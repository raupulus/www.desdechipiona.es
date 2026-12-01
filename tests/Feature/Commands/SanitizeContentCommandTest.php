<?php

namespace Tests\Feature\Commands;

use App\Enums\ContentStatus;
use App\Models\News;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SanitizeContentCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_sanitize_content_command_cleans_internal_sections_codes_and_broken_links(): void
    {
        $user = User::factory()->create();

        $page = Page::create([
            'slug' => 'tartessos-y-fenicios',
            'title' => ['es' => 'Tartessos y fenicios', 'en' => 'Tartessians and Phoenicians'],
            'content' => [
                'es' => "## Resumen\nTexto del resumen [F-0001; F-0071].\n\n*Ilustración generada por IA con fines divulgativos.*\n\n## Indicios pendientes\nIndicios pendientes de archivo. Ver [00-proyecto/nota-indicios.md](/pages/nota-indicios).\n\n## Cuestiones abiertas\n- [ ] Pregunta 1.",
                'en' => "## Summary\nSummary text `[F-0001]`.\n\n*AI-generated illustration for informational purposes.*\n\n## Pending clues\nPending archival traces. See [00-proyecto/nota-indicios.md](/pages/nota-indicios).\n\n## Open questions\n- [ ] Question 1.",
            ],
            'status' => ContentStatus::Published,
            'is_active' => true,
            'user_id' => $user->id,
        ]);

        $pageWithLocalConf = Page::create([
            'slug' => 'berza-de-chipiona',
            'title' => ['es' => 'Berza de Chipiona', 'en' => 'Chipiona Traditional Berza Stew'],
            'content' => [
                'es' => "## Resumen\nPlato típico (F-0012, p. 4).\n\n## Confirmación local\nConfirmado el 2 de noviembre de 2026.\n\n## Ficha rápida\nTabla de datos.",
                'en' => "## Summary\nTypical dish.\n\n## Local confirmation\nConfirmed locally.\n\n## Quick Facts\nData table.",
            ],
            'status' => ContentStatus::Published,
            'is_active' => true,
            'user_id' => $user->id,
        ]);

        $news = News::create([
            'slug' => 'noticia-prueba-codigos',
            'title' => ['es' => 'Noticia de prueba', 'en' => 'Sample news'],
            'content' => [
                'es' => "## Crónica\nEl documento histórico `[F-0043]` confirma los datos del puerto [F-0001].\n- [ ] Revisar mapa.",
                'en' => "## Chronicle\nThe historical record `[F-0043; F-0071]` confirms port data.\n- [x] Verify map.",
            ],
            'status' => ContentStatus::Published,
            'is_active' => true,
            'user_id' => $user->id,
        ]);

        $this->artisan('chipiona:sanitize-content')
            ->expectsOutputToContain('Saneamiento completado')
            ->assertSuccessful();

        $page->refresh();
        $esContent = $page->getTranslation('content', 'es');
        $enContent = $page->getTranslation('content', 'en');
        $this->assertStringNotContainsString('Indicios pendientes', $esContent);
        $this->assertStringNotContainsString('nota-indicios', $esContent);
        $this->assertStringNotContainsString('Cuestiones abiertas', $esContent);
        $this->assertStringNotContainsString('F-0001', $esContent);
        $this->assertStringNotContainsString('Ilustración generada por IA', $esContent);
        $this->assertStringNotContainsString('- [ ]', $esContent);
        $this->assertStringContainsString('Texto del resumen.', $esContent);

        $this->assertStringNotContainsString('Pending clues', $enContent);
        $this->assertStringNotContainsString('nota-indicios', $enContent);
        $this->assertStringNotContainsString('Open questions', $enContent);
        $this->assertStringNotContainsString('F-0001', $enContent);
        $this->assertStringNotContainsString('AI-generated illustration', $enContent);
        $this->assertStringContainsString('Summary text.', $enContent);

        $pageWithLocalConf->refresh();
        $this->assertStringNotContainsString('Confirmación local', $pageWithLocalConf->getTranslation('content', 'es'));
        $this->assertStringNotContainsString('F-0012', $pageWithLocalConf->getTranslation('content', 'es'));
        $this->assertStringNotContainsString('Local confirmation', $pageWithLocalConf->getTranslation('content', 'en'));
        $this->assertStringContainsString('Ficha rápida', $pageWithLocalConf->getTranslation('content', 'es'));

        $news->refresh();
        $this->assertStringNotContainsString('F-0043', $news->getTranslation('content', 'es'));
        $this->assertStringNotContainsString('F-0001', $news->getTranslation('content', 'es'));
        $this->assertStringNotContainsString('- [ ]', $news->getTranslation('content', 'es'));
        $this->assertStringNotContainsString('F-0043', $news->getTranslation('content', 'en'));
        $this->assertStringNotContainsString('- [x]', $news->getTranslation('content', 'en'));
    }

    public function test_page_and_news_rendered_content_attributes_strip_internal_sections_on_the_fly(): void
    {
        $user = User::factory()->create();

        $page = Page::create([
            'slug' => 'prueba-indicios',
            'title' => ['es' => 'Prueba Indicios'],
            'content' => [
                'es' => "## Resumen\nTexto público [F-0005].\n\n## Cuestiones abiertas\n- [ ] Pendiente.\n\n## Indicios pendientes\nTexto interno con [00-proyecto/nota-indicios.md](/pages/nota-indicios).",
            ],
            'status' => ContentStatus::Published,
            'is_active' => true,
            'user_id' => $user->id,
        ]);

        $news = News::create([
            'slug' => 'noticia-al-vuelo',
            'title' => ['es' => 'Noticia al vuelo'],
            'content' => [
                'es' => "## Contexto\nNoticia verificada `[F-0010]` sobre Chipiona.\n\n*AI-generated illustration.*",
            ],
            'status' => ContentStatus::Published,
            'is_active' => true,
            'user_id' => $user->id,
        ]);

        $renderedPage = $page->rendered_content;
        $this->assertStringContainsString('Texto público.', $renderedPage);
        $this->assertStringNotContainsString('F-0005', $renderedPage);
        $this->assertStringNotContainsString('Cuestiones abiertas', $renderedPage);
        $this->assertStringNotContainsString('Indicios pendientes', $renderedPage);
        $this->assertStringNotContainsString('nota-indicios', $renderedPage);

        $renderedNews = $news->rendered_content;
        $this->assertStringContainsString('Noticia verificada sobre Chipiona.', $renderedNews);
        $this->assertStringNotContainsString('F-0010', $renderedNews);
        $this->assertStringNotContainsString('AI-generated', $renderedNews);
    }
}
