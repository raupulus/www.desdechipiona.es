<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SocialChannel;
use App\Enums\SocialPublicationStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Registro centralizado de cola y auditoría de difusión en redes sociales.
 * Garantiza mediante clave única (publishable_type, publishable_id, channel) que ningún
 * contenido se envíe por duplicado al mismo canal.
 *
 * @property int $id Identificador único del envío
 * @property string $publishable_type Clase del modelo publicado (News, Page, Proverb, Post)
 * @property int $publishable_id ID del modelo publicado
 * @property SocialChannel $channel Canal de destino (telegram, etc.)
 * @property SocialPublicationStatus $status Estado del envío (pending, processing, sent, failed, skipped)
 * @property Carbon|null $scheduled_for Fecha mínima de despacho
 * @property Carbon|null $published_at Fecha efectiva de publicación en la red
 * @property string|null $external_id ID externo devuelto por la API del canal
 * @property string|null $external_url Enlace público al mensaje publicado si existe
 * @property int $attempts Número de intentos realizados
 * @property Carbon|null $last_attempt_at Fecha del último intento
 * @property string|null $last_error Último error registrado
 * @property array<string, mixed>|null $payload Instantánea del mensaje enviado
 * @property Carbon $created_at Fecha de creación
 * @property Carbon $updated_at Fecha de actualización
 * @property-read Model|null $publishable Contenido asociado
 *
 * @method static Builder<SocialPublication> forChannel(SocialChannel $channel)
 * @method static Builder<SocialPublication> due()
 */
class SocialPublication extends Model
{
    /** @var array<int, string> Campos asignables en masa */
    protected $fillable = [
        'publishable_type',
        'publishable_id',
        'channel',
        'status',
        'scheduled_for',
        'published_at',
        'external_id',
        'external_url',
        'attempts',
        'last_attempt_at',
        'last_error',
        'payload',
    ];

    /**
     * Definición de casts de atributos.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => SocialChannel::class,
            'status' => SocialPublicationStatus::class,
            'scheduled_for' => 'datetime',
            'published_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'attempts' => 'integer',
            'payload' => 'array',
        ];
    }

    /**
     * Relación polimórfica con el contenido publicado (News, Page, Proverb, Post).
     *
     * @return MorphTo<Model, $this>
     */
    public function publishable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Filtra registros pertenecientes a un canal concreto.
     *
     * @param  Builder<SocialPublication>  $query
     * @return Builder<SocialPublication>
     */
    public function scopeForChannel(Builder $query, SocialChannel $channel): Builder
    {
        return $query->where('channel', $channel->value);
    }

    /**
     * Filtra registros pendientes cuya hora programada ya ha vencido.
     *
     * @param  Builder<SocialPublication>  $query
     * @return Builder<SocialPublication>
     */
    public function scopeDue(Builder $query): Builder
    {
        return $query
            ->where('status', SocialPublicationStatus::Pending->value)
            ->where(function (Builder $q): void {
                $q->whereNull('scheduled_for')
                    ->orWhere('scheduled_for', '<=', now());
            });
    }

    /**
     * Devuelve un título legible del contenido vinculado para listados y logs.
     */
    public function getContentTitleAttribute(): string
    {
        $title = $this->payload['title'] ?? null;
        if (is_string($title) && trim($title) !== '') {
            return $title;
        }

        $model = $this->publishable;
        if ($model instanceof News || $model instanceof Page || $model instanceof Post) {
            return (string) ($model->getTranslation('title', 'es') ?: $model->slug);
        }

        if ($model instanceof Proverb) {
            return (string) $model->text;
        }

        return class_basename($this->publishable_type).' #'.$this->publishable_id;
    }

    /**
     * Etiqueta legible del tipo de contenido vinculado.
     */
    public function getContentTypeLabelAttribute(): string
    {
        return match ($this->publishable_type) {
            News::class => __('filament.news_singular'),
            Page::class => __('filament.page'),
            Proverb::class => __('filament.proverb'),
            Post::class => __('filament.post'),
            default => class_basename($this->publishable_type),
        };
    }
}
