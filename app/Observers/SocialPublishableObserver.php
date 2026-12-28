<?php

declare(strict_types=1);

namespace App\Observers;

use App\Contracts\SocialPublishable;
use App\Services\SocialPublishing\SocialPublicationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Observador unificado para modelos editoriales (`News`, `Page`, `Proverb`, `Post`).
 * Encola o sincroniza automáticamente el envío en redes al crear/publicar/reprogramar contenido,
 * sin tocar jamás publicaciones históricas preexistentes ni duplicar envíos ya confirmados.
 */
class SocialPublishableObserver
{
    public function __construct(
        private readonly SocialPublicationService $service,
    ) {}

    public function created(Model $model): void
    {
        $this->safeSync($model);
    }

    public function updated(Model $model): void
    {
        $this->safeSync($model);
    }

    public function deleted(Model $model): void
    {
        try {
            $this->service->skipPendingForModel($model);
        } catch (Throwable $e) {
            Log::warning('No se pudo omitir la cola social tras eliminar contenido.', [
                'model' => $model::class,
                'id' => $model->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function safeSync(Model $model): void
    {
        if (! $model instanceof SocialPublishable) {
            return;
        }

        try {
            $this->service->syncForModel($model);
        } catch (Throwable $e) {
            Log::warning('Error al sincronizar difusión social del contenido.', [
                'model' => $model::class,
                'id' => $model->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
