<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Auth\TokenAbilities;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware que exige un usuario administrador activo (`admin` o `superadmin`,
 * `is_active = true`, no eliminado lógicamente) y un token Sanctum con la ability
 * administrativa explícita `content:write` (rechazando tokens comodín `*`).
 */
class EnsureUserIsActiveAdmin
{
    /**
     * Valida la sesión/token administrativo antes de permitir acceso a la API de ingesta.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json([
                'success' => false,
                'message' => __('messages.api_unauthenticated'),
            ], 401);
        }

        if (! $user->is_active || $user->trashed()) {
            TokenAbilities::currentToken($user)?->delete();

            return response()->json([
                'success' => false,
                'message' => __('messages.account_deactivated'),
            ], 403);
        }

        if (! $user->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => __('messages.api_forbidden'),
            ], 403);
        }

        if (! TokenAbilities::hasExplicitAdminAbility($user, TokenAbilities::CONTENT_WRITE)) {
            return response()->json([
                'success' => false,
                'message' => __('messages.api_forbidden'),
            ], 403);
        }

        return $next($request);
    }
}
