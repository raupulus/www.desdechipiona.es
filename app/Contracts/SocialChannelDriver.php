<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\SocialChannel;
use App\Services\SocialPublishing\SocialMessage;
use App\Services\SocialPublishing\SocialPublishResult;

/**
 * Contrato para los drivers de publicación por red social (Telegram, Bluesky, Mastodon, etc.).
 */
interface SocialChannelDriver
{
    /**
     * Canal que gestiona este driver.
     */
    public function channel(): SocialChannel;

    /**
     * Determina si el canal está habilitado y tiene credenciales mínimas configuradas.
     */
    public function isConfigured(): bool;

    /**
     * Envía el mensaje normalizado al canal externo y devuelve el resultado estructurado.
     */
    public function publish(SocialMessage $message): SocialPublishResult;

    /**
     * Devuelve el texto/previsualización formateado específicamente para este canal.
     */
    public function formatPreview(SocialMessage $message): string;
}
