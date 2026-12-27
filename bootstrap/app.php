<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserIsActiveAdmin;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ThrottleContentIngestionByIp;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'admin.active' => EnsureUserIsActiveAdmin::class,
            'throttle.content.ip' => ThrottleContentIngestionByIp::class,
        ]);
        $middleware->prependToPriorityList(
            AuthenticatesRequests::class,
            ThrottleContentIngestionByIp::class,
        );
        $middleware->appendToGroup('web', SetLocale::class);
        $middleware->appendToGroup('web', EnsureUserIsActive::class);
        $middleware->appendToGroup('api', EnsureUserIsActive::class);
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $e): bool {
            return $request->is('api/*') || $request->expectsJson();
        });

        // Sobre JSON uniforme `{success: false, message: ...}` para la API de ingesta (`/api/v1/content/*`)
        $exceptions->render(function (AuthenticationException $e, Request $request): ?JsonResponse {
            if (! $request->is('api/v1/content', 'api/v1/content/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => __('messages.api_unauthenticated'),
            ], 401);
        });

        $exceptions->render(function (MissingAbilityException|AuthorizationException|AccessDeniedHttpException $e, Request $request): ?JsonResponse {
            if (! $request->is('api/v1/content', 'api/v1/content/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => __('messages.api_forbidden'),
            ], 403);
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request): ?JsonResponse {
            if (! $request->is('api/v1/content', 'api/v1/content/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => __('messages.api_not_found'),
            ], 404);
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request): ?JsonResponse {
            if (! $request->is('api/v1/content', 'api/v1/content/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => __('messages.api_method_not_allowed'),
            ], 405, $e->getHeaders());
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request): ?JsonResponse {
            if (! $request->is('api/v1/content', 'api/v1/content/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => __('messages.api_too_many_requests'),
            ], 429, $e->getHeaders());
        });
    })->create();
