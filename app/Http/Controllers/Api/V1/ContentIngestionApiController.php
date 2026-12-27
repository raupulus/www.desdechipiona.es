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
