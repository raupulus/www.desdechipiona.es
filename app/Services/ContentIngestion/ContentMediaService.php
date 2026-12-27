<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Imagick;
use InvalidArgumentException;
use Throwable;

/**
 * Servicio de ingesta multimedia para la API de contenidos.
 *
 * Valida formatos seguros (JPEG, PNG, WebP — bloqueando SVG), protege contra bombas
 * de píxeles, elimina metadatos EXIF y almacena obligatoriamente en formato `.webp`
 * dentro de `Storage::disk('public')`.
 */
class ContentMediaService
{
    /** @var array<int, string> Tipos MIME permitidos */
    public const SAFE_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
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

        [$webpBinary, $finalWidth, $finalHeight] = $this->convertToWebp($realPath, $detectedMime, $width, $height);

        $disk = (string) config('content_ingestion.media.disk', 'public');
        Storage::disk($disk)->put($relativePath, $webpBinary);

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
     * Elimina un archivo WebP previamente subido del disco público.
     */
    public function deleteByPath(string $relativePath): bool
    {
        $disk = (string) config('content_ingestion.media.disk', 'public');

        return Storage::disk($disk)->delete($relativePath);
    }

    /**
     * Convierte una imagen raster segura a WebP eliminando metadatos EXIF.
     *
     * @return array{0: string, 1: int, 2: int} [binario WebP, ancho final, alto final]
     */
    private function convertToWebp(string $sourcePath, string $mimeType, int $fallbackWidth, int $fallbackHeight): array
    {
        $quality = max(10, min(100, (int) config('content_ingestion.media.webp_quality', 84)));

        if (class_exists(Imagick::class)) {
            try {
                $imagick = new Imagick;
                $imagick->setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 128 * 1024 * 1024);
                $imagick->setResourceLimit(Imagick::RESOURCETYPE_MAP, 256 * 1024 * 1024);
                $imagick->readImage($sourcePath);
                $imagick->setIteratorIndex(0);
                $imagick->autoOrient();
                $imagick->stripImage();
                $imagick->setImageFormat('webp');
                $imagick->setImageCompressionQuality($quality);

                $finalWidth = (int) $imagick->getImageWidth();
                $finalHeight = (int) $imagick->getImageHeight();
                $blob = $imagick->getImageBlob();
                $imagick->clear();
                $imagick->destroy();

                if ($blob === '') {
                    throw new InvalidArgumentException('No se pudo generar el binario WebP.');
                }

                return [$blob, $finalWidth, $finalHeight];
            } catch (Throwable $e) {
                throw new InvalidArgumentException('Error al procesar la imagen con Imagick: '.$e->getMessage(), 0, $e);
            }
        }

        if (function_exists('imagewebp')) {
            $resource = match ($mimeType) {
                'image/jpeg' => @imagecreatefromjpeg($sourcePath),
                'image/png' => @imagecreatefrompng($sourcePath),
                'image/webp' => @imagecreatefromwebp($sourcePath),
                default => false,
            };

            if ($resource === false) {
                throw new InvalidArgumentException('No se pudo decodificar la imagen con GD.');
            }

            if (function_exists('imagepalettetotruecolor')) {
                imagepalettetotruecolor($resource);
            }
            imagealphablending($resource, true);
            imagesavealpha($resource, true);

            ob_start();
            imagewebp($resource, null, $quality);
            $blob = (string) ob_get_clean();
            $finalWidth = imagesx($resource);
            $finalHeight = imagesy($resource);
            imagedestroy($resource);

            if ($blob === '') {
                throw new InvalidArgumentException('No se pudo codificar la imagen a WebP.');
            }

            return [$blob, $finalWidth, $finalHeight];
        }

        if ($mimeType === 'image/webp') {
            $blob = file_get_contents($sourcePath);
            if ($blob !== false && $blob !== '') {
                return [$blob, $fallbackWidth, $fallbackHeight];
            }
        }

        throw new InvalidArgumentException('El servidor no dispone de soporte Imagick/GD para convertir la imagen a WebP.');
    }
}
