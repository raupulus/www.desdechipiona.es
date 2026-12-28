<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PageResource;
use App\Models\Page;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controlador de la API para el acceso público a las páginas estáticas.
 * Endpoints disponibles sin autenticación.
 *
 * @group Páginas
 */
class PageApiController extends Controller
{
    /**
     * Devuelve un listado paginado de páginas publicadas y activas.
     *
     * @unauthenticated
     *
     * @queryParam per_page int Elementos por página (1 a 50, por defecto 12). Example: 12
     *
     * @response 200 scenario="Listado paginado" {"current_page":1,"data":[{"id":1,"slug":"ejemplo-pagina","title":"Ejemplo de página","excerpt":"Resumen breve.","status":"published"}],"per_page":12,"total":1}
     *
     * @param  Request  $request  La petición HTTP con parámetros de paginación
     * @return JsonResponse Listado paginado de páginas con sus categorías
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min($request->integer('per_page', 12), 50));

        $pages = Page::publishedAndActive()
            ->with('categories:id,slug,name')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(fn (Page $page) => (new PageResource($page))->resolve());

        return response()->json($pages);
    }

    /**
     * Devuelve el detalle de una página específica identificada por su slug.
     * Devuelve 404 si la página no existe, no está publicada o no está activa.
     *
     * @unauthenticated
     *
     * @urlParam slug string required Slug de la página. Example: ejemplo-pagina
     *
     * @response 200 scenario="Detalle de página" {"id":1,"slug":"ejemplo-pagina","title":"Ejemplo de página","excerpt":"Resumen breve.","content":"Contenido de ejemplo.","status":"published"}
     * @response 404 scenario="No encontrada" {"message":"No query results for model [App\\Models\\Page]."}
     *
     * @param  string  $slug  El slug único de la página
     * @return JsonResponse Datos completos de la página con sus relaciones
     */
    public function show(string $slug): JsonResponse
    {
        $page = Page::where('slug', $slug)
            ->publishedAndActive()
            ->with('categories:id,slug,name')
            ->firstOrFail();

        return response()->json(new PageResource($page));
    }
}
