<?php

declare(strict_types=1);

namespace App\Services\SocialPublishing;

/**
 * Resultado estructurado del intento de publicación de un driver de red social.
 */
final readonly class SocialPublishResult
{
    /**
     * @param  bool  $success  Indica si el envío fue confirmado por la API externa
     * @param  string|null  $externalId  Identificador externo devuelto (ej. message_id)
     * @param  string|null  $externalUrl  URL pública al mensaje publicado si aplica
     * @param  string|null  $error  Descripción legible del error si falló
     * @param  array<string, mixed>  $meta  Metadatos adicionales devueltos por el canal
     */
    public function __construct(
        public bool $success,
        public ?string $externalId = null,
        public ?string $externalUrl = null,
        public ?string $error = null,
        public array $meta = [],
    ) {}

    /**
     * Crea un resultado exitoso.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function ok(?string $externalId = null, ?string $externalUrl = null, array $meta = []): self
    {
        return new self(
            success: true,
            externalId: $externalId,
            externalUrl: $externalUrl,
            meta: $meta,
        );
    }

    /**
     * Crea un resultado fallido.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function fail(string $error, array $meta = []): self
    {
        return new self(
            success: false,
            error: $error,
            meta: $meta,
        );
    }
}
