<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion\Handlers;

use App\Contracts\ContentCollectionHandler;
use App\Enums\SuggestionStatus;
use App\Models\Page;
use App\Models\Proverb;
use App\Models\User;
use App\Services\ContentIngestion\ContentSanitizer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * Handler de ingesta para el Refranero Popular de Chipiona (`App\Models\Proverb`).
 * Utiliza su `id` numérico como identificador de ruta (`GET/PUT/PATCH/DELETE /api/v1/content/proverbs/{id}`).
 */
class ProverbIngestionHandler implements ContentCollectionHandler
{
    /** @var array<int, string> Categorías oficiales del refranero */
    public const VALID_CATEGORIES = ['mar', 'campo', 'vientos', 'fiestas', 'vida'];

    public function __construct(
        private readonly ContentSanitizer $sanitizer,
    ) {}

    public function key(): string
    {
        return 'proverbs';
    }

    public function label(): string
    {
        return 'Refranero popular de Chipiona';
    }

    /**
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return ['proverb', 'refranes'];
    }

    /**
     * @return class-string<Model>
     */
    public function modelClass(): string
    {
        return Proverb::class;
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
            'identifier' => 'id',
            'content_format' => 'plain_text',
            'supports_translations' => false,
            'available_locales' => ['es'],
            'requires_platform' => false,
            'statuses' => $this->acceptedFilterStatuses(),
            'enums' => [
                'category' => self::VALID_CATEGORIES,
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function acceptedFilterStatuses(): array
    {
        return array_map(static fn (SuggestionStatus $c): string => $c->value, SuggestionStatus::cases());
    }

    /**
     * @return array<string, mixed>
     */
    public function validationRules(bool $isCreate, bool $isPatch): array
    {
        $requiredOrSometimes = $isPatch ? 'sometimes' : 'required';

        return [
            'text' => [$requiredOrSometimes, 'string', 'min:5', 'max:500'],
            'meaning' => ['nullable', 'string', 'max:2000'],
            'category' => [$isPatch ? 'sometimes' : 'nullable', 'string', Rule::in(self::VALID_CATEGORIES)],
            'source_code' => ['nullable', 'string', 'max:150'],
            'author_name' => ['nullable', 'string', 'max:150'],
            'author_email' => ['nullable', 'email', 'max:191'],
            'status' => ['nullable', 'string', Rule::in($this->acceptedFilterStatuses())],
            'featured' => ['nullable', 'boolean'],
            'related_page' => ['nullable', 'string', 'max:255', Rule::exists('pages', 'slug')->whereNull('deleted_at')],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Model>
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $query = Proverb::query()
            ->with(['relatedPage:id,slug,title'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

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

            $query->where(function (Builder $sub) use ($likeOp, $term): void {
                $sub->where('text', $likeOp, $term)
                    ->orWhere('meaning', $likeOp, $term);
            });
        }

        return $query->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function findByIdentifier(string $identifier): ?Model
    {
        if (! ctype_digit($identifier)) {
            return null;
        }

        return Proverb::query()
            ->with(['relatedPage:id,slug,title'])
            ->find((int) $identifier);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function hasConflict(array $validated): bool
    {
        $text = trim((string) ($validated['text'] ?? ''));
        if ($text === '') {
            return false;
        }

        return Proverb::query()
            ->whereRaw('LOWER(TRIM(text)) = ?', [mb_strtolower($text)])
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function create(array $validated, array $rawInput, User $actor): Model
    {
        $proverb = new Proverb;
        $proverb->text = (string) ($this->sanitizer->sanitizePlainEditorialText((string) $validated['text']) ?? trim((string) $validated['text']));
        $proverb->meaning = array_key_exists('meaning', $rawInput) && is_string($validated['meaning'] ?? null)
            ? $this->sanitizer->sanitizePlainEditorialText($validated['meaning'])
            : null;
        $proverb->category = (string) ($validated['category'] ?? 'mar');
        $proverb->source_code = isset($validated['source_code']) ? trim(strip_tags((string) $validated['source_code'])) : null;
        $proverb->author_name = isset($validated['author_name']) && trim((string) $validated['author_name']) !== ''
            ? trim(strip_tags((string) $validated['author_name']))
            : 'Archivo Oral Desde Chipiona';
        $proverb->author_email = isset($validated['author_email']) ? mb_strtolower(trim((string) $validated['author_email'])) : null;
        $proverb->status = SuggestionStatus::from((string) ($validated['status'] ?? SuggestionStatus::Approved->value));
        $proverb->featured = array_key_exists('featured', $rawInput) ? (bool) $validated['featured'] : false;
        $proverb->related_page_id = $this->resolveRelatedPageId($validated['related_page'] ?? null);
        $proverb->save();

        return $proverb->fresh(['relatedPage:id,slug,title']) ?? $proverb;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function update(Model $record, array $validated, array $rawInput, User $actor, bool $isPatch): Model
    {
        /** @var Proverb $proverb */
        $proverb = $record;

        if (array_key_exists('text', $rawInput) && isset($validated['text'])) {
            $proverb->text = (string) ($this->sanitizer->sanitizePlainEditorialText((string) $validated['text']) ?? trim((string) $validated['text']));
        }
        if (array_key_exists('meaning', $rawInput)) {
            $proverb->meaning = is_string($validated['meaning'] ?? null)
                ? $this->sanitizer->sanitizePlainEditorialText($validated['meaning'])
                : null;
        } elseif (! $isPatch) {
            $proverb->meaning = null;
        }
        if (array_key_exists('category', $rawInput) && isset($validated['category'])) {
            $proverb->category = (string) $validated['category'];
        }
        if (array_key_exists('source_code', $rawInput)) {
            $proverb->source_code = is_string($validated['source_code'] ?? null)
                ? trim(strip_tags($validated['source_code']))
                : null;
        } elseif (! $isPatch) {
            $proverb->source_code = null;
        }
        if (array_key_exists('author_name', $rawInput) && is_string($validated['author_name'] ?? null) && trim($validated['author_name']) !== '') {
            $proverb->author_name = trim(strip_tags($validated['author_name']));
        }
        if (array_key_exists('author_email', $rawInput)) {
            $proverb->author_email = is_string($validated['author_email'] ?? null)
                ? mb_strtolower(trim($validated['author_email']))
                : null;
        }
        if (array_key_exists('status', $rawInput) && isset($validated['status'])) {
            $proverb->status = SuggestionStatus::from((string) $validated['status']);
        }
        if (array_key_exists('featured', $rawInput) && $validated['featured'] !== null) {
            $proverb->featured = (bool) $validated['featured'];
        }
        if (array_key_exists('related_page', $rawInput)) {
            $proverb->related_page_id = $this->resolveRelatedPageId($validated['related_page'] ?? null);
        } elseif (! $isPatch) {
            $proverb->related_page_id = null;
        }

        $proverb->save();

        return $proverb->fresh(['relatedPage:id,slug,title']) ?? $proverb;
    }

    public function delete(Model $record): void
    {
        $record->delete();
    }

    public function routeIdentifier(Model $record): string
    {
        /** @var Proverb $record */
        return (string) $record->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummaryArray(Model $record, Request $request): array
    {
        /** @var Proverb $proverb */
        $proverb = $record;

        return [
            'collection' => $this->key(),
            'id' => (int) $proverb->id,
            'text' => $proverb->text,
            'category' => $proverb->category,
            'status' => $proverb->status->value,
            'featured' => (bool) $proverb->featured,
            'public_url' => route('proverbs.index'),
            'created_at' => $proverb->created_at?->utc()->toISOString(),
            'updated_at' => $proverb->updated_at?->utc()->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDetailArray(Model $record, Request $request): array
    {
        /** @var Proverb $proverb */
        $proverb = $record;

        return [
            'collection' => $this->key(),
            'id' => (int) $proverb->id,
            'text' => $proverb->text,
            'meaning' => $proverb->meaning,
            'category' => $proverb->category,
            'source_code' => $proverb->source_code,
            'author_name' => $proverb->author_name,
            'status' => $proverb->status->value,
            'featured' => (bool) $proverb->featured,
            'related_page' => $proverb->relatedPage ? [
                'id' => (int) $proverb->relatedPage->id,
                'slug' => $proverb->relatedPage->slug,
                'title' => $proverb->relatedPage->getTranslation('title', 'es', false) ?: $proverb->relatedPage->title,
            ] : null,
            'public_url' => route('proverbs.index'),
            'created_at' => $proverb->created_at?->utc()->toISOString(),
            'updated_at' => $proverb->updated_at?->utc()->toISOString(),
        ];
    }

    /**
     * Resuelve el slug de página relacionada a su ID en `pages`.
     */
    private function resolveRelatedPageId(mixed $slug): ?int
    {
        if (! is_string($slug) || trim($slug) === '') {
            return null;
        }

        $id = Page::query()->where('slug', trim($slug))->value('id');

        return $id !== null ? (int) $id : null;
    }
}
