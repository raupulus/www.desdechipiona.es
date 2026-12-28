<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\SocialPublishing\SocialMessage;
use Carbon\Carbon;

/**
 * Contrato que implementa todo modelo editorial susceptible de difundirse en redes sociales
 * (News, Page, Proverb, Post) de forma centralizada y agnóstica del canal.
 */
interface SocialPublishable
{
    /**
     * Indica si el registro está actualmente publicado/aprobado, activo y con fecha vigente (<= now()).
     */
    public function isPublishedNow(): bool;

    /**
     * Indica si el registro está en estado publicable (aunque su fecha `published_at` sea futura)
     * y tiene habilitada la difusión automática (`auto_share = true`) con ruta pública disponible.
     */
    public function isEligibleForSocialEnqueue(): bool;

    /**
     * Fecha/hora a partir de la cual el contenido puede enviarse a redes (null = inmediatamente).
     */
    public function socialScheduledFor(): ?Carbon;

    /**
     * Construye el objeto de mensaje normalizado (título, extracto, URL, imagen, etiquetas).
     */
    public function toSocialMessage(): SocialMessage;
}
