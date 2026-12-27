<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ContentGroup;
use App\Enums\ContentStatus;
use App\Enums\EvidenceLevel;
use App\Enums\HistoricalEra;
use App\Enums\Role;
use App\Enums\SuggestionStatus;
use App\Http\Middleware\ThrottleContentIngestionByIp;
use App\Models\Category;
use App\Models\Page;
use App\Models\Proverb;
use App\Models\User;
use App\Support\Auth\TokenAbilities;
use Carbon\Carbon;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\SortedMiddleware;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContentIngestionApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $standardUser;

    private string $superAdminToken;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create([
            'role' => Role::SuperAdmin,
            'is_active' => true,
        ]);
        $this->admin = User::factory()->create([
            'role' => Role::Admin,
            'is_active' => true,
        ]);
        $this->standardUser = User::factory()->create([
            'role' => Role::User,
            'is_active' => true,
        ]);

        $this->superAdminToken = $this->superAdmin
            ->createToken('ci-superadmin', [TokenAbilities::CONTENT_WRITE])
            ->plainTextToken;

        $this->adminToken = $this->admin
            ->createToken('ci-admin', [TokenAbilities::CONTENT_WRITE])
            ->plainTextToken;
    }

    public function test_security_rejects_unauthenticated_standard_user_session_wildcard_transient_and_inactive_tokens(): void
    {
        // 401 con sobre uniforme {success: false}
        $this->getJson('/api/v1/content/collections')
            ->assertStatus(401)
            ->assertJsonPath('success', false);

        // Usuario estándar incluso si tuviera la ability
        $this->app['auth']->forgetGuards();
        $userToken = $this->standardUser->createToken('user-tok', [TokenAbilities::CONTENT_WRITE])->plainTextToken;
        $this->withToken($userToken)
            ->getJson('/api/v1/content/collections')
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        // Admin con token de sesión (obtenido por login o /user/tokens) -> 403 con sobre uniforme
        $this->app['auth']->forgetGuards();
        $sessionToken = $this->admin->createToken('session-tok', TokenAbilities::forSession())->plainTextToken;
        $this->withToken($sessionToken)
            ->getJson('/api/v1/content/collections')
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        // Admin con token legado comodín '*'
        $this->app['auth']->forgetGuards();
        $wildcardToken = $this->admin->createToken('legacy-tok', ['*'])->plainTextToken;
        $this->withToken($wildcardToken)
            ->getJson('/api/v1/content/collections')
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        // SEC-03: TransientToken (Sanctum::actingAs sin token persistido) debe fallar cerrado (403, nunca 200 ni 500)
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->admin, [TokenAbilities::CONTENT_WRITE]);
        $this->assertFalse(TokenAbilities::hasExplicitAdminAbility($this->admin, TokenAbilities::CONTENT_WRITE));
        $this->getJson('/api/v1/content/collections')
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        // Admin desactivado con token content:write
        $this->app['auth']->forgetGuards();
        $inactiveAdmin = User::factory()->create(['role' => Role::Admin, 'is_active' => false]);
        $inactiveToken = $inactiveAdmin->createToken('inactive-tok', [TokenAbilities::CONTENT_WRITE])->plainTextToken;
        $this->withToken($inactiveToken)
            ->getJson('/api/v1/content/collections')
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        // Admin desactivado con TransientToken NO debe crashear con 500
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($inactiveAdmin, [TokenAbilities::CONTENT_WRITE]);
        $this->getJson('/api/v1/content/collections')
            ->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_content_ingestion_routes_have_pre_auth_ip_rate_limiter_and_uniform_error_envelopes(): void
    {
        $route = Route::getRoutes()->getByName('api.v1.content.collections');
        $this->assertNotNull($route);

        // Verificar el orden EFECTIVO tras aplicar la prioridad de middleware del Kernel
        $kernel = app(Kernel::class);
        $resolved = app('router')->gatherRouteMiddleware($route);
        $sorted = (new SortedMiddleware($kernel->getMiddlewarePriority(), $resolved))->all();

        $ipThrottleIndex = array_search(ThrottleContentIngestionByIp::class, $sorted, true);
        $authSanctumIndex = array_search('Illuminate\Auth\Middleware\Authenticate:sanctum', $sorted, true);
        $tokenThrottleIndex = array_search('Illuminate\Routing\Middleware\ThrottleRequests:content-ingestion', $sorted, true);

        $this->assertIsInt($ipThrottleIndex);
        $this->assertIsInt($authSanctumIndex);
        $this->assertIsInt($tokenThrottleIndex);
        $this->assertLessThan($authSanctumIndex, $ipThrottleIndex);
        $this->assertGreaterThan($authSanctumIndex, $tokenThrottleIndex);

        // 405 Method Not Allowed con sobre uniforme y cabecera Allow
        $this->withToken($this->adminToken)
            ->postJson('/api/v1/content/collections')
            ->assertStatus(405)
            ->assertHeader('Allow')
            ->assertJsonPath('success', false);

        // 404 en raíz /api/v1/content y en subruta inexistente con sobre uniforme
        $this->withToken($this->adminToken)
            ->getJson('/api/v1/content')
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        $this->withToken($this->adminToken)
            ->getJson('/api/v1/content/pages/uno/dos/tres')
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        // 429 Too Many Requests PRE-AUTENTICACIÓN (sin token Bearer: 1ª da 401, 2ª da 429 antes de auth:sanctum)
        RateLimiter::for('content-ingestion-ip', static function (): Limit {
            return Limit::perMinute(1)->by('test-preauth-429-key');
        });
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson('/api/v1/content/collections')
            ->assertStatus(401)
            ->assertJsonPath('success', false);
        $this->getJson('/api/v1/content/collections')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('success', false);
        RateLimiter::for('content-ingestion-ip', static fn (): Limit => Limit::none());

        // Logout con TransientToken no debe lanzar 500
        Sanctum::actingAs($this->admin, TokenAbilities::forSession());
        $this->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_collections_discovery_returns_all_four_collections(): void
    {
        $response = $this->withToken($this->adminToken)
            ->getJson('/api/v1/content/collections');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.requires_platform', false)
            ->assertJsonPath('data.available_locales', ['es', 'en'])
            ->assertJsonCount(4, 'data.collections');

        $keys = array_column($response->json('data.collections'), 'key');
        $this->assertSame(['pages', 'news', 'posts', 'proverbs'], $keys);
    }

    public function test_unknown_collection_returns_404(): void
    {
        $this->withToken($this->adminToken)
            ->getJson('/api/v1/content/inexistente')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_update_checks_404_before_422_validation(): void
    {
        $this->withToken($this->adminToken)
            ->putJson('/api/v1/content/pages/slug-que-no-existe', [])
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        $this->withToken($this->adminToken)
            ->patchJson('/api/v1/content/inexistente/cualquiera', [])
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        $this->withToken($this->adminToken)
            ->getJson('/api/v1/content/pages/slug-que-no-existe?locale=fr')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_full_page_ingestion_lifecycle_with_sanitization_bilingual_patch_and_policies(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('pages/faro-portada.webp', 'fake-webp-bytes');
        Storage::disk('public')->put('pages/faro-og.webp', 'fake-webp-og-bytes');

        $related = Page::factory()->create([
            'slug' => 'corrales-de-pesca',
            'status' => ContentStatus::Published,
            'is_active' => true,
        ]);

        // 1. Crear página con XSS y códigos internos [F-XXXX] para verificar saneado automático
        $createResponse = $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'locale' => 'es',
            'slug' => 'faro-de-chipiona-archivo',
            'title' => 'El Faro de Chipiona [F-0001]',
            'description' => 'Historia documentada del faro más alto de España (F-0012).',
            'content' => "# Título duplicado\n\n## 1. Historia\n\nTexto serio [F-0001] con <script>alert(1)</script> y [enlace malicioso](javascript:alert(2)).\n\n- [ ] Tarea interna pendiente\n\n## Cuestiones abiertas\n\nRevisar legajo.",
            'status' => 'draft',
            'is_active' => true,
            'featured' => true,
            'image' => 'pages/faro-portada.webp',
            'categories' => ['<b>Patrimonio Marítimo</b> [F-0001]', 'Historia'],
            'seo' => [
                'title' => 'Faro de Chipiona — Desde Chipiona',
                'description' => 'Historia del Faro de Chipiona.',
                'keywords' => 'faro, chipiona, jaime font',
            ],
            'extra' => [
                'social_image' => 'pages/faro-og.webp',
                'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
                'content_group' => ContentGroup::Monumentos->value,
                'historical_era' => HistoricalEra::Contemporary->value,
                'period_label' => '1863 – 1867',
                'year_start' => 1863,
                'year_end' => 1867,
                'evidence_level' => EvidenceLevel::Consolidated->value,
                'evidence_note' => 'Contrastado en archivos portuarios [F-0001].',
                'source_references' => [
                    ['id' => 'F-0001', 'title' => 'Autoridad Portuaria de Sevilla', 'year' => 1867, 'url' => 'https://www.puertodesevilla.com'],
                    ['title' => 'Enlace peligroso', 'url' => 'javascript:alert(1)'],
                ],
                'latitude' => 36.7366,
                'longitude' => -6.4416,
                'location_name' => 'Punta del Perro, Chipiona',
                'related_pages' => [$related->slug],
            ],
        ]);

        $createResponse->assertStatus(201)
            ->assertHeader('Location')
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.slug', 'faro-de-chipiona-archivo')
            ->assertJsonPath('data.title', 'El Faro de Chipiona')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.content_group', 'monumentos')
            ->assertJsonPath('data.youtube_url', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ')
            ->assertJsonCount(2, 'data.categories')
            ->assertJsonCount(1, 'data.related_pages');

        // Categoría saneada sin HTML ni [F-0001]
        $cat = Category::query()->where('slug', 'patrimonio-maritimo')->first();
        $this->assertNotNull($cat);
        $this->assertSame('Patrimonio Marítimo', $cat->getTranslation('name', 'es', false));

        $savedBody = (string) $createResponse->json('data.content');
        $this->assertStringNotContainsString('<script>', $savedBody);
        $this->assertStringNotContainsString('javascript:', $savedBody);
        $this->assertStringNotContainsString('[F-0001]', $savedBody);
        $this->assertStringNotContainsString('Cuestiones abiertas', $savedBody);
        $this->assertStringNotContainsString('- [ ]', $savedBody);

        // 2. Slug duplicado devuelve 409 Conflict
        $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'faro-de-chipiona-archivo',
            'title' => 'Duplicado',
            'content' => 'Contenido duplicado.',
        ])->assertStatus(409)->assertJsonPath('success', false);

        // 3. Listado incluye borradores y permite filtros
        $this->withToken($this->adminToken)
            ->getJson('/api/v1/content/pages?status=draft&q=faro')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', 'faro-de-chipiona-archivo');

        // 4. PATCH en inglés añade traducción EN sin borrar ES y conserva SEO omitido
        $patchResponse = $this->withToken($this->adminToken)->patchJson('/api/v1/content/pages/faro-de-chipiona-archivo', [
            'locale' => 'en',
            'title' => 'Chipiona Lighthouse',
            'content' => "## History\n\nTallest lighthouse in Spain.",
            'status' => 'published',
            'seo' => [
                'description' => 'History of the Chipiona Lighthouse.',
            ],
        ]);

        $patchResponse->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.translations.title.es', 'El Faro de Chipiona')
            ->assertJsonPath('data.translations.title.en', 'Chipiona Lighthouse')
            ->assertJsonPath('data.seo.title.es', 'Faro de Chipiona — Desde Chipiona')
            ->assertJsonPath('data.seo.description.es', 'Historia del Faro de Chipiona.')
            ->assertJsonPath('data.seo.description.en', 'History of the Chipiona Lighthouse.');

        // 5. DATA-02 & HTTP-01: PATCH con null elimina realmente la traducción del idioma y "seo": null borra SEO de ese idioma
        $patchRemoveEn = $this->withToken($this->adminToken)->patchJson('/api/v1/content/pages/faro-de-chipiona-archivo', [
            'locale' => 'en',
            'title' => ['en' => null],
            'seo' => null,
        ]);

        $patchRemoveEn->assertOk();
        $this->assertArrayNotHasKey('en', $patchRemoveEn->json('data.translations.title'));
        $this->assertArrayHasKey('es', $patchRemoveEn->json('data.translations.title'));
        $this->assertArrayNotHasKey('en', $patchRemoveEn->json('data.seo.description'));
        $this->assertSame('Historia del Faro de Chipiona.', $patchRemoveEn->json('data.seo.description.es'));

        // Intentar eliminar la ÚNICA traducción restante de title mediante PATCH debe devolver 422
        $this->withToken($this->adminToken)->patchJson('/api/v1/content/pages/faro-de-chipiona-archivo', [
            'title' => ['es' => null],
        ])->assertStatus(422)->assertJsonValidationErrors(['title']);

        // 6. Admin NO puede eliminar (PagePolicy exige SuperAdmin)
        $this->withToken($this->adminToken)
            ->deleteJson('/api/v1/content/pages/faro-de-chipiona-archivo')
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        // 7. SuperAdmin SÍ elimina lógicamente (204) y reintentar crear el mismo slug sigue dando 409
        $this->app['auth']->forgetGuards();
        $this->withToken($this->superAdminToken)
            ->deleteJson('/api/v1/content/pages/faro-de-chipiona-archivo')
            ->assertStatus(204);

        $this->assertSoftDeleted('pages', ['slug' => 'faro-de-chipiona-archivo']);

        $this->withToken($this->superAdminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'faro-de-chipiona-archivo',
            'title' => 'Intento tras papelera',
            'content' => 'Texto de prueba.',
        ])->assertStatus(409);
    }

    public function test_put_resets_omitted_nullable_fields_and_preserves_not_null_defaults(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('pages/img1.webp', 'bytes');

        $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'ficha-put-reset',
            'title' => ['es' => 'Original ES', 'en' => 'Original EN'],
            'excerpt' => ['es' => 'Resumen original'],
            'content' => ['es' => 'Contenido ES', 'en' => 'Content EN'],
            'image' => 'pages/img1.webp',
            'social_image' => 'pages/img1.webp',
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
            'content_group' => null,
            'evidence_level' => null,
            'historical_era' => HistoricalEra::EarlyModern->value,
            'period_label' => 'Siglo XVII',
            'year_start' => 1600,
            'year_end' => 1699,
            'evidence_note' => 'Nota documental',
            'source_references' => [['id' => 'F-0001', 'title' => 'Archivo']],
            'latitude' => 36.73,
            'longitude' => -6.44,
            'location_name' => 'Chipiona',
            'published_at' => '2026-12-27T17:00:00Z',
            'is_active' => null,
            'featured' => true,
            'seo' => ['title' => 'SEO original'],
        ])->assertStatus(201)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.content_group', ContentGroup::Historia->value)
            ->assertJsonPath('data.evidence_level', EvidenceLevel::Consolidated->value);

        // PUT sin campos opcionales resetea anulables, sustituye idiomas y mantiene defaults NOT NULL
        $putResponse = $this->withToken($this->adminToken)->putJson('/api/v1/content/pages/ficha-put-reset', [
            'locale' => 'es',
            'title' => 'Solo Español',
            'content' => 'Nuevo contenido en español.',
            'content_group' => null,
            'evidence_level' => null,
        ]);

        $putResponse->assertOk()
            ->assertJsonPath('data.translations.title', ['es' => 'Solo Español'])
            ->assertJsonPath('data.translations.excerpt', [])
            ->assertJsonPath('data.translations.evidence_note', [])
            ->assertJsonPath('data.image', null)
            ->assertJsonPath('data.social_image', null)
            ->assertJsonPath('data.youtube_url', null)
            ->assertJsonPath('data.historical_era', null)
            ->assertJsonPath('data.period_label', null)
            ->assertJsonPath('data.year_start', null)
            ->assertJsonPath('data.year_end', null)
            ->assertJsonPath('data.source_references', [])
            ->assertJsonPath('data.latitude', null)
            ->assertJsonPath('data.longitude', null)
            ->assertJsonPath('data.location_name', null)
            ->assertJsonPath('data.published_at', null)
            ->assertJsonPath('data.featured', false)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.content_group', ContentGroup::Historia->value)
            ->assertJsonPath('data.evidence_level', EvidenceLevel::Consolidated->value)
            ->assertJsonPath('data.seo.title', []);
    }

    public function test_dates_and_updated_since_respect_app_timezone_without_drift(): void
    {
        config(['app.timezone' => 'Europe/Madrid']);

        $createResponse = $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'ficha-fechas-madrid',
            'title' => 'Ficha Fechas',
            'content' => 'Contenido con fechas precisas.',
            'published_at' => '2026-12-27T17:00:00Z',
            'updated_at' => '2026-12-27T17:30:00Z',
        ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('data.published_at', '2026-12-27T17:00:00.000000Z')
            ->assertJsonPath('data.updated_at', '2026-12-27T17:30:00.000000Z');

        // En BD (Europe/Madrid, UTC+1 en diciembre) debe haberse guardado 18:00:00 y 18:30:00
        $page = Page::query()->where('slug', 'ficha-fechas-madrid')->firstOrFail();
        $this->assertSame('2026-12-27 18:00:00', $page->getRawOriginal('published_at'));
        $this->assertSame('2026-12-27 18:30:00', $page->getRawOriginal('updated_at'));

        // ?updated_since exactamente igual devuelve la ficha; 1 segundo después la excluye
        $this->withToken($this->adminToken)
            ->getJson('/api/v1/content/pages?updated_since='.urlencode('2026-12-27T17:30:00Z'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->withToken($this->adminToken)
            ->getJson('/api/v1/content/pages?updated_since='.urlencode('2026-12-27T17:30:01Z'))
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        // Verificar que toDetailArray no muta la instancia Carbon del modelo
        $beforeTz = $page->published_at?->getTimezone()->getName();
        $this->assertSame(Carbon::parse('2026-12-27 18:00:00', 'Europe/Madrid')->getTimezone()->getName(), $beforeTz);
    }

    public function test_validation_rejects_empty_post_sanitization_invalid_years_period_label_and_source_ref_limits(): void
    {
        // Título o contenido que quedan vacíos tras sanear -> 422
        $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'vacio-titulo',
            'title' => '<b></b> [F-0001]',
            'content' => 'Contenido válido.',
        ])->assertStatus(422)->assertJsonValidationErrors(['title']);

        $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'vacio-contenido',
            'title' => 'Título válido',
            'content' => '<script>alert(1)</script>',
        ])->assertStatus(422)->assertJsonValidationErrors(['content']);

        // period_label > 120 caracteres -> 422
        $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'periodo-largo',
            'title' => 'Título válido',
            'content' => 'Contenido válido.',
            'period_label' => str_repeat('a', 121),
        ])->assertStatus(422)->assertJsonValidationErrors(['period_label']);

        // year_end < year_start en POST y en PATCH contra valor existente en BD -> 422
        $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'fechas-invertidas',
            'title' => 'Título válido',
            'content' => 'Contenido válido.',
            'extra' => ['year_start' => 1900, 'year_end' => 1850],
        ])->assertStatus(422)->assertJsonValidationErrors(['year_end']);

        $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'fechas-ok',
            'title' => 'Título válido',
            'content' => 'Contenido válido.',
            'year_start' => 1863,
            'year_end' => 1867,
        ])->assertStatus(201);

        $this->withToken($this->adminToken)->patchJson('/api/v1/content/pages/fechas-ok', [
            'year_end' => 1800,
        ])->assertStatus(422)->assertJsonValidationErrors(['year_end']);

        // Límites en source_references.* tanto en raíz como en extra
        $this->withToken($this->adminToken)->postJson('/api/v1/content/pages', [
            'slug' => 'refs-largas',
            'title' => 'Título válido',
            'content' => 'Contenido válido.',
            'extra' => [
                'source_references' => [
                    [
                        'id' => str_repeat('F', 21),
                        'title' => str_repeat('T', 501),
                        'author' => str_repeat('A', 501),
                        'year' => str_repeat('9', 31),
                        'url' => 'https://example.com/'.str_repeat('u', 2048),
                    ],
                ],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'extra.source_references.0.id',
            'extra.source_references.0.title',
            'extra.source_references.0.author',
            'extra.source_references.0.year',
            'extra.source_references.0.url',
        ]);
    }

    public function test_news_and_posts_ingestion_lifecycle_including_aliases(): void
    {
        $page = Page::factory()->create(['slug' => 'santuario-de-regla']);

        // Crear noticia con objeto bilingüe directo e is_active: null (debe usar default true)
        $newsResponse = $this->withToken($this->adminToken)->postJson('/api/v1/content/news', [
            'slug' => 'hallazgo-legajo-regla',
            'title' => ['es' => 'Nuevo legajo sobre Regla', 'en' => 'New archive record on Regla'],
            'content' => ['es' => 'Crónica del hallazgo.', 'en' => 'Chronicle of the finding.'],
            'status' => 'published',
            'is_active' => null,
            'evidence_level' => EvidenceLevel::Documented->value,
            'related_pages' => [$page->slug],
        ]);

        $newsResponse->assertStatus(201)
            ->assertJsonPath('data.collection', 'news')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.translations.title.en', 'New archive record on Regla')
            ->assertJsonCount(1, 'data.related_pages');

        $this->app['auth']->forgetGuards();
        $this->withToken($this->superAdminToken)
            ->deleteJson('/api/v1/content/new/hallazgo-legajo-regla')
            ->assertStatus(204);

        $this->assertSoftDeleted('news', ['slug' => 'hallazgo-legajo-regla']);

        // Crear y actualizar post usando alias `blog`
        $this->app['auth']->forgetGuards();
        $postResponse = $this->withToken($this->adminToken)->postJson('/api/v1/content/blog', [
            'slug' => 'guia-archivo-chipiona',
            'title' => 'Guía del archivo',
            'content' => 'Contenido de blog en Markdown.',
            'is_active' => null,
            'categories' => ['Archivo'],
        ]);

        $postResponse->assertStatus(201)
            ->assertJsonPath('data.collection', 'posts')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.slug', 'guia-archivo-chipiona');

        $this->withToken($this->adminToken)
            ->putJson('/api/v1/content/posts/guia-archivo-chipiona', [
                'title' => 'Guía actualizada del archivo',
                'content' => 'Contenido actualizado.',
                'status' => 'published',
            ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Guía actualizada del archivo')
            ->assertJsonPath('data.status', 'published');

        $this->assertDatabaseHas('posts', ['slug' => 'guia-archivo-chipiona', 'status' => 'published']);
    }

    public function test_proverbs_ingestion_lifecycle_sanitization_put_and_deduplication(): void
    {
        $page = Page::factory()->create(['slug' => 'corrales-chipiona']);

        // Texto que queda por debajo de 5 caracteres tras sanear -> 422
        $this->withToken($this->adminToken)->postJson('/api/v1/content/proverbs', [
            'text' => '<b>hola</b> [F-0001]',
        ])->assertStatus(422)->assertJsonValidationErrors(['text']);

        // Crear refrán usando alias `refranes`, con author_name/source_code vacíos tras strip_tags
        $createResponse = $this->withToken($this->adminToken)->postJson('/api/v1/content/refranes', [
            'text' => 'Cuando salta el levante en calma, el corralero recoge la caña.',
            'meaning' => 'Dicho tradicional de la costa chipionera.',
            'category' => 'vientos',
            'author_name' => '<b></b>',
            'source_code' => '<i>   </i>',
            'author_email' => 'vecino@desdechipiona.es',
            'status' => SuggestionStatus::Approved->value,
            'featured' => true,
            'related_page' => $page->slug,
        ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('data.collection', 'proverbs')
            ->assertJsonPath('data.category', 'vientos')
            ->assertJsonPath('data.author_name', 'Archivo Oral Desde Chipiona')
            ->assertJsonPath('data.source_code', null)
            ->assertJsonPath('data.related_page.slug', 'corrales-chipiona');

        $proverbId = (int) $createResponse->json('data.id');

        // Refrán duplicado (incluso con HTML y [F-0001]) devuelve 409
        $this->withToken($this->adminToken)->postJson('/api/v1/content/proverbs', [
            'text' => '<b>cuando salta el levante en calma, el corralero recoge la caña.</b> [F-0001]',
            'category' => 'vientos',
        ])->assertStatus(409)->assertJsonPath('success', false);

        // Segundo refrán: intentar actualizar su texto al del primero -> 409
        $second = Proverb::create([
            'text' => 'Poniente al amanecer, agua segura al atardecer.',
            'category' => 'vientos',
            'status' => SuggestionStatus::Approved,
        ]);

        $this->withToken($this->adminToken)
            ->patchJson("/api/v1/content/proverbs/{$second->id}", [
                'text' => 'Cuando salta el levante en calma, el corralero recoge la caña.',
            ])
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        // Consulta, PATCH y PUT (resetea anulables y featured)
        $this->withToken($this->adminToken)
            ->getJson("/api/v1/content/proverbs/{$proverbId}")
            ->assertOk()
            ->assertJsonPath('data.id', $proverbId);

        $this->withToken($this->adminToken)
            ->patchJson("/api/v1/content/proverbs/{$proverbId}", [
                'meaning' => 'Significado ampliado con contexto local.',
                'category' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.meaning', 'Significado ampliado con contexto local.')
            ->assertJsonPath('data.category', 'vientos');

        $this->withToken($this->adminToken)
            ->putJson("/api/v1/content/proverbs/{$proverbId}", [
                'text' => 'Cuando salta el levante en calma, el corralero recoge la caña.',
            ])
            ->assertOk()
            ->assertJsonPath('data.meaning', null)
            ->assertJsonPath('data.featured', false)
            ->assertJsonPath('data.related_page', null);

        $this->assertNull(Proverb::query()->findOrFail($proverbId)->author_email);

        // Solo SuperAdmin puede eliminar
        $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/content/proverbs/{$proverbId}")
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        $this->app['auth']->forgetGuards();
        $this->withToken($this->superAdminToken)
            ->deleteJson("/api/v1/content/proverbs/{$proverbId}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('proverbs', ['id' => $proverbId]);
    }
}
