<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Estados del ciclo de vida de una difusión programada o enviada a redes sociales.
 */
enum SocialPublicationStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Sent = 'sent';
    case Failed = 'failed';
    case Skipped = 'skipped';

    /**
     * Etiqueta traducida del estado.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => __('filament.social_status_pending'),
            self::Processing => __('filament.social_status_processing'),
            self::Sent => __('filament.social_status_sent'),
            self::Failed => __('filament.social_status_failed'),
            self::Skipped => __('filament.social_status_skipped'),
        };
    }

    public function getLabel(): ?string
    {
        return $this->label();
    }

    /**
     * Color semántico del badge en Filament.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Processing => 'info',
            self::Sent => 'success',
            self::Failed => 'danger',
            self::Skipped => 'gray',
        };
    }

    public function getColor(): string|array|null
    {
        return $this->color();
    }
}
