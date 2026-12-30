<?php

declare(strict_types=1);

namespace Tests\Feature\SocialPublishing;

use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Enums\SocialChannel;
use App\Enums\SocialPublicationStatus;
use App\Enums\SuggestionStatus;
use App\Models\News;
use App\Models\Page;
use App\Models\Post;
use App\Models\Proverb;
use App\Models\SocialPublication;
use App\Models\User;
use App\Services\SocialPublishing\SocialPublicationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocialPublishingAndFeedTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function enableTelegramSocialPublishing(): void
    {
        config([
            'services.telegram.bot_token' => '123456789:TEST_SECRET_TOKEN',
            'services.telegram.channel_id' => '@desdechipiona',
            'services.social_publishing.enabled' => true,
            'services.social_publishing.interval_minutes' => 10,
            'services.social_publishing.window_start' => '08:00',
            'services.social_publishing.window_end' => '22:00',
            'services.social_publishing.max_attempts' => 3,
            'services.social_publishing.channels.telegram' => true,
        ]);
    }

    public function test_future_published_at_hides_news_pages_and_proverbs_until_due(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'Europe/Madrid'));

        $futureNews = News::factory()->published()->create([
            'slug' => 'noticia-programada-manana',
            'title' => ['es' => 'Noticia programada para mañana', 'en' => 'Scheduled news'],
            'published_at' => Carbon::parse('2026-12-29 10:00:00', 'Europe/Madrid'),
        ]);

        $futurePage = Page::factory()->published()->create([
            'slug' => 'ficha-programada-manana',
            'title' => ['es' => 'Ficha programada para mañana', 'en' => 'Scheduled page'],
            'published_at' => Carbon::parse('2026-12-29 10:00:00', 'Europe/Madrid'),
        ]);

        $futureProverb = Proverb::factory()->approved()->create([
            'text' => 'Refrán programado para mañana en Chipiona.',
            'published_at' => Carbon::parse('2026-12-29 10:00:00', 'Europe/Madrid'),
        ]);

        // Antes de su fecha programada, ninguno es visible en web ni en el feed RSS
        $this->get(route('news.show', $futureNews->slug))->assertNotFound();
        $this->get(route('pages.show', $futurePage->slug))->assertNotFound();
        $this->get(route('proverbs.index'))->assertOk()->assertDontSee($futureProverb->text);
        $this->get(route('feed.index'))
            ->assertOk()
            ->assertDontSee('Noticia programada para mañana')
            ->assertDontSee('Ficha programada para mañana')
            ->assertDontSee($futureProverb->text);

        // Al cumplirse la fecha programada, todos pasan a ser visibles automáticamente
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:01:00', 'Europe/Madrid'));

        $this->get(route('news.show', $futureNews->slug))->assertOk();
        $this->get(route('pages.show', $futurePage->slug))->assertOk();
        $this->get(route('proverbs.index'))->assertOk()->assertSee($futureProverb->text);
        $this->get(route('feed.index'))
            ->assertOk()
            ->assertSee('Noticia programada para mañana')
            ->assertSee('Ficha programada para mañana')
            ->assertSee($futureProverb->text);
    }

    public function test_rss_feed_returns_valid_xml_supports_type_filter_and_is_autodiscovered(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Europe/Madrid'));

        News::factory()->published()->create([
            'slug' => 'noticia-rss-chipiona',
            'title' => ['es' => 'Noticia RSS & Archivo', 'en' => 'RSS News'],
            'published_at' => now()->subHours(1),
        ]);
        Page::factory()->published()->create([
            'slug' => 'ficha-rss-faro',
            'title' => ['es' => 'Ficha RSS del Faro', 'en' => 'RSS Page'],
            'published_at' => now()->subHours(2),
        ]);
        Proverb::factory()->approved()->create([
            'text' => 'Cuando el poniente refresca, la mar se aquieta.',
            'published_at' => now()->subHours(3),
        ]);
        News::factory()->draft()->create([
            'slug' => 'borrador-no-rss',
            'title' => ['es' => 'Borrador oculto RSS', 'en' => 'Draft'],
        ]);

        // Redirección /feed -> /feed.xml
        $this->get('/feed')->assertStatus(301)->assertRedirect('/feed.xml');

        // Autodescubrimiento en el <head>
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('application/rss+xml', false)
            ->assertSee(route('feed.index'), false);

        // XML RSS 2.0 válido y servible inline en navegador (sin forzar descarga) con hoja XSL
        $response = $this->get(route('feed.index'));
        $response->assertOk();
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $response->assertSee('<?xml-stylesheet type="text/xsl"', false);
        $this->assertFileExists(public_path('feed.xsl'));
        $this->assertNotFalse(simplexml_load_file(public_path('feed.xsl')));

        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml);
        $this->assertSame('2.0', (string) $xml['version']);
        $this->assertCount(3, $xml->channel->item);
        $response->assertSee('Noticia RSS &amp; Archivo', false);
        $response->assertSee('Ficha RSS del Faro', false);
        $response->assertSee('Cuando el poniente refresca, la mar se aquieta.', false);
        $response->assertDontSee('Borrador oculto RSS', false);

        // Filtro ?type=news
        $newsOnly = $this->get(route('feed.index', ['type' => 'news']))->assertOk();
        $newsOnly->assertSee('Noticia RSS &amp; Archivo', false);
        $newsOnly->assertDontSee('Ficha RSS del Faro', false);
    }

    public function test_observer_enqueues_only_new_eligible_content_and_respects_auto_share_and_reschedule(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 11:00:00', 'Europe/Madrid'));

        // Con difusión global desactivada (estado inicial), nada histórico entra en cola
        config(['services.social_publishing.enabled' => false]);
        News::factory()->published()->create(['slug' => 'historica-previa']);
        $this->assertSame(0, SocialPublication::count());

        // Activamos difusión automática
        $this->enableTelegramSocialPublishing();

        // Noticia con auto_share=false no se encola
        News::factory()->published()->create([
            'slug' => 'noticia-sin-difusion',
            'auto_share' => false,
        ]);
        $this->assertSame(0, SocialPublication::count());

        // Noticia programada para dentro de 3 horas se encola con scheduled_for correcto
        $scheduledAt = Carbon::parse('2026-12-28 14:00:00', 'Europe/Madrid');
        $news = News::factory()->published()->create([
            'slug' => 'noticia-programada',
            'title' => ['es' => 'Estreno documental', 'en' => 'Documentary premiere'],
            'published_at' => $scheduledAt,
            'auto_share' => true,
        ]);

        $pub = SocialPublication::query()
            ->where('publishable_type', News::class)
            ->where('publishable_id', $news->id)
            ->where('channel', SocialChannel::Telegram->value)
            ->first();

        $this->assertNotNull($pub);
        $this->assertSame(SocialPublicationStatus::Pending, $pub->status);
        $this->assertTrue($pub->scheduled_for->equalTo($scheduledAt));

        // Al reprogramar published_at mientras sigue pending, se actualiza scheduled_for
        $rescheduledAt = Carbon::parse('2026-12-28 16:30:00', 'Europe/Madrid');
        $news->update(['published_at' => $rescheduledAt]);
        $this->assertTrue($pub->fresh()->scheduled_for->equalTo($rescheduledAt));

        // Al desactivar auto_share mientras sigue pending, pasa a skipped
        $news->update(['auto_share' => false]);
        $this->assertSame(SocialPublicationStatus::Skipped, $pub->fresh()->status);

        // Al volver a activar auto_share, vuelve a pending
        $news->update(['auto_share' => true]);
        $this->assertSame(SocialPublicationStatus::Pending, $pub->fresh()->status);

        // Los Posts del blog desactivado no generan enlaces rotos en cola
        Post::factory()->published()->create(['slug' => 'post-inactivo', 'auto_share' => true]);
        $this->assertSame(0, SocialPublication::where('publishable_type', Post::class)->count());
    }

    public function test_dispatcher_respects_quiet_hours_and_ten_minute_drip_interval_and_never_duplicates(): void
    {
        $this->enableTelegramSocialPublishing();

        // 1. Fuera de ventana horaria (22:30 Madrid) -> no envía nada
        Carbon::setTestNow(Carbon::parse('2026-12-28 22:30:00', 'Europe/Madrid'));

        $news1 = News::factory()->published()->create([
            'slug' => 'noticia-uno',
            'title' => ['es' => 'Primera noticia <especial> & única', 'en' => 'First news'],
            'published_at' => now()->subMinutes(5),
            'image' => null,
        ]);
        $proverb1 = Proverb::factory()->approved()->create([
            'text' => 'A levante fuerte, amarra el bote fuerte.',
            'meaning' => 'Consejo marinero de la costa chipionera.',
            'published_at' => now()->subMinutes(2),
        ]);

        Http::fake([
            'https://api.telegram.org/bot123456789:TEST_SECRET_TOKEN/sendMessage' => Http::sequence()
                ->push(['ok' => true, 'result' => ['message_id' => 101]], 200)
                ->push(['ok' => true, 'result' => ['message_id' => 102]], 200),
        ]);
        $service = app(SocialPublicationService::class);

        $nightResult = $service->dispatchPending();
        $this->assertSame(0, $nightResult['sent']);
        $this->assertSame('outside_window', $nightResult['reason']);
        Http::assertNothingSent();

        // 2. A las 08:00 Madrid (dentro de 08:00–22:00) -> envía SOLO el primero (goteo)
        Carbon::setTestNow(Carbon::parse('2026-12-29 08:00:00', 'Europe/Madrid'));

        $tick1 = $service->dispatchPending();
        $this->assertSame(1, $tick1['sent']);
        $this->assertSame('101', $tick1['items'][0]['external_id']);
        $this->assertSame('https://t.me/desdechipiona/101', $tick1['items'][0]['external_url']);

        // Editar la noticia ya enviada NO duplica ni vuelve a encolar
        $news1->update(['title' => ['es' => 'Primera noticia editada', 'en' => 'Edited']]);
        $this->assertSame(
            SocialPublicationStatus::Sent,
            SocialPublication::where('publishable_type', News::class)
                ->where('publishable_id', $news1->id)
                ->value('status')
        );

        // 3. A las 08:05 Madrid (solo pasaron 5 min < 10 min) -> en enfriamiento (cooldown)
        Carbon::setTestNow(Carbon::parse('2026-12-29 08:05:00', 'Europe/Madrid'));
        $tick2 = $service->dispatchPending();
        $this->assertSame(0, $tick2['sent']);
        $this->assertSame('interval_cooldown', $tick2['reason']);

        // 4. A las 08:11 Madrid (>= 10 min) -> envía el segundo (el refrán)
        Carbon::setTestNow(Carbon::parse('2026-12-29 08:11:00', 'Europe/Madrid'));
        $tick3 = $service->dispatchPending();
        $this->assertSame(1, $tick3['sent']);
        $this->assertSame('102', $tick3['items'][0]['external_id']);

        Http::assertSentCount(2);
        Http::assertSent(function (HttpClientRequest $request): bool {
            $text = (string) ($request['text'] ?? '');

            return str_contains($request->url(), '/sendMessage')
                && str_contains($text, 'Primera noticia &lt;especial&gt; &amp; única');
        });
        Http::assertSent(function (HttpClientRequest $request) use ($proverb1): bool {
            $text = (string) ($request['text'] ?? '');

            return str_contains($request->url(), '/sendMessage')
                && str_contains($text, $proverb1->text);
        });
    }

    public function test_telegram_driver_transcodes_local_webp_in_memory_for_send_photo(): void
    {
        $webpBytes = null;
        if (function_exists('imagewebp') && function_exists('imagecreatefromwebp')) {
            $img = imagecreatetruecolor(32, 32);
            ob_start();
            imagewebp($img, null, 80);
            $webpBytes = (string) ob_get_clean();
            imagedestroy($img);
        } elseif (class_exists(\Imagick::class)) {
            $imagick = new \Imagick;
            $imagick->newImage(32, 32, new \ImagickPixel('#1e3a8a'));
            $imagick->setImageFormat('webp');
            $webpBytes = $imagick->getImageBlob();
            $imagick->clear();
            $imagick->destroy();
        }

        if (! is_string($webpBytes) || $webpBytes === '') {
            $this->markTestSkipped('Ni GD WebP ni Imagick están disponibles en este entorno.');
        }

        Storage::fake('public');
        $this->enableTelegramSocialPublishing();
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Europe/Madrid'));

        Storage::disk('public')->put('news/portada-faro.webp', $webpBytes);

        $page = Page::factory()->published()->create([
            'slug' => 'faro-de-chipiona-social',
            'title' => ['es' => 'El Faro de Chipiona', 'en' => 'Chipiona Lighthouse'],
            'image' => 'news/portada-faro.webp',
            'published_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://api.telegram.org/bot123456789:TEST_SECRET_TOKEN/sendPhoto' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 555],
            ], 200),
        ]);

        $this->artisan('social:dispatch')
            ->assertExitCode(0);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return str_contains($request->url(), '/sendPhoto')
                && $request->isMultipart()
                && str_contains($request->body(), 'cover.jpg');
        });

        // Jamás se ha guardado ningún .jpg en disco
        $this->assertFalse(Storage::disk('public')->exists('news/portada-faro.jpg'));

        $pub = SocialPublication::where('publishable_type', Page::class)
            ->where('publishable_id', $page->id)
            ->firstOrFail();

        $this->assertSame(SocialPublicationStatus::Sent, $pub->status);
        $this->assertSame('555', $pub->external_id);
        $this->assertSame('https://t.me/desdechipiona/555', $pub->external_url);
    }

    public function test_failed_dispatch_records_error_and_retries_and_dry_run_is_readonly(): void
    {
        $this->enableTelegramSocialPublishing();
        Carbon::setTestNow(Carbon::parse('2026-12-28 13:00:00', 'Europe/Madrid'));

        $news = News::factory()->published()->create([
            'slug' => 'noticia-con-reintento',
            'image' => null,
            'published_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://api.telegram.org/*' => Http::sequence()
                ->push(['ok' => false, 'description' => 'Bad Gateway'], 500)
                ->push(['ok' => true, 'result' => ['message_id' => 777]], 200),
        ]);

        // --dry-run no envía HTTP ni cambia el estado en BD
        $this->artisan('social:dispatch', ['--dry-run' => true])->assertExitCode(0);
        Http::assertNothingSent();
        $this->assertSame(
            SocialPublicationStatus::Pending,
            SocialPublication::where('publishable_id', $news->id)->value('status')
        );

        // Fallo 500 de Telegram -> pasa a failed con attempts = 1
        $this->artisan('social:dispatch')->assertExitCode(0);

        $pub = SocialPublication::where('publishable_id', $news->id)->firstOrFail();
        $this->assertSame(SocialPublicationStatus::Failed, $pub->status);
        $this->assertSame(1, $pub->attempts);
        $this->assertStringContainsString('Bad Gateway', (string) $pub->last_error);

        // Pasados 15 minutos se reintenta y logra enviar
        Carbon::setTestNow(Carbon::parse('2026-12-28 13:15:00', 'Europe/Madrid'));
        $this->artisan('social:dispatch')->assertExitCode(0);

        $pub->refresh();
        $this->assertSame(SocialPublicationStatus::Sent, $pub->status);
        $this->assertSame(2, $pub->attempts);
        $this->assertNull($pub->last_error);
        $this->assertSame('777', $pub->external_id);
    }

    public function test_ingestion_api_supports_auto_share_and_proverb_published_at(): void
    {
        $this->enableTelegramSocialPublishing();
        Carbon::setTestNow(Carbon::parse('2026-12-28 15:00:00', 'Europe/Madrid'));

        $admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $token = $admin->createToken('test-social-ingest', ['content:write'])->plainTextToken;

        $futureIso = '2026-12-30T10:30:00+01:00';

        // Noticia con auto_share = false -> no encola
        $this->withToken($token)
            ->postJson('/api/v1/content/news', [
                'slug' => 'noticia-api-sin-redes',
                'title' => 'Noticia API sin redes',
                'content' => 'Contenido de prueba suficientemente largo para ingesta.',
                'status' => ContentStatus::Published->value,
                'auto_share' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.auto_share', false);

        $this->assertSame(0, SocialPublication::where('publishable_type', News::class)->count());

        // Refrán programado con published_at futuro y auto_share = true -> encola para la fecha programada
        $proverbResponse = $this->withToken($token)
            ->postJson('/api/v1/content/proverbs', [
                'text' => 'Con marea viva, los corrales relucen en Chipiona.',
                'meaning' => 'Dicho sobre las bajamares vivas en la costa.',
                'category' => 'mar',
                'status' => SuggestionStatus::Approved->value,
                'auto_share' => true,
                'published_at' => $futureIso,
            ])
            ->assertCreated()
            ->assertJsonPath('data.auto_share', true);

        $proverbId = (int) $proverbResponse->json('data.id');
        $pub = SocialPublication::where('publishable_type', Proverb::class)
            ->where('publishable_id', $proverbId)
            ->firstOrFail();

        $this->assertSame(SocialPublicationStatus::Pending, $pub->status);
        $this->assertSame('2026-12-30 10:30:00', $pub->scheduled_for->timezone('Europe/Madrid')->format('Y-m-d H:i:s'));
    }

    public function test_admin_can_access_social_publications_panel_and_standard_user_cannot(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $user = User::factory()->create(['role' => Role::User, 'is_active' => true]);

        $this->actingAs($admin)
            ->get('/admin/social-publications')
            ->assertOk();

        $this->actingAs($user)
            ->get('/admin/social-publications')
            ->assertForbidden();
    }

    public function test_stale_processing_row_recovers_and_dispatch_single_now_prevents_double_send(): void
    {
        $this->enableTelegramSocialPublishing();
        Carbon::setTestNow(Carbon::parse('2026-12-28 14:00:00', 'Europe/Madrid'));

        $news = News::factory()->published()->create([
            'slug' => 'noticia-recuperable',
            'image' => null,
            'published_at' => now()->subHour(),
        ]);

        $pub = SocialPublication::where('publishable_type', News::class)
            ->where('publishable_id', $news->id)
            ->firstOrFail();

        // Simulamos un crash que dejó la fila atascada en `processing` hace 15 minutos
        $pub->forceFill([
            'status' => SocialPublicationStatus::Processing,
            'updated_at' => now()->subMinutes(15),
        ])->saveQuietly();

        Http::fake([
            'https://api.telegram.org/bot123456789:TEST_SECRET_TOKEN/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 901],
            ], 200),
        ]);

        $service = app(SocialPublicationService::class);
        $summary = $service->dispatchPending();

        $this->assertSame(1, $summary['sent']);
        $this->assertSame(SocialPublicationStatus::Sent, $pub->fresh()->status);

        // Un segundo intento manual sobre la misma fila ya enviada se rechaza atómicamente sin disparar HTTP
        $second = $service->dispatchSingleNow($pub->fresh());
        $this->assertFalse($second->success);
        Http::assertSentCount(1);
    }

    public function test_manual_enqueue_overrides_auto_share_false_and_future_publish_reschedules_instead_of_skipping(): void
    {
        $this->enableTelegramSocialPublishing();
        Carbon::setTestNow(Carbon::parse('2026-12-28 15:00:00', 'Europe/Madrid'));

        $news = News::factory()->published()->create([
            'slug' => 'noticia-historica-manual',
            'image' => null,
            'auto_share' => false,
            'published_at' => now()->subDays(5),
        ]);

        $service = app(SocialPublicationService::class);
        $pub = $service->enqueueManual($news, SocialChannel::Telegram);

        $this->assertTrue((bool) $news->fresh()->auto_share);
        $this->assertSame(SocialPublicationStatus::Pending, $pub->status);

        Http::fake([
            'https://api.telegram.org/bot123456789:TEST_SECRET_TOKEN/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 902],
            ], 200),
        ]);

        $result = $service->dispatchPending();
        $this->assertSame(1, $result['sent']);
        $this->assertSame(SocialPublicationStatus::Sent, $pub->fresh()->status);

        // Contenido programado a futuro con scheduled_for adelantado -> se reprograma a pending, no se omite
        $futureDate = Carbon::parse('2026-12-29 11:00:00', 'Europe/Madrid');
        $futureNews = News::factory()->published()->create([
            'slug' => 'noticia-futura-reajustable',
            'image' => null,
            'published_at' => $futureDate,
            'auto_share' => true,
        ]);
        $futurePub = SocialPublication::where('publishable_id', $futureNews->id)->firstOrFail();
        $futurePub->update(['scheduled_for' => now()->subMinute()]);

        $rescheduleResult = $service->dispatchPending(force: true);
        $this->assertSame(0, $rescheduleResult['sent']);
        $this->assertSame(0, $rescheduleResult['skipped']);
        $this->assertSame(SocialPublicationStatus::Pending, $futurePub->fresh()->status);
        $this->assertTrue($futurePub->fresh()->scheduled_for->equalTo($futureDate));
    }

    public function test_telegram_driver_keeps_valid_html_for_long_titles_and_falls_back_on_send_photo_400(): void
    {
        $webpBytes = null;
        if (function_exists('imagewebp') && function_exists('imagecreatefromwebp')) {
            $img = imagecreatetruecolor(32, 32);
            ob_start();
            imagewebp($img, null, 80);
            $webpBytes = (string) ob_get_clean();
            imagedestroy($img);
        } elseif (class_exists(\Imagick::class)) {
            $imagick = new \Imagick;
            $imagick->newImage(32, 32, new \ImagickPixel('#1e3a8a'));
            $imagick->setImageFormat('webp');
            $webpBytes = $imagick->getImageBlob();
            $imagick->clear();
            $imagick->destroy();
        }

        Storage::fake('public');
        $this->enableTelegramSocialPublishing();
        Carbon::setTestNow(Carbon::parse('2026-12-28 16:00:00', 'Europe/Madrid'));

        if (is_string($webpBytes) && $webpBytes !== '') {
            Storage::disk('public')->put('news/foto-rechazada.webp', $webpBytes);
        }

        $longTitle = str_repeat('Historia & <Archivo> de Chipiona ', 45);
        $news = News::factory()->published()->create([
            'slug' => 'noticia-titulo-largo-y-fallback',
            'title' => ['es' => $longTitle, 'en' => 'Long title'],
            'image' => is_string($webpBytes) ? 'news/foto-rechazada.webp' : null,
            'published_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://api.telegram.org/bot123456789:TEST_SECRET_TOKEN/sendPhoto' => Http::response([
                'ok' => false,
                'description' => 'Bad Request: PHOTO_INVALID_DIMENSIONS',
            ], 400),
            'https://api.telegram.org/bot123456789:TEST_SECRET_TOKEN/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 903],
            ], 200),
        ]);

        $this->artisan('social:dispatch')->assertExitCode(0);

        $pub = SocialPublication::where('publishable_id', $news->id)->firstOrFail();
        $this->assertSame(SocialPublicationStatus::Sent, $pub->status);
        $this->assertSame('903', $pub->external_id);

        // Verificar que las etiquetas <b> están perfectamente balanceadas
        $preview = (string) ($pub->payload['preview'] ?? '');
        $this->assertSame(substr_count($preview, '<b>'), substr_count($preview, '</b>'));
    }

    public function test_view_social_publication_proverb_future_page_link_and_rss_xml_sanitization(): void
    {
        $this->enableTelegramSocialPublishing();
        Carbon::setTestNow(Carbon::parse('2026-12-28 17:00:00', 'Europe/Madrid'));

        $futurePage = Page::factory()->published()->create([
            'slug' => 'ficha-futura-oculta',
            'title' => ['es' => 'Ficha futura oculta', 'en' => 'Future page'],
            'published_at' => now()->addDays(2),
        ]);
        $proverb = Proverb::factory()->approved()->create([
            'text' => 'Refrán con página futura enlazada.',
            'related_page_id' => $futurePage->id,
            'published_at' => now()->subHour(),
        ]);

        // ProverbController NO debe renderizar un enlace 404 a la página futura
        $this->get(route('proverbs.index'))
            ->assertOk()
            ->assertSee($proverb->text)
            ->assertDontSee(route('pages.show', $futurePage->slug), false);

        // RSS decodifica &nbsp; y limpia caracteres de control XML sin doble escape
        News::factory()->published()->create([
            'slug' => 'noticia-entidades-rss',
            'title' => ['es' => "Noticia\x07 con &nbsp; entidades", 'en' => 'Entities'],
            'excerpt' => ['es' => 'Texto&nbsp;limpio &ldquo;Chipiona&rdquo;', 'en' => 'Clean'],
            'published_at' => now()->subMinutes(10),
        ]);

        $feed = $this->get(route('feed.index'))->assertOk();
        $this->assertNotFalse(simplexml_load_string((string) $feed->getContent()));
        $feed->assertDontSee('&amp;nbsp;', false);

        // Vista detalle /admin/social-publications/{id} funciona sin LazyLoadingViolationException
        $admin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $pub = SocialPublication::where('publishable_type', Proverb::class)
            ->where('publishable_id', $proverb->id)
            ->firstOrFail();
        $pub->update(['payload' => null]);

        $this->actingAs($admin)
            ->get('/admin/social-publications/'.$pub->id)
            ->assertOk();

        // --force reintenta inmediatamente un envío fallido sin esperar cooldown
        $pub->update([
            'status' => SocialPublicationStatus::Failed,
            'attempts' => 1,
            'last_attempt_at' => now(),
        ]);
        Http::fake([
            'https://api.telegram.org/bot123456789:TEST_SECRET_TOKEN/sendMessage' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 904],
            ], 200),
        ]);

        $this->artisan('social:dispatch', ['--force' => true])->assertExitCode(0);
        $this->assertSame(SocialPublicationStatus::Sent, $pub->fresh()->status);
    }
}
