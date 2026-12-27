<?php

namespace App\Traits;

use App\Support\Storage\MediaReferenceChecker;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Trait para eliminar físicamente del disco 'public' los archivos de imagen o avatar
 * asociados a un modelo cuando son reemplazados o cuando el registro se elimina definitivamente.
 *
 * El borrado físico se difiere mediante `DB::afterCommit()` para no destruir archivos si la
 * transacción revierte, y verifica antes de borrar que la ruta no siga referenciada en otro
 * atributo del mismo modelo ni en otros registros de la plataforma.
 */
trait CleansUpStorageFiles
{
    /**
     * Registra los eventos del ciclo de vida del modelo para limpiar archivos huérfanos.
     */
    public static function bootCleansUpStorageFiles(): void
    {
        static::updated(function ($model): void {
            $pathsToCheck = [];

            foreach ($model->storageFileAttributes() as $attribute) {
                if ($model->wasChanged($attribute)) {
                    $original = $model->getOriginal($attribute);
                    if (is_string($original) && $original !== '') {
                        $pathsToCheck[] = $original;
                    }
                }
            }

            static::scheduleStorageCleanup($pathsToCheck);
        });

        $deleteFiles = function ($model): void {
            $pathsToCheck = [];

            foreach ($model->storageFileAttributes() as $attribute) {
                $path = $model->getAttribute($attribute);
                if (is_string($path) && $path !== '') {
                    $pathsToCheck[] = $path;
                }
            }

            static::scheduleStorageCleanup($pathsToCheck);
        };

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::forceDeleted($deleteFiles);
        } else {
            static::deleted($deleteFiles);
        }
    }

    /**
     * Programa la eliminación diferida tras el commit de la transacción activa,
     * borrando únicamente archivos relativos en storage que ya no estén referenciados.
     *
     * @param  array<int, string>  $paths
     */
    protected static function scheduleStorageCleanup(array $paths): void
    {
        $candidates = array_values(array_unique(array_filter(
            $paths,
            static function (string $path): bool {
                $trimmed = trim($path);

                return $trimmed !== ''
                    && ! str_starts_with($trimmed, 'http://')
                    && ! str_starts_with($trimmed, 'https://')
                    && ! str_starts_with($trimmed, 'images/');
            }
        )));

        if ($candidates === []) {
            return;
        }

        DB::afterCommit(static function () use ($candidates): void {
            foreach ($candidates as $path) {
                if (! MediaReferenceChecker::isReferenced($path)) {
                    Storage::disk('public')->delete($path);
                }
            }
        });
    }

    /**
     * Atributos del modelo que almacenan rutas de archivo en Storage::disk('public').
     *
     * @return array<int, string>
     */
    protected function storageFileAttributes(): array
    {
        return property_exists($this, 'storageAttributes')
            ? $this->storageAttributes
            : ['image'];
    }
}
