<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Utilidad centralizada para validar URLs de redirección interna y prevenir
 * vulnerabilidades de Open Redirect (incluyendo esquemas peligrosos, hosts externos
 * y rutas protocol-relative con `//` o barras invertidas `/\`).
 */
final class SafeRedirect
{
    /**
     * Valida que una URL destino pertenezca estrictamente al mismo host que la aplicación.
     * Si no es válida o apunta a un origen externo, devuelve el fallback seguro (`route('home')`).
     */
    public static function toLocalUrl(Request $request, ?string $url, ?string $fallback = null): string
    {
        $safeFallback = $fallback ?? route('home');

        if ($url === null) {
            return $safeFallback;
        }

        $trimmed = trim($url);

        if (
            $trimmed === ''
            || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1
            || str_contains($trimmed, '\\')
            || str_starts_with($trimmed, '//')
        ) {
            return $safeFallback;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        if ($scheme !== '' && ! in_array($scheme, ['http', 'https'], true)) {
            return $safeFallback;
        }

        $targetHost = strtolower((string) parse_url($trimmed, PHP_URL_HOST));
        if ($targetHost === '') {
            // Ruta relativa: debe empezar estrictamente por '/' seguida de algo que no sea '/' ni '\'
            if (! str_starts_with($trimmed, '/')) {
                return $safeFallback;
            }

            return $trimmed;
        }

        $allowedHosts = array_filter([
            strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            strtolower($request->getHost()),
        ]);

        if (! in_array($targetHost, $allowedHosts, true)) {
            return $safeFallback;
        }

        return $trimmed;
    }
}
