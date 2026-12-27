<?php

declare(strict_types=1);

namespace App\Services\ContentIngestion;

use App\Models\Page;

/**
 * Saneador centralizado para cuerpos Markdown/HTML y textos recibidos por la API de ingesta.
 *
 * Aplica cuatro defensas en cadena:
 * 1. Protección temporal de bloques cercados y spans de código Markdown para no corromperlos.
 * 2. Limpieza editorial de Desde Chipiona (`Page::sanitizeContentBody`): elimina códigos
 *    internos `[F-XXXX]`, secciones de borrador (`## Cuestiones abiertas`) y checkboxes `- [ ]`.
 * 3. Neutralización de esquemas peligrosos (`javascript:`, `vbscript:`, `data:`, etc.) en enlaces,
 *    imágenes, paréntesis anidados, autolinks `<javascript:...>` y definiciones `[id]: javascript:...`.
 * 4. Saneamiento HTML5 por lista blanca DOM (`Page::sanitizeHtmlString`).
 */
class ContentSanitizer
{
    /**
     * Sanea un cuerpo de texto Markdown/HTML antes de persistirlo en base de datos.
     */
    public function sanitizeBody(string $content, bool $applyEditorialCleanup = true): string
    {
        $clean = $content;

        // Retirar códigos de archivo [F-XXXX] envueltos en backticks antes de proteger spans de código
        if ($applyEditorialCleanup) {
            $clean = (string) preg_replace('/`\[F-\d{3,4}[^\]]*\]`/iu', '', $clean);
        }

        // 1. Proteger bloques cercados (``` / ~~~) y spans de código (`...`) para no corromper código
        [$clean, $placeholders] = $this->protectCodeSegments($clean);

        // 2. Limpieza editorial (secciones internas, códigos [F-XXXX], checkboxes)
        $clean = $applyEditorialCleanup ? Page::sanitizeContentBody($clean) : trim($clean);

        // 3. Neutralizar definiciones de enlaces por referencia `[id]: javascript:...`
        $clean = $this->sanitizeMarkdownReferenceDefinitions($clean);

        // 4. Neutralizar enlaces e imágenes Markdown (con soporte de paréntesis anidados, <...> y tabs/espacios)
        $clean = $this->sanitizeMarkdownInlineLinks($clean);

        // 5. Neutralizar autolinks peligrosos `<javascript:...>` y preservar autolinks seguros `<https://...>`
        $clean = $this->sanitizeMarkdownAutolinks($clean);

        // 6. Restaurar antes del saneamiento HTML5 cualquier segmento con etiquetas `<...>`
        //    o todos si el documento contiene bloques HTML (evitando contrabando XSS en backticks)
        $hasHtmlBlocks = preg_match('/<(p|div|section|article|h2|h3|ul|ol|table)\b/i', $clean) === 1;
        $restoreBeforeHtml = [];
        $restoreAfterHtml = [];

        foreach ($placeholders as $token => $originalSegment) {
            if ($hasHtmlBlocks || preg_match('/<[a-z\/!?]/i', $originalSegment) === 1) {
                $restoreBeforeHtml[$token] = $originalSegment;
            } else {
                $restoreAfterHtml[$token] = $originalSegment;
            }
        }

        if ($restoreBeforeHtml !== []) {
            $clean = strtr($clean, $restoreBeforeHtml);
        }

        // 7. Saneamiento HTML5 por lista blanca DOM (etiquetas, atributos, sin on* ni style)
        $clean = Page::sanitizeHtmlString($clean);

        // 8. Restaurar bloques y spans de código puros (sin `<tag>`) protegidos
        if ($restoreAfterHtml !== []) {
            $clean = strtr($clean, $restoreAfterHtml);
        }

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
                $safeUrl = Page::sanitizeUrlString($ref['url'], allowMailto: false, allowFragment: false);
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

    /**
     * Sustituye bloques cercados y spans de código Markdown por marcadores temporales con nonce.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function protectCodeSegments(string $text): array
    {
        $nonce = bin2hex(random_bytes(8));
        $placeholders = [];
        $counter = 0;

        // 1. Bloques cercados correctamente cerrados con ``` o ~~~ (incluye bloques vacíos)
        $text = (string) preg_replace_callback(
            '/(?ms)^[ ]{0,3}(?:(`{3,})[^`\r\n]*\R(?:.*?\R)?[ ]{0,3}\1`*|(~{3,})[^\r\n]*\R(?:.*?\R)?[ ]{0,3}\2~*)[ \t]*(?=\R|\Z)/u',
            static function (array $matches) use ($nonce, &$placeholders, &$counter): string {
                $token = 'CHIPIONACODEBLOCK'.$nonce.'X'.($counter++).'END';
                $placeholders[$token] = $matches[0];

                return $token;
            },
            $text
        );

        // 2. Spans de código inline (`...` o ``...``)
        $text = (string) preg_replace_callback(
            '/(`+)(?!`)(.+?)(?<!`)\1(?!`)/su',
            static function (array $matches) use ($nonce, &$placeholders, &$counter): string {
                $token = 'CHIPIONACODESPAN'.$nonce.'X'.($counter++).'END';
                $placeholders[$token] = $matches[0];

                return $token;
            },
            $text
        );

        return [$text, $placeholders];
    }

    /**
     * Neutraliza definiciones de referencia Markdown (`[id]: javascript:...`, `[id]: <javascript:...>`).
     */
    private function sanitizeMarkdownReferenceDefinitions(string $text): string
    {
        return (string) preg_replace_callback(
            '/(?m)^([ ]{0,3}\[(?:[^\[\]\\\]|\\\.)+\]:[ \t]*(?:\r?\n[ \t]*)?)(.+)$/u',
            static function (array $matches): string {
                $prefix = $matches[1];
                $rawRest = trim($matches[2]);

                if ($rawRest === '') {
                    return $matches[0];
                }

                // Caso destino delimitado por ángulos: [id]: <url> "título"
                if (str_starts_with($rawRest, '<')) {
                    $closePos = strpos($rawRest, '>');
                    if ($closePos !== false) {
                        $dest = substr($rawRest, 1, $closePos - 1);
                        $titlePart = substr($rawRest, $closePos + 1);
                        $safe = Page::sanitizeUrlString($dest);

                        return $prefix.$safe.$titlePart;
                    }
                }

                // Separar posible título entre comillas al final
                $dest = $rawRest;
                $titlePart = '';
                if (preg_match('/^(.*?)([ \t]+(?:"[^"]*"|\'[^\']*\'|\([^)]*\)))\s*$/u', $rawRest, $parts) === 1) {
                    $dest = trim($parts[1]);
                    $titlePart = $parts[2];
                }

                $safe = Page::sanitizeUrlString($dest);

                return $prefix.$safe.$titlePart;
            },
            $text
        );
    }

    /**
     * Escanea y neutraliza enlaces e imágenes Markdown inline (`[label](dest)` / `![alt](dest)`),
     * soportando corchetes anidados (p. ej. `[![img](url)](dest)`), paréntesis anidados,
     * destinos `<...>` y esquemas con tabs o espacios.
     */
    private function sanitizeMarkdownInlineLinks(string $text): string
    {
        $length = strlen($text);
        $offset = 0;
        $result = '';

        while (($closeBracketPos = strpos($text, '](', $offset)) !== false) {
            if ($this->isEscapedAt($text, $closeBracketPos)) {
                $result .= substr($text, $offset, ($closeBracketPos + 2) - $offset);
                $offset = $closeBracketPos + 2;

                continue;
            }

            $openBracketPos = $this->findMatchingOpenBracket($text, $closeBracketPos);
            if ($openBracketPos === null) {
                $result .= substr($text, $offset, ($closeBracketPos + 2) - $offset);
                $offset = $closeBracketPos + 2;

                continue;
            }

            $parenOpenPos = $closeBracketPos + 1;
            $isImage = $openBracketPos > 0
                && $text[$openBracketPos - 1] === '!'
                && ! $this->isEscapedAt($text, $openBracketPos - 1);

            $result .= substr($text, $offset, ($parenOpenPos + 1) - $offset);

            $cursor = $parenOpenPos + 1;
            while ($cursor < $length && ($text[$cursor] === ' ' || $text[$cursor] === "\t" || $text[$cursor] === "\r" || $text[$cursor] === "\n")) {
                $cursor++;
            }

            $destination = '';
            $titleSuffix = '';
            $closingPos = null;

            if ($cursor < $length && $text[$cursor] === '<') {
                // Destino entre ángulos: (<...>)
                $destStart = $cursor + 1;
                $cursor++;
                while ($cursor < $length) {
                    if ($text[$cursor] === '\\' && ($cursor + 1) < $length) {
                        $cursor += 2;

                        continue;
                    }
                    if ($text[$cursor] === '>') {
                        break;
                    }
                    $cursor++;
                }

                if ($cursor < $length && $text[$cursor] === '>') {
                    $destination = substr($text, $destStart, $cursor - $destStart);
                    $afterAngle = $cursor + 1;
                    $titleCursor = $afterAngle;
                    $inQuote = null;
                    while ($titleCursor < $length) {
                        $ch = $text[$titleCursor];
                        if ($ch === '\\' && ($titleCursor + 1) < $length) {
                            $titleCursor += 2;

                            continue;
                        }
                        if ($inQuote !== null) {
                            if ($ch === $inQuote) {
                                $inQuote = null;
                            }
                        } elseif ($ch === '"' || $ch === "'") {
                            $inQuote = $ch;
                        } elseif ($ch === ')') {
                            $closingPos = $titleCursor;
                            $titleSuffix = substr($text, $afterAngle, $titleCursor - $afterAngle);
                            break;
                        }
                        $titleCursor++;
                    }
                }
            } else {
                // Destino sin ángulos: soporta paréntesis balanceados (ej. javascript:alert(1) o Wikipedia_(Cadiz))
                $rawStart = $cursor;
                $depth = 0;
                $inQuote = null;

                while ($cursor < $length) {
                    $ch = $text[$cursor];
                    if ($ch === '\\' && ($cursor + 1) < $length) {
                        $cursor += 2;

                        continue;
                    }
                    if ($inQuote !== null) {
                        if ($ch === $inQuote) {
                            $inQuote = null;
                        }
                    } elseif ($ch === '"' || $ch === "'") {
                        $inQuote = $ch;
                    } elseif ($ch === '(') {
                        $depth++;
                    } elseif ($ch === ')') {
                        if ($depth === 0) {
                            $closingPos = $cursor;
                            break;
                        }
                        $depth--;
                    }
                    $cursor++;
                }

                if ($closingPos !== null) {
                    $inner = trim(substr($text, $rawStart, $closingPos - $rawStart));
                    if (preg_match('/^(.*?)([ \t]+(?:"[^"]*"|\'[^\']*\'))\s*$/su', $inner, $parts) === 1) {
                        $destination = trim($parts[1]);
                        $titleSuffix = $parts[2];
                    } else {
                        $destination = $inner;
                    }
                }
            }

            if ($closingPos === null) {
                // Paréntesis no cerrado: continuar tras `(`
                $offset = $parenOpenPos + 1;

                continue;
            }

            $safeUrl = Page::sanitizeUrlString(
                url: $destination,
                allowMailto: ! $isImage,
                allowFragment: ! $isImage,
            );

            $result .= $safeUrl.$titleSuffix.')';
            $offset = $closingPos + 1;
        }

        return $result.substr($text, $offset);
    }

    /**
     * Comprueba si el carácter en `$pos` está precedido por un número impar de barras invertidas.
     */
    private function isEscapedAt(string $text, int $pos): bool
    {
        $backslashes = 0;
        $i = $pos - 1;
        while ($i >= 0 && $text[$i] === '\\') {
            $backslashes++;
            $i--;
        }

        return ($backslashes % 2) === 1;
    }

    /**
     * Localiza el corchete de apertura `[` balanceado correspondiente al `]` en `$closeBracketPos`.
     */
    private function findMatchingOpenBracket(string $text, int $closeBracketPos): ?int
    {
        $depth = 0;
        for ($i = $closeBracketPos - 1; $i >= 0; $i--) {
            $ch = $text[$i];
            if ($ch === ']' && ! $this->isEscapedAt($text, $i)) {
                $depth++;
            } elseif ($ch === '[' && ! $this->isEscapedAt($text, $i)) {
                if ($depth === 0) {
                    return $i;
                }
                $depth--;
            }
        }

        return null;
    }

    /**
     * Neutraliza autolinks Markdown peligrosos (`<javascript:...>`, `<data:...>`, `<vbscript:...>`)
     * y convierte autolinks seguros (`<https://...>`, `<mailto:...>`) a sintaxis Markdown `[url](url)`
     * para evitar que el parser HTML5 los interprete como etiquetas desconocidas.
     */
    private function sanitizeMarkdownAutolinks(string $text): string
    {
        return (string) preg_replace_callback(
            '/<([^<>\r\n]+)>/u',
            static function (array $matches): string {
                $inner = $matches[1];
                $decoded = html_entity_decode($inner, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $compact = preg_replace('/[\x00-\x20\x7F]+/', '', $decoded) ?? '';

                // Si parece un esquema URL (p. ej. javascript:, data:, vbscript:, https://, mailto:)
                if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $compact) !== 1) {
                    return $matches[0];
                }

                // Evitar confundir una etiqueta HTML real con atributos (`<a href="https://...">`)
                if (preg_match('/^[a-z][a-z0-9-]*\s+/i', ltrim($inner)) === 1) {
                    return $matches[0];
                }

                $safe = Page::sanitizeUrlString($inner);
                if ($safe === '#') {
                    return '';
                }

                return '['.$safe.']('.$safe.')';
            },
            $text
        );
    }
}
