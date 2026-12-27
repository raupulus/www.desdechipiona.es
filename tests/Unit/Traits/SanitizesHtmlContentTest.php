<?php

namespace Tests\Unit\Traits;

use App\Enums\ContentStatus;
use App\Models\News;
use App\Models\Page;
use App\Services\ContentIngestion\ContentSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SanitizesHtmlContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_sanitizes_html_string_strips_entity_encoded_javascript_urls(): void
    {
        $dirty = '<p><a href="javascript&#58;alert(1)">Click 1</a> <a href="&#x6a;avascript:alert(2)">Click 2</a> <a href="java&#9;script:alert(3)">Click 3</a> <a href="https://desdechipiona.es">Safe</a></p>';

        $clean = Page::sanitizeHtmlString($dirty);

        $this->assertStringNotContainsString('alert(1)', $clean);
        $this->assertStringNotContainsString('alert(2)', $clean);
        $this->assertStringNotContainsString('alert(3)', $clean);
        $this->assertStringContainsString('href="#"', $clean);
        $this->assertStringContainsString('href="https://desdechipiona.es"', $clean);
    }

    public function test_sanitizes_html_string_blocks_stored_xss_bypasses_and_inline_styles(): void
    {
        $dirty = '<p>'
            .'<img src="x"onerror=alert(1)>'
            .'<img/onerror=alert(2) src=x>'
            .'<details/open/ontoggle=alert(3)>Detalle</details>'
            .'<textarea/autofocus/onfocus=alert(4)>x</textarea>'
            .'<a href="#"/onclick=alert(5) style="position:fixed;inset:0">Enlace</a>'
            .'<a href="https://desdechipiona.es/buscar?a=1&amp;b=2" target="_blank">Query</a>'
            .'<a href="//evil.example/phish">ProtocolRelative</a>'
            .'<a href="mailto:archivo@desdechipiona.es">Mail</a>'
            .'<img src="/storage/pages/faro.webp" alt="Faro" loading="lazy">'
            .'</p>';

        $clean = Page::sanitizeHtmlString($dirty);

        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('ontoggle', $clean);
        $this->assertStringNotContainsString('onfocus', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('<textarea', $clean);
        $this->assertStringNotContainsString('style=', $clean);
        $this->assertStringNotContainsString('evil.example', $clean);
        $this->assertStringNotContainsString('&amp;amp;', $clean);
        $this->assertStringContainsString('href="https://desdechipiona.es/buscar?a=1&amp;b=2"', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
        $this->assertStringContainsString('href="mailto:archivo@desdechipiona.es"', $clean);
        $this->assertStringContainsString('src="/storage/pages/faro.webp"', $clean);
    }

    public function test_rendered_content_sanitizes_xss_even_when_html_blocks_bypass_markdown(): void
    {
        $payload = '<p>Hola</p><img src="x"onerror=alert(1)><img/onerror=alert(2) src=x><details/open/ontoggle=alert(3)>d</details><textarea/autofocus/onfocus=alert(4)></textarea><a href="#"/onclick=alert(5) style="color:red">clic</a>';

        $page = Page::factory()->create([
            'content' => ['es' => $payload],
            'status' => ContentStatus::Published,
            'is_active' => true,
        ]);
        $news = News::factory()->create([
            'content' => ['es' => $payload],
            'status' => ContentStatus::Published,
            'is_active' => true,
        ]);

        foreach ([$page->rendered_content, $news->rendered_content] as $rendered) {
            $this->assertStringNotContainsString('onerror', $rendered);
            $this->assertStringNotContainsString('ontoggle', $rendered);
            $this->assertStringNotContainsString('onfocus', $rendered);
            $this->assertStringNotContainsString('onclick', $rendered);
            $this->assertStringNotContainsString('<textarea', $rendered);
            $this->assertStringNotContainsString('style=', $rendered);
            $this->assertStringContainsString('Hola', $rendered);
        }
    }

    public function test_content_sanitizer_protects_markdown_code_and_neutralizes_advanced_markdown_xss(): void
    {
        $sanitizer = app(ContentSanitizer::class);

        $markdown = "## Ejemplo técnico\n\n"
            ."```js\nconst demo = \"[x](javascript:alert(1))\";\nif (a < b && c > d) {}\n```\n\n"
            ."Código inline: `a < b && [k](javascript:alert(9))`\n\n"
            ."Autolink malo: <javascript:alert(1)> y <java\tscript:alert(2)>\n\n"
            ."Autolink bueno: <https://desdechipiona.es>\n\n"
            ."Paréntesis anidados: [mal](javascript:void(alert(1))) y [tab](java\tscript:alert(2)) y [ang](<javascript:alert(3)>)\n\n"
            ."Wikipedia válida: [Chipiona](https://es.wikipedia.org/wiki/Chipiona_(Cadiz))\n\n"
            ."[refmal]: javascript:alert(4)\n"
            .'[refang]: <javascript:alert(5)> "Titulo"';

        $clean = $sanitizer->sanitizeBody($markdown, applyEditorialCleanup: true);

        // Bloques y spans de código preservados sin corrupción
        $this->assertStringContainsString('if (a < b && c > d) {}', $clean);
        $this->assertStringContainsString('`a < b && [k](javascript:alert(9))`', $clean);

        // Enlaces seguros preservados
        $this->assertStringContainsString('[https://desdechipiona.es](https://desdechipiona.es)', $clean);
        $this->assertStringContainsString('[Chipiona](https://es.wikipedia.org/wiki/Chipiona_(Cadiz))', $clean);

        // Todos los vectores Markdown fuera de código neutralizados
        $this->assertStringNotContainsString('<javascript:', $clean);
        $this->assertStringNotContainsString('javascript:void(alert(1))', $clean);
        $this->assertStringNotContainsString("java\tscript:", $clean);
        $this->assertStringNotContainsString('[refmal]: javascript:', $clean);
        $this->assertStringNotContainsString('[refang]: <javascript:', $clean);
        $this->assertStringContainsString('[mal](#)', $clean);
        $this->assertStringContainsString('[tab](#)', $clean);
        $this->assertStringContainsString('[ang](#)', $clean);
        $this->assertStringContainsString('[refmal]: #', $clean);
    }

    public function test_content_sanitizer_blocks_empty_fence_unclosed_fence_html_backticks_nested_links_and_backslash_urls(): void
    {
        $sanitizer = app(ContentSanitizer::class);

        // 1. Bloque cercado vacío no puede engullir el resto del documento
        $emptyFence = $sanitizer->sanitizeBody("```\n```\n<p>Hola</p><img src=x onerror=alert(1)>");
        $this->assertStringNotContainsString('onerror', $emptyFence);
        $this->assertStringContainsString('<p>Hola</p>', $emptyFence);

        // 2. Bloque cercado sin cerrar tras HTML no puede contrabandar XSS
        $unclosedFence = $sanitizer->sanitizeBody("<p>Hola</p>\n```\n<img/onerror=alert(1) src=x>");
        $this->assertStringNotContainsString('onerror', $unclosedFence);

        // 3. Backticks inline dentro de HTML no pueden contrabandar XSS
        $htmlBackticks = $sanitizer->sanitizeBody('<p>Hola `<img/onerror=alert(1) src=x>` y `<script>alert(2)</script>`</p>');
        $this->assertStringNotContainsString('onerror', $htmlBackticks);
        $this->assertStringNotContainsString('<script', $htmlBackticks);

        // 4. Enlaces Markdown con corchetes anidados (imagen enlazada y corchetes internos)
        $nestedLinks = $sanitizer->sanitizeBody(
            '[![Faro](https://desdechipiona.es/faro.webp)](javascript:alert(1)) y [ver [detalle]](javascript:alert(2))'
        );
        $this->assertStringNotContainsString('javascript:', $nestedLinks);
        $this->assertStringContainsString('[![Faro](https://desdechipiona.es/faro.webp)](#)', $nestedLinks);
        $this->assertStringContainsString('[ver [detalle]](#)', $nestedLinks);

        // 5. Protocol-relative con barra invertida (/\evil.com) y NUL byte en etiqueta
        $this->assertSame('#', Page::sanitizeUrlString('/\\evil.com'));
        $backslashHtml = Page::sanitizeHtmlString('<p><a href="/\\evil.com">Phish</a><scr'."\0".'ipt>alert(1)</script></p>');
        $this->assertStringNotContainsString('evil.com', $backslashHtml);
        $this->assertStringNotContainsString('<script', $backslashHtml);
    }

    public function test_sanitizes_page_content_blocks_recursively_on_save(): void
    {
        $page = Page::create([
            'title' => ['es' => 'Ficha con Bloques'],
            'slug' => 'ficha-con-bloques',
            'status' => ContentStatus::Published,
            'is_active' => true,
            'content' => [
                'es' => [
                    [
                        'type' => 'text',
                        'data' => [
                            'content' => '<p>Texto seguro</p><script>alert("xss")</script><a href="javascript&#58;evil()">Enlace</a>',
                        ],
                    ],
                    [
                        'type' => 'cta',
                        'data' => [
                            'title' => 'Botón',
                            'button_url' => 'javascript:alert(1)',
                        ],
                    ],
                ],
            ],
        ]);

        $blocks = $page->fresh()->getTranslation('content', 'es');

        $this->assertIsArray($blocks);
        $this->assertStringNotContainsString('<script>', $blocks[0]['data']['content']);
        $this->assertStringNotContainsString('evil()', $blocks[0]['data']['content']);
        $this->assertEquals('#', $blocks[1]['data']['button_url']);
    }

    public function test_security_headers_include_content_security_policy_for_web_and_api(): void
    {
        $webResponse = $this->get('/');
        $webResponse->assertHeader('Content-Security-Policy');
        $this->assertStringContainsString("object-src 'none'", (string) $webResponse->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("base-uri 'self'", (string) $webResponse->headers->get('Content-Security-Policy'));

        $apiResponse = $this->getJson('/api/v1/posts');
        $apiResponse->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
    }
}
