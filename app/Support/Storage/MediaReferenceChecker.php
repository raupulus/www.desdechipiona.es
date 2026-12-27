<?php

declare(strict_types=1);

namespace App\Support\Storage;

use Illuminate\Support\Facades\DB;

/**
 * Comprueba si una ruta relativa en el disco público sigue referenciada
 * por algún registro editorial o de usuario antes de eliminar el archivo físico.
 */
final class MediaReferenceChecker
{
    /**
     * Determina si la ruta relativa indicada está referenciada en cualquiera de las
     * tablas de contenido (`pages`, `news`, `posts`, `categories`, `slides`, `sections`, `users`),
     * incluyendo registros en papelera (soft-deleted) y referencias incrustadas en `content`.
     */
    public static function isReferenced(string $relativePath): bool
    {
        $path = ltrim(trim($relativePath), '/');
        if ($path === '') {
            return false;
        }

        // Comprobación directa en columnas de imagen (exact match)
        if (
            DB::table('pages')->where('image', $path)->orWhere('social_image', $path)->exists()
            || DB::table('news')->where('image', $path)->orWhere('social_image', $path)->exists()
            || DB::table('posts')->where('image', $path)->exists()
            || DB::table('categories')->where('image', $path)->exists()
            || DB::table('slides')->where('image', $path)->orWhere('image_vertical', $path)->exists()
            || DB::table('sections')->where('image', $path)->exists()
            || DB::table('users')->where('avatar', $path)->exists()
        ) {
            return true;
        }

        // Comprobación de referencias incrustadas dentro de cuerpos `content` (Markdown/HTML/bloques JSON)
        foreach (['pages', 'news', 'posts', 'slides', 'sections'] as $table) {
            if (self::tableContentContainsPath($table, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Comprueba si la columna `content` de una tabla contiene la ruta relativa indicada
     * (compatible tanto con JSONB en PostgreSQL como con TEXT JSON escapado `\/` en SQLite).
     */
    private static function tableContentContainsPath(string $table, string $path): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            return DB::table($table)
                ->whereNotNull('content')
                ->whereRaw('strpos(content::text, ?) > 0', [$path])
                ->exists();
        }

        $escapedPath = str_replace('/', '\\/', $path);

        return DB::table($table)
            ->whereNotNull('content')
            ->where(function ($query) use ($path, $escapedPath): void {
                $query->whereRaw('instr(CAST(content AS TEXT), ?) > 0', [$path])
                    ->orWhereRaw('instr(CAST(content AS TEXT), ?) > 0', [$escapedPath]);
            })
            ->exists();
    }
}
