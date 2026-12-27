<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\TokenCreateRequest;
use App\Http\Resources\TokenResource;
use App\Support\Auth\TokenAbilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controlador para la gestión de tokens de API personales.
 * Cada usuario solo puede ver y gestionar sus propios tokens.
 *
 * @group Tokens de API
 *
 * @authenticated
 */
class TokenController extends Controller
{
    /**
     * Número máximo de tokens activos permitidos por usuario.
     */
    public const MAX_TOKENS_PER_USER = 20;

    /**
     * Lista todos los tokens de API del usuario autenticado.
     * Los tokens se ordenan del más reciente al más antiguo.
     *
     * @param  Request  $request  La petición con el usuario autenticado
     * @return JsonResponse Colección de tokens del usuario
     */
    public function index(Request $request): JsonResponse
    {
        $tokens = $request->user()->tokens()->orderByDesc('created_at')->get();

        return response()->json(TokenResource::collection($tokens));
    }

    /**
     * Crea un nuevo token de API para el usuario autenticado.
     * El token en texto plano solo se devuelve en esta respuesta, no se puede recuperar después.
     *
     * @param  TokenCreateRequest  $request  Datos validados con el nombre del token
     * @return JsonResponse Token creado con su valor en texto plano
     */
    public function store(TokenCreateRequest $request): JsonResponse
    {
        if ($request->user()->tokens()->count() >= self::MAX_TOKENS_PER_USER) {
            return response()->json([
                'message' => __('messages.api_token_limit_reached', ['max' => self::MAX_TOKENS_PER_USER]),
            ], 422);
        }

        // Crear el token con alcance de sesión (aislado de content:write) y devolverlo en texto plano
        $token = $request->user()->createToken($request->name, TokenAbilities::forSession());

        return response()->json([
            'message' => __('messages.api_token_created'),
            'token' => $token->plainTextToken,
            'name' => $request->name,
        ], 201);
    }

    /**
     * Elimina un token de API específico del usuario autenticado.
     * Solo se puede eliminar un token propio, no de otros usuarios.
     *
     * @param  Request  $request  La petición con el usuario autenticado
     * @param  int  $tokenId  El ID del token a eliminar
     * @return JsonResponse Confirmación de la eliminación
     */
    public function destroy(Request $request, int $tokenId): JsonResponse
    {
        // Buscar el token entre los del usuario autenticado (seguridad)
        $token = $request->user()->tokens()->find($tokenId);

        if (! $token) {
            return response()->json(['message' => __('messages.api_token_not_found')], 404);
        }

        $token->delete();

        return response()->json(['message' => __('messages.api_token_deleted')]);
    }
}
