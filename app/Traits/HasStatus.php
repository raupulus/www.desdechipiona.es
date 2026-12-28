<?php

namespace App\Traits;

use App\Enums\ContentStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * Trait para gestionar el estado de los modelos de contenido (posts, páginas).
 * Proporciona scopes para filtrar por estado y métodos helper para verificaciones.
 */
trait HasStatus
{
    /**
     * Hook de arranque del trait: asigna published_at automáticamente si se publica sin fecha.
     */
    public static function bootHasStatus(): void
    {
        static::saving(function ($model): void {
            if ($model->status === ContentStatus::Published && empty($model->published_at)) {
                $model->published_at = now();
            }
        });
    }

    /**
     * Scope para obtener únicamente contenido con estado 'published'.
     *
     * @param  Builder  $query  El constructor de consultas Eloquent
     * @return Builder Consulta filtrada por estado publicado
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', ContentStatus::Published);
    }

    /**
     * Scope para obtener únicamente contenido con estado 'draft' (borrador).
     *
     * @param  Builder  $query  El constructor de consultas Eloquent
     * @return Builder Consulta filtrada por estado borrador
     */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', ContentStatus::Draft);
    }

    /**
     * Scope para obtener contenido publicado, activo y cuya fecha de publicación ya ha llegado.
     * Usado en el frontend, buscador, sitemap, API pública y feed RSS para soportar publicación programada.
     *
     * @param  Builder  $query  El constructor de consultas Eloquent
     * @return Builder Consulta filtrada por publicado, activo y fecha vigente
     */
    public function scopePublishedAndActive(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('status'), ContentStatus::Published)
            ->where($query->qualifyColumn('is_active'), true)
            ->where(function (Builder $q): void {
                $q->whereNull($q->qualifyColumn('published_at'))
                    ->orWhere($q->qualifyColumn('published_at'), '<=', now());
            });
    }

    /**
     * Comprueba si el contenido está publicado, activo y vigente en este instante (`published_at <= now()`).
     */
    public function isPublishedNow(): bool
    {
        return $this->status === ContentStatus::Published
            && (bool) ($this->is_active ?? true)
            && ($this->published_at === null || $this->published_at->lte(now()));
    }

    /**
     * Comprueba si el contenido tiene estado publicado.
     *
     * @return bool True si el estado es Published
     */
    public function isPublished(): bool
    {
        return $this->status === ContentStatus::Published;
    }

    /**
     * Comprueba si el contenido tiene estado borrador.
     *
     * @return bool True si el estado es Draft
     */
    public function isDraft(): bool
    {
        return $this->status === ContentStatus::Draft;
    }
}
