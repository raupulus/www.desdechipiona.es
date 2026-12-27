<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ContentGroup;
use App\Enums\ContentStatus;
use App\Enums\EvidenceLevel;
use App\Enums\HistoricalEra;
use App\Enums\Role;
use App\Enums\SuggestionStatus;
use App\Models\Page;
use App\Models\Post;
use App\Models\User;
use App\Support\Auth\TokenAbilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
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

    public function test_security_rejects_unauthenticated_standard_user_session_wildcard_and_inactive_tokens(): void
    {
        $this->getJson('/api/v1/content/collections')->assertStatus(401);

        // Usuario estándar incluso si tuviera la ability
        $this->app['auth']->forgetGuards();
        $userToken = $this->standardUser->createToken('user-tok', [TokenAbilities::CONTENT_WRITE])->plainTextToken;
        $this->withToken($userToken)->getJson('/api/v1/content/collections')->assertStatus(403);

        // Admin con token de sesión (obtenido por login o /user/tokens)
        $this->app['auth']->forgetGuards();
        $sessionToken = $this->admin->createToken('session-tok', TokenAbilities::forSession())->plainTextToken;
        $this->withToken($sessionToken)->getJson('/api/v1/content/collections')->assertStatus(403);

        // Admin con token legado comodín '*'
        $this->app['auth']->forgetGuards();
        $wildcardToken = $this->admin->createToken('legacy-tok', ['*'])->plainTextToken;
        $this->withToken($wildcardToken)->getJson('/api/v1/content/collections')->assertStatus(403);

        // Admin desactivado con token content:write
        $this->app['auth']->forgetGuards();
        $inactiveAdmin = User::factory()->create(['role' => Role::Admin, 'is_active' => false]);
        $inactiveToken = $inactiveAdmin->createToken('inactive-tok', [TokenAbilities::CONTENT_WRITE])->plainTextToken;
        $this->withToken($inactiveToken)->getJson('/api/v1/content/collections')->assertStatus(403);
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
            'categories' => ['Patrimonio Marítimo', 'Historia'],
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
        ])->assertStatus(409);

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
            'content' => '## History\n\nTallest lighthouse in Spain.',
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

        // 5. Admin NO puede eliminar (PagePolicy exige SuperAdmin)
        $this->withToken($this->adminToken)
            ->deleteJson('/api/v1/content/pages/faro-de-chipiona-archivo')
            ->assertStatus(403);

        // 6. SuperAdmin SÍ elimina lógicamente (204) y reintentar crear el mismo slug sigue dando 409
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

    public function test_news_and_posts_ingestion_lifecycle_including_aliases(): void
    {
        $page = Page::factory()->create(['slug' => 'santuario-de-regla']);

        // Crear noticia con objeto bilingüe directo
        $newsResponse = $this->withToken($this->adminToken)->postJson('/api/v1/content/news', [
            'slug' => 'hallazgo-legajo-regla',
            'title' => ['es' => 'Nuevo legajo sobre Regla', 'en' => 'New archive record on Regla'],
            'content' => ['es' => 'Crónica del hallazgo.', 'en' => 'Chronicle of the finding.'],
            'status' => 'published',
            'evidence_level' => EvidenceLevel::Documented->value,
            'related_pages' => [$page->slug],
        ]);

        $newsResponse->assertStatus(201)
            ->assertJsonPath('data.collection', 'news')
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
            'categories' => ['Archivo'],
        ]);

        $postResponse->assertStatus(201)
            ->assertJsonPath('data.collection', 'posts')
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

    public function test_proverbs_ingestion_lifecycle_and_deduplication(): void
    {
        $page = Page::factory()->create(['slug' => 'corrales-chipiona']);

        // Crear refrán usando alias `refranes`
        $createResponse = $this->withToken($this->adminToken)->postJson('/api/v1/content/refranes', [
            'text' => 'Cuando salta el levante en calma, el corralero recoge la caña.',
            'meaning' => 'Dicho tradicional de la costa chipionera.',
            'category' => 'vientos',
            'status' => SuggestionStatus::Approved->value,
            'featured' => true,
            'related_page' => $page->slug,
        ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('data.collection', 'proverbs')
            ->assertJsonPath('data.category', 'vientos')
            ->assertJsonPath('data.related_page.slug', 'corrales-chipiona');

        $proverbId = (int) $createResponse->json('data.id');

        // Refrán duplicado devuelve 409
        $this->withToken($this->adminToken)->postJson('/api/v1/content/proverbs', [
            'text' => 'cuando salta el levante en calma, el corralero recoge la caña.',
            'category' => 'vientos',
        ])->assertStatus(409);

        // Consulta y PATCH
        $this->withToken($this->adminToken)
            ->getJson("/api/v1/content/proverbs/{$proverbId}")
            ->assertOk()
            ->assertJsonPath('data.id', $proverbId);

        $this->withToken($this->adminToken)
            ->patchJson("/api/v1/content/proverbs/{$proverbId}", [
                'meaning' => 'Significado ampliado con contexto local.',
            ])
            ->assertOk()
            ->assertJsonPath('data.meaning', 'Significado ampliado con contexto local.');

        // Solo SuperAdmin puede eliminar
        $this->withToken($this->adminToken)
            ->deleteJson("/api/v1/content/proverbs/{$proverbId}")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withToken($this->superAdminToken)
            ->deleteJson("/api/v1/content/proverbs/{$proverbId}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('proverbs', ['id' => $proverbId]);
    }
}
