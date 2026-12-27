<?php

declare(strict_types=1);

namespace App\Support\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Catálogo centralizado de abilities (scopes) de los tokens Sanctum de la plataforma.
 *
 * Aísla estrictamente los tokens de sesión estándar (`session`) frente a los
 * tokens administrativos de ingesta de contenidos (`content:write`).
 * El comodín `*` nunca se emite desde código de la aplicación.
 */
final class TokenAbilities
{
    /**
     * Token de sesión de usuario emitido por `/api/v1/auth/login` o `/api/v1/user/tokens`.
     * Nunca concede permisos administrativos de ingesta de contenidos.
     */
    public const SESSION = 'session';

    /**
     * Ingesta y sincronización administrativa de contenidos (`/api/v1/content/*`).
     * Exclusivo para administradores activos (`admin` o `superadmin`).
     */
    public const CONTENT_WRITE = 'content:write';

    /**
     * Abilities administrativas válidas emitibles desde CLI o panel Filament Admin.
     *
     * @var array<string, string>
     */
    public const ADMIN_ABILITIES = [
        self::CONTENT_WRITE => 'Ingesta de contenidos (content:write)',
    ];

    /**
     * Descripciones detalladas de cada ability administrativa para el panel Filament.
     *
     * @var array<string, string>
     */
    public const ADMIN_ABILITY_HINTS = [
        self::CONTENT_WRITE => 'Crear, consultar (incluidos borradores), actualizar y eliminar páginas, noticias, posts, refranes y medios WebP vía /api/v1/content/*.',
    ];

    /**
     * Devuelve el conjunto de abilities para tokens de sesión estándar.
     *
     * @return array<int, string>
     */
    public static function forSession(): array
    {
        return [self::SESSION];
    }

    /**
     * Devuelve el token Sanctum persistido en base de datos para la petición actual, o null.
     */
    public static function currentToken(?Authenticatable $user): ?PersonalAccessToken
    {
        if (! $user || ! method_exists($user, 'currentAccessToken')) {
            return null;
        }

        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token : null;
    }

    /**
     * Verifica de forma estricta que el usuario autenticado posea la ability administrativa
     * solicitada, rechazando tokens legados con comodín `*`.
     */
    public static function hasExplicitAdminAbility(?Authenticatable $user, string $ability): bool
    {
        if (! $user || ! method_exists($user, 'tokenCan')) {
            return false;
        }

        $persistedToken = self::currentToken($user);
        if ($persistedToken !== null) {
            $abilities = (array) ($persistedToken->abilities ?? []);

            return ! in_array('*', $abilities, true) && in_array($ability, $abilities, true);
        }

        return (bool) $user->tokenCan($ability);
    }
}
