<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Contracts\ContentCollectionHandler;
use App\Http\Requests\Api\V1\Content\StoreContentEntryRequest;
use App\Http\Requests\Api\V1\Content\UpdateContentEntryRequest;
use App\Models\User;
use App\Services\ContentIngestion\ContentIngestionRegistry;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Controlador API v1 para descubrir colecciones e ingerir, consultar (incluidos borradores),
 * actualizar y eliminar contenidos editoriales de Desde Chipiona (`/api/v1/content/*`).
 *
 * @group Ingesta de Contenidos
 *
 * @authenticated
 */
class ContentIngestionApiController extends BaseIngestionApiController
{
    public function __construct(
        private readonly ContentIngestionRegistry $registry,
    ) {}

    /**
     * Descubre las colecciones habilitadas (`pages`, `news`, `posts`, `proverbs`), sus alias,
     * idiomas soportados (`es`, `en`), enums válidos y parámetros de subida multimedia WebP.
     *
     * @response 200 scenario="Colecciones activas" {"success":true,"message":"Operación realizada correctamente.","data":{"instance":"Desde Chipiona","requires_platform":false,"default_locale":"es","available_locales":["es","en"],"collections":[]}}
     */
    public function collections(): JsonResponse
    {
        return $this->successResponse($this->registry->describe());
    }

    /**
     * Lista de forma paginada las entradas de la colección indicada (incluyendo borradores e inactivas).
     *
     * @urlParam collection string required Colección destino o alias (`pages`/`page`, `news`/`new`, `posts`/`blog`/`post`, `proverbs`/`proverb`/`refranes`). Example: pages
     *
     * @queryParam per_page int Elementos por página (1 a 100, por defecto 25). Example: 25
     * @queryParam status string Filtrar por estado (`draft`/`published` o `pending`/`approved`/`rejected` en refranes). Example: draft
     * @queryParam locale string Idioma preferido para el resumen (`es` o `en`). Example: es
     * @queryParam updated_since string Fecha ISO 8601 mínima de `updated_at` (convertida a la zona horaria de la aplicación). Example: 2026-12-01T00:00:00Z
     * @queryParam q string Búsqueda parcial por slug, título o texto. Example: faro
     *
     * @response 200 scenario="Listado paginado" {"success":true,"message":"Operación realizada correctamente.","data":[],"meta":{"total":0,"per_page":25,"current_page":1,"last_page":1,"from":null,"to":null}}
     * @response 404 scenario="Colección no registrada" {"success":false,"message":"La colección solicitada no está registrada en esta instancia."}
     */
    public function index(Request $request, string $collection): JsonResponse
    {
        $handler = $this->resolveCollection($collection);
        if ($handler === null) {
            return $this->notFoundResponse(__('messages.api_content_collection_not_found'));
        }

        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->can('viewAny', $handler->modelClass())) {
            return $this->forbiddenResponse();
        }

        $availableLocales = (array) config('content_ingestion.available_locales', ['es', 'en']);

        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'string', Rule::in($handler->acceptedFilterStatuses())],
            'locale' => ['nullable', 'string', Rule::in($availableLocales)],
            'updated_since' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:120'],
        ], [
            'locale.in' => 'El idioma solicitado no está soportado (permitidos: es, en).',
        ]);

        $appTimezone = (string) config('app.timezone', 'Europe/Madrid');
        $updatedSince = isset($validated['updated_since'])
            ? Carbon::parse((string) $validated['updated_since'], $appTimezone)->setTimezone($appTimezone)
            : null;

        $paginator = $handler->paginate($actor, [
            'status' => isset($validated['status']) ? (string) $validated['status'] : null,
            'locale' => isset($validated['locale']) ? (string) $validated['locale'] : null,
            'updated_since' => $updatedSince,
            'q' => isset($validated['q']) ? (string) $validated['q'] : null,
            'per_page' => isset($validated['per_page']) ? (int) $validated['per_page'] : 25,
        ]);

        $items = array_map(
            static fn (Model $record): array => $handler->toSummaryArray($record, $request),
            $paginator->items(),
        );

        $mappedPaginator = new LengthAwarePaginator(
            items: $items,
            total: $paginator->total(),
            perPage: $paginator->perPage(),
            currentPage: $paginator->currentPage(),
            options: ['path' => $request->url(), 'query' => $request->query()],
        );

        return $this->paginatedResponse($mappedPaginator);
    }

    /**
     * Consulta el detalle completo de una entrada por colección e identificador (`slug` o `id` en refranes),
     * incluyendo borradores e inactivas y todas las traducciones disponibles.
     *
     * @urlParam collection string required Colección destino o alias. Example: pages
     * @urlParam identifier string required Slug de la entrada (`id` numérico en `proverbs`). Example: faro-de-chipiona
     *
     * @queryParam locale string Idioma preferido para campos de nivel raíz (`es` o `en`). Example: es
     *
     * @response 200 scenario="Detalle de entrada" {"success":true,"message":"Operación realizada correctamente.","data":{"collection":"pages","id":1,"slug":"faro-de-chipiona"}}
     * @response 404 scenario="No encontrada" {"success":false,"message":"Recurso no encontrado."}
     */
    public function show(Request $request, string $collection, string $identifier): JsonResponse
    {
        $handler = $this->resolveCollection($collection);
        if ($handler === null) {
            return $this->notFoundResponse(__('messages.api_content_collection_not_found'));
        }

        $record = $handler->findByIdentifier($identifier);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->can('view', $record)) {
            return $this->forbiddenResponse();
        }

        $availableLocales = (array) config('content_ingestion.available_locales', ['es', 'en']);
        $request->validate([
            'locale' => ['nullable', 'string', Rule::in($availableLocales)],
        ], [
            'locale.in' => 'El idioma solicitado no está soportado (permitidos: es, en).',
        ]);

        return $this->successResponse($handler->toDetailArray($record, $request));
    }

    /**
     * Crea una nueva entrada en la colección indicada.
     * Devuelve `409 Conflict` si ya existe el slug (incluso en papelera) o un refrán idéntico.
     *
     * @urlParam collection string required Colección destino o alias. Example: pages
     *
     * @bodyParam locale string Idioma del contenido (`es` o `en`, por defecto `es`). Example: es
     * @bodyParam slug string Slug kebab-case único (obligatorio en `pages`, `news` y `posts`). Example: faro-de-chipiona
     * @bodyParam title string Título en el idioma activo u objeto bilingüe `{"es": "...", "en": "..."}`. Example: El Faro de Chipiona
     * @bodyParam excerpt string Extracto o resumen editorial (alias: `description`). Example: Historia documentada del Faro de Chipiona.
     * @bodyParam content string Cuerpo principal en Markdown (saneado contra XSS y códigos internos). Example: ## Historia\n\nTexto documentado.
     * @bodyParam status string Estado (`draft`/`published` o `pending`/`approved`/`rejected` en refranes). Example: draft
     * @bodyParam is_active boolean Si la entrada está activa públicamente cuando `status = published`. Example: true
     * @bodyParam featured boolean Marca la entrada como destacada. Example: false
     * @bodyParam image string Ruta relativa `.webp` en disco público obtenida mediante `POST /api/v1/content/media`. Example: pages/faro-a1b2c3.webp
     * @bodyParam social_image string Ruta relativa `.webp` 1200x630 para Open Graph (`pages` y `news`). Example: pages/faro-og-a1b2c3.webp
     * @bodyParam categories string[] Lista de slugs o nombres de categorías. Example: ["historia", "monumentos"]
     * @bodyParam related_pages string[] Slugs de páginas relacionadas (`pages` y `news`). Example: ["corrales-de-pesca"]
     * @bodyParam seo object Metadatos SEO (`title`, `description`, `keywords`).
     * @bodyParam extra object Campos específicos de Chipiona (`content_group`, `historical_era`, `period_label`, `year_start`, `year_end`, `evidence_level`, `evidence_note`, `source_references`, `latitude`, `longitude`, `location_name`, `youtube_url`).
     * @bodyParam text string Solo en `proverbs`: texto literal del refrán o dicho popular. Example: Con marea de aguaje el corral se sale.
     * @bodyParam meaning string Solo en `proverbs`: significado y contexto local. Example: Dicho marinero chipionero.
     * @bodyParam category string Solo en `proverbs`: `mar`, `campo`, `vientos`, `fiestas` o `vida`. Example: mar
     * @bodyParam related_page string Solo en `proverbs`: slug de página relacionada. Example: corrales-de-pesca
     *
     * @response 201 scenario="Contenido creado" {"success":true,"message":"Contenido creado correctamente.","data":{"collection":"pages","id":1,"slug":"faro-de-chipiona"}}
     * @response 409 scenario="Slug o refrán duplicado" {"success":false,"message":"Ya existe un contenido con ese slug en esta colección (incluyendo elementos en papelera)."}
     */
    public function store(Request $request, string $collection): JsonResponse
    {
        $handler = $this->resolveCollection($collection);
        if ($handler === null) {
            return $this->notFoundResponse(__('messages.api_content_collection_not_found'));
        }

        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->can('create', $handler->modelClass())) {
            return $this->forbiddenResponse();
        }

        /** @var StoreContentEntryRequest $formRequest */
        $formRequest = app(StoreContentEntryRequest::class);
        $validated = $formRequest->validated();

        if ($handler->hasConflict($validated)) {
            return $this->conflictResponse();
        }

        try {
            $record = $handler->create($validated, $formRequest->all(), $actor);
        } catch (UniqueConstraintViolationException|ConflictHttpException $e) {
            return $this->conflictResponse($e instanceof ConflictHttpException && $e->getMessage() !== '' ? $e->getMessage() : null);
        }

        $location = route('api.v1.content.show', [
            'collection' => $handler->key(),
            'identifier' => $handler->routeIdentifier($record),
        ]);

        return $this->createdResponse(
            data: $handler->toDetailArray($record, $request),
            message: __('messages.api_content_created'),
            location: $location,
        );
    }

    /**
     * Actualiza una entrada existente (`PUT` actualización completa o `PATCH` parcial sin pisar
     * campos omitidos ni traducciones de otros idiomas).
     * Resuelve existencia (`404`) y autorización (`403`) antes de validar el payload (`422`).
     *
     * @urlParam collection string required Colección destino o alias. Example: pages
     * @urlParam identifier string required Slug de la entrada (`id` numérico en `proverbs`). Example: faro-de-chipiona
     *
     * @bodyParam locale string Idioma a actualizar (`es` o `en`; en PATCH no sobrescribe el otro idioma). Example: en
     * @bodyParam title string Título actualizado (opcional en PATCH). Example: Chipiona Lighthouse
     * @bodyParam excerpt string Extracto actualizado (opcional en PATCH). Example: Documented history of the Chipiona Lighthouse.
     * @bodyParam content string Cuerpo Markdown actualizado (opcional en PATCH). Example: ## History\n\nTallest lighthouse in Spain.
     * @bodyParam status string Estado de publicación (`draft`/`published` o `pending`/`approved`/`rejected`). Example: published
     * @bodyParam is_active boolean Si la entrada está activa. Example: true
     * @bodyParam featured boolean Marca la entrada como destacada. Example: false
     * @bodyParam image string Ruta relativa `.webp` en disco público. Example: pages/faro-a1b2c3.webp
     * @bodyParam categories string[] Slugs o nombres de categorías. Example: ["historia"]
     * @bodyParam related_pages string[] Slugs de páginas relacionadas. Example: ["corrales-de-pesca"]
     * @bodyParam seo object Metadatos SEO (`title`, `description`, `keywords`; en PATCH conserva subclaves omitidas).
     * @bodyParam extra object Campos específicos de Chipiona (también aceptados en raíz).
     *
     * @response 200 scenario="Contenido actualizado" {"success":true,"message":"Contenido actualizado correctamente.","data":{"collection":"pages","id":1,"slug":"faro-de-chipiona"}}
     * @response 404 scenario="Entrada no encontrada" {"success":false,"message":"Recurso no encontrado."}
     */
    public function update(Request $request, string $collection, string $identifier): JsonResponse
    {
        $handler = $this->resolveCollection($collection);
        if ($handler === null) {
            return $this->notFoundResponse(__('messages.api_content_collection_not_found'));
        }

        $record = $handler->findByIdentifier($identifier);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->can('update', $record)) {
            return $this->forbiddenResponse();
        }

        /** @var UpdateContentEntryRequest $formRequest */
        $formRequest = app(UpdateContentEntryRequest::class);

        try {
            $updated = $handler->update(
                record: $record,
                validated: $formRequest->validated(),
                rawInput: $formRequest->all(),
                actor: $actor,
                isPatch: $request->isMethod('PATCH'),
            );
        } catch (UniqueConstraintViolationException|ConflictHttpException $e) {
            return $this->conflictResponse($e instanceof ConflictHttpException && $e->getMessage() !== '' ? $e->getMessage() : null);
        }

        return $this->successResponse(
            data: $handler->toDetailArray($updated, $request),
            message: __('messages.api_content_updated'),
        );
    }

    /**
     * Elimina una entrada existente (borrado lógico en `pages`, `news` y `posts`).
     * Según las Policies de la plataforma, solo `superadmin` puede eliminar registros.
     *
     * @urlParam collection string required Colección destino o alias. Example: pages
     * @urlParam identifier string required Slug de la entrada (`id` numérico en `proverbs`). Example: faro-de-chipiona
     *
     * @response 204 scenario="Entrada eliminada" {}
     * @response 403 scenario="Sin permisos (Admin intentando eliminar)" {"success":false,"message":"No tienes permisos para realizar esta acción."}
     * @response 404 scenario="Entrada no encontrada" {"success":false,"message":"Recurso no encontrado."}
     */
    public function destroy(Request $request, string $collection, string $identifier): JsonResponse
    {
        $handler = $this->resolveCollection($collection);
        if ($handler === null) {
            return $this->notFoundResponse(__('messages.api_content_collection_not_found'));
        }

        $record = $handler->findByIdentifier($identifier);
        if ($record === null) {
            return $this->notFoundResponse();
        }

        /** @var User $actor */
        $actor = $request->user();
        if (! $actor->can('delete', $record)) {
            return $this->forbiddenResponse();
        }

        $handler->delete($record);

        return $this->deletedResponse();
    }

    /**
     * Resuelve el handler de la colección solicitada.
     */
    private function resolveCollection(string $collection): ?ContentCollectionHandler
    {
        return $this->registry->resolve($collection);
    }
}
