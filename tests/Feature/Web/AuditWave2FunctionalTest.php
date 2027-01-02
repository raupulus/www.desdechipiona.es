<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Enums\ContentGroup;
use App\Enums\EmailStatus;
use App\Mail\GenericMail;
use App\Models\Comment;
use App\Models\News;
use App\Models\Page;
use App\Models\Setting;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Tests de regresión de la Oleada 2 de auditoría:
 * - [AUD-07] Fallback seguro de `contact_email` cuando el setting existe con cadena vacía `''`.
 * - [AUD-08] Orden determinista en noticias relacionadas de `PageController` y páginas costeras en `WeatherController`.
 * - [AUD-09] Idioma determinista en `SetLocale` (ignora `Accept-Language` para proteger SEO canónico).
 * - [AUD-10] Saneamiento HTML defensivo en `GenericMail`.
 */
class AuditWave2FunctionalTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_form_falls_back_to_mail_from_when_contact_email_setting_is_empty_string(): void
    {
        Mail::fake();
        config(['mail.from.address' => 'fallback@desdechipiona.es']);

        Setting::updateOrCreate(
            ['key' => 'contact_email'],
            [
                'display_name' => 'Email de contacto',
                'value' => '',
                'type' => 'text',
                'group' => 'contact',
                'order' => 1,
            ]
        );
        app(SettingService::class)->clearCache();

        $this->post(route('contact.send'), [
            'name' => 'Vecino de Chipiona',
            'email' => 'vecino@example.com',
            'subject' => 'Consulta documental',
            'message' => 'Mensaje de prueba con longitud suficiente para pasar validación.',
            'privacy' => '1',
        ])->assertRedirect(route('contact'));

        $this->assertDatabaseHas('sent_emails', [
            'to' => 'fallback@desdechipiona.es',
            'status' => EmailStatus::Sent->value,
        ]);
    }

    public function test_set_locale_ignores_accept_language_header_and_serves_default_locale_on_clean_urls(): void
    {
        $this->withHeaders(['Accept-Language' => 'EN-US,en;q=0.9'])
            ->get(route('about'))
            ->assertOk();
        $this->assertSame('es', app()->getLocale());

        $this->flushSession();

        $this->withHeaders(['Accept-Language' => 'fr-FR,fr;q=0.9,en;q=0.8,es;q=0.5'])
            ->get(route('about'))
            ->assertOk();
        $this->assertSame('es', app()->getLocale());

        $this->flushSession();

        $this->withHeaders(['Accept-Language' => 'es-ES,es;q=0.9'])
            ->get(route('about').'?lang=en')
            ->assertOk();
        $this->assertSame('en', app()->getLocale());
    }

    public function test_page_related_news_and_weather_coastal_pages_follow_deterministic_order(): void
    {
        $page = Page::factory()->published()->create([
            'slug' => 'playa-de-regla-audit',
            'content_group' => ContentGroup::Playas,
            'featured' => true,
            'published_at' => now(),
        ]);

        $olderNews = News::factory()->published()->create([
            'slug' => 'noticia-antigua-regla',
            'title' => ['es' => 'Noticia antigua de Regla', 'en' => 'Old Regla news'],
            'published_at' => now()->subDays(10),
        ]);
        $newerNews = News::factory()->published()->create([
            'slug' => 'noticia-nueva-regla',
            'title' => ['es' => 'Noticia nueva de Regla', 'en' => 'New Regla news'],
            'published_at' => now(),
        ]);

        $page->news()->attach([$olderNews->id, $newerNews->id]);

        $this->withSession(['locale' => 'es'])
            ->get(route('pages.show', $page->slug))
            ->assertOk()
            ->assertSeeInOrder(['Noticia nueva de Regla', 'Noticia antigua de Regla']);

        Page::factory()->published()->create([
            'slug' => 'monumento-secundario-audit',
            'title' => ['es' => 'Monumento secundario', 'en' => 'Secondary monument'],
            'content_group' => ContentGroup::Monumentos,
            'featured' => false,
            'published_at' => now()->subDays(5),
        ]);

        $this->withSession(['locale' => 'es'])
            ->get(route('weather.index'))
            ->assertOk()
            ->assertSeeInOrder([$page->getTranslation('title', 'es'), 'Monumento secundario']);
    }

    public function test_generic_mail_sanitizes_dangerous_html_content(): void
    {
        $mailable = new GenericMail(
            'Aviso de prueba',
            '<p>Hola</p><script>alert(1)</script><img src="x"onerror=alert(2)>'
        );

        $rendered = $mailable->render();

        $this->assertStringContainsString('<p>Hola</p>', $rendered);
        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringNotContainsString('onerror', $rendered);
    }

    public function test_comment_model_defaults_to_unapproved_for_pre_moderation(): void
    {
        $page = Page::factory()->published()->create();

        $comment = Comment::create([
            'commentable_type' => Page::class,
            'commentable_id' => $page->id,
            'author_name' => 'Vecino',
            'body' => 'Recuerdo vecinal sin especificar is_approved.',
        ]);

        $this->assertFalse($comment->is_approved);
        $this->assertFalse($comment->fresh()->is_approved);
    }
}
