<?php

namespace Tests\Feature\Web;

use App\Enums\ContentGroup;
use App\Enums\EvidenceLevel;
use App\Enums\HistoricalEra;
use App\Enums\SuggestionStatus;
use App\Models\News;
use App\Models\OfficialPhone;
use App\Models\Page;
use App\Models\Proverb;
use App\Models\Setting;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tests integrales de las funcionalidades públicas de Desde Chipiona:
 * - Buscador y filtrado multicriterio (por apartado, época, años, evidencia y mapa).
 * - Páginas enciclopédicas con páginas enlazadas, vídeo de YouTube y coordenadas.
 * - Sección independiente de Noticias (/news).
 * - Refranero popular (/proverbs) y envío de refranes.
 * - Formulario de sugerencias de contenido (/suggestions), correcciones (/corrections) y comentarios (/comments).
 * - Identificación social ligera con Facebook/Google sin cuentas locales.
 * - El Tiempo y Mareas (AEMET) (/weather), Teléfonos Oficiales (/phones) y Aviso Legal (/legal).
 */
class ChipionaFeaturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_explorer_filters_by_group_era_evidence_and_map(): void
    {
        $faro = Page::factory()->published()->withCoordinates()->create([
            'slug' => 'faro-de-chipiona',
            'title' => ['es' => 'El Faro de Chipiona', 'en' => 'Chipiona Lighthouse'],
            'content_group' => ContentGroup::Monumentos,
            'historical_era' => HistoricalEra::Contemporary,
            'year_start' => 1863,
            'year_end' => 1867,
            'evidence_level' => EvidenceLevel::Consolidated,
        ]);

        $leyenda = Page::factory()->published()->create([
            'slug' => 'leyenda-virgen-regla',
            'title' => ['es' => 'Leyenda de la Virgen de Regla', 'en' => 'Legend of Regla'],
            'content_group' => ContentGroup::Historia,
            'historical_era' => HistoricalEra::MiddleAges,
            'year_start' => 1330,
            'evidence_level' => EvidenceLevel::Tradition,
            'latitude' => null,
            'longitude' => null,
        ]);

        // Filtro por grupo 'monumentos' (en idioma español)
        $this->withSession(['locale' => 'es'])
            ->get(route('home', ['group' => 'monumentos']))
            ->assertStatus(200)
            ->assertSee('El Faro de Chipiona')
            ->assertDontSee('Leyenda de la Virgen de Regla');

        // Filtro por nivel de evidencia 'tradicion'
        $this->withSession(['locale' => 'es'])
            ->get(route('home', ['evidence' => 'tradicion']))
            ->assertStatus(200)
            ->assertSee('Leyenda de la Virgen de Regla')
            ->assertDontSee('El Faro de Chipiona');

        // Filtro por época 'contemporanea' y con coordenadas GPS
        $this->withSession(['locale' => 'es'])
            ->get(route('home', ['era' => 'contemporanea', 'map' => 1]))
            ->assertStatus(200)
            ->assertSee('El Faro de Chipiona')
            ->assertDontSee('Leyenda de la Virgen de Regla');
    }

    public function test_home_renders_bilingual_labels_in_spanish_and_english(): void
    {
        $page = Page::factory()->published()->create([
            'slug' => 'faro-de-chipiona',
            'title' => ['es' => 'El Faro de Chipiona', 'en' => 'Chipiona Lighthouse'],
            'content_group' => ContentGroup::Monumentos,
            'evidence_level' => EvidenceLevel::Consolidated,
        ]);

        $related = Page::factory()->published()->create([
            'slug' => 'las-canteras',
            'title' => ['es' => 'Playa de Las Canteras', 'en' => 'Las Canteras Beach'],
        ]);
        $page->relatedPages()->attach($related->id);

        News::factory()->published()->create([
            'title' => ['es' => 'Nueva excavación', 'en' => 'New excavation'],
            'content' => ['es' => 'Detalle', 'en' => 'Detail'],
        ]);

        // Versión en español
        $this->withSession(['locale' => 'es'])
            ->get(route('home'))
            ->assertStatus(200)
            ->assertSee('Explorador de Contenidos de Chipiona')
            ->assertSee('Nuestro compromiso con la verdad histórica:')
            ->assertSee('Época histórica o siglo:')
            ->assertSee('Rigor documental:')
            ->assertSee('Rango cronológico (años):')
            ->assertSee('Páginas enlazadas:')
            ->assertSee('Leer reportaje completo')
            ->assertSee('Ver todas las noticias');

        // Versión en inglés
        $this->withSession(['locale' => 'en'])
            ->get(route('home'))
            ->assertStatus(200)
            ->assertSee('Chipiona Content Explorer')
            ->assertSee('Our commitment to historical truth:')
            ->assertSee('Historical era or century:')
            ->assertSee('Documentary rigor:')
            ->assertSee('Year range:')
            ->assertSee('Linked pages:')
            ->assertSee('Read full story')
            ->assertSee('View all news');
    }

    public function test_page_show_renders_linked_pages_coordinates_youtube_and_evidence_banner(): void
    {
        $salmedina = Page::factory()->published()->create([
            'slug' => 'bajo-de-salmedina',
            'title' => ['es' => 'El Bajo de Salmedina', 'en' => 'Salmedina Reef'],
        ]);

        $faro = Page::factory()->published()->withCoordinates()->create([
            'slug' => 'faro-de-chipiona',
            'title' => ['es' => 'El Faro de Chipiona', 'en' => 'Chipiona Lighthouse'],
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'source_references' => [
                ['id' => 'F-0071', 'title' => 'Archivo Histórico Provincial de Cádiz', 'author' => 'Ministerio de Fomento', 'year' => 1867],
            ],
        ]);

        $faro->relatedPages()->attach($salmedina->id);

        $this->withSession(['locale' => 'es'])
            ->get(route('pages.show', $faro->slug))
            ->assertStatus(200)
            ->assertSee('El Faro de Chipiona')
            ->assertSee('El Bajo de Salmedina')
            ->assertSee('Archivo Histórico Provincial de Cádiz')
            ->assertSee('fuente oficial verificada')
            ->assertSee('maps.google.com');
    }

    public function test_independent_news_section_and_detail_work(): void
    {
        $news = News::factory()->published()->create([
            'slug' => 'nuevo-legajo-carta-puebla',
            'title' => ['es' => 'Digitalizado el legajo de la Carta Puebla', 'en' => 'Charter digitized'],
        ]);

        $this->withSession(['locale' => 'es'])
            ->get(route('news.index'))
            ->assertStatus(200)
            ->assertSee('Digitalizado el legajo de la Carta Puebla');

        $this->withSession(['locale' => 'es'])
            ->get(route('news.show', $news->slug))
            ->assertStatus(200)
            ->assertSee('Digitalizado el legajo de la Carta Puebla');
    }

    public function test_news_index_orders_strictly_by_newest_published_at_even_when_older_news_are_featured(): void
    {
        News::factory()->published()->create([
            'slug' => 'noticia-antigua-destacada',
            'title' => ['es' => 'Noticia antigua destacada', 'en' => 'Older featured news'],
            'featured' => true,
            'published_at' => now()->subDays(30),
        ]);

        News::factory()->published()->create([
            'slug' => 'noticia-reciente-normal',
            'title' => ['es' => 'Noticia reciente de hoy', 'en' => 'Recent news today'],
            'featured' => false,
            'published_at' => now(),
        ]);

        $this->withSession(['locale' => 'es'])
            ->get(route('news.index'))
            ->assertOk()
            ->assertSeeInOrder([
                'Noticia reciente de hoy',
                'Noticia antigua destacada',
            ]);

        $this->withSession(['locale' => 'es'])
            ->get(route('news.index', ['category' => 'historia']))
            ->assertOk()
            ->assertSee('name="category" value="historia"', false)
            ->assertSee(__('messages.clear_filters'));
    }

    public function test_unauthenticated_visitor_cannot_submit_proverb_suggestion_correction_or_comment(): void
    {
        $page = Page::factory()->published()->create(['slug' => 'corrales-de-pesca']);

        // 1. Subir refrán sin OAuth debe fallar con error 'auth'
        $this->post(route('proverbs.store'), [
            'text' => 'Con Levante en la punta, el pescado se junta.',
            'meaning' => 'Cuando sopla Levante templado entra pescado al corral.',
            'category' => 'mar',
            'privacy' => '1',
            'cf-turnstile-response' => 'test-token',
        ])->assertSessionHasErrors('auth');

        $this->assertDatabaseCount('proverbs', 0);

        // 2. Enviar sugerencia sin OAuth debe fallar con error 'auth'
        $this->post(route('suggestions.store'), [
            'content_group' => ContentGroup::Gastronomia->value,
            'title' => 'Receta tradicional de la telera en sarmientos',
            'body' => 'Se prepara con sarmientos de las viñas de moscatel y pescado fresco de roca.',
            'privacy' => '1',
            'cf-turnstile-response' => 'test-token',
        ])->assertSessionHasErrors('auth');

        $this->assertDatabaseCount('content_suggestions', 0);

        // 3. Enviar corrección sin OAuth debe fallar con error 'auth'
        $this->post(route('corrections.store'), [
            'correctable_type' => 'page',
            'correctable_id' => $page->id,
            'proposed_correction' => 'El dato documental exacto figura en el pleito de 1536.',
            'privacy' => '1',
            'cf-turnstile-response' => 'test-token',
        ])->assertSessionHasErrors('auth');

        $this->assertDatabaseCount('correction_requests', 0);

        // 4. Enviar comentario sin OAuth debe fallar con error 'auth'
        $this->post(route('comments.store'), [
            'commentable_type' => 'page',
            'commentable_id' => $page->id,
            'body' => 'Qué gran recuerdo de los corrales con mi abuelo.',
            'privacy' => '1',
            'cf-turnstile-response' => 'test-token',
        ])->assertSessionHasErrors('auth');

        $this->assertDatabaseCount('comments', 0);
    }

    public function test_visitor_can_submit_correction_comment_content_suggestion_and_proverb(): void
    {
        $page = Page::factory()->published()->create(['slug' => 'corrales-de-pesca']);

        // 1. Identificación social ligera simulada
        $this->get(route('social.redirect', ['provider' => 'google']))
            ->assertRedirect();
        $this->assertNotNull(session('public_social_identity'));

        // 2. Enviar propuesta de corrección sobre una página
        $this->post(route('corrections.store'), [
            'correctable_type' => 'page',
            'correctable_id' => $page->id,
            'quoted_text' => 'Dato antiguo',
            'proposed_correction' => 'El dato documental exacto figura en el pleito de 1536.',
            'sources_info' => 'Archivo Ducal, F-0042',
            'privacy' => '1',
            'cf-turnstile-response' => 'test-token',
        ])->assertRedirect();

        $this->assertDatabaseHas('correction_requests', [
            'correctable_id' => $page->id,
            'oauth_provider' => 'google',
            'status' => SuggestionStatus::Pending->value,
        ]);

        // 3. Enviar comentario en la página (queda pendiente de moderación: is_approved = false)
        $this->post(route('comments.store'), [
            'commentable_type' => 'page',
            'commentable_id' => $page->id,
            'body' => 'Qué gran recuerdo de los corrales con mi abuelo.',
            'privacy' => '1',
            'cf-turnstile-response' => 'test-token',
        ])->assertRedirect();

        $this->assertDatabaseHas('comments', [
            'commentable_id' => $page->id,
            'oauth_provider' => 'google',
            'is_approved' => false,
        ]);

        // 4. Enviar sugerencia de nuevo contenido
        $this->post(route('suggestions.store'), [
            'content_group' => ContentGroup::Gastronomia->value,
            'title' => 'Receta tradicional de la telera en sarmientos',
            'related_page_id' => $page->id,
            'body' => 'Se prepara con sarmientos de las viñas de moscatel y pescado fresco de roca.',
            'privacy' => '1',
            'cf-turnstile-response' => 'test-token',
        ])->assertRedirect(route('suggestions.create'));

        $this->assertDatabaseHas('content_suggestions', [
            'title' => 'Receta tradicional de la telera en sarmientos',
            'content_group' => ContentGroup::Gastronomia->value,
        ]);

        // 5. Subir un refrán al refranero popular
        $this->post(route('proverbs.store'), [
            'text' => 'Con Levante en la punta, el pescado se junta.',
            'meaning' => 'Cuando sopla Levante templado entra pescado al corral.',
            'category' => 'mar',
            'privacy' => '1',
            'cf-turnstile-response' => 'test-token',
        ])->assertRedirect(route('proverbs.index'));

        $this->assertDatabaseHas('proverbs', [
            'text' => 'Con Levante en la punta, el pescado se junta.',
            'status' => SuggestionStatus::Pending->value,
        ]);

        // 6. Desconectar la identidad social ligera mediante POST
        $this->post(route('social.disconnect'))->assertRedirect();
        $this->assertNull(session('public_social_identity'));
    }

    public function test_utility_and_legal_pages_are_accessible(): void
    {
        OfficialPhone::factory()->create(['name' => 'Policía Local de Chipiona', 'phone' => '956 92 90 60']);
        Proverb::factory()->approved()->create(['text' => 'En Chipiona el sol se esconde en la mar.']);

        $this->withSession(['locale' => 'es'])
            ->get(route('weather.index'))
            ->assertStatus(200)
            ->assertSee('AEMET')
            ->assertSee('Tabla de Mareas');

        $this->withSession(['locale' => 'en'])
            ->get(route('weather.index'))
            ->assertStatus(200)
            ->assertSee('AEMET')
            ->assertSee('Tide Table');

        $this->withSession(['locale' => 'es'])
            ->get(route('phones.index'))
            ->assertStatus(200)
            ->assertSee('Policía Local de Chipiona')
            ->assertSee('tel:956929060');

        $this->withSession(['locale' => 'es'])
            ->get(route('proverbs.index'))
            ->assertStatus(200)
            ->assertSee('En Chipiona el sol se esconde en la mar.');

        $this->withSession(['locale' => 'es'])
            ->get(route('suggestions.create'))
            ->assertStatus(200);

        $this->withSession(['locale' => 'es'])
            ->get(route('legal'))
            ->assertStatus(200)
            ->assertSee('Raúl Caro Pastorino')
            ->assertSee('raupulus.dev')
            ->assertSee('AGPLv3');
    }

    public function test_language_switch_and_social_disconnect_reject_external_open_redirects(): void
    {
        $this->from('https://evil.example.com/phishing')
            ->get(route('language.switch', 'en'))
            ->assertRedirect(route('home'));

        $this->withSession(['public_social_identity' => ['name' => 'Test', 'provider' => 'google']])
            ->from('https://evil.example.com/phishing')
            ->post(route('social.disconnect'))
            ->assertRedirect(route('home'));
    }

    public function test_html_and_source_references_strip_svg_and_javascript_urls(): void
    {
        $page = Page::factory()->published()->create([
            'slug' => 'test-sanitizacion-svg',
            'title' => ['es' => 'Sanitización', 'en' => 'Sanitization'],
            'content' => [
                'es' => '<p>Texto seguro</p><svg onload="alert(1)"><animate onbegin="alert(1)"/></svg>',
                'en' => '<p>Safe text</p>',
            ],
            'source_references' => [
                ['id' => 'F-0001', 'title' => 'Fuente maligna', 'url' => 'javascript:alert(1)'],
                ['id' => 'F-0002', 'title' => 'Fuente segura', 'url' => 'https://desdechipiona.es/fuente'],
            ],
        ]);

        $page->refresh();
        $this->assertStringNotContainsString('<svg', $page->getTranslation('content', 'es'));
        $this->assertStringNotContainsString('<animate', $page->getTranslation('content', 'es'));
        $this->assertSame('#', $page->source_references[0]['url']);
        $this->assertSame('https://desdechipiona.es/fuente', $page->source_references[1]['url']);
    }

    public function test_out_of_range_pagination_returns_404(): void
    {
        Page::factory()->published()->create();
        News::factory()->published()->create();
        Proverb::factory()->approved()->create();

        $this->get(route('home', ['page' => 999]))->assertNotFound();
        $this->get(route('news.index', ['page' => 999]))->assertNotFound();
        $this->get(route('proverbs.index', ['page' => 999]))->assertNotFound();
    }

    public function test_page_falls_back_to_spanish_content_when_viewed_in_english_if_english_content_is_missing(): void
    {
        $page = Page::factory()->published()->create([
            'slug' => 'test-fallback-es-en',
            'title' => ['es' => 'Pinar de Prueba', 'en' => 'Test Pine Forest'],
            'content' => [
                'es' => '<p>Contenido histórico original de Chipiona en español.</p>',
            ],
            'evidence_note' => [
                'es' => 'Nota probatoria en español',
            ],
        ]);

        $response = $this->get(route('pages.show', ['slug' => $page->slug, 'lang' => 'en']));

        $response->assertOk();
        $response->assertSee('Test Pine Forest');
        $response->assertSee('Contenido histórico original de Chipiona en español.');
        $response->assertSee('Nota probatoria en español');

        // Verificar también con contenido vacío en inglés
        $pageEmptyEn = Page::factory()->published()->create([
            'slug' => 'test-fallback-empty-en',
            'title' => ['es' => 'Faro de Prueba'],
            'content' => [
                'es' => '<p>Historia del Faro de Chipiona.</p>',
                'en' => '',
            ],
        ]);

        app()->setLocale('en');
        $this->assertSame('Faro de Prueba', $pageEmptyEn->title);
        $this->assertStringContainsString('Historia del Faro de Chipiona.', $pageEmptyEn->rendered_content);
    }

    public function test_adsense_fixed_slots_render_only_on_interior_pages_and_never_on_home(): void
    {
        $page = Page::factory()->published()->create([
            'slug' => 'test-adsense-interior',
            'title' => ['es' => 'Ficha Interior AdSense', 'en' => 'Interior AdSense Page'],
        ]);

        // 1. Con AdSense y preview desactivados: no se muestra nada ni se inyecta script en ninguna vista
        config([
            'services.adsense.enabled' => false,
            'services.adsense.preview' => false,
            'services.adsense.client_id' => '',
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('data-ad-variant', false)
            ->assertDontSee('pagead2.googlesyndication.com', false)
            ->assertDontSee('google-adsense-account', false)
            ->assertDontSee('fundingchoicesmessages.google.com', false);

        $this->get(route('pages.show', $page->slug))
            ->assertOk()
            ->assertDontSee('data-ad-variant', false)
            ->assertDontSee('pagead2.googlesyndication.com', false)
            ->assertDontSee('google-adsense-account', false)
            ->assertDontSee('fundingchoicesmessages.google.com', false);

        // 2. Con AdSense activo: en portada y páginas sin slots jamás se incluye el cargador de bloques ni anuncios,
        //    pero sí se declaran google-adsense-account, Google Consent Mode v2 y la CMP certificada TCF v2.2;
        //    en páginas interiores con slots sí se incluye el cargador de AdSense condicionado a consentimiento RGPD
        config([
            'services.adsense.enabled' => true,
            'services.adsense.preview' => false,
            'services.adsense.cmp_enabled' => true,
            'services.adsense.client_id' => 'ca-pub-1234567890123456',
            'services.adsense.slot_sidebar' => '1111111111',
            'services.adsense.slot_horizontal' => '2222222222',
        ]);

        foreach (['home', 'explore', 'about', 'legal', 'contact', 'privacy', 'cookies', 'suggestions.create'] as $nonAdRoute) {
            $this->get(route($nonAdRoute))
                ->assertOk()
                ->assertSee('<meta name="google-adsense-account" content="ca-pub-1234567890123456" />', false)
                ->assertSee("gtag('consent', 'default'", false)
                ->assertSee('https://fundingchoicesmessages.google.com/i/pub-1234567890123456?ers=1', false)
                ->assertDontSee('pagead2.googlesyndication.com', false)
                ->assertDontSee('data-ad-format="auto"', false)
                ->assertDontSee('data-ad-variant', false);
        }

        $this->get(route('pages.show', $page->slug))
            ->assertOk()
            ->assertSee('<meta name="google-adsense-account" content="ca-pub-1234567890123456" />', false)
            ->assertSee("gtag('consent', 'default'", false)
            ->assertSee('https://fundingchoicesmessages.google.com/i/pub-1234567890123456?ers=1', false)
            ->assertSee('data-ad-variant="sidebar"', false)
            ->assertSee('data-ad-variant="horizontal"', false)
            ->assertSee('data-ad-client="ca-pub-1234567890123456"', false)
            ->assertSee('data-ad-format="auto"', false)
            ->assertSee('data-full-width-responsive="true"', false)
            ->assertSee('https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-1234567890123456', false)
            ->assertSee('(adsbygoogle = window.adsbygoogle || []).push({});', false)
            ->assertSee("(window.adsbygoogle = window.adsbygoogle || []).requestNonPersonalizedAds =\n                        localStorage.getItem('chipiona_cookie_consent') === 'all' ? 0 : 1;", false)
            ->assertDontSee('x-show="cookieConsent === \'all\'"', false);
    }

    public function test_ads_txt_and_legal_cookie_privacy_compliance(): void
    {
        // 1. Sin client_id configurado -> /ads.txt devuelve 404
        config(['services.adsense.client_id' => '']);
        Setting::where('key', 'adsense_client_id')->delete();
        app(SettingService::class)->clearCache();
        $this->get(route('ads.txt'))->assertNotFound();

        // 2. Con client_id ca-pub-... en config -> /ads.txt normaliza a pub-... y devuelve línea oficial IAB
        config(['services.adsense.client_id' => 'ca-pub-9876543210987654']);
        $this->get(route('ads.txt'))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('google.com, pub-9876543210987654, DIRECT, f08c47fec0942fa0', false);

        // 3. Con client_id guardado en base de datos (Setting) sin prefijo ca-pub- -> normaliza a pub-...
        config(['services.adsense.client_id' => '']);
        Setting::updateOrCreate(
            ['key' => 'adsense_client_id'],
            ['display_name' => 'AdSense Client ID', 'value' => '1122334455667788', 'type' => 'text', 'group' => 'ads', 'order' => 2]
        );
        app(SettingService::class)->clearCache();
        $this->get(route('ads.txt'))
            ->assertOk()
            ->assertSee('google.com, pub-1122334455667788, DIRECT, f08c47fec0942fa0', false);

        // 4. Banner RGPD y páginas /cookies y /privacy contienen información de Google AdSense, modo contextual (requestNonPersonalizedAds) y panel de revocación
        $this->withSession(['locale' => 'es'])
            ->get(route('cookies'))
            ->assertOk()
            ->assertSee('Google AdSense')
            ->assertSee('requestNonPersonalizedAds = 1')
            ->assertSee('policies.google.com/technologies/partner-sites', false)
            ->assertSee('adssettings.google.com', false)
            ->assertSee('cookie-consent-panel', false)
            ->assertSee('this.setCookieConsent(value)', false)
            ->assertSee('Aceptar todas')
            ->assertSee('Solo necesarias');

        $this->withSession(['locale' => 'es'])
            ->get(route('privacy'))
            ->assertOk()
            ->assertSee('Google AdSense')
            ->assertSee('requestNonPersonalizedAds = 1')
            ->assertSee('policies.google.com/technologies/partner-sites', false)
            ->assertSee('adssettings.google.com', false);

        $this->withSession(['locale' => 'en'])
            ->get(route('cookies'))
            ->assertOk()
            ->assertSee('Google AdSense')
            ->assertSee('requestNonPersonalizedAds = 1')
            ->assertSee('Accept all')
            ->assertSee('Essential only');
    }
}
