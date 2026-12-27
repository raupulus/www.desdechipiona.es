<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion;

use App\Models\Category;
use Illuminate\Support\Str;

/**
 * Resuelve nombres o slugs de categorías a IDs existentes en `categories`,
 * aplicando la política configurada (`create` | `ignore`) para categorías nuevas.
 */
class CategoryResolver
{
    /**
     * Convierte una lista de slugs o nombres en IDs de `Category`.
     * Compatible tanto con PostgreSQL como con SQLite (en tests).
     *
     * @param  array<int, string>  $inputs  Slugs o nombres recibidos en la petición
     * @param  string  $locale  Idioma principal del nombre (`es` o `en`)
     * @return array<int, int> IDs únicos de categorías resueltas
     */
    public function resolveIds(array $inputs, string $locale = 'es'): array
    {
        $policy = (string) config('content_ingestion.unknown_categories', 'create');
        $ids = [];

        $existing = Category::query()->get(['id', 'slug', 'name']);

        foreach ($inputs as $raw) {
            $value = trim($raw);
            if ($value === '') {
                continue;
            }

            $slug = Str::slug($value);
            if ($slug === '') {
                continue;
            }

            $needle = mb_strtolower($value);
            $category = $existing->first(function (Category $cat) use ($slug, $needle, $locale): bool {
                if ($cat->slug === $slug) {
                    return true;
                }

                $esName = mb_strtolower((string) $cat->getTranslation('name', 'es', false));
                $locName = mb_strtolower((string) $cat->getTranslation('name', $locale, false));

                return $esName === $needle || ($locName !== '' && $locName === $needle);
            });

            if (! $category instanceof Category && $policy === 'create') {
                // Comprobar si existía en papelera para restaurarla en lugar de colisionar por slug único
                $trashed = Category::onlyTrashed()->where('slug', $slug)->first();
                if ($trashed instanceof Category) {
                    $trashed->restore();
                    $trashed->update(['is_active' => true]);
                    $category = $trashed;
                } else {
                    $translations = ['es' => $value];
                    if ($locale !== 'es') {
                        $translations[$locale] = $value;
                    }

                    $category = Category::create([
                        'slug' => $slug,
                        'name' => $translations,
                        'is_active' => true,
                        'order' => 0,
                    ]);
                }

                $existing->push($category);
            }

            if ($category instanceof Category) {
                $ids[] = (int) $category->id;
            }
        }

        return array_values(array_unique($ids));
    }
}
