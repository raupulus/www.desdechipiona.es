<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware dedicado de rate limiting por IP pre-autenticación para `/api/v1/content/*`.
 *
 * Se registra con mayor prioridad que `AuthenticatesRequests` en `bootstrap/app.php`
 * para ejecutarse estrictamente ANTES de `auth:sanctum` (frenando fuerza bruta de tokens
 * sin alterar la ejecución post-autenticación de los limitadores por token).
 */
class ThrottleContentIngestionByIp
{
    public function __construct(
        private readonly ThrottleRequests $throttle,
    ) {}

    /**
     * Aplica el limitador `content-ingestion-ip` antes de la autenticación Sanctum.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $this->throttle->handle($request, $next, 'content-ingestion-ip');
    }
}
