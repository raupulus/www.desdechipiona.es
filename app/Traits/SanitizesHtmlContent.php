<?php

namespace App\Traits;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;

/**
 * Trait para sanear en servidor el contenido HTML enriquecido (RichEditor) y Markdown
 * antes de persistirlo en columnas JSONB traducibles o renderizarlo en vistas Blade.
 *
 * Utiliza el parser HTML5 nativo de PHP 8.5 (`Dom\HTMLDocument`) con lista blanca
 * estricta de etiquetas y atributos seguros (sin `on*`, sin `style` y con validación
 * estricta de esquemas en `href`/`src`/`cite`).
 */
trait SanitizesHtmlContent
{
    /**
     * Etiquetas HTML permitidas en contenido editorial.
     *
     * @var array<int, string>
     */
    private const ALLOWED_HTML_TAGS = [
        'p', 'br', 'hr', 'div', 'span', 'section', 'article', 'aside',
        'blockquote', 'pre', 'code', 'figure', 'figcaption', 'address',
        'details', 'summary',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'b', 'em', 'i', 'u', 's', 'del', 'ins', 'sub', 'sup',
        'mark', 'small', 'abbr', 'cite', 'q', 'kbd', 'samp', 'var', 'time',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'a', 'img',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup', 'col',
    ];

    /**
     * Etiquetas peligrosas o ejecutables que se eliminan junto con todo su contenido interno.
     *
     * @var array<int, string>
     */
    private const DROP_WITH_CONTENT_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'applet', 'template',
        'noscript', 'svg', 'math', 'textarea', 'select', 'option', 'optgroup',
        'button', 'input', 'form', 'fieldset', 'legend', 'label', 'datalist',
        'output', 'meter', 'progress', 'head', 'title', 'meta', 'link', 'base',
        'audio', 'video', 'track', 'canvas', 'map', 'area', 'portal', 'xmp',
        'plaintext', 'noembed', 'noframes', 'frameset', 'frame', 'dialog', 'slot',
    ];

    /**
     * Atributos globales seguros permitidos en cualquier etiqueta de la lista blanca.
     *
     * @var array<int, string>
     */
    private const GLOBAL_ALLOWED_ATTRIBUTES = [
        'class', 'id', 'title', 'lang', 'dir',
        'role', 'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden',
    ];

    /**
     * Atributos adicionales permitidos por etiqueta específica.
     *
     * @var array<string, array<int, string>>
     */
    private const TAG_ALLOWED_ATTRIBUTES = [
        'a' => ['href', 'target', 'rel'],
        'img' => ['src', 'alt', 'width', 'height', 'loading', 'decoding'],
        'th' => ['colspan', 'rowspan', 'scope', 'align'],
        'td' => ['colspan', 'rowspan', 'scope', 'align'],
        'col' => ['span'],
        'colgroup' => ['span'],
        'ol' => ['start', 'type', 'reversed'],
        'blockquote' => ['cite'],
        'q' => ['cite'],
        'del' => ['cite', 'datetime'],
        'ins' => ['cite', 'datetime'],
        'time' => ['datetime'],
        'details' => ['open'],
    ];

    /**
     * Tokens permitidos en el atributo `rel` de enlaces `<a>`.
     *
     * @var array<int, string>
     */
    private const ALLOWED_REL_TOKENS = [
        'noopener', 'noreferrer', 'nofollow', 'ugc', 'sponsored', 'external',
    ];

    /**
     * Registra el evento saving para limpiar etiquetas y atributos peligrosos (XSS).
     */
    public static function bootSanitizesHtmlContent(): void
    {
        static::saving(function ($model): void {
            if (is_array($model->source_references ?? null)) {
                $refs = $model->source_references;
                foreach ($refs as $idx => $ref) {
                    if (is_array($ref) && isset($ref['url']) && is_string($ref['url'])) {
                        $refs[$idx]['url'] = static::sanitizeUrlString($ref['url']);
                    }
                }
                $model->source_references = $refs;
            }

            if (! method_exists($model, 'getTranslations')) {
                return;
            }

            foreach (['content'] as $field) {
                $translations = $model->getTranslations($field);
                if (empty($translations)) {
                    continue;
                }

                $sanitized = [];
                foreach ($translations as $locale => $html) {
                    $sanitized[$locale] = static::sanitizeContentValue($html);
                }

                if (method_exists($model, 'replaceTranslations')) {
                    $model->replaceTranslations($field, $sanitized);
                } else {
                    $model->setTranslations($field, $sanitized);
                }
            }
        });
    }

    /**
     * Sanea recursivamente un valor traducible (string o array de bloques).
     */
    protected static function sanitizeContentValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return static::sanitizeHtmlString($value);
        }

        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                if ($k === 'button_url' && is_string($v)) {
                    $result[$k] = static::sanitizeUrlString($v);
                } else {
                    $result[$k] = static::sanitizeContentValue($v);
                }
            }

            return $result;
        }

        return $value;
    }

    /**
     * Sanea una cadena HTML mediante el parser HTML5 nativo (`Dom\HTMLDocument`) con lista
     * blanca estricta de etiquetas seguras y atributos permitidos (sin `on*`, sin `style`
     * y validando `href`/`src`/`cite` sin doble codificación de `&`).
     */
    public static function sanitizeHtmlString(string $html): string
    {
        $html = str_replace("\0", '', $html);

        if ($html === '' || preg_match('/<[a-z\/!?]/i', $html) !== 1) {
            return $html;
        }

        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>';
        $document = HTMLDocument::createFromString($wrapped, LIBXML_NOERROR);

        $body = $document->body;
        if ($body === null) {
            return '';
        }

        static::sanitizeDomChildren($body);

        return $body->innerHTML;
    }

    /**
     * Valida y limpia una URL permitiendo exclusivamente esquemas y prefijos seguros:
     * `http://`, `https://`, `mailto:` (si aplica), rutas absolutas `/` (excluyendo `//`)
     * y fragmentos `#` (si aplica). Devuelve `#` para cualquier esquema ejecutable o no permitido.
     */
    public static function sanitizeUrlString(
        string $url,
        bool $allowMailto = true,
        bool $allowFragment = true,
    ): string {
        $decoded = $url;
        for ($i = 0; $i < 3; $i++) {
            $next = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }

        // Eliminar caracteres de control ASCII (NUL, tabs, saltos de línea, etc.)
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $decoded) ?? '';
        $trimmed = trim($cleaned);

        if ($trimmed === '') {
            return '#';
        }

        // Comprobar versión sin espacios para detectar esquemas ofuscados (p. ej. "java script:")
        $compact = preg_replace('/\s+/', '', $trimmed) ?? '';

        if ($compact === '#' || ($allowFragment && str_starts_with($trimmed, '#'))) {
            return $trimmed;
        }

        if (
            str_starts_with($trimmed, '/')
            && ! str_starts_with($compact, '//')
            && ! str_starts_with($compact, '/\\')
        ) {
            return $trimmed;
        }

        if (preg_match('/^https?:\/\//i', $compact) === 1 && preg_match('/^https?:\/\//i', $trimmed) === 1) {
            return $trimmed;
        }

        if ($allowMailto && preg_match('/^mailto:/i', $compact) === 1 && preg_match('/^mailto:/i', $trimmed) === 1) {
            return $trimmed;
        }

        return '#';
    }

    /**
     * Recorre y sanea recursivamente todos los nodos hijos de un nodo DOM.
     */
    private static function sanitizeDomChildren(Node $parent): void
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $parent->removeChild($child);

                continue;
            }

            if (! $child instanceof Element) {
                continue;
            }

            $tag = strtolower($child->localName);

            if (in_array($tag, self::DROP_WITH_CONTENT_TAGS, true)) {
                $parent->removeChild($child);

                continue;
            }

            static::sanitizeDomChildren($child);

            if (! in_array($tag, self::ALLOWED_HTML_TAGS, true)) {
                while ($child->firstChild !== null) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);

                continue;
            }

            static::sanitizeElementAttributes($child, $tag);
        }
    }

    /**
     * Filtra los atributos de un elemento permitido aplicando lista blanca por etiqueta
     * y validación estricta de URLs, `target`, `rel` y valores numéricos.
     */
    private static function sanitizeElementAttributes(Element $element, string $tag): void
    {
        $allowedForTag = array_merge(
            self::GLOBAL_ALLOWED_ATTRIBUTES,
            self::TAG_ALLOWED_ATTRIBUTES[$tag] ?? [],
        );

        $attributes = [];
        foreach ($element->attributes as $attr) {
            $attributes[] = [$attr->name, $attr->value];
        }

        $needsNoopener = false;

        foreach ($attributes as [$rawName, $rawValue]) {
            $attrName = strtolower($rawName);

            if (
                str_starts_with($attrName, 'on')
                || $attrName === 'style'
                || ! in_array($attrName, $allowedForTag, true)
            ) {
                $element->removeAttribute($rawName);

                continue;
            }

            if ($attrName === 'href') {
                $safeHref = static::sanitizeUrlString($rawValue, allowMailto: true, allowFragment: true);
                $element->setAttribute('href', $safeHref);

                continue;
            }

            if ($attrName === 'src' || $attrName === 'cite') {
                $safeUrl = static::sanitizeUrlString($rawValue, allowMailto: false, allowFragment: false);
                if ($safeUrl === '#') {
                    $element->removeAttribute($rawName);
                } else {
                    $element->setAttribute($attrName, $safeUrl);
                }

                continue;
            }

            if ($tag === 'a' && $attrName === 'target') {
                $target = strtolower(trim($rawValue));
                if (! in_array($target, ['_blank', '_self'], true)) {
                    $element->removeAttribute($rawName);
                } else {
                    $element->setAttribute('target', $target);
                    if ($target === '_blank') {
                        $needsNoopener = true;
                    }
                }

                continue;
            }

            if ($tag === 'a' && $attrName === 'rel') {
                $tokens = array_values(array_unique(array_filter(
                    preg_split('/\s+/', strtolower(trim($rawValue))) ?: [],
                    static fn (string $token): bool => in_array($token, self::ALLOWED_REL_TOKENS, true),
                )));

                if ($tokens === []) {
                    $element->removeAttribute($rawName);
                } else {
                    $element->setAttribute('rel', implode(' ', $tokens));
                }

                continue;
            }

            if (in_array($attrName, ['width', 'height', 'colspan', 'rowspan', 'span', 'start'], true)) {
                $digits = trim($rawValue);
                if ($digits === '' || ! ctype_digit($digits)) {
                    $element->removeAttribute($rawName);
                } else {
                    $element->setAttribute($attrName, $digits);
                }

                continue;
            }

            if ($tag === 'img' && $attrName === 'loading') {
                $loading = strtolower(trim($rawValue));
                if (! in_array($loading, ['lazy', 'eager'], true)) {
                    $element->removeAttribute($rawName);
                } else {
                    $element->setAttribute('loading', $loading);
                }

                continue;
            }

            if ($tag === 'img' && $attrName === 'decoding') {
                $decoding = strtolower(trim($rawValue));
                if (! in_array($decoding, ['async', 'sync', 'auto'], true)) {
                    $element->removeAttribute($rawName);
                } else {
                    $element->setAttribute('decoding', $decoding);
                }

                continue;
            }
        }

        if ($tag === 'a' && $needsNoopener) {
            $existingRel = preg_split('/\s+/', strtolower(trim((string) $element->getAttribute('rel')))) ?: [];
            $mergedRel = array_values(array_unique(array_filter(
                array_merge($existingRel, ['noopener', 'noreferrer']),
                static fn (string $token): bool => in_array($token, self::ALLOWED_REL_TOKENS, true),
            )));
            $element->setAttribute('rel', implode(' ', $mergedRel));
        }
    }
}
