<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware que establece el idioma de la aplicación de forma determinista
 * según el parámetro explícito ?lang=xx o la sesión del usuario.
 *
 * No cambia el idioma automáticamente por la cabecera Accept-Language para
 * garantizar que una misma URL canónica sirva siempre el mismo idioma a
 * buscadores y visitantes (español en la URL limpia, inglés solo en ?lang=en).
 */
class SetLocale
{
    /**
     * Maneja la petición entrante estableciendo el locale de la aplicación.
     *
     * @param  Request  $request  La petición HTTP entrante
     * @param  Closure  $next  El siguiente middleware en la cadena
     * @return Response La respuesta HTTP
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Obtener los idiomas disponibles y el idioma por defecto desde la configuración
        $available = config('locales.available', ['es', 'en']);
        $defaultLocale = (string) config('locales.default', config('app.locale', 'es'));

        // 1. Parámetro explícito ?lang=xx (usado en alternates hreflang y enlaces directos)
        $queryLocale = $request->query('lang');
        if (is_string($queryLocale) && in_array($queryLocale, $available, true)) {
            $locale = $queryLocale;
            session(['locale' => $locale]);

            // Redirigir permanentemente ?lang=es (idioma por defecto) a la URL canónica limpia
            if (
                $locale === $defaultLocale
                && in_array($request->getMethod(), ['GET', 'HEAD'], true)
                && ! $request->expectsJson()
            ) {
                $remainingQuery = $request->query();
                unset($remainingQuery['lang']);

                $cleanUrl = $request->url();
                if (! empty($remainingQuery)) {
                    $cleanUrl .= '?'.http_build_query($remainingQuery);
                }

                app()->setLocale($defaultLocale);

                return redirect()->to($cleanUrl, 301);
            }
        } else {
            // 2. Idioma guardado explícitamente en sesión (selector de idioma o panel admin)
            $locale = session('locale');
        }

        // 3. Fallback determinista al idioma por defecto (sin negociación por Accept-Language)
        $locale = is_string($locale) && in_array($locale, $available, true) ? $locale : $defaultLocale;
        app()->setLocale($locale);

        return $next($request);
    }
}
