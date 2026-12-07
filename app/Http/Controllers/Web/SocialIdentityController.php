<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/**
 * Controlador de identificación pública ligera (Facebook / Google) sin cuentas locales.
 * Guarda temporalmente la identidad verificada en sesión (`public_social_identity`)
 * para que el visitante pueda comentar, proponer correcciones, aportar contenido o subir refranes
 * sin necesidad de registrarse ni recordar contraseñas.
 */
class SocialIdentityController extends Controller
{
    /** @var array<int, string> Proveedores OAuth soportados vía Socialite */
    private const ALLOWED_PROVIDERS = ['facebook', 'google'];

    /** @var array<int, string> Campos oficiales firmados por Telegram Login Widget */
    private const TELEGRAM_SIGNED_FIELDS = ['auth_date', 'first_name', 'id', 'last_name', 'photo_url', 'username'];

    /** @var int Vigencia máxima en segundos de una firma de Telegram Login Widget (24 horas) */
    private const TELEGRAM_AUTH_MAX_AGE = 86400;

    /**
     * Redirige al visitante al proveedor OAuth (Facebook o Google).
     * Si en desarrollo local las credenciales OAuth no están configuradas, permite un modo demostración seguro.
     */
    public function redirect(Request $request, string $provider): RedirectResponse
    {
        abort_unless(in_array($provider, self::ALLOWED_PROVIDERS, true), 404);

        $previousUrl = url()->previous(route('home'));
        $appHost = parse_url(config('app.url'), PHP_URL_HOST);
        $prevHost = parse_url($previousUrl, PHP_URL_HOST);

        if (! empty($prevHost) && $prevHost !== $appHost && $prevHost !== $request->getHost()) {
            $previousUrl = route('home');
        }

        $request->session()->put('social_intended_url', $previousUrl);

        $clientId = config("services.{$provider}.client_id");
        $clientSecret = config("services.{$provider}.client_secret");

        if (empty($clientId) || empty($clientSecret)) {
            if (! app()->environment(['local', 'testing'])) {
                abort(503, 'El servicio de autenticación social no está configurado.');
            }

            $request->session()->put('public_social_identity', [
                'provider' => $provider,
                'id' => 'local-'.$provider.'-visitor',
                'name' => $provider === 'facebook' ? 'Vecino de Chipiona (Facebook)' : 'Visitante Verificado (Google)',
                'email' => null,
                'avatar' => null,
            ]);

            return redirect()->to($this->safeIntendedUrl($request));
        }

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Procesa la respuesta del proveedor OAuth y almacena la identidad pública en la sesión.
     */
    public function callback(Request $request, string $provider): RedirectResponse
    {
        abort_unless(in_array($provider, self::ALLOWED_PROVIDERS, true), 404);

        try {
            $socialUser = Socialite::driver($provider)->user();

            $rawName = (string) ($socialUser->getName() ?: $socialUser->getNickname() ?: 'Vecino de Chipiona');
            $rawEmail = $socialUser->getEmail();
            $rawAvatar = $socialUser->getAvatar();

            $request->session()->put('public_social_identity', [
                'provider' => $provider,
                'id' => Str::limit((string) $socialUser->getId(), 191, ''),
                'name' => Str::limit($rawName, 150, ''),
                'email' => is_string($rawEmail) && $rawEmail !== '' ? Str::limit($rawEmail, 191, '') : null,
                'avatar' => is_string($rawAvatar) && $rawAvatar !== '' ? Str::limit($rawAvatar, 512, '') : null,
            ]);
        } catch (Throwable $e) {
            Log::warning('Fallo en autenticación social con proveedor: '.$provider, [
                'error' => $e->getMessage(),
            ]);

            return redirect()
                ->to($this->safeIntendedUrl($request))
                ->with('error', 'No se pudo completar la identificación con '.ucfirst($provider).'.');
        }

        return redirect()->to($this->safeIntendedUrl($request));
    }

    /**
     * Verifica la firma HMAC-SHA256 oficial de Telegram Login Widget y guarda
     * la identidad pública ligera en sesión (`public_social_identity`).
     */
    public function telegramCallback(Request $request): RedirectResponse
    {
        $returnUrl = $this->sanitizeReturnUrl(
            $request,
            (string) ($request->query('return') ?: url()->previous(route('home')))
        );

        $botToken = (string) config('services.telegram.bot_token', '');
        if ($botToken === '') {
            if (! app()->environment(['local', 'testing'])) {
                abort(503, 'El servicio de identificación con Telegram no está configurado.');
            }

            $request->session()->put('public_social_identity', [
                'provider' => 'telegram',
                'id' => 'local-telegram-visitor',
                'name' => 'Vecino de Chipiona (Telegram)',
                'email' => null,
                'avatar' => null,
            ]);

            return redirect()->to($returnUrl);
        }

        $receivedHash = strtolower((string) $request->query('hash', ''));
        $telegramId = (string) $request->query('id', '');
        $authDateRaw = (string) $request->query('auth_date', '');

        if (
            ! preg_match('/^[a-f0-9]{64}$/', $receivedHash)
            || ! ctype_digit($telegramId)
            || ! ctype_digit($authDateRaw)
        ) {
            Log::warning('Fallo en autenticación social con Telegram: parámetros incompletos o con formato inválido.');

            return redirect()
                ->to($returnUrl)
                ->with('error', 'No se pudo completar la identificación con Telegram.');
        }

        $authDate = (int) $authDateRaw;
        if (abs(time() - $authDate) > self::TELEGRAM_AUTH_MAX_AGE) {
            Log::warning('Fallo en autenticación social con Telegram: firma caducada.', [
                'auth_date' => $authDate,
            ]);

            return redirect()
                ->to($returnUrl)
                ->with('error', 'La verificación de Telegram ha caducado. Inténtalo de nuevo.');
        }

        $signedData = [];
        foreach (self::TELEGRAM_SIGNED_FIELDS as $field) {
            $value = $request->query($field);
            if ($value !== null && $value !== '') {
                $signedData[$field] = (string) $value;
            }
        }
        ksort($signedData);

        $dataCheckParts = [];
        foreach ($signedData as $key => $value) {
            $dataCheckParts[] = $key.'='.$value;
        }
        $dataCheckString = implode("\n", $dataCheckParts);

        $secretKey = hash('sha256', $botToken, true);
        $expectedHash = hash_hmac('sha256', $dataCheckString, $secretKey);

        if (! hash_equals($expectedHash, $receivedHash)) {
            Log::warning('Fallo en autenticación social con Telegram: firma HMAC inválida.');

            return redirect()
                ->to($returnUrl)
                ->with('error', 'No se pudo verificar la firma de Telegram.');
        }

        $fullName = trim(($signedData['first_name'] ?? '').' '.($signedData['last_name'] ?? ''));
        $username = isset($signedData['username']) ? '@'.ltrim($signedData['username'], '@') : '';
        $displayName = $fullName !== '' ? $fullName : ($username !== '' ? $username : 'Vecino de Chipiona');

        $rawAvatar = $signedData['photo_url'] ?? null;
        $safeAvatar = is_string($rawAvatar) && str_starts_with($rawAvatar, 'https://')
            ? Str::limit($rawAvatar, 512, '')
            : null;

        $request->session()->put('public_social_identity', [
            'provider' => 'telegram',
            'id' => Str::limit($telegramId, 191, ''),
            'name' => Str::limit($displayName, 150, ''),
            'email' => null,
            'avatar' => $safeAvatar,
        ]);

        return redirect()->to($returnUrl);
    }

    /**
     * Valida que una URL de retorno pertenezca al mismo dominio para prevenir Open Redirect.
     */
    private function sanitizeReturnUrl(Request $request, string $url): string
    {
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        $urlHost = parse_url($url, PHP_URL_HOST);
        $urlScheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (
            $url === ''
            || str_starts_with($url, '//')
            || ($urlScheme !== '' && ! in_array($urlScheme, ['http', 'https'], true))
            || (! empty($urlHost) && $urlHost !== $appHost && $urlHost !== $request->getHost())
        ) {
            return route('home');
        }

        return $url;
    }

    /**
     * Elimina la identidad social ligera de la sesión actual.
     */
    public function disconnect(Request $request): RedirectResponse
    {
        $request->session()->forget('public_social_identity');

        $previousUrl = url()->previous(route('home'));
        $appHost = parse_url(config('app.url'), PHP_URL_HOST);
        $prevHost = parse_url($previousUrl, PHP_URL_HOST);
        $prevScheme = strtolower((string) parse_url($previousUrl, PHP_URL_SCHEME));

        if (
            str_starts_with($previousUrl, '//')
            || ($prevScheme !== '' && ! in_array($prevScheme, ['http', 'https'], true))
            || (! empty($prevHost) && $prevHost !== $appHost && $prevHost !== $request->getHost())
        ) {
            $previousUrl = route('home');
        }

        return redirect()->to($previousUrl);
    }

    /**
     * Obtiene y valida la URL de retorno almacenada para prevenir Open Redirect.
     */
    private function safeIntendedUrl(Request $request): string
    {
        $url = (string) $request->session()->pull('social_intended_url', route('home'));
        $appHost = parse_url(config('app.url'), PHP_URL_HOST);
        $urlHost = parse_url($url, PHP_URL_HOST);
        $urlScheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (
            str_starts_with($url, '//')
            || ($urlScheme !== '' && ! in_array($urlScheme, ['http', 'https'], true))
            || (! empty($urlHost) && $urlHost !== $appHost && $urlHost !== $request->getHost())
        ) {
            return route('home');
        }

        return $url;
    }
}
