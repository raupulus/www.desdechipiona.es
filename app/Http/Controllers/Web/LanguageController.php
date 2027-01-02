<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\SafeRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Controlador para el cambio de idioma del sitio web.
 * Persiste el idioma seleccionado en la sesión del usuario.
 */
class LanguageController extends Controller
{
    /**
     * Cambia el idioma activo de la aplicación y redirige a la página anterior verificada.
     * Solo acepta idiomas que estén en la lista de idiomas disponibles.
     *
     * @param  Request  $request  Petición HTTP entrante
     * @param  string  $locale  El código del idioma a establecer (ej: 'es', 'en')
     * @return RedirectResponse Redirección segura a la página de origen
     */
    public function switch(Request $request, string $locale): RedirectResponse
    {
        $available = config('locales.available', ['es', 'en']);
        $defaultLocale = (string) config('locales.default', config('app.locale', 'es'));

        // Validar que el idioma solicitado está disponible en la aplicación
        if (in_array($locale, $available, true)) {
            session()->put('locale', $locale);
            app()->setLocale($locale);
        }

        $previousUrl = SafeRedirect::toLocalUrl($request, url()->previous(route('home')));
        $redirectUrl = $this->normalizeLocaleQueryParam($previousUrl, app()->getLocale(), $defaultLocale);

        return redirect()->to($redirectUrl)->withHeaders(['Content-Language' => app()->getLocale()]);
    }

    /**
     * Normaliza el parámetro `lang` si ya estaba presente en la URL de origen
     * para que cambiar de idioma desde una URL con `?lang=en` o `?lang=es` no quede bloqueado.
     */
    private function normalizeLocaleQueryParam(string $url, string $activeLocale, string $defaultLocale): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['query'])) {
            return $url;
        }

        parse_str($parts['query'], $query);
        if (! array_key_exists('lang', $query)) {
            return $url;
        }

        if ($activeLocale === $defaultLocale) {
            unset($query['lang']);
        } else {
            $query['lang'] = $activeLocale;
        }

        $rebuilt = '';
        if (isset($parts['scheme'])) {
            $rebuilt .= $parts['scheme'].'://';
        }
        if (isset($parts['host'])) {
            $rebuilt .= $parts['host'];
        }
        if (isset($parts['port'])) {
            $rebuilt .= ':'.$parts['port'];
        }
        $rebuilt .= $parts['path'] ?? '';

        if (! empty($query)) {
            $rebuilt .= '?'.http_build_query($query);
        }
        if (isset($parts['fragment'])) {
            $rebuilt .= '#'.$parts['fragment'];
        }

        return $rebuilt !== '' ? $rebuilt : route('home');
    }
}
