<?php

declare(strict_types=1);

namespace App\Services\SocialPublishing;

use App\Contracts\SocialChannelDriver;
use App\Contracts\SocialPublishable;
use App\Enums\SocialChannel;
use App\Enums\SocialPublicationStatus;
use App\Models\SocialPublication;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Orquestador central de encolado, sincronización y despacho por goteo hacia redes sociales.
 */
class SocialPublicationService
{
    /** @var int Minutos tras los cuales una fila bloqueada en `processing` (crash/timeout) se recupera automáticamente */
    private const STALE_PROCESSING_MINUTES = 10;

    public function __construct(
        private readonly SocialPublisherRegistry $registry,
    ) {}

    /**
     * Sincroniza la cola de difusión para un modelo recién creado o actualizado.
     * Solo encola automáticamente si la difusión global está activa y el modelo es elegible.
     * Nunca vuelve a encolar registros que ya se encuentren en estado `sent`.
     *
     * @param  Model&SocialPublishable  $model
     */
    public function syncForModel(Model $model): void
    {
        if (! $model instanceof SocialPublishable) {
            return;
        }

        if (! $model->isEligibleForSocialEnqueue()) {
            $this->skipPendingForModel($model);

            return;
        }

        $enabledChannels = $this->registry->enabledChannels();
        if ($enabledChannels === []) {
            return;
        }

        $scheduledFor = $model->socialScheduledFor() ?? now();
        $payload = $model->toSocialMessage()->toArray();

        foreach ($enabledChannels as $channel) {
            $existing = SocialPublication::query()
                ->where('publishable_type', $model->getMorphClass())
                ->where('publishable_id', $model->getKey())
                ->where('channel', $channel->value)
                ->first();

            if ($existing === null) {
                SocialPublication::create([
                    'publishable_type' => $model->getMorphClass(),
                    'publishable_id' => $model->getKey(),
                    'channel' => $channel->value,
                    'status' => SocialPublicationStatus::Pending,
                    'scheduled_for' => $scheduledFor,
                    'payload' => $payload,
                ]);

                continue;
            }

            if ($existing->status === SocialPublicationStatus::Pending) {
                $existing->update([
                    'scheduled_for' => $scheduledFor,
                    'payload' => $payload,
                ]);
            } elseif ($existing->status === SocialPublicationStatus::Skipped) {
                $existing->update([
                    'status' => SocialPublicationStatus::Pending,
                    'scheduled_for' => $scheduledFor,
                    'last_error' => null,
                    'payload' => $payload,
                ]);
            }
        }
    }

    /**
     * Marca como `skipped` los envíos aún pendientes de un modelo (al pasar a borrador, desactivar o borrar).
     */
    public function skipPendingForModel(Model $model): void
    {
        SocialPublication::query()
            ->where('publishable_type', $model->getMorphClass())
            ->where('publishable_id', $model->getKey())
            ->where('status', SocialPublicationStatus::Pending->value)
            ->update([
                'status' => SocialPublicationStatus::Skipped->value,
                'updated_at' => now(),
            ]);
    }

    /**
     * Encola manualmente un registro (por ejemplo, histórico previo) para difundirlo en un canal concreto.
     *
     * @param  Model&SocialPublishable  $model
     */
    public function enqueueManual(
        Model $model,
        SocialChannel $channel = SocialChannel::Telegram,
        ?Carbon $scheduledFor = null,
        bool $requeueIfSent = false,
    ): SocialPublication {
        // Si el administrador encola manualmente un contenido con auto_share=false,
        // activamos auto_share de forma silenciosa para que el motor de despacho no lo omita.
        if (array_key_exists('auto_share', $model->getAttributes()) && ! (bool) $model->getAttribute('auto_share')) {
            $model->setAttribute('auto_share', true);
            $model->saveQuietly();
        }

        $targetDate = $scheduledFor ?? ($model->socialScheduledFor()?->isFuture() ? $model->socialScheduledFor() : now());
        $payload = $model->toSocialMessage()->toArray();

        $existing = SocialPublication::query()
            ->where('publishable_type', $model->getMorphClass())
            ->where('publishable_id', $model->getKey())
            ->where('channel', $channel->value)
            ->first();

        if ($existing === null) {
            return SocialPublication::create([
                'publishable_type' => $model->getMorphClass(),
                'publishable_id' => $model->getKey(),
                'channel' => $channel->value,
                'status' => SocialPublicationStatus::Pending,
                'scheduled_for' => $targetDate,
                'payload' => $payload,
            ]);
        }

        if ($existing->status === SocialPublicationStatus::Sent && ! $requeueIfSent) {
            return $existing;
        }

        $existing->update([
            'status' => SocialPublicationStatus::Pending,
            'scheduled_for' => $targetDate,
            'attempts' => 0,
            'last_error' => null,
            'payload' => $payload,
        ]);

        return $existing->fresh() ?? $existing;
    }

    /**
     * Ejecuta un ciclo de despacho programado respetando ventana horaria (08:00–22:00) e intervalo de goteo.
     *
     * @return array{sent: int, failed: int, skipped: int, deferred: int, reason: ?string, items: array<int, array<string, mixed>>}
     */
    public function dispatchPending(
        ?SocialChannel $onlyChannel = null,
        bool $force = false,
        bool $dryRun = false,
    ): array {
        $summary = [
            'sent' => 0,
            'failed' => 0,
            'skipped' => 0,
            'deferred' => 0,
            'reason' => null,
            'items' => [],
        ];

        if (! $force && ! $this->registry->isGloballyEnabled()) {
            $summary['reason'] = 'global_disabled';

            return $summary;
        }

        if (! $force && ! $this->registry->isWithinPublishingWindow()) {
            $summary['reason'] = 'outside_window';

            return $summary;
        }

        $channels = $onlyChannel !== null
            ? [$onlyChannel]
            : array_map(static fn ($driver): SocialChannel => $driver->channel(), $this->registry->allDrivers());

        $intervalMinutes = $this->registry->intervalMinutes();
        $maxAttempts = $this->registry->maxAttempts();

        if (! $dryRun) {
            $this->recoverStaleProcessing($maxAttempts);
        }

        foreach ($channels as $channel) {
            if (! $force && ! $this->registry->isChannelEnabled($channel)) {
                continue;
            }

            $driver = $this->registry->driver($channel);
            if ($driver === null || ! $driver->isConfigured()) {
                $summary['deferred']++;
                $summary['reason'] ??= 'channel_not_configured';

                continue;
            }

            if (! $force && $intervalMinutes > 0 && $this->isChannelCoolingDown($channel, $intervalMinutes)) {
                $summary['deferred']++;
                $summary['reason'] ??= 'interval_cooldown';

                continue;
            }

            // Reclamamos como máximo 1 publicación válida por canal en cada tick para respetar el goteo
            $dispatchedInChannel = false;
            while (! $dispatchedInChannel) {
                $publication = $dryRun
                    ? $this->peekNextDue($channel, $maxAttempts, $intervalMinutes, $force)
                    : $this->claimNextDue($channel, $maxAttempts, $intervalMinutes, $force);

                if ($publication === null) {
                    break;
                }

                $publishable = $publication->publishable;

                if (
                    $publishable instanceof SocialPublishable
                    && ! $publishable->isPublishedNow()
                    && $publishable->isEligibleForSocialEnqueue()
                    && $publishable->socialScheduledFor()?->isFuture()
                ) {
                    // Contenido programado a futuro: reajustamos scheduled_for y devolvemos a pending sin omitirlo
                    if (! $dryRun) {
                        $publication->update([
                            'status' => SocialPublicationStatus::Pending,
                            'scheduled_for' => $publishable->socialScheduledFor(),
                        ]);
                    }
                    $summary['deferred']++;
                    $summary['items'][] = [
                        'id' => $publication->id,
                        'channel' => $channel->value,
                        'result' => 'rescheduled',
                    ];

                    if ($dryRun) {
                        break;
                    }

                    continue;
                }

                if (
                    ! $publishable instanceof SocialPublishable
                    || ! $publishable->isPublishedNow()
                    || ! $publishable->isEligibleForSocialEnqueue()
                ) {
                    if (! $dryRun) {
                        $publication->update([
                            'status' => SocialPublicationStatus::Skipped,
                            'last_error' => 'Contenido no publicado, inactivo, eliminado o con difusión desactivada.',
                        ]);
                    }
                    $summary['skipped']++;
                    $summary['items'][] = [
                        'id' => $publication->id,
                        'channel' => $channel->value,
                        'result' => 'skipped',
                    ];

                    if ($dryRun) {
                        break;
                    }

                    continue;
                }

                $message = $publishable->toSocialMessage();

                if ($dryRun) {
                    $summary['items'][] = [
                        'id' => $publication->id,
                        'channel' => $channel->value,
                        'result' => 'dry_run',
                        'title' => $message->title,
                        'url' => $message->url,
                        'preview' => $driver->formatPreview($message),
                    ];
                    $dispatchedInChannel = true;

                    continue;
                }

                $result = $this->deliver($publication, $message, $driver);
                $dispatchedInChannel = true;

                if ($result->success) {
                    $summary['sent']++;
                    $summary['items'][] = [
                        'id' => $publication->id,
                        'channel' => $channel->value,
                        'result' => 'sent',
                        'external_id' => $result->externalId,
                        'external_url' => $result->externalUrl,
                    ];
                } else {
                    $summary['failed']++;
                    $summary['items'][] = [
                        'id' => $publication->id,
                        'channel' => $channel->value,
                        'result' => 'failed',
                        'error' => $result->error,
                    ];
                }
            }
        }

        return $summary;
    }

    /**
     * Envía inmediatamente una publicación concreta desde el panel Filament (acción manual).
     * Reclama la fila atómicamente para impedir envíos duplicados ante doble clic o solapamiento con cron.
     */
    public function dispatchSingleNow(SocialPublication $publication): SocialPublishResult
    {
        $driver = $this->registry->driver($publication->channel);
        if ($driver === null || ! $driver->isConfigured()) {
            return SocialPublishResult::fail('El canal '.$publication->channel->value.' no está configurado.');
        }

        $publication->loadMissing('publishable');
        $publishable = $publication->publishable;
        if (! $publishable instanceof SocialPublishable || ! $publishable->isPublishedNow()) {
            return SocialPublishResult::fail('El contenido asociado no está publicado y vigente en este momento.');
        }

        $claimed = SocialPublication::query()
            ->where('id', $publication->id)
            ->whereIn('status', [
                SocialPublicationStatus::Pending->value,
                SocialPublicationStatus::Failed->value,
                SocialPublicationStatus::Skipped->value,
            ])
            ->update([
                'status' => SocialPublicationStatus::Processing->value,
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return SocialPublishResult::fail('Esta publicación ya está enviándose o ya fue confirmada anteriormente.');
        }

        $publication->refresh();
        $publication->loadMissing('publishable');

        return $this->deliver($publication, $publishable->toSocialMessage(), $driver);
    }

    /**
     * Recupera publicaciones atascadas en estado `processing` tras un crash o timeout del proceso PHP.
     */
    public function recoverStaleProcessing(?int $maxAttempts = null): int
    {
        $limit = $maxAttempts ?? $this->registry->maxAttempts();
        $staleCutoff = now()->subMinutes(self::STALE_PROCESSING_MINUTES);

        $staleRows = SocialPublication::query()
            ->where('status', SocialPublicationStatus::Processing->value)
            ->where('updated_at', '<=', $staleCutoff)
            ->get();

        $recovered = 0;
        foreach ($staleRows as $row) {
            $nextAttempts = $row->attempts + 1;
            $nextStatus = $nextAttempts >= $limit
                ? SocialPublicationStatus::Failed
                : SocialPublicationStatus::Pending;

            $row->update([
                'status' => $nextStatus,
                'attempts' => $nextAttempts,
                'last_attempt_at' => now(),
                'last_error' => 'Envío interrumpido inesperadamente (recuperado desde estado processing).',
            ]);
            $recovered++;
        }

        return $recovered;
    }

    /**
     * Comprueba si ya se envió un mensaje en el canal dentro de los últimos N minutos.
     */
    private function isChannelCoolingDown(SocialChannel $channel, int $intervalMinutes): bool
    {
        $lastSent = SocialPublication::query()
            ->where('channel', $channel->value)
            ->where('status', SocialPublicationStatus::Sent->value)
            ->whereNotNull('published_at')
            ->latest('published_at')
            ->first(['published_at']);

        if ($lastSent === null || $lastSent->published_at === null) {
            return false;
        }

        return $lastSent->published_at->gt(now()->subMinutes($intervalMinutes));
    }

    /**
     * Consulta la siguiente publicación elegible sin modificar su estado (modo `--dry-run`).
     */
    private function peekNextDue(SocialChannel $channel, int $maxAttempts, int $intervalMinutes, bool $force = false): ?SocialPublication
    {
        return $this->eligibleQueueQuery($channel, $maxAttempts, $intervalMinutes, $force)
            ->with('publishable')
            ->first();
    }

    /**
     * Reclama atómicamente la siguiente publicación elegible pasándola a `processing`.
     */
    private function claimNextDue(SocialChannel $channel, int $maxAttempts, int $intervalMinutes, bool $force = false): ?SocialPublication
    {
        return DB::transaction(function () use ($channel, $maxAttempts, $intervalMinutes, $force): ?SocialPublication {
            $query = $this->eligibleQueueQuery($channel, $maxAttempts, $intervalMinutes, $force);

            if (DB::connection()->getDriverName() === 'pgsql') {
                $query->lock('for update skip locked');
            }

            $publication = $query->first();
            if ($publication === null) {
                return null;
            }

            $updated = SocialPublication::query()
                ->where('id', $publication->id)
                ->whereIn('status', [
                    SocialPublicationStatus::Pending->value,
                    SocialPublicationStatus::Failed->value,
                ])
                ->update([
                    'status' => SocialPublicationStatus::Processing->value,
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                return null;
            }

            return SocialPublication::query()
                ->with('publishable')
                ->find($publication->id);
        });
    }

    /**
     * Construye la consulta de publicaciones vencidas (`pending` o `failed` reintentables).
     *
     * @return Builder<SocialPublication>
     */
    private function eligibleQueueQuery(SocialChannel $channel, int $maxAttempts, int $intervalMinutes, bool $force = false)
    {
        $retryCutoff = now()->subMinutes(max(5, $intervalMinutes));

        return SocialPublication::query()
            ->where('channel', $channel->value)
            ->where(function ($q) use ($maxAttempts, $retryCutoff, $force): void {
                $q->where(function ($pending): void {
                    $pending->where('status', SocialPublicationStatus::Pending->value)
                        ->where(function ($due): void {
                            $due->whereNull('scheduled_for')
                                ->orWhere('scheduled_for', '<=', now());
                        });
                })->orWhere(function ($failed) use ($maxAttempts, $retryCutoff, $force): void {
                    $failed->where('status', SocialPublicationStatus::Failed->value)
                        ->where('attempts', '<', $maxAttempts)
                        ->where(function ($due): void {
                            $due->whereNull('scheduled_for')
                                ->orWhere('scheduled_for', '<=', now());
                        });

                    if (! $force) {
                        $failed->where(function ($retry) use ($retryCutoff): void {
                            $retry->whereNull('last_attempt_at')
                                ->orWhere('last_attempt_at', '<=', $retryCutoff);
                        });
                    }
                });
            })
            ->orderByRaw('COALESCE(scheduled_for, created_at) ASC')
            ->orderBy('id');
    }

    /**
     * Ejecuta el envío con el driver y persiste el resultado final en `social_publications`.
     */
    private function deliver(
        SocialPublication $publication,
        SocialMessage $message,
        SocialChannelDriver $driver,
    ): SocialPublishResult {
        $result = $driver->publish($message);

        $snapshot = array_merge($message->toArray(), [
            'preview' => $driver->formatPreview($message),
            'meta' => $result->meta,
        ]);

        if ($result->success) {
            $publication->update([
                'status' => SocialPublicationStatus::Sent,
                'published_at' => now(),
                'external_id' => $result->externalId,
                'external_url' => $result->externalUrl,
                'attempts' => $publication->attempts + 1,
                'last_attempt_at' => now(),
                'last_error' => null,
                'payload' => $snapshot,
            ]);
        } else {
            $publication->update([
                'status' => SocialPublicationStatus::Failed,
                'attempts' => $publication->attempts + 1,
                'last_attempt_at' => now(),
                'last_error' => Str::limit((string) $result->error, 1000),
                'payload' => $snapshot,
            ]);
        }

        return $result;
    }
}
