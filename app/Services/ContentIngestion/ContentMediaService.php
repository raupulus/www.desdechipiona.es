<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion;

use App\Support\Storage\MediaReferenceChecker;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Imagick;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Servicio de ingesta multimedia para la API de contenidos.
 *
 * Valida formatos seguros (JPEG, PNG, WebP — bloqueando SVG), valida correspondencia
 * entre tipo binario (`IMAGETYPE_*`) y MIME, protege contra bombas de píxeles, elimina
 * metadatos EXIF y almacena obligatoriamente re-codificado en formato `.webp` dentro
 * de `Storage::disk('public')`.
 */
class ContentMediaService
{
    /** @var array<int, string> Tipos MIME permitidos */
    public const SAFE_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /** @var array<int, string> Mapa estricto de constantes IMAGETYPE_* a MIME permitido */
    private const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_WEBP => 'image/webp',
    ];

    /**
     * Valida, convierte a WebP sin EXIF y almacena una imagen subida en disco público.
     *
     * @param  UploadedFile  $uploadedFile  Archivo recibido en multipart/form-data
     * @param  string|null  $directory  Subdirectorio permitido (`pages`, `news`, `posts`, `content/inline`)
     * @param  string|null  $preferredName  Nombre base opcional (se convierte a slug seguro)
     * @return array<string, mixed> Metadatos del archivo WebP almacenado
     *
     * @throws InvalidArgumentException Si la imagen es inválida o supera los límites de seguridad
     * @throws RuntimeException Si falla el almacenamiento en disco
     */
    public function storeUploadedImage(
        UploadedFile $uploadedFile,
        ?string $directory = null,
        ?string $preferredName = null,
    ): array {
        if (! $uploadedFile->isValid()) {
            throw new InvalidArgumentException('Archivo subido corrupto o incompleto.');
        }

        $realPath = $uploadedFile->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            throw new InvalidArgumentException('No se pudo leer el archivo temporal.');
        }

        $detectedMime = (string) ($uploadedFile->getMimeType() ?? '');
        if (! in_array($detectedMime, self::SAFE_IMAGE_MIMES, true)) {
            throw new InvalidArgumentException('Formato MIME no permitido.');
        }

        $imageInfo = @getimagesize($realPath);
        if (! is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
            throw new InvalidArgumentException('El archivo no es una imagen raster válida.');
        }

        $imageType = (int) ($imageInfo[2] ?? 0);
        if (! isset(self::ALLOWED_IMAGE_TYPES[$imageType]) || self::ALLOWED_IMAGE_TYPES[$imageType] !== $detectedMime) {
            throw new InvalidArgumentException('El formato binario de la imagen no coincide con el tipo MIME detectado.');
        }

        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];
        $maxPixels = max(1, (int) config('content_ingestion.media.max_pixels', 25_000_000));

        if (($width * $height) > $maxPixels) {
            throw new InvalidArgumentException('La imagen excede el máximo de píxeles permitido.');
        }

        $allowedDirectories = (array) config('content_ingestion.media.allowed_directories', [
            'pages',
            'news',
            'posts',
            'content/inline',
        ]);
        $defaultDirectory = (string) config('content_ingestion.media.default_directory', 'content/inline');
        $targetDir = trim((string) ($directory ?: $defaultDirectory), '/');

        if (! in_array($targetDir, $allowedDirectories, true)) {
            throw new InvalidArgumentException('Directorio de destino no permitido.');
        }

        $baseName = $preferredName !== null && trim($preferredName) !== ''
            ? Str::slug(pathinfo($preferredName, PATHINFO_FILENAME))
            : Str::slug(pathinfo($uploadedFile->getClientOriginalName(), PATHINFO_FILENAME));

        $baseName = $baseName !== '' ? Str::limit($baseName, 80, '') : 'media';
        $fileName = $baseName.'-'.Str::lower(Str::random(10)).'.webp';
        $relativePath = $targetDir.'/'.$fileName;

        [$webpBinary, $finalWidth, $finalHeight] = $this->convertToWebp($realPath, $detectedMime, $maxPixels);

        $disk = (string) config('content_ingestion.media.disk', 'public');
        $stored = Storage::disk($disk)->put($relativePath, $webpBinary);
        if ($stored !== true) {
            throw new RuntimeException('No se pudo almacenar la imagen WebP en el disco público.');
        }

        return [
            'path' => $relativePath,
            'url' => Storage::disk($disk)->url($relativePath),
            'directory' => $targetDir,
            'name' => $fileName,
            'original_name' => $uploadedFile->getClientOriginalName(),
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'size' => strlen($webpBinary),
            'width' => $finalWidth,
            'height' => $finalHeight,
        ];
    }

    /**
     * Comprueba si una ruta de imagen relativa sigue referenciada por algún contenido en BD.
     */
    public function isReferenced(string $relativePath): bool
    {
        return MediaReferenceChecker::isReferenced($relativePath);
    }

    /**
     * Elimina un archivo WebP previamente subido del disco público.
     */
    public function deleteByPath(string $relativePath): bool
    {
        $disk = (string) config('content_ingestion.media.disk', 'public');

        return Storage::disk($disk)->delete($relativePath);
    }

    /**
     * Convierte obligatoriamente una imagen raster segura a WebP eliminando metadatos EXIF
     * (sin passthrough de WebP crudo).
     *
     * @return array{0: string, 1: int, 2: int} [binario WebP, ancho final, alto final]
     */
    private function convertToWebp(string $sourcePath, string $mimeType, int $maxPixels): array
    {
        $quality = max(10, min(100, (int) config('content_ingestion.media.webp_quality', 84)));

        if (class_exists(Imagick::class)) {
            $coderPrefix = match ($mimeType) {
                'image/jpeg' => 'jpeg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                default => throw new InvalidArgumentException('Formato MIME no permitido.'),
            };

            $imagick = new Imagick;

            try {
                $imagick->setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 128 * 1024 * 1024);
                $imagick->setResourceLimit(Imagick::RESOURCETYPE_MAP, 256 * 1024 * 1024);
                $imagick->setResourceLimit(Imagick::RESOURCETYPE_DISK, 256 * 1024 * 1024);
                $imagick->setResourceLimit(Imagick::RESOURCETYPE_AREA, $maxPixels);
                $imagick->setResourceLimit(Imagick::RESOURCETYPE_TIME, 15);

                $imagick->readImage($coderPrefix.':'.$sourcePath.'[0]');
                $imagick->setIteratorIndex(0);
                $imagick->autoOrient();
                $imagick->stripImage();
                $imagick->setImageFormat('webp');
                $imagick->setImageCompressionQuality($quality);

                $finalWidth = (int) $imagick->getImageWidth();
                $finalHeight = (int) $imagick->getImageHeight();
                $blob = $imagick->getImageBlob();

                if ($blob === '') {
                    throw new InvalidArgumentException('No se pudo generar el binario WebP.');
                }

                return [$blob, $finalWidth, $finalHeight];
            } catch (InvalidArgumentException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new InvalidArgumentException('Error al procesar la imagen con Imagick: '.$e->getMessage(), 0, $e);
            } finally {
                $imagick->clear();
                $imagick->destroy();
            }
        }

        if (function_exists('imagewebp')) {
            $resource = match ($mimeType) {
                'image/jpeg' => @imagecreatefromjpeg($sourcePath),
                'image/png' => @imagecreatefrompng($sourcePath),
                'image/webp' => @imagecreatefromwebp($sourcePath),
                default => false,
            };

            if (! $resource instanceof GdImage) {
                throw new InvalidArgumentException('No se pudo decodificar la imagen con GD.');
            }

            if ($mimeType === 'image/jpeg') {
                $resource = $this->applyGdExifOrientation($resource, $sourcePath);
            }

            if (function_exists('imagepalettetotruecolor')) {
                imagepalettetotruecolor($resource);
            }
            imagealphablending($resource, true);
            imagesavealpha($resource, true);

            ob_start();
            $encoded = imagewebp($resource, null, $quality);
            $blob = (string) ob_get_clean();
            $finalWidth = imagesx($resource);
            $finalHeight = imagesy($resource);
            unset($resource);

            if ($encoded === false || $blob === '') {
                throw new InvalidArgumentException('No se pudo codificar la imagen a WebP.');
            }

            return [$blob, $finalWidth, $finalHeight];
        }

        throw new InvalidArgumentException('El servidor no dispone de soporte Imagick/GD para convertir la imagen a WebP.');
    }

    /**
     * Aplica la rotación/volteo según orientación EXIF en imágenes JPEG procesadas con GD.
     */
    private function applyGdExifOrientation(GdImage $image, string $sourcePath): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($sourcePath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return match ($orientation) {
            2 => tap($image, static fn (GdImage $img) => imageflip($img, IMG_FLIP_HORIZONTAL)),
            3 => imagerotate($image, 180, 0) ?: $image,
            4 => tap($image, static fn (GdImage $img) => imageflip($img, IMG_FLIP_VERTICAL)),
            5 => tap(imagerotate($image, -90, 0) ?: $image, static fn (GdImage $img) => imageflip($img, IMG_FLIP_HORIZONTAL)),
            6 => imagerotate($image, -90, 0) ?: $image,
            7 => tap(imagerotate($image, 90, 0) ?: $image, static fn (GdImage $img) => imageflip($img, IMG_FLIP_HORIZONTAL)),
            8 => imagerotate($image, 90, 0) ?: $image,
            default => $image,
        };
    }
}
