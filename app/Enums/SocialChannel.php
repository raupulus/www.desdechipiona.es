<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Enum de canales de difusión automática en redes sociales.
 * Diseñado para incorporar nuevos drivers (Bluesky, Mastodon, etc.) sin alterar el motor central.
 */
enum SocialChannel: string implements HasColor, HasLabel
{
    case Telegram = 'telegram';

    /**
     * Etiqueta traducida del canal para la interfaz administrativa.
     */
    public function label(): string
    {
        return match ($this) {
            self::Telegram => __('filament.social_channel_telegram'),
        };
    }

    public function getLabel(): ?string
    {
        return $this->label();
    }

    /**
     * Color del badge en Filament.
     */
    public function color(): string
    {
        return match ($this) {
            self::Telegram => 'info',
        };
    }

    public function getColor(): string|array|null
    {
        return $this->color();
    }
}
