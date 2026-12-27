<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion;

use App\Contracts\ContentCollectionHandler;
use App\Services\ContentIngestion\Handlers\NewsIngestionHandler;
use App\Services\ContentIngestion\Handlers\PageIngestionHandler;
use App\Services\ContentIngestion\Handlers\PostIngestionHandler;
use App\Services\ContentIngestion\Handlers\ProverbIngestionHandler;

/**
 * Registro central de colecciones habilitadas en la API de ingesta (`/api/v1/content/*`).
 * Resuelve claves canónicas y alias (`pages`/`page`, `news`/`new`, `posts`/`blog`/`post`,
 * `proverbs`/`proverb`/`refranes`) y expone sus metadatos para descubrimiento.
 */
class ContentIngestionRegistry
{
    /** @var array<string, ContentCollectionHandler> */
    private array $handlers = [];

    /** @var array<string, string> Mapa de alias -> clave canónica */
    private array $aliases = [];

    public function __construct(
        PageIngestionHandler $pageHandler,
        NewsIngestionHandler $newsHandler,
        PostIngestionHandler $postHandler,
        ProverbIngestionHandler $proverbHandler,
    ) {
        foreach ([$pageHandler, $newsHandler, $postHandler, $proverbHandler] as $handler) {
            $key = $handler->key();
            $this->handlers[$key] = $handler;
            $this->aliases[$key] = $key;

            foreach ($handler->aliases() as $alias) {
                $this->aliases[mb_strtolower($alias)] = $key;
            }
        }
    }

    /**
     * Resuelve una colección por su clave o alias.
     */
    public function resolve(string $collection): ?ContentCollectionHandler
    {
        $normalized = mb_strtolower(trim($collection));
        $key = $this->aliases[$normalized] ?? null;

        return $key !== null ? ($this->handlers[$key] ?? null) : null;
    }

    /**
     * Devuelve la descripción completa del servidor y sus colecciones para `GET /api/v1/content/collections`.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'instance' => config('app.name', 'Desde Chipiona'),
            'requires_platform' => false,
            'default_locale' => (string) config('content_ingestion.default_locale', 'es'),
            'available_locales' => (array) config('content_ingestion.available_locales', ['es', 'en']),
            'media' => [
                'endpoint' => route('api.v1.content.media.store'),
                'format' => 'webp',
                'allowed_directories' => (array) config('content_ingestion.media.allowed_directories', []),
                'max_file_size_kb' => (int) config('content_ingestion.media.max_file_size_kb', 10240),
            ],
            'collections' => array_values(array_map(
                static fn (ContentCollectionHandler $handler): array => $handler->describe(),
                $this->handlers,
            )),
        ];
    }
}
