<?php

declare(strict_types=1);

namespace App\Services\SocialPublishing;

use App\Contracts\SocialChannelDriver;
use App\Enums\SocialChannel;
use App\Services\SocialPublishing\Drivers\TelegramChannelDriver;
use Carbon\Carbon;

/**
 * Registro central de drivers de redes sociales y configuración dinámica (Ajustes + .env).
 * Para añadir futuras redes (Bluesky, Mastodon, etc.), basta registrar su driver aquí.
 */
class SocialPublisherRegistry
{
    /** @var array<string, SocialChannelDriver> */
    private array $drivers = [];

    public function __construct(TelegramChannelDriver $telegramDriver)
    {
        $this->register($telegramDriver);
    }

    /**
     * Registra un driver de publicación para un canal concreto.
     */
    public function register(SocialChannelDriver $driver): void
    {
        $this->drivers[$driver->channel()->value] = $driver;
    }

    /**
     * Obtiene el driver correspondiente a un canal.
     */
    public function driver(SocialChannel $channel): ?SocialChannelDriver
    {
        return $this->drivers[$channel->value] ?? null;
    }

    /**
     * Devuelve todos los drivers registrados.
     *
     * @return array<int, SocialChannelDriver>
     */
    public function allDrivers(): array
    {
        return array_values($this->drivers);
    }

    /**
     * Devuelve los canales habilitados para auto-encolado.
     *
     * @return array<int, SocialChannel>
     */
    public function enabledChannels(): array
    {
        if (! $this->isGloballyEnabled()) {
            return [];
        }

        $channels = [];
        foreach ($this->drivers as $driver) {
            if ($this->isChannelEnabled($driver->channel())) {
                $channels[] = $driver->channel();
            }
        }

        return $channels;
    }

    /**
     * Comprueba si el sistema global de difusión automática está encendido.
     */
    public function isGloballyEnabled(): bool
    {
        $settingValue = setting('social_auto_publish_enabled');
        if ($settingValue !== null && $settingValue !== '') {
            return filter_var($settingValue, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) config('services.social_publishing.enabled', false);
    }

    /**
     * Comprueba si un canal concreto está habilitado en configuración.
     */
    public function isChannelEnabled(SocialChannel $channel): bool
    {
        $settingKey = 'social_'.$channel->value.'_enabled';
        $settingValue = setting($settingKey);
        if ($settingValue !== null && $settingValue !== '') {
            return filter_var($settingValue, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) config("services.social_publishing.channels.{$channel->value}", true);
    }

    /**
     * Intervalo mínimo en minutos entre dos envíos consecutivos en un mismo canal (goteo anti-spam).
     */
    public function intervalMinutes(): int
    {
        $raw = setting('social_interval_minutes');
        $value = ($raw !== null && $raw !== '')
            ? (int) $raw
            : (int) config('services.social_publishing.interval_minutes', 10);

        return max(0, min(1440, $value));
    }

    /**
     * Hora de inicio permitida para el envío automático (`HH:MM` en zona horaria de la aplicación).
     */
    public function windowStart(): string
    {
        $raw = trim((string) setting('social_window_start', ''));
        $candidate = $raw !== '' ? $raw : (string) config('services.social_publishing.window_start', '08:00');

        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $candidate) ? $candidate : '08:00';
    }

    /**
     * Hora de fin permitida para el envío automático (`HH:MM` en zona horaria de la aplicación).
     */
    public function windowEnd(): string
    {
        $raw = trim((string) setting('social_window_end', ''));
        $candidate = $raw !== '' ? $raw : (string) config('services.social_publishing.window_end', '22:00');

        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $candidate) ? $candidate : '22:00';
    }

    /**
     * Número máximo de reintentos automáticos ante fallos temporales de red.
     */
    public function maxAttempts(): int
    {
        $raw = setting('social_max_attempts');
        $value = ($raw !== null && $raw !== '')
            ? (int) $raw
            : (int) config('services.social_publishing.max_attempts', 3);

        return max(1, min(10, $value));
    }

    /**
     * Verifica si el instante dado cae dentro de la franja horaria activa (por defecto 08:00–22:00 Europe/Madrid).
     */
    public function isWithinPublishingWindow(?Carbon $now = null): bool
    {
        $timezone = (string) config('app.timezone', 'Europe/Madrid');
        $current = ($now ? $now->copy() : now())->timezone($timezone);

        $currentMinutes = ($current->hour * 60) + $current->minute;
        $startMinutes = $this->parseMinutes($this->windowStart());
        $endMinutes = $this->parseMinutes($this->windowEnd());

        if ($startMinutes <= $endMinutes) {
            return $currentMinutes >= $startMinutes && $currentMinutes <= $endMinutes;
        }

        // Soporte por si alguna vez se configura una ventana que cruce medianoche
        return $currentMinutes >= $startMinutes || $currentMinutes <= $endMinutes;
    }

    private function parseMinutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return ($h * 60) + $m;
    }
}
