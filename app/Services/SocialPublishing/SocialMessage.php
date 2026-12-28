<?php

declare(strict_types=1);

namespace App\Services\SocialPublishing;

/**
 * DTO inmutable con el contenido normalizado listo para ser formateado por cualquier driver social.
 */
final readonly class SocialMessage
{
    /**
     * @param  string  $type  Tipo de contenido (news, page, proverb, post)
     * @param  string  $badge  Cabecera corta identificativa del tipo de publicación
     * @param  string  $title  Titular o texto principal del contenido
     * @param  string|null  $summary  Resumen o explicación complementaria
     * @param  string  $url  URL pública canónica en Desde Chipiona
     * @param  string  $ctaLabel  Etiqueta del botón/enlace de llamada a la acción
     * @param  string|null  $imagePath  Ruta relativa local en disco public o public/images/
     * @param  string|null  $imageUrl  URL pública absoluta de la imagen WebP
     * @param  array<int, string>  $hashtags  Lista de etiquetas oficiales sin duplicados
     * @param  string|null  $metaLine  Línea opcional de contexto (autoría, ubicación o época)
     */
    public function __construct(
        public string $type,
        public string $badge,
        public string $title,
        public ?string $summary,
        public string $url,
        public string $ctaLabel,
        public ?string $imagePath = null,
        public ?string $imageUrl = null,
        public array $hashtags = [],
        public ?string $metaLine = null,
    ) {}

    /**
     * Serializa el DTO para guardarlo como instantánea en `social_publications.payload`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'badge' => $this->badge,
            'title' => $this->title,
            'summary' => $this->summary,
            'url' => $this->url,
            'cta_label' => $this->ctaLabel,
            'image_path' => $this->imagePath,
            'image_url' => $this->imageUrl,
            'hashtags' => $this->hashtags,
            'meta_line' => $this->metaLine,
        ];
    }
}
