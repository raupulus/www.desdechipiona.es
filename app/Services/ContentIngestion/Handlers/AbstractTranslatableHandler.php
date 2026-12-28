<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion\Handlers;

use App\Contracts\ContentCollectionHandler;
use App\Enums\ContentStatus;
use App\Models\Category;
use App\Models\Page;
use App\Rules\TranslatableString;
use App\Rules\ValidPublicWebpPath;
use App\Services\ContentIngestion\CategoryResolver;
use App\Services\ContentIngestion\ContentSanitizer;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Base compartida para handlers de colecciones editoriales traducibles (`Page`, `News`, `Post`).
 * Centraliza la validación común, la fusión/reemplazo de traducciones ES/EN en PUT/PATCH,
 * la resolución de categorías, páginas relacionadas y fechas normalizadas a `APP_TIMEZONE`.
 */
abstract class AbstractTranslatableHandler implements ContentCollectionHandler
{
    public function __construct(
        protected readonly ContentSanitizer $sanitizer,
        protected readonly CategoryResolver $categoryResolver,
    ) {}

    /**
     * Estados aceptados en el listado filtrado.
     *
     * @return array<int, string>
     */
    public function acceptedFilterStatuses(): array
    {
        return array_map(static fn (ContentStatus $case): string => $case->value, ContentStatus::cases());
    }

    /**
     * Reglas de validación base compartidas por `pages`, `news` y `posts`.
     *
     * @return array<string, mixed>
     */
    protected function baseEditorialRules(bool $isCreate, bool $isPatch): array
    {
        $availableLocales = (array) config('content_ingestion.available_locales', ['es', 'en']);
        $reservedSlugs = (array) config('content_ingestion.reserved_slugs', []);
        $requiredOrSometimes = $isPatch ? 'sometimes' : 'required';

        return [
            'locale' => ['nullable', 'string', Rule::in($availableLocales)],
            'slug' => $isCreate
                ? [
                    'required',
                    'string',
                    'max:255',
                    'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                    Rule::notIn($reservedSlugs),
                ]
                : [
                    'nullable',
                    'string',
                    'max:255',
                    'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                    Rule::notIn($reservedSlugs),
                ],
            'title' => [$requiredOrSometimes, new TranslatableString(maxLength: 255, requireNonEmpty: ! $isPatch)],
            'excerpt' => ['nullable', new TranslatableString(maxLength: 1023)],
            'description' => ['nullable', new TranslatableString(maxLength: 1023)],
            'content' => [$requiredOrSometimes, new TranslatableString(maxLength: null, requireNonEmpty: ! $isPatch)],
            'status' => ['nullable', 'string', Rule::in($this->acceptedFilterStatuses())],
            'is_active' => ['nullable', 'boolean'],
            'featured' => ['nullable', 'boolean'],
            'auto_share' => ['nullable', 'boolean'],
            'image' => ['nullable', 'string', 'max:500', new ValidPublicWebpPath],
            'cover_path' => ['nullable', 'string', 'max:500', new ValidPublicWebpPath],
            'category' => ['nullable', 'string', 'max:100'],
            'categories' => ['nullable', 'array', 'max:20'],
            'categories.*' => ['string', 'max:100'],
            'seo' => ['nullable', 'array'],
            'seo.title' => ['nullable', new TranslatableString(maxLength: 255)],
            'seo.description' => ['nullable', new TranslatableString(maxLength: 500)],
            'seo.keywords' => ['nullable', new TranslatableString(maxLength: 511)],
            'published_at' => ['nullable', 'date'],
            'created_at' => ['nullable', 'date'],
            'updated_at' => ['nullable', 'date'],
            'extra' => ['nullable', 'array'],
        ];
    }

    /**
     * Reglas de validación detalladas para referencias documentales (`source_references`).
     *
     * @return array<string, mixed>
     */
    protected function sourceReferenceValidationRules(): array
    {
        return [
            'source_references' => ['nullable', 'array', 'max:100'],
            'source_references.*' => [
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value)) {
                        if (mb_strlen($value) > 500) {
                            $fail('Cada referencia textual no puede superar los 500 caracteres.');
                        }

                        return;
                    }

                    if (! is_array($value)) {
                        $fail('Cada referencia documental debe ser una cadena o un objeto estructurado.');
                    }
                },
            ],
            'source_references.*.id' => ['nullable', 'string', 'max:20'],
            'source_references.*.title' => ['nullable', 'string', 'max:500'],
            'source_references.*.author' => ['nullable', 'string', 'max:500'],
            'source_references.*.year' => [
                'nullable',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_int($value) && ! is_string($value)) {
                        $fail('El año de la referencia debe ser un entero o una cadena de texto.');

                        return;
                    }

                    if (mb_strlen((string) $value) > 30) {
                        $fail('El año de la referencia no puede superar los 30 caracteres.');
                    }
                },
            ],
            'source_references.*.url' => ['nullable', 'string', 'max:2048'],
        ];
    }

    /**
     * Aplica filtros comunes (`status`, `updated_since`, `q`) compatibles con PostgreSQL y SQLite.
     *
     * @param  Builder<covariant Model>  $query
     * @param  array<string, mixed>  $filters
     */
    protected function applyCommonFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if ($filters['updated_since'] instanceof Carbon) {
            $query->where('updated_at', '>=', $filters['updated_since']);
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $isPgsql = $query->getConnection()->getDriverName() === 'pgsql';
            $likeOp = $isPgsql ? 'ILIKE' : 'LIKE';
            $term = '%'.addcslashes($search, '%_\\').'%';

            $query->where(function (Builder $sub) use ($isPgsql, $likeOp, $term): void {
                $sub->where('slug', $likeOp, $term);
                if ($isPgsql) {
                    $sub->orWhereRaw("COALESCE(title->>'es', '') ILIKE ? OR COALESCE(title->>'en', '') ILIKE ?", [$term, $term]);
                } else {
                    $sub->orWhere('title', $likeOp, $term);
                }
            });
        }
    }

    /**
     * Resuelve el idioma activo del payload (`es` por defecto).
     *
     * @param  array<string, mixed>  $validated
     */
    protected function resolveLocale(array $validated): string
    {
        return (string) ($validated['locale'] ?? config('content_ingestion.default_locale', 'es'));
    }

    /**
     * Fusiona una cadena o mapa de traducciones sobre las traducciones existentes del modelo
     * sin perder traducciones de otros idiomas en `PATCH`.
     *
     * @param  array<string, string>  $existing
     * @param  callable(string): ?string  $transform
     * @return array<string, string>
     */
    protected function mergeTranslatableValue(
        array $existing,
        mixed $incoming,
        string $locale,
        bool $isPatch,
        callable $transform,
    ): array {
        $base = $isPatch ? $existing : [];

        if (is_string($incoming)) {
            $processed = $transform($incoming);
            if ($processed !== null && trim($processed) !== '') {
                $base[$locale] = $processed;
            } else {
                unset($base[$locale]);
            }

            return $base;
        }

        if (is_array($incoming)) {
            foreach ($incoming as $lang => $text) {
                if (! is_string($lang)) {
                    continue;
                }
                if ($text === null) {
                    unset($base[$lang]);

                    continue;
                }
                if (is_string($text)) {
                    $processed = $transform($text);
                    if ($processed !== null && trim($processed) !== '') {
                        $base[$lang] = $processed;
                    } else {
                        unset($base[$lang]);
                    }
                }
            }
        }

        return $base;
    }

    /**
     * Garantiza que tras el saneamiento quede al menos una traducción no vacía.
     *
     * @param  array<string, string>  $translations
     */
    protected function assertNonEmptyTranslations(array $translations, string $field, string $message): void
    {
        foreach ($translations as $text) {
            if (is_string($text) && trim($text) !== '') {
                return;
            }
        }

        throw ValidationException::withMessages([
            $field => [$message],
        ]);
    }

    /**
     * Extrae un campo aceptando tanto clave de nivel superior como anidada en `extra.*`.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     * @return array{0: bool, 1: mixed} [si estuvo presente en el input, valor validado]
     */
    protected function extractField(array $validated, array $rawInput, string $key): array
    {
        if (array_key_exists($key, $rawInput)) {
            return [true, $validated[$key] ?? null];
        }

        if (Arr::has($rawInput, 'extra.'.$key)) {
            return [true, Arr::get($validated, 'extra.'.$key)];
        }

        return [false, null];
    }

    /**
     * Recopila las categorías enviadas (`category` + `categories`) y determina si deben sincronizarse.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     * @return array{0: bool, 1: array<int, string>}
     */
    protected function extractCategoryInputs(array $validated, array $rawInput): array
    {
        $present = array_key_exists('category', $rawInput) || array_key_exists('categories', $rawInput);
        if (! $present) {
            return [false, []];
        }

        $values = [];
        if (isset($validated['category']) && is_string($validated['category'])) {
            $values[] = $validated['category'];
        }
        if (isset($validated['categories']) && is_array($validated['categories'])) {
            foreach ($validated['categories'] as $cat) {
                if (is_string($cat)) {
                    $values[] = $cat;
                }
            }
        }

        return [true, $values];
    }

    /**
     * Convierte una lista de slugs de páginas a sus IDs reales en `pages` (excluyendo opcionalmente un ID).
     *
     * @param  array<int, string>  $slugs
     * @return array<int, int>
     */
    protected function resolveRelatedPageIds(array $slugs, ?int $excludePageId = null): array
    {
        $cleanSlugs = array_values(array_unique(array_filter(
            array_map(static fn (mixed $s): string => is_string($s) ? trim($s) : '', $slugs),
            static fn (string $s): bool => $s !== ''
        )));

        if ($cleanSlugs === []) {
            return [];
        }

        $query = Page::query()->whereIn('slug', $cleanSlugs);
        if ($excludePageId !== null) {
            $query->where('id', '!=', $excludePageId);
        }

        return $query->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Convierte una fecha entrante ISO 8601 a la zona horaria configurada de la aplicación
     * (`Europe/Madrid`) para persistir y comparar sin desfase frente a columnas
     * PostgreSQL `TIMESTAMP WITHOUT TIME ZONE`.
     */
    protected function parseAppDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $appTimezone = (string) config('app.timezone', 'Europe/Madrid');

        return Carbon::parse($value, $appTimezone)->setTimezone($appTimezone);
    }

    /**
     * Serializa una fecha del modelo a ISO 8601 en UTC sin mutar la instancia Carbon original.
     */
    protected function formatIsoUtc(?Carbon $date): ?string
    {
        return $date?->copy()->utc()->toISOString();
    }

    /**
     * Aplica timestamps explícitos (`created_at` / `updated_at`) al final de la operación.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    protected function applyExplicitTimestamps(Model $record, array $validated, array $rawInput): void
    {
        $dirty = false;
        if (array_key_exists('created_at', $rawInput) && ! empty($validated['created_at'])) {
            $record->created_at = $this->parseAppDate($validated['created_at']);
            $dirty = true;
        }
        if (array_key_exists('updated_at', $rawInput) && ! empty($validated['updated_at'])) {
            $record->updated_at = $this->parseAppDate($validated['updated_at']);
            $dirty = true;
        }

        if ($dirty) {
            $record->timestamps = false;
            $record->saveQuietly();
            $record->timestamps = true;
        }
    }

    /**
     * Serializa las categorías cargadas sin disparar lazy loading.
     *
     * @param  iterable<int, Category>  $categories
     * @return array<int, array<string, mixed>>
     */
    protected function serializeCategories(iterable $categories): array
    {
        $items = [];
        foreach ($categories as $category) {
            $items[] = [
                'id' => (int) $category->id,
                'slug' => $category->slug,
                'name' => $category->getTranslation('name', 'es', false) ?: $category->name,
                'translations' => $category->getTranslations('name'),
            ];
        }

        return $items;
    }

    /**
     * Serializa las páginas enlazadas cargadas sin disparar lazy loading.
     *
     * @param  iterable<int, Page>  $pages
     * @return array<int, array<string, mixed>>
     */
    protected function serializeRelatedPages(iterable $pages): array
    {
        $items = [];
        foreach ($pages as $page) {
            $items[] = [
                'id' => (int) $page->id,
                'slug' => $page->slug,
                'title' => $page->getTranslation('title', 'es', false) ?: $page->title,
            ];
        }

        return $items;
    }

    /**
     * Aplica campos SEO (`seo.title`, `seo.description`, `seo.keywords`) preservando
     * subclaves omitidas en `PATCH`, reemplazando completamente en `PUT` y soportando `"seo": null`.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    protected function applySeoFields(Model $record, array $validated, array $rawInput, string $locale, bool $isPatch): void
    {
        $map = [
            'title' => 'seo_title',
            'description' => 'seo_description',
            'keywords' => 'seo_keywords',
        ];

        if (! array_key_exists('seo', $rawInput)) {
            if (! $isPatch) {
                foreach ($map as $attribute) {
                    $record->replaceTranslations($attribute, []);
                }
            }

            return;
        }

        if ($rawInput['seo'] === null || ($validated['seo'] ?? null) === null) {
            foreach ($map as $attribute) {
                if ($isPatch) {
                    $existing = method_exists($record, 'getTranslations') ? $record->getTranslations($attribute) : [];
                    unset($existing[$locale]);
                    $record->replaceTranslations($attribute, $existing);
                } else {
                    $record->replaceTranslations($attribute, []);
                }
            }

            return;
        }

        $seoRaw = is_array($rawInput['seo']) ? $rawInput['seo'] : [];
        $seoVal = is_array($validated['seo']) ? $validated['seo'] : [];

        foreach ($map as $inputKey => $attribute) {
            if (! array_key_exists($inputKey, $seoRaw)) {
                if (! $isPatch) {
                    $record->replaceTranslations($attribute, []);
                }

                continue;
            }

            $existing = method_exists($record, 'getTranslations') ? $record->getTranslations($attribute) : [];
            $incoming = $seoVal[$inputKey] ?? null;

            if ($incoming === null) {
                if ($isPatch) {
                    unset($existing[$locale]);
                    $record->replaceTranslations($attribute, $existing);
                } else {
                    $record->replaceTranslations($attribute, []);
                }

                continue;
            }

            $merged = $this->mergeTranslatableValue(
                existing: $existing,
                incoming: $incoming,
                locale: $locale,
                isPatch: $isPatch,
                transform: fn (string $v): ?string => $this->sanitizer->sanitizePlainEditorialText($v),
            );
            $record->replaceTranslations($attribute, $merged);
        }
    }
}
