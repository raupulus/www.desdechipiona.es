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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Handler de ingesta para el Refranero Popular de Chipiona (`App\Models\Proverb`).
 * Utiliza su `id` numérico como identificador de ruta (`GET/PUT/PATCH/DELETE /api/v1/content/proverbs/{id}`).
 */
class ProverbIngestionHandler implements ContentCollectionHandler
{
    /** @var array<int, string> Categorías oficiales del refranero */
    public const VALID_CATEGORIES = ['mar', 'campo', 'vientos', 'fiestas', 'vida'];

    /** @var string Autor por defecto cuando se omite o queda vacío tras saneamiento */
    private const DEFAULT_AUTHOR_NAME = 'Archivo Oral Desde Chipiona';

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
            'category' => ['nullable', 'string', Rule::in(self::VALID_CATEGORIES)],
            'source_code' => ['nullable', 'string', 'max:150'],
            'author_name' => ['nullable', 'string', 'max:150'],
            'author_email' => ['nullable', 'email', 'max:191'],
            'status' => ['nullable', 'string', Rule::in($this->acceptedFilterStatuses())],
            'featured' => ['nullable', 'boolean'],
            'auto_share' => ['nullable', 'boolean'],
            'published_at' => ['nullable', 'date'],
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
     * Comprueba duplicidad usando el texto ya saneado (evitando falsos negativos con HTML o `[F-XXXX]`).
     *
     * @param  array<string, mixed>  $validated
     */
    public function hasConflict(array $validated): bool
    {
        $cleanText = $this->sanitizer->sanitizePlainEditorialText(
            isset($validated['text']) && is_string($validated['text']) ? $validated['text'] : null
        );
        if ($cleanText === null || mb_strlen($cleanText) < 5) {
            return false;
        }

        return $this->duplicateExists($cleanText);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function create(array $validated, array $rawInput, User $actor): Model
    {
        $sanitizedText = $this->sanitizeRequiredProverbText((string) $validated['text']);

        return DB::transaction(function () use ($sanitizedText, $validated, $rawInput): Proverb {
            $this->acquireProverbAdvisoryLock($sanitizedText);

            if ($this->duplicateExists($sanitizedText)) {
                throw new ConflictHttpException('Ya existe un refrán idéntico en el refranero.');
            }

            $proverb = new Proverb;
            $proverb->text = $sanitizedText;
            $proverb->meaning = array_key_exists('meaning', $rawInput) && is_string($validated['meaning'] ?? null)
                ? $this->sanitizer->sanitizePlainEditorialText($validated['meaning'])
                : null;
            $proverb->category = is_string($validated['category'] ?? null) ? $validated['category'] : 'mar';
            $proverb->source_code = $this->sanitizeOptionalSourceCode($validated['source_code'] ?? null);
            $proverb->author_name = $this->sanitizeAuthorName($validated['author_name'] ?? null);
            $proverb->author_email = is_string($validated['author_email'] ?? null)
                ? mb_strtolower(trim($validated['author_email']))
                : null;
            $proverb->status = SuggestionStatus::from((string) ($validated['status'] ?? SuggestionStatus::Approved->value));
            $proverb->featured = ($validated['featured'] ?? null) !== null ? (bool) $validated['featured'] : false;
            $proverb->auto_share = ($validated['auto_share'] ?? null) !== null ? (bool) $validated['auto_share'] : true;
            if (! empty($validated['published_at']) && is_string($validated['published_at'])) {
                $appTz = (string) config('app.timezone', 'Europe/Madrid');
                $proverb->published_at = Carbon::parse($validated['published_at'], $appTz)->setTimezone($appTz);
            }
            $proverb->related_page_id = $this->resolveRelatedPageId($validated['related_page'] ?? null);
            $proverb->save();

            return $proverb->fresh(['relatedPage:id,slug,title']) ?? $proverb;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function update(Model $record, array $validated, array $rawInput, User $actor, bool $isPatch): Model
    {
        /** @var Proverb $proverb */
        $proverb = $record;

        $hasText = array_key_exists('text', $rawInput) && isset($validated['text']);
        $sanitizedText = $hasText ? $this->sanitizeRequiredProverbText((string) $validated['text']) : null;

        return DB::transaction(function () use ($proverb, $sanitizedText, $validated, $rawInput, $isPatch): Proverb {
            if ($sanitizedText !== null) {
                $this->acquireProverbAdvisoryLock($sanitizedText);

                if ($this->duplicateExists($sanitizedText, excludeId: (int) $proverb->id)) {
                    throw new ConflictHttpException('Ya existe un refrán idéntico en el refranero.');
                }

                $proverb->text = $sanitizedText;
            }

            if (array_key_exists('meaning', $rawInput)) {
                $proverb->meaning = is_string($validated['meaning'] ?? null)
                    ? $this->sanitizer->sanitizePlainEditorialText($validated['meaning'])
                    : null;
            } elseif (! $isPatch) {
                $proverb->meaning = null;
            }

            if (array_key_exists('category', $rawInput) && is_string($validated['category'] ?? null)) {
                $proverb->category = $validated['category'];
            } elseif (! $isPatch) {
                $proverb->category = 'mar';
            }

            if (array_key_exists('source_code', $rawInput)) {
                $proverb->source_code = $this->sanitizeOptionalSourceCode($validated['source_code'] ?? null);
            } elseif (! $isPatch) {
                $proverb->source_code = null;
            }

            if (array_key_exists('author_name', $rawInput)) {
                $proverb->author_name = $this->sanitizeAuthorName($validated['author_name'] ?? null);
            } elseif (! $isPatch) {
                $proverb->author_name = self::DEFAULT_AUTHOR_NAME;
            }

            if (array_key_exists('author_email', $rawInput)) {
                $proverb->author_email = is_string($validated['author_email'] ?? null)
                    ? mb_strtolower(trim($validated['author_email']))
                    : null;
            } elseif (! $isPatch) {
                $proverb->author_email = null;
            }

            if (array_key_exists('status', $rawInput) && is_string($validated['status'] ?? null)) {
                $proverb->status = SuggestionStatus::from($validated['status']);
            }

            if (array_key_exists('featured', $rawInput) && ($validated['featured'] ?? null) !== null) {
                $proverb->featured = (bool) $validated['featured'];
            } elseif (! $isPatch) {
                $proverb->featured = false;
            }

            if (array_key_exists('auto_share', $rawInput) && ($validated['auto_share'] ?? null) !== null) {
                $proverb->auto_share = (bool) $validated['auto_share'];
            } elseif (! $isPatch) {
                $proverb->auto_share = true;
            }

            if (array_key_exists('published_at', $rawInput)) {
                if (! empty($validated['published_at']) && is_string($validated['published_at'])) {
                    $appTz = (string) config('app.timezone', 'Europe/Madrid');
                    $proverb->published_at = Carbon::parse($validated['published_at'], $appTz)->setTimezone($appTz);
                } else {
                    $proverb->published_at = null;
                }
            } elseif (! $isPatch) {
                $proverb->published_at = null;
            }

            if (array_key_exists('related_page', $rawInput)) {
                $proverb->related_page_id = $this->resolveRelatedPageId($validated['related_page'] ?? null);
            } elseif (! $isPatch) {
                $proverb->related_page_id = null;
            }

            $proverb->save();

            return $proverb->fresh(['relatedPage:id,slug,title']) ?? $proverb;
        });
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
            'auto_share' => (bool) ($proverb->auto_share ?? true),
            'published_at' => $proverb->published_at?->copy()->utc()->toISOString(),
            'public_url' => route('proverbs.index'),
            'created_at' => $proverb->created_at?->copy()->utc()->toISOString(),
            'updated_at' => $proverb->updated_at?->copy()->utc()->toISOString(),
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
            'auto_share' => (bool) ($proverb->auto_share ?? true),
            'published_at' => $proverb->published_at?->copy()->utc()->toISOString(),
            'related_page' => $proverb->relatedPage ? [
                'id' => (int) $proverb->relatedPage->id,
                'slug' => $proverb->relatedPage->slug,
                'title' => $proverb->relatedPage->getTranslation('title', 'es', false) ?: $proverb->relatedPage->title,
            ] : null,
            'public_url' => route('proverbs.index'),
            'created_at' => $proverb->created_at?->copy()->utc()->toISOString(),
            'updated_at' => $proverb->updated_at?->copy()->utc()->toISOString(),
        ];
    }

    /**
     * Sanea el texto del refrán y exige al menos 5 caracteres válidos tras eliminar HTML y códigos `[F-XXXX]`.
     */
    private function sanitizeRequiredProverbText(string $raw): string
    {
        $sanitized = $this->sanitizer->sanitizePlainEditorialText($raw);

        if ($sanitized === null || mb_strlen($sanitized) < 5) {
            throw ValidationException::withMessages([
                'text' => ['El texto del refrán debe tener al menos 5 caracteres válidos tras el saneamiento.'],
            ]);
        }

        return $sanitized;
    }

    /**
     * Sanea el nombre del autor aplicando el valor por defecto si queda vacío tras `strip_tags`.
     */
    private function sanitizeAuthorName(mixed $raw): string
    {
        if (! is_string($raw)) {
            return self::DEFAULT_AUTHOR_NAME;
        }

        $clean = trim(strip_tags($raw));

        return $clean !== '' ? $clean : self::DEFAULT_AUTHOR_NAME;
    }

    /**
     * Sanea `source_code` devolviendo `null` si queda vacío tras `strip_tags`.
     */
    private function sanitizeOptionalSourceCode(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $clean = trim(strip_tags($raw));

        return $clean !== '' ? $clean : null;
    }

    /**
     * Comprueba si ya existe un refrán con el mismo texto normalizado.
     */
    private function duplicateExists(string $sanitizedText, ?int $excludeId = null): bool
    {
        $query = Proverb::query()
            ->whereRaw('LOWER(TRIM(text)) = ?', [mb_strtolower(trim($sanitizedText))]);

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->exists();
    }

    /**
     * Adquiere un advisory lock transaccional en PostgreSQL para evitar duplicados concurrentes.
     */
    private function acquireProverbAdvisoryLock(string $sanitizedText): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                'SELECT pg_advisory_xact_lock(hashtext(?))',
                ['proverb:'.mb_strtolower(trim($sanitizedText))]
            );
        }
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
