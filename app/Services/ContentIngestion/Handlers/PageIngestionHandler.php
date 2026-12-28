<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion\Handlers;

use App\Enums\ContentGroup;
use App\Enums\ContentStatus;
use App\Enums\EvidenceLevel;
use App\Enums\HistoricalEra;
use App\Models\Page;
use App\Models\User;
use App\Rules\TranslatableString;
use App\Rules\ValidPublicWebpPath;
use App\Support\YouTubeUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Handler de ingesta para páginas enciclopédicas y fichas patrimoniales (`App\Models\Page`).
 */
class PageIngestionHandler extends AbstractTranslatableHandler
{
    public function key(): string
    {
        return 'pages';
    }

    public function label(): string
    {
        return 'Páginas enciclopédicas y patrimonio';
    }

    /**
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return ['page'];
    }

    /**
     * @return class-string<Model>
     */
    public function modelClass(): string
    {
        return Page::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'key' => $this->key(),
            'label' => $this->label(),
            'aliases' => $this->aliases(),
            'identifier' => 'slug',
            'content_format' => 'markdown',
            'supports_translations' => true,
            'available_locales' => (array) config('content_ingestion.available_locales', ['es', 'en']),
            'requires_platform' => false,
            'statuses' => $this->acceptedFilterStatuses(),
            'enums' => [
                'content_group' => array_map(static fn (ContentGroup $c): string => $c->value, ContentGroup::cases()),
                'historical_era' => array_map(static fn (HistoricalEra $c): string => $c->value, HistoricalEra::cases()),
                'evidence_level' => array_map(static fn (EvidenceLevel $c): string => $c->value, EvidenceLevel::cases()),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationRules(bool $isCreate, bool $isPatch): array
    {
        $groupValues = array_map(static fn (ContentGroup $c): string => $c->value, ContentGroup::cases());
        $eraValues = array_map(static fn (HistoricalEra $c): string => $c->value, HistoricalEra::cases());
        $evidenceValues = array_map(static fn (EvidenceLevel $c): string => $c->value, EvidenceLevel::cases());

        $specific = array_merge([
            'content_group' => ['nullable', 'string', Rule::in($groupValues)],
            'historical_era' => ['nullable', 'string', Rule::in($eraValues)],
            'period_label' => ['nullable', 'string', 'max:120'],
            'year_start' => ['nullable', 'integer', 'between:-32000,32000'],
            'year_end' => ['nullable', 'integer', 'between:-32000,32000'],
            'evidence_level' => ['nullable', 'string', Rule::in($evidenceValues)],
            'evidence_note' => ['nullable', new TranslatableString(maxLength: 2000)],
            'social_image' => ['nullable', 'string', 'max:500', new ValidPublicWebpPath],
            'youtube_url' => ['nullable', 'string', 'max:255', 'regex:'.YouTubeUrl::VALIDATION_REGEX],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'location_name' => ['nullable', 'string', 'max:255'],
            'related_pages' => ['nullable', 'array', 'max:30'],
            'related_pages.*' => ['string', 'max:255', Rule::exists('pages', 'slug')->whereNull('deleted_at')],
        ], $this->sourceReferenceValidationRules());

        $extraRules = [];
        foreach ($specific as $field => $rules) {
            $extraRules['extra.'.$field] = $rules;
        }

        return array_merge(
            $this->baseEditorialRules($isCreate, $isPatch),
            $specific,
            $extraRules,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Model>
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $query = Page::query()
            ->with(['categories:id,slug,name', 'relatedPages:id,slug,title'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        $this->applyCommonFilters($query, $filters);

        return $query->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function findByIdentifier(string $identifier): ?Model
    {
        return Page::query()
            ->with(['categories:id,slug,name', 'relatedPages:id,slug,title'])
            ->where('slug', $identifier)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function hasConflict(array $validated): bool
    {
        $slug = (string) ($validated['slug'] ?? '');
        if ($slug === '') {
            return false;
        }

        return Page::withTrashed()->where('slug', $slug)->exists();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function create(array $validated, array $rawInput, User $actor): Model
    {
        return DB::transaction(function () use ($validated, $rawInput, $actor): Page {
            $page = new Page;
            $page->slug = (string) $validated['slug'];
            $page->user_id = $actor->id;
            $page->status = ContentStatus::from((string) ($validated['status'] ?? ContentStatus::Draft->value));
            $page->content_group = ContentGroup::Historia;
            $page->evidence_level = EvidenceLevel::Consolidated;
            $page->is_active = ($validated['is_active'] ?? null) !== null ? (bool) $validated['is_active'] : true;
            $page->featured = ($validated['featured'] ?? null) !== null ? (bool) $validated['featured'] : false;
            $page->auto_share = ($validated['auto_share'] ?? null) !== null ? (bool) $validated['auto_share'] : true;

            $this->hydratePage($page, $validated, $rawInput, isPatch: false);
            $page->save();

            $this->syncRelations($page, $validated, $rawInput, isPatch: false);
            $this->applyExplicitTimestamps($page, $validated, $rawInput);

            return $page->fresh(['categories:id,slug,name', 'relatedPages:id,slug,title']) ?? $page;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function update(Model $record, array $validated, array $rawInput, User $actor, bool $isPatch): Model
    {
        /** @var Page $page */
        $page = $record;

        return DB::transaction(function () use ($page, $validated, $rawInput, $isPatch): Page {
            if (array_key_exists('status', $rawInput) && ($validated['status'] ?? null) !== null) {
                $page->status = ContentStatus::from((string) $validated['status']);
            }
            if (array_key_exists('is_active', $rawInput) && ($validated['is_active'] ?? null) !== null) {
                $page->is_active = (bool) $validated['is_active'];
            } elseif (! $isPatch) {
                $page->is_active = true;
            }
            if (array_key_exists('featured', $rawInput) && ($validated['featured'] ?? null) !== null) {
                $page->featured = (bool) $validated['featured'];
            } elseif (! $isPatch) {
                $page->featured = false;
            }
            if (array_key_exists('auto_share', $rawInput) && ($validated['auto_share'] ?? null) !== null) {
                $page->auto_share = (bool) $validated['auto_share'];
            } elseif (! $isPatch) {
                $page->auto_share = true;
            }

            $this->hydratePage($page, $validated, $rawInput, isPatch: $isPatch);
            $page->save();

            $this->syncRelations($page, $validated, $rawInput, isPatch: $isPatch);
            $this->applyExplicitTimestamps($page, $validated, $rawInput);

            return $page->fresh(['categories:id,slug,name', 'relatedPages:id,slug,title']) ?? $page;
        });
    }

    public function delete(Model $record): void
    {
        $record->delete();
    }

    public function routeIdentifier(Model $record): string
    {
        /** @var Page $record */
        return (string) $record->slug;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummaryArray(Model $record, Request $request): array
    {
        /** @var Page $page */
        $page = $record;
        $locale = (string) ($request->query('locale') ?: config('content_ingestion.default_locale', 'es'));

        return [
            'collection' => $this->key(),
            'id' => (int) $page->id,
            'slug' => $page->slug,
            'locale' => $locale,
            'available_locales' => array_keys($page->getTranslations('title')),
            'title' => $page->getTranslation('title', $locale, false) ?: $page->getTranslation('title', 'es', false),
            'content_group' => $page->content_group?->value,
            'historical_era' => $page->historical_era?->value,
            'evidence_level' => $page->evidence_level?->value,
            'status' => $page->status->value,
            'is_active' => (bool) $page->is_active,
            'featured' => (bool) $page->featured,
            'auto_share' => (bool) ($page->auto_share ?? true),
            'public_url' => route('pages.show', ['slug' => $page->slug]),
            'published_at' => $this->formatIsoUtc($page->published_at),
            'created_at' => $this->formatIsoUtc($page->created_at),
            'updated_at' => $this->formatIsoUtc($page->updated_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDetailArray(Model $record, Request $request): array
    {
        /** @var Page $page */
        $page = $record;
        $locale = (string) ($request->query('locale') ?: config('content_ingestion.default_locale', 'es'));

        return [
            'collection' => $this->key(),
            'id' => (int) $page->id,
            'slug' => $page->slug,
            'locale' => $locale,
            'available_locales' => array_keys($page->getTranslations('title')),
            'title' => $page->getTranslation('title', $locale, false) ?: $page->getTranslation('title', 'es', false),
            'excerpt' => $page->getTranslation('excerpt', $locale, false) ?: $page->getTranslation('excerpt', 'es', false),
            'content' => $page->getTranslation('content', $locale, false) ?: $page->getTranslation('content', 'es', false),
            'translations' => [
                'title' => $page->getTranslations('title'),
                'excerpt' => $page->getTranslations('excerpt'),
                'content' => $page->getTranslations('content'),
                'evidence_note' => $page->getTranslations('evidence_note'),
            ],
            'status' => $page->status->value,
            'is_active' => (bool) $page->is_active,
            'featured' => (bool) $page->featured,
            'auto_share' => (bool) ($page->auto_share ?? true),
            'public_url' => route('pages.show', ['slug' => $page->slug]),
            'image' => $page->image,
            'image_url' => $page->image_url,
            'social_image' => $page->social_image,
            'social_image_url' => $page->social_image_url,
            'youtube_url' => $page->youtube_url,
            'youtube_embed_url' => $page->youtube_embed_url,
            'content_group' => $page->content_group?->value,
            'historical_era' => $page->historical_era?->value,
            'period_label' => $page->period_label,
            'year_start' => $page->year_start,
            'year_end' => $page->year_end,
            'evidence_level' => $page->evidence_level?->value,
            'evidence_note' => $page->getTranslation('evidence_note', $locale, false) ?: $page->getTranslation('evidence_note', 'es', false),
            'source_references' => $page->source_references ?? [],
            'latitude' => $page->latitude,
            'longitude' => $page->longitude,
            'location_name' => $page->location_name,
            'categories' => $this->serializeCategories($page->categories),
            'related_pages' => $this->serializeRelatedPages($page->relatedPages),
            'seo' => [
                'title' => $page->getTranslations('seo_title'),
                'description' => $page->getTranslations('seo_description'),
                'keywords' => $page->getTranslations('seo_keywords'),
            ],
            'published_at' => $this->formatIsoUtc($page->published_at),
            'created_at' => $this->formatIsoUtc($page->created_at),
            'updated_at' => $this->formatIsoUtc($page->updated_at),
        ];
    }

    /**
     * Asigna los atributos validados y saneados al modelo Page.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    private function hydratePage(Page $page, array $validated, array $rawInput, bool $isPatch): void
    {
        $locale = $this->resolveLocale($validated);

        if (array_key_exists('title', $rawInput) && isset($validated['title'])) {
            $titles = $this->mergeTranslatableValue(
                existing: $page->getTranslations('title'),
                incoming: $validated['title'],
                locale: $locale,
                isPatch: $isPatch,
                transform: fn (string $v): ?string => $this->sanitizer->sanitizePlainEditorialText($v),
            );
            $this->assertNonEmptyTranslations($titles, 'title', 'El título no puede quedar vacío tras el saneamiento.');
            $page->replaceTranslations('title', $titles);
        }

        if (array_key_exists('excerpt', $rawInput) || array_key_exists('description', $rawInput)) {
            $incomingExcerpt = array_key_exists('excerpt', $rawInput)
                ? ($validated['excerpt'] ?? null)
                : ($validated['description'] ?? null);

            if ($incomingExcerpt === null) {
                $existing = $page->getTranslations('excerpt');
                unset($existing[$locale]);
                $page->replaceTranslations('excerpt', $isPatch ? $existing : []);
            } else {
                $page->replaceTranslations('excerpt', $this->mergeTranslatableValue(
                    existing: $page->getTranslations('excerpt'),
                    incoming: $incomingExcerpt,
                    locale: $locale,
                    isPatch: $isPatch,
                    transform: fn (string $v): ?string => $this->sanitizer->sanitizePlainEditorialText($v),
                ));
            }
        } elseif (! $isPatch) {
            $page->replaceTranslations('excerpt', []);
        }

        if (array_key_exists('content', $rawInput) && isset($validated['content'])) {
            $contents = $this->mergeTranslatableValue(
                existing: $page->getTranslations('content'),
                incoming: $validated['content'],
                locale: $locale,
                isPatch: $isPatch,
                transform: fn (string $v): string => $this->sanitizer->sanitizeBody($v, applyEditorialCleanup: true),
            );
            $this->assertNonEmptyTranslations($contents, 'content', 'El contenido no puede quedar vacío tras el saneamiento.');
            $page->replaceTranslations('content', $contents);
        }

        [$hasEvidenceNote, $evidenceNote] = $this->extractField($validated, $rawInput, 'evidence_note');
        if ($hasEvidenceNote) {
            if ($evidenceNote === null) {
                $existing = $page->getTranslations('evidence_note');
                unset($existing[$locale]);
                $page->replaceTranslations('evidence_note', $isPatch ? $existing : []);
            } else {
                $page->replaceTranslations('evidence_note', $this->mergeTranslatableValue(
                    existing: $page->getTranslations('evidence_note'),
                    incoming: $evidenceNote,
                    locale: $locale,
                    isPatch: $isPatch,
                    transform: fn (string $v): ?string => $this->sanitizer->sanitizePlainEditorialText($v),
                ));
            }
        } elseif (! $isPatch) {
            $page->replaceTranslations('evidence_note', []);
        }

        if (array_key_exists('image', $rawInput) || array_key_exists('cover_path', $rawInput)) {
            $page->image = array_key_exists('image', $rawInput)
                ? ($validated['image'] ?? null)
                : ($validated['cover_path'] ?? null);
        } elseif (! $isPatch) {
            $page->image = null;
        }

        [$hasSocial, $socialImage] = $this->extractField($validated, $rawInput, 'social_image');
        if ($hasSocial) {
            $page->social_image = is_string($socialImage) ? $socialImage : null;
        } elseif (! $isPatch) {
            $page->social_image = null;
        }

        [$hasYt, $ytUrl] = $this->extractField($validated, $rawInput, 'youtube_url');
        if ($hasYt) {
            $page->youtube_url = is_string($ytUrl) ? YouTubeUrl::normalize($ytUrl) : null;
        } elseif (! $isPatch) {
            $page->youtube_url = null;
        }

        // Columnas NOT NULL en PostgreSQL: nunca asignar null
        [$hasGroup, $group] = $this->extractField($validated, $rawInput, 'content_group');
        if ($hasGroup && is_string($group)) {
            $page->content_group = ContentGroup::from($group);
        } elseif (! $isPatch) {
            $page->content_group = ContentGroup::Historia;
        }

        [$hasEra, $era] = $this->extractField($validated, $rawInput, 'historical_era');
        if ($hasEra) {
            $page->historical_era = is_string($era) ? HistoricalEra::from($era) : null;
        } elseif (! $isPatch) {
            $page->historical_era = null;
        }

        [$hasPeriod, $period] = $this->extractField($validated, $rawInput, 'period_label');
        if ($hasPeriod) {
            $page->period_label = is_string($period) ? $this->sanitizer->sanitizePlainEditorialText($period) : null;
        } elseif (! $isPatch) {
            $page->period_label = null;
        }

        [$hasYearStart, $yearStart] = $this->extractField($validated, $rawInput, 'year_start');
        $effectiveYearStart = $hasYearStart
            ? ($yearStart !== null ? (int) $yearStart : null)
            : ($isPatch ? $page->year_start : null);

        [$hasYearEnd, $yearEnd] = $this->extractField($validated, $rawInput, 'year_end');
        $effectiveYearEnd = $hasYearEnd
            ? ($yearEnd !== null ? (int) $yearEnd : null)
            : ($isPatch ? $page->year_end : null);

        if ($effectiveYearStart !== null && $effectiveYearEnd !== null && $effectiveYearEnd < $effectiveYearStart) {
            throw ValidationException::withMessages([
                'year_end' => ['El año de fin no puede ser anterior al año de inicio.'],
            ]);
        }

        if ($hasYearStart || ! $isPatch) {
            $page->year_start = $effectiveYearStart;
        }
        if ($hasYearEnd || ! $isPatch) {
            $page->year_end = $effectiveYearEnd;
        }

        // Columna NOT NULL en PostgreSQL: nunca asignar null
        [$hasEvidenceLevel, $evidenceLevel] = $this->extractField($validated, $rawInput, 'evidence_level');
        if ($hasEvidenceLevel && is_string($evidenceLevel)) {
            $page->evidence_level = EvidenceLevel::from($evidenceLevel);
        } elseif (! $isPatch) {
            $page->evidence_level = EvidenceLevel::Consolidated;
        }

        [$hasRefs, $refs] = $this->extractField($validated, $rawInput, 'source_references');
        if ($hasRefs) {
            $page->source_references = $this->sanitizer->sanitizeSourceReferences(is_array($refs) ? $refs : null);
        } elseif (! $isPatch) {
            $page->source_references = null;
        }

        [$hasLat, $lat] = $this->extractField($validated, $rawInput, 'latitude');
        if ($hasLat) {
            $page->latitude = $lat !== null ? (float) $lat : null;
        } elseif (! $isPatch) {
            $page->latitude = null;
        }

        [$hasLng, $lng] = $this->extractField($validated, $rawInput, 'longitude');
        if ($hasLng) {
            $page->longitude = $lng !== null ? (float) $lng : null;
        } elseif (! $isPatch) {
            $page->longitude = null;
        }

        [$hasLoc, $loc] = $this->extractField($validated, $rawInput, 'location_name');
        if ($hasLoc) {
            $page->location_name = is_string($loc) ? $this->sanitizer->sanitizePlainEditorialText($loc) : null;
        } elseif (! $isPatch) {
            $page->location_name = null;
        }

        if (array_key_exists('published_at', $rawInput)) {
            $page->published_at = $this->parseAppDate($validated['published_at'] ?? null);
        } elseif (! $isPatch) {
            $page->published_at = null;
        }

        $this->applySeoFields($page, $validated, $rawInput, $locale, $isPatch);
    }

    /**
     * Sincroniza categorías y páginas relacionadas (`page_relations`).
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    private function syncRelations(Page $page, array $validated, array $rawInput, bool $isPatch): void
    {
        $locale = $this->resolveLocale($validated);
        [$hasCategories, $categoryInputs] = $this->extractCategoryInputs($validated, $rawInput);
        if ($hasCategories) {
            $page->categories()->sync($this->categoryResolver->resolveIds($categoryInputs, $locale));
        } elseif (! $isPatch && $page->wasRecentlyCreated === false) {
            $page->categories()->sync([]);
        }

        [$hasRelated, $relatedSlugs] = $this->extractField($validated, $rawInput, 'related_pages');
        if ($hasRelated) {
            $ids = is_array($relatedSlugs) ? $this->resolveRelatedPageIds($relatedSlugs, (int) $page->id) : [];
            $page->relatedPages()->sync($ids);
        } elseif (! $isPatch && $page->wasRecentlyCreated === false) {
            $page->relatedPages()->sync([]);
        }
    }
}
