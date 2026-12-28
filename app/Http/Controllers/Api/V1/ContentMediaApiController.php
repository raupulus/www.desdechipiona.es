<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\Content\DeleteContentMediaRequest;
use App\Http\Requests\Api\V1\Content\UploadContentMediaRequest;
use App\Models\User;
use App\Services\ContentIngestion\ContentMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Controlador API v1 para la subida y eliminación de imágenes WebP de ingesta
 * (`/api/v1/content/media`).
 *
 * @group Ingesta de Contenidos
 *
 * @authenticated
 */
class ContentMediaApiController extends BaseIngestionApiController
{
    public function __construct(
        private readonly ContentMediaService $mediaService,
    ) {}

    /**
     * Sube una imagen segura (JPEG, PNG o WebP), elimina metadatos EXIF y la guarda
     * obligatoriamente como `.webp` en el disco público.
     *
     * @header Content-Type multipart/form-data
     *
     * @response 201 scenario="Imagen subida y convertida a WebP" {"success":true,"message":"Imagen subida y convertida a WebP correctamente.","data":{"path":"pages/faro-de-chipiona-a1b2c3d4e5.webp","url":"https://desdechipiona.es/storage/pages/faro-de-chipiona-a1b2c3d4e5.webp","directory":"pages","name":"faro-de-chipiona-a1b2c3d4e5.webp","original_name":"faro.png","mime_type":"image/webp","extension":"webp","size":48210,"width":1600,"height":900}}
     * @response 422 scenario="Archivo inválido o límites excedidos" {"success":false,"message":"La imagen enviada no tiene un formato seguro permitido o excede los límites admitidos."}
     */
    public function store(UploadContentMediaRequest $request): JsonResponse
    {
        $validated = $request->validated();

        /** @var UploadedFile $uploadedFile */
        $uploadedFile = $request->file('file');

        try {
            $media = $this->mediaService->storeUploadedImage(
                uploadedFile: $uploadedFile,
                directory: isset($validated['directory']) ? (string) $validated['directory'] : null,
                preferredName: isset($validated['name']) ? (string) $validated['name'] : null,
            );
        } catch (InvalidArgumentException) {
            return $this->errorResponse(__('messages.api_media_invalid'), 422);
        }

        return $this->createdResponse(
            data: $media,
            message: __('messages.api_media_uploaded'),
            location: (string) $media['url'],
        );
    }

    /**
     * Elimina del almacenamiento público un archivo `.webp` previamente subido.
     * Requiere rol `superadmin` y comprueba integridad referencial antes de eliminar (`409` si está en uso).
     *
     * @response 204 scenario="Archivo eliminado" {}
     * @response 403 scenario="Sin permisos (Admin intentando eliminar)" {"success":false,"message":"No tienes permisos para realizar esta acción."}
     * @response 409 scenario="Imagen referenciada en contenidos" {"success":false,"message":"No se puede eliminar la imagen porque sigue referenciada en contenidos publicados o en borrador."}
     * @response 422 scenario="Ruta inválida o inexistente" {"success":false,"message":"The path field is invalid.","errors":{"path":["La imagen indicada no existe en el almacenamiento público."]}}
     */
    public function destroy(DeleteContentMediaRequest $request): JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isSuperAdmin()) {
            return $this->forbiddenResponse();
        }

        $validated = $request->validated();
        $path = trim((string) $validated['path']);

        if ($this->mediaService->isReferenced($path)) {
            return $this->conflictResponse(__('messages.api_media_in_use'));
        }

        $this->mediaService->deleteByPath($path);

        return $this->deletedResponse();
    }
}
