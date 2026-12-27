<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion\Handlers;

use App\Enums\ContentStatus;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Handler de ingesta para artículos del blog (`App\Models\Post`).
 */
class PostIngestionHandler extends AbstractTranslatableHandler
{
    public function key(): string
    {
        return 'posts';
    }

    public function label(): string
    {
        return 'Artículos del blog';
    }

    /**
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return ['blog', 'post'];
    }

    /**
     * @return class-string<Model>
     */
    public function modelClass(): string
    {
        return Post::class;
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationRules(bool $isCreate, bool $isPatch): array
    {
        return $this->baseEditorialRules($isCreate, $isPatch);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Model>
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $query = Post::query()
            ->with(['categories:id,slug,name'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        $this->applyCommonFilters($query, $filters);

        return $query->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function findByIdentifier(string $identifier): ?Model
    {
        return Post::query()
            ->with(['categories:id,slug,name'])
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

        return Post::withTrashed()->where('slug', $slug)->exists();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function create(array $validated, array $rawInput, User $actor): Model
    {
        return DB::transaction(function () use ($validated, $rawInput, $actor): Post {
            $post = new Post;
            $post->slug = (string) $validated['slug'];
            $post->user_id = $actor->id;
            $post->status = ContentStatus::from((string) ($validated['status'] ?? ContentStatus::Draft->value));
            $post->is_active = array_key_exists('is_active', $rawInput) ? (bool) $validated['is_active'] : true;
            $post->featured = array_key_exists('featured', $rawInput) ? (bool) $validated['featured'] : false;

            $this->hydratePost($post, $validated, $rawInput, isPatch: false);
            $post->save();

            $this->syncRelations($post, $validated, $rawInput, isPatch: false);
            $this->applyExplicitTimestamps($post, $validated, $rawInput);

            return $post->fresh(['categories:id,slug,name']) ?? $post;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function update(Model $record, array $validated, array $rawInput, User $actor, bool $isPatch): Model
    {
        /** @var Post $post */
        $post = $record;

        return DB::transaction(function () use ($post, $validated, $rawInput, $isPatch): Post {
            if (array_key_exists('status', $rawInput) && $validated['status'] !== null) {
                $post->status = ContentStatus::from((string) $validated['status']);
            }
            if (array_key_exists('is_active', $rawInput) && $validated['is_active'] !== null) {
                $post->is_active = (bool) $validated['is_active'];
            }
            if (array_key_exists('featured', $rawInput) && $validated['featured'] !== null) {
                $post->featured = (bool) $validated['featured'];
            }

            $this->hydratePost($post, $validated, $rawInput, isPatch: $isPatch);
            $post->save();

            $this->syncRelations($post, $validated, $rawInput, isPatch: $isPatch);
            $this->applyExplicitTimestamps($post, $validated, $rawInput);

            return $post->fresh(['categories:id,slug,name']) ?? $post;
        });
    }

    public function delete(Model $record): void
    {
        $record->delete();
    }

    public function routeIdentifier(Model $record): string
    {
        /** @var Post $record */
        return (string) $record->slug;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummaryArray(Model $record, Request $request): array
    {
        /** @var Post $post */
        $post = $record;
        $locale = (string) ($request->query('locale') ?: config('content_ingestion.default_locale', 'es'));

        return [
            'collection' => $this->key(),
            'id' => (int) $post->id,
            'slug' => $post->slug,
            'locale' => $locale,
            'available_locales' => array_keys($post->getTranslations('title')),
            'title' => $post->getTranslation('title', $locale, false) ?: $post->getTranslation('title', 'es', false),
            'status' => $post->status->value,
            'is_active' => (bool) $post->is_active,
            'featured' => (bool) $post->featured,
            'public_url' => route('api.v1.posts.show', ['slug' => $post->slug]),
            'published_at' => $post->published_at?->utc()->toISOString(),
            'created_at' => $post->created_at?->utc()->toISOString(),
            'updated_at' => $post->updated_at?->utc()->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDetailArray(Model $record, Request $request): array
    {
        /** @var Post $post */
        $post = $record;
        $locale = (string) ($request->query('locale') ?: config('content_ingestion.default_locale', 'es'));

        return [
            'collection' => $this->key(),
            'id' => (int) $post->id,
            'slug' => $post->slug,
            'locale' => $locale,
            'available_locales' => array_keys($post->getTranslations('title')),
            'title' => $post->getTranslation('title', $locale, false) ?: $post->getTranslation('title', 'es', false),
            'excerpt' => $post->getTranslation('excerpt', $locale, false) ?: $post->getTranslation('excerpt', 'es', false),
            'content' => $post->getTranslation('content', $locale, false) ?: $post->getTranslation('content', 'es', false),
            'translations' => [
                'title' => $post->getTranslations('title'),
                'excerpt' => $post->getTranslations('excerpt'),
                'content' => $post->getTranslations('content'),
            ],
            'status' => $post->status->value,
            'is_active' => (bool) $post->is_active,
            'featured' => (bool) $post->featured,
            'public_url' => route('api.v1.posts.show', ['slug' => $post->slug]),
            'image' => $post->image,
            'image_url' => $post->image_url,
            'categories' => $this->serializeCategories($post->categories),
            'seo' => [
                'title' => $post->getTranslations('seo_title'),
                'description' => $post->getTranslations('seo_description'),
                'keywords' => $post->getTranslations('seo_keywords'),
            ],
            'published_at' => $post->published_at?->utc()->toISOString(),
            'created_at' => $post->created_at?->utc()->toISOString(),
            'updated_at' => $post->updated_at?->utc()->toISOString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    private function hydratePost(Post $post, array $validated, array $rawInput, bool $isPatch): void
    {
        $locale = $this->resolveLocale($validated);

        if (array_key_exists('title', $rawInput) && isset($validated['title'])) {
            $post->setTranslations('title', $this->mergeTranslatableValue(
                existing: $post->getTranslations('title'),
                incoming: $validated['title'],
                locale: $locale,
                isPatch: $isPatch,
                transform: fn (string $v): ?string => $this->sanitizer->sanitizePlainEditorialText($v),
            ));
        }

        if (array_key_exists('excerpt', $rawInput) || array_key_exists('description', $rawInput)) {
            $incomingExcerpt = array_key_exists('excerpt', $rawInput)
                ? ($validated['excerpt'] ?? null)
                : ($validated['description'] ?? null);

            if ($incomingExcerpt === null) {
                $existing = $post->getTranslations('excerpt');
                unset($existing[$locale]);
                $post->setTranslations('excerpt', $isPatch ? $existing : []);
            } else {
                $post->setTranslations('excerpt', $this->mergeTranslatableValue(
                    existing: $post->getTranslations('excerpt'),
                    incoming: $incomingExcerpt,
                    locale: $locale,
                    isPatch: $isPatch,
                    transform: fn (string $v): ?string => $this->sanitizer->sanitizePlainEditorialText($v),
                ));
            }
        }

        if (array_key_exists('content', $rawInput) && isset($validated['content'])) {
            $post->setTranslations('content', $this->mergeTranslatableValue(
                existing: $post->getTranslations('content'),
                incoming: $validated['content'],
                locale: $locale,
                isPatch: $isPatch,
                transform: fn (string $v): string => $this->sanitizer->sanitizeBody($v, applyEditorialCleanup: true),
            ));
        }

        if (array_key_exists('image', $rawInput) || array_key_exists('cover_path', $rawInput)) {
            $post->image = array_key_exists('image', $rawInput)
                ? ($validated['image'] ?? null)
                : ($validated['cover_path'] ?? null);
        }

        if (array_key_exists('published_at', $rawInput)) {
            $post->published_at = $this->parseUtcDate($validated['published_at'] ?? null);
        }

        $this->applySeoFields($post, $validated, $rawInput, $locale, $isPatch);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    private function syncRelations(Post $post, array $validated, array $rawInput, bool $isPatch): void
    {
        $locale = $this->resolveLocale($validated);
        [$hasCategories, $categoryInputs] = $this->extractCategoryInputs($validated, $rawInput);
        if ($hasCategories) {
            $post->categories()->sync($this->categoryResolver->resolveIds($categoryInputs, $locale));
        } elseif (! $isPatch && $post->wasRecentlyCreated === false) {
            $post->categories()->sync([]);
        }
    }
}
