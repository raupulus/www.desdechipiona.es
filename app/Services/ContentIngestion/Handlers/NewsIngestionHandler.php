<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion\Handlers;

use App\Enums\ContentStatus;
use App\Enums\EvidenceLevel;
use App\Models\News;
use App\Models\User;
use App\Rules\ValidPublicWebpPath;
use App\Support\YouTubeUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Handler de ingesta para noticias y hallazgos documentales (`App\Models\News`).
 */
class NewsIngestionHandler extends AbstractTranslatableHandler
{
    public function key(): string
    {
        return 'news';
    }

    public function label(): string
    {
        return 'Noticias y hallazgos documentales';
    }

    /**
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return ['new'];
    }

    /**
     * @return class-string<Model>
     */
    public function modelClass(): string
    {
        return News::class;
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
                'evidence_level' => array_map(static fn (EvidenceLevel $c): string => $c->value, EvidenceLevel::cases()),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationRules(bool $isCreate, bool $isPatch): array
    {
        $evidenceValues = array_map(static fn (EvidenceLevel $c): string => $c->value, EvidenceLevel::cases());

        $specific = array_merge([
            'evidence_level' => ['nullable', 'string', Rule::in($evidenceValues)],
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
        $query = News::query()
            ->with(['categories:id,slug,name', 'relatedPages:id,slug,title'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        $this->applyCommonFilters($query, $filters);

        return $query->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function findByIdentifier(string $identifier): ?Model
    {
        return News::query()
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

        return News::withTrashed()->where('slug', $slug)->exists();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function create(array $validated, array $rawInput, User $actor): Model
    {
        return DB::transaction(function () use ($validated, $rawInput, $actor): News {
            $news = new News;
            $news->slug = (string) $validated['slug'];
            $news->user_id = $actor->id;
            $news->status = ContentStatus::from((string) ($validated['status'] ?? ContentStatus::Draft->value));
            $news->evidence_level = EvidenceLevel::Documented;
            $news->is_active = ($validated['is_active'] ?? null) !== null ? (bool) $validated['is_active'] : true;
            $news->featured = ($validated['featured'] ?? null) !== null ? (bool) $validated['featured'] : false;
            $news->auto_share = ($validated['auto_share'] ?? null) !== null ? (bool) $validated['auto_share'] : true;

            $this->hydrateNews($news, $validated, $rawInput, isPatch: false);
            $news->save();

            $this->syncRelations($news, $validated, $rawInput, isPatch: false);
            $this->applyExplicitTimestamps($news, $validated, $rawInput);

            return $news->fresh(['categories:id,slug,name', 'relatedPages:id,slug,title']) ?? $news;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function update(Model $record, array $validated, array $rawInput, User $actor, bool $isPatch): Model
    {
        /** @var News $news */
        $news = $record;

        return DB::transaction(function () use ($news, $validated, $rawInput, $isPatch): News {
            if (array_key_exists('status', $rawInput) && ($validated['status'] ?? null) !== null) {
                $news->status = ContentStatus::from((string) $validated['status']);
            }
            if (array_key_exists('is_active', $rawInput) && ($validated['is_active'] ?? null) !== null) {
                $news->is_active = (bool) $validated['is_active'];
            } elseif (! $isPatch) {
                $news->is_active = true;
            }
            if (array_key_exists('featured', $rawInput) && ($validated['featured'] ?? null) !== null) {
                $news->featured = (bool) $validated['featured'];
            } elseif (! $isPatch) {
                $news->featured = false;
            }
            if (array_key_exists('auto_share', $rawInput) && ($validated['auto_share'] ?? null) !== null) {
                $news->auto_share = (bool) $validated['auto_share'];
            } elseif (! $isPatch) {
                $news->auto_share = true;
            }

            $this->hydrateNews($news, $validated, $rawInput, isPatch: $isPatch);
            $news->save();

            $this->syncRelations($news, $validated, $rawInput, isPatch: $isPatch);
            $this->applyExplicitTimestamps($news, $validated, $rawInput);

            return $news->fresh(['categories:id,slug,name', 'relatedPages:id,slug,title']) ?? $news;
        });
    }

    public function delete(Model $record): void
    {
        $record->delete();
    }

    public function routeIdentifier(Model $record): string
    {
        /** @var News $record */
        return (string) $record->slug;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummaryArray(Model $record, Request $request): array
    {
        /** @var News $news */
        $news = $record;
        $locale = (string) ($request->query('locale') ?: config('content_ingestion.default_locale', 'es'));

        return [
            'collection' => $this->key(),
            'id' => (int) $news->id,
            'slug' => $news->slug,
            'locale' => $locale,
            'available_locales' => array_keys($news->getTranslations('title')),
            'title' => $news->getTranslation('title', $locale, false) ?: $news->getTranslation('title', 'es', false),
            'evidence_level' => $news->evidence_level?->value,
            'status' => $news->status->value,
            'is_active' => (bool) $news->is_active,
            'featured' => (bool) $news->featured,
            'auto_share' => (bool) ($news->auto_share ?? true),
            'public_url' => route('news.show', ['slug' => $news->slug]),
            'published_at' => $this->formatIsoUtc($news->published_at),
            'created_at' => $this->formatIsoUtc($news->created_at),
            'updated_at' => $this->formatIsoUtc($news->updated_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDetailArray(Model $record, Request $request): array
    {
        /** @var News $news */
        $news = $record;
        $locale = (string) ($request->query('locale') ?: config('content_ingestion.default_locale', 'es'));

        return [
            'collection' => $this->key(),
            'id' => (int) $news->id,
            'slug' => $news->slug,
            'locale' => $locale,
            'available_locales' => array_keys($news->getTranslations('title')),
            'title' => $news->getTranslation('title', $locale, false) ?: $news->getTranslation('title', 'es', false),
            'excerpt' => $news->getTranslation('excerpt', $locale, false) ?: $news->getTranslation('excerpt', 'es', false),
            'content' => $news->getTranslation('content', $locale, false) ?: $news->getTranslation('content', 'es', false),
            'translations' => [
                'title' => $news->getTranslations('title'),
                'excerpt' => $news->getTranslations('excerpt'),
                'content' => $news->getTranslations('content'),
            ],
            'status' => $news->status->value,
            'is_active' => (bool) $news->is_active,
            'featured' => (bool) $news->featured,
            'auto_share' => (bool) ($news->auto_share ?? true),
            'public_url' => route('news.show', ['slug' => $news->slug]),
            'image' => $news->image,
            'image_url' => $news->image_url,
            'social_image' => $news->social_image,
            'social_image_url' => $news->social_image_url,
            'youtube_url' => $news->youtube_url,
            'youtube_embed_url' => $news->youtube_embed_url,
            'evidence_level' => $news->evidence_level?->value,
            'source_references' => $news->source_references ?? [],
            'latitude' => $news->latitude,
            'longitude' => $news->longitude,
            'location_name' => $news->location_name,
            'categories' => $this->serializeCategories($news->categories),
            'related_pages' => $this->serializeRelatedPages($news->relatedPages),
            'seo' => [
                'title' => $news->getTranslations('seo_title'),
                'description' => $news->getTranslations('seo_description'),
                'keywords' => $news->getTranslations('seo_keywords'),
            ],
            'published_at' => $this->formatIsoUtc($news->published_at),
            'created_at' => $this->formatIsoUtc($news->created_at),
            'updated_at' => $this->formatIsoUtc($news->updated_at),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    private function hydrateNews(News $news, array $validated, array $rawInput, bool $isPatch): void
    {
        $locale = $this->resolveLocale($validated);

        if (array_key_exists('title', $rawInput) && isset($validated['title'])) {
            $titles = $this->mergeTranslatableValue(
                existing: $news->getTranslations('title'),
                incoming: $validated['title'],
                locale: $locale,
                isPatch: $isPatch,
                transform: fn (string $v): ?string => $this->sanitizer->sanitizePlainEditorialText($v),
            );
            $this->assertNonEmptyTranslations($titles, 'title', 'El título no puede quedar vacío tras el saneamiento.');
            $news->replaceTranslations('title', $titles);
        }

        if (array_key_exists('excerpt', $rawInput) || array_key_exists('description', $rawInput)) {
            $incomingExcerpt = array_key_exists('excerpt', $rawInput)
                ? ($validated['excerpt'] ?? null)
                : ($validated['description'] ?? null);

            if ($incomingExcerpt === null) {
                $existing = $news->getTranslations('excerpt');
                unset($existing[$locale]);
                $news->replaceTranslations('excerpt', $isPatch ? $existing : []);
            } else {
                $news->replaceTranslations('excerpt', $this->mergeTranslatableValue(
                    existing: $news->getTranslations('excerpt'),
                    incoming: $incomingExcerpt,
                    locale: $locale,
                    isPatch: $isPatch,
                    transform: fn (string $v): ?string => $this->sanitizer->sanitizePlainEditorialText($v),
                ));
            }
        } elseif (! $isPatch) {
            $news->replaceTranslations('excerpt', []);
        }

        if (array_key_exists('content', $rawInput) && isset($validated['content'])) {
            $contents = $this->mergeTranslatableValue(
                existing: $news->getTranslations('content'),
                incoming: $validated['content'],
                locale: $locale,
                isPatch: $isPatch,
                transform: fn (string $v): string => $this->sanitizer->sanitizeBody($v, applyEditorialCleanup: true),
            );
            $this->assertNonEmptyTranslations($contents, 'content', 'El contenido no puede quedar vacío tras el saneamiento.');
            $news->replaceTranslations('content', $contents);
        }

        if (array_key_exists('image', $rawInput) || array_key_exists('cover_path', $rawInput)) {
            $news->image = array_key_exists('image', $rawInput)
                ? ($validated['image'] ?? null)
                : ($validated['cover_path'] ?? null);
        } elseif (! $isPatch) {
            $news->image = null;
        }

        [$hasSocial, $socialImage] = $this->extractField($validated, $rawInput, 'social_image');
        if ($hasSocial) {
            $news->social_image = is_string($socialImage) ? $socialImage : null;
        } elseif (! $isPatch) {
            $news->social_image = null;
        }

        [$hasYt, $ytUrl] = $this->extractField($validated, $rawInput, 'youtube_url');
        if ($hasYt) {
            $news->youtube_url = is_string($ytUrl) ? YouTubeUrl::normalize($ytUrl) : null;
        } elseif (! $isPatch) {
            $news->youtube_url = null;
        }

        // Columna NOT NULL en PostgreSQL: nunca asignar null
        [$hasEvidenceLevel, $evidenceLevel] = $this->extractField($validated, $rawInput, 'evidence_level');
        if ($hasEvidenceLevel && is_string($evidenceLevel)) {
            $news->evidence_level = EvidenceLevel::from($evidenceLevel);
        } elseif (! $isPatch) {
            $news->evidence_level = EvidenceLevel::Documented;
        }

        [$hasRefs, $refs] = $this->extractField($validated, $rawInput, 'source_references');
        if ($hasRefs) {
            $news->source_references = $this->sanitizer->sanitizeSourceReferences(is_array($refs) ? $refs : null);
        } elseif (! $isPatch) {
            $news->source_references = null;
        }

        [$hasLat, $lat] = $this->extractField($validated, $rawInput, 'latitude');
        if ($hasLat) {
            $news->latitude = $lat !== null ? (float) $lat : null;
        } elseif (! $isPatch) {
            $news->latitude = null;
        }

        [$hasLng, $lng] = $this->extractField($validated, $rawInput, 'longitude');
        if ($hasLng) {
            $news->longitude = $lng !== null ? (float) $lng : null;
        } elseif (! $isPatch) {
            $news->longitude = null;
        }

        [$hasLoc, $loc] = $this->extractField($validated, $rawInput, 'location_name');
        if ($hasLoc) {
            $news->location_name = is_string($loc) ? $this->sanitizer->sanitizePlainEditorialText($loc) : null;
        } elseif (! $isPatch) {
            $news->location_name = null;
        }

        if (array_key_exists('published_at', $rawInput)) {
            $news->published_at = $this->parseAppDate($validated['published_at'] ?? null);
        } elseif (! $isPatch) {
            $news->published_at = null;
        }

        $this->applySeoFields($news, $validated, $rawInput, $locale, $isPatch);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    private function syncRelations(News $news, array $validated, array $rawInput, bool $isPatch): void
    {
        $locale = $this->resolveLocale($validated);
        [$hasCategories, $categoryInputs] = $this->extractCategoryInputs($validated, $rawInput);
        if ($hasCategories) {
            $news->categories()->sync($this->categoryResolver->resolveIds($categoryInputs, $locale));
        } elseif (! $isPatch && $news->wasRecentlyCreated === false) {
            $news->categories()->sync([]);
        }

        [$hasRelated, $relatedSlugs] = $this->extractField($validated, $rawInput, 'related_pages');
        if ($hasRelated) {
            $ids = is_array($relatedSlugs) ? $this->resolveRelatedPageIds($relatedSlugs) : [];
            $news->relatedPages()->sync($ids);
        } elseif (! $isPatch && $news->wasRecentlyCreated === false) {
            $news->relatedPages()->sync([]);
        }
    }
}
