<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Utilidad para validar y normalizar URLs de YouTube en la API de ingesta.
 */
final class YouTubeUrl
{
    /** @var string Expresión regular de validación para formatos habituales de YouTube */
    public const VALIDATION_REGEX = '/^https?:\/\/(?:www\.|m\.)?(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/)|youtu\.be\/)[A-Za-z0-9_-]{11}(?:[?&].*)?$/i';

    /**
     * Extrae el identificador de 11 caracteres de un vídeo de YouTube.
     */
    public static function extractId(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        if (preg_match('/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/i', trim($url), $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Normaliza cualquier URL válida de YouTube a su formato canónico `watch?v={id}`.
     */
    public static function normalize(?string $url): ?string
    {
        $id = self::extractId($url);

        return $id !== null ? 'https://www.youtube.com/watch?v='.$id : null;
    }
}
