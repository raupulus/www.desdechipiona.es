<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion;

use App\Models\Page;

/**
 * Saneador centralizado para cuerpos Markdown/HTML y textos recibidos por la API de ingesta.
 *
 * Aplica tres defensas en cadena:
 * 1. Limpieza editorial de Desde Chipiona (`Page::sanitizeContentBody`): elimina códigos
 *    internos `[F-XXXX]`, secciones de borrador (`## Cuestiones abiertas`) y checkboxes `- [ ]`.
 * 2. Neutralización de esquemas peligrosos (`javascript:`, `vbscript:`, `data:`) en enlaces e
 *    imágenes Markdown nativos.
 * 3. Eliminación de etiquetas HTML ejecutables y eventos `on*` (`Page::sanitizeHtmlString`).
 */
class ContentSanitizer
{
    /**
     * Sanea un cuerpo de texto Markdown/HTML antes de persistirlo en base de datos.
     */
    public function sanitizeBody(string $content, bool $applyEditorialCleanup = true): string
    {
        $clean = $applyEditorialCleanup ? Page::sanitizeContentBody($content) : trim($content);

        // Neutralizar enlaces o imágenes Markdown con esquemas peligrosos (javascript:, vbscript:, data:)
        $clean = (string) preg_replace_callback(
            '/(!?\[[^\]]*\])\(\s*([^)\s]+)([^)]*)\)/u',
            static function (array $matches): string {
                $label = $matches[1];
                $url = $matches[2];
                $rest = $matches[3];
                $safeUrl = Page::sanitizeUrlString($url);

                return $label.'('.$safeUrl.$rest.')';
            },
            $clean
        );

        // Eliminar etiquetas ejecutables, atributos on* y protocolos peligrosos en HTML incrustado
        $clean = Page::sanitizeHtmlString($clean);

        return trim($clean);
    }

    /**
     * Limpia un texto plano editorial (título, extracto, nota de evidencia) eliminando etiquetas
     * HTML y códigos internos `[F-XXXX]`.
     */
    public function sanitizePlainEditorialText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $clean = strip_tags($text);
        $clean = (string) preg_replace('/`\[F-\d{3,4}[^\]]*\]`/iu', '', $clean);
        $clean = (string) preg_replace('/\[F-\d{3,4}(?:\s*[;,]\s*(?:F-\d{3,4}|p{1,2}\.\s*[\d\-–]+|[^\]]{1,40}))*\]/iu', '', $clean);
        $clean = (string) preg_replace('/\(\s*F-\d{3,4}(?:\s*[;,]\s*(?:F-\d{3,4}|p{1,2}\.\s*[\d\-–]+|[^\)]{1,40}))*\s*\)/iu', '', $clean);
        $clean = (string) preg_replace('/[ \t]+([.,;:\)])/u', '$1', $clean);
        $clean = (string) preg_replace('/[ \t]{2,}/u', ' ', $clean);

        $trimmed = trim($clean);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Normaliza y sanea las referencias documentales estructuradas (`source_references`).
     *
     * @param  array<int, mixed>|null  $references
     * @return array<int, array<string, mixed>>|null
     */
    public function sanitizeSourceReferences(?array $references): ?array
    {
        if ($references === null) {
            return null;
        }

        $normalized = [];

        foreach ($references as $ref) {
            if (is_string($ref)) {
                $title = trim(strip_tags($ref));
                if ($title !== '') {
                    $normalized[] = ['title' => $title];
                }

                continue;
            }

            if (! is_array($ref)) {
                continue;
            }

            $entry = [];
            if (isset($ref['id']) && is_string($ref['id']) && trim($ref['id']) !== '') {
                $entry['id'] = trim(strip_tags($ref['id']));
            }
            if (isset($ref['title']) && is_string($ref['title']) && trim($ref['title']) !== '') {
                $entry['title'] = trim(strip_tags($ref['title']));
            }
            if (isset($ref['author']) && is_string($ref['author']) && trim($ref['author']) !== '') {
                $entry['author'] = trim(strip_tags($ref['author']));
            }
            if (isset($ref['year']) && (is_int($ref['year']) || (is_string($ref['year']) && trim($ref['year']) !== ''))) {
                $entry['year'] = is_int($ref['year']) ? $ref['year'] : trim(strip_tags($ref['year']));
            }
            if (isset($ref['url']) && is_string($ref['url']) && trim($ref['url']) !== '') {
                $safeUrl = Page::sanitizeUrlString($ref['url']);
                if ($safeUrl !== '#' && preg_match('/^https?:\/\//i', $safeUrl) === 1) {
                    $entry['url'] = $safeUrl;
                }
            }

            if ($entry !== []) {
                $normalized[] = $entry;
            }
        }

        return $normalized;
    }
}
