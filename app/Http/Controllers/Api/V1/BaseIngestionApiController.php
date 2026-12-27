<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Controlador base con sobre JSON uniforme para la API administrativa de ingesta
 * de contenidos (`/api/v1/content/*`), alineado con el contrato de Api Raupulus.
 */
abstract class BaseIngestionApiController extends Controller
{
    /**
     * Respuesta exitosa estándar (HTTP 200 por defecto).
     *
     * @param  mixed  $data  Carga útil de respuesta
     * @param  string|null  $message  Mensaje descriptivo opcional
     * @param  int  $status  Código HTTP
     */
    protected function successResponse(mixed $data = null, ?string $message = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message ?? __('messages.api_success'),
            'data' => $data,
        ], $status);
    }

    /**
     * Respuesta de recurso creado (HTTP 201) con cabecera Location opcional.
     *
     * @param  mixed  $data  Recurso creado
     * @param  string|null  $message  Mensaje descriptivo
     * @param  string|null  $location  URL absoluta del recurso creado
     */
    protected function createdResponse(mixed $data, ?string $message = null, ?string $location = null): JsonResponse
    {
        $response = $this->successResponse($data, $message ?? __('messages.api_content_created'), 201);

        if ($location !== null && $location !== '') {
            $response->header('Location', $location);
        }

        return $response;
    }

    /**
     * Respuesta paginada con bloque `meta` uniforme.
     *
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     */
    protected function paginatedResponse(LengthAwarePaginator $paginator, ?string $message = null): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message ?? __('messages.api_success'),
            'data' => $paginator->items(),
            'meta' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * Respuesta sin contenido tras eliminación (HTTP 204).
     */
    protected function deletedResponse(): JsonResponse
    {
        return response()->json(null, 204);
    }

    /**
     * Respuesta de error uniforme.
     *
     * @param  string  $message  Mensaje explicativo del error
     * @param  int  $status  Código HTTP de error
     * @param  array<string, mixed>|null  $errors  Mapa opcional de errores de validación
     */
    protected function errorResponse(string $message, int $status = 400, ?array $errors = null): JsonResponse
    {
        $payload = [
            'success' => false,
            'message' => $message,
        ];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status);
    }

    /**
     * Respuesta 403 Forbidden.
     */
    protected function forbiddenResponse(?string $message = null): JsonResponse
    {
        return $this->errorResponse($message ?? __('messages.api_forbidden'), 403);
    }

    /**
     * Respuesta 404 Not Found.
     */
    protected function notFoundResponse(?string $message = null): JsonResponse
    {
        return $this->errorResponse($message ?? __('messages.api_not_found'), 404);
    }

    /**
     * Respuesta 409 Conflict (slug duplicado).
     */
    protected function conflictResponse(?string $message = null): JsonResponse
    {
        return $this->errorResponse($message ?? __('messages.api_content_conflict'), 409);
    }
}
