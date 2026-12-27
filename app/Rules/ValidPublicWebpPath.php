<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Regla de validación que verifica que una ruta de imagen relativa corresponda a un
 * archivo regular `.webp` existente en el disco público dentro de los directorios permitidos.
 * Bloquea path traversal (`..`), enlaces simbólicos, directorios falsos (`.webp`),
 * URLs externas y formatos distintos a `.webp`.
 */
class ValidPublicWebpPath implements ValidationRule
{
    /**
     * Valida la ruta relativa del archivo WebP en el disco público.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            $fail('La ruta de la imagen debe ser una cadena de texto válida.');

            return;
        }

        $path = trim($value);

        if (
            str_contains($path, "\0")
            || str_contains($path, '..')
            || str_contains($path, '\\')
            || str_starts_with($path, '/')
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $path) === 1
        ) {
            $fail('La ruta de la imagen no es válida por motivos de seguridad.');

            return;
        }

        if (! preg_match('/\.webp$/i', $path)) {
            $fail('Todas las imágenes deben estar obligatoriamente en formato WebP (.webp).');

            return;
        }

        $allowedDirectories = (array) config('content_ingestion.media.allowed_directories', [
            'pages',
            'news',
            'posts',
            'content/inline',
        ]);

        $inAllowedDirectory = false;
        foreach ($allowedDirectories as $dir) {
            $prefix = trim((string) $dir, '/').'/';
            if (str_starts_with($path, $prefix)) {
                $inAllowedDirectory = true;
                break;
            }
        }

        if (! $inAllowedDirectory) {
            $fail('La imagen debe residir en uno de los directorios permitidos ('.implode(', ', $allowedDirectories).').');

            return;
        }

        $disk = (string) config('content_ingestion.media.disk', 'public');
        $filesystem = Storage::disk($disk);

        if (! $filesystem->fileExists($path)) {
            $fail('La imagen indicada no existe en el almacenamiento público. Súbela primero mediante POST /api/v1/content/media.');

            return;
        }

        $driver = (string) config("filesystems.disks.{$disk}.driver", 'local');
        if ($driver === 'local') {
            $fullPath = $filesystem->path($path);
            $rootPath = $filesystem->path('');

            if (is_link($fullPath) || ! is_file($fullPath)) {
                $fail('La ruta de la imagen no corresponde a un archivo regular válido.');

                return;
            }

            $resolvedRoot = realpath($rootPath);
            $resolvedFile = realpath($fullPath);

            if (
                $resolvedRoot === false
                || $resolvedFile === false
                || ! str_starts_with($resolvedFile, rtrim($resolvedRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)
            ) {
                $fail('La ruta de la imagen no es válida por motivos de seguridad.');
            }
        }
    }
}
