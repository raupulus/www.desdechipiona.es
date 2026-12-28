<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SocialChannel;
use App\Services\SocialPublishing\SocialPublicationService;
use Illuminate\Console\Command;

/**
 * Despacha publicaciones pendientes hacia redes sociales respetando fecha programada,
 * ventana horaria (08:00–22:00) e intervalo de goteo entre mensajes.
 */
class DispatchSocialPublicationsCommand extends Command
{
    protected $signature = 'social:dispatch
                            {--channel= : Limitar el despacho a un canal concreto (ej. telegram)}
                            {--force : Ignorar ventana horaria, interruptor global e intervalo de goteo}
                            {--dry-run : Simular el despacho mostrando la previsualización sin enviar}';

    protected $description = 'Despacha la cola de difusión en redes sociales respetando programación, ventana horaria e intervalo de goteo.';

    public function handle(SocialPublicationService $service): int
    {
        $channelOption = $this->option('channel');
        $channel = null;

        if (is_string($channelOption) && trim($channelOption) !== '') {
            $channel = SocialChannel::tryFrom(strtolower(trim($channelOption)));
            if ($channel === null) {
                $valid = implode(', ', array_map(static fn (SocialChannel $c): string => $c->value, SocialChannel::cases()));
                $this->error("Canal no soportado: {$channelOption}. Valores válidos: {$valid}");

                return self::FAILURE;
            }
        }

        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $summary = $service->dispatchPending(
            onlyChannel: $channel,
            force: $force,
            dryRun: $dryRun,
        );

        if ($dryRun) {
            $this->info('Modo simulación (--dry-run) completado.');
            foreach ($summary['items'] as $item) {
                if (($item['result'] ?? '') === 'dry_run') {
                    $this->line("[{$item['channel']}] #{$item['id']} — {$item['title']} ({$item['url']})");
                }
            }

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Difusión social: %d enviada(s), %d fallida(s), %d omitida(s), %d aplazada(s)%s.',
            $summary['sent'],
            $summary['failed'],
            $summary['skipped'],
            $summary['deferred'],
            $summary['reason'] !== null ? ' ['.$summary['reason'].']' : ''
        ));

        return self::SUCCESS;
    }
}
