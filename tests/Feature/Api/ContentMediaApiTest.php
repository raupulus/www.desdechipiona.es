<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Models\Category;
use App\Models\News;
use App\Models\Page;
use App\Models\Post;
use App\Models\Section;
use App\Models\Slide;
use App\Models\User;
use App\Support\Auth\TokenAbilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Imagick;
use ImagickPixel;
use Tests\TestCase;

class ContentMediaApiTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;

    private string $superAdminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create([
            'role' => Role::Admin,
            'is_active' => true,
        ]);
        $superAdmin = User::factory()->create([
            'role' => Role::SuperAdmin,
            'is_active' => true,
        ]);

        $this->adminToken = $admin
            ->createToken('media-admin', [TokenAbilities::CONTENT_WRITE])
            ->plainTextToken;

        $this->superAdminToken = $superAdmin
            ->createToken('media-superadmin', [TokenAbilities::CONTENT_WRITE])
            ->plainTextToken;
    }

    public function test_upload_converts_png_to_webp_admin_cannot_delete_and_superadmin_can_delete(): void
    {
        Storage::fake('public');

        $tmpPng = tempnam(sys_get_temp_dir(), 'chipiona-test-').'.png';
        $imagick = new Imagick;
        $imagick->newImage(160, 90, new ImagickPixel('#ea580c'));
        $imagick->setImageFormat('png');
        $imagick->writeImage($tmpPng);
        $imagick->clear();
        $imagick->destroy();

        $uploadedFile = new UploadedFile(
            path: $tmpPng,
            originalName: 'faro-chipiona.png',
            mimeType: 'image/png',
            test: true,
        );

        $uploadResponse = $this->withToken($this->adminToken)->post('/api/v1/content/media', [
            'file' => $uploadedFile,
            'directory' => 'pages',
            'name' => 'Faro de Chipiona Portada',
        ], ['Accept' => 'application/json']);

        @unlink($tmpPng);

        $uploadResponse->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.mime_type', 'image/webp')
            ->assertJsonPath('data.extension', 'webp')
            ->assertJsonPath('data.directory', 'pages')
            ->assertJsonPath('data.width', 160)
            ->assertJsonPath('data.height', 90);

        $path = (string) $uploadResponse->json('data.path');
        $this->assertStringStartsWith('pages/faro-de-chipiona-portada-', $path);
        $this->assertStringEndsWith('.webp', $path);
        Storage::disk('public')->assertExists($path);

        // Admin NO puede borrar medios (debe devolver 403 con sobre uniforme)
        $this->withToken($this->adminToken)
            ->deleteJson('/api/v1/content/media', ['path' => $path])
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        Storage::disk('public')->assertExists($path);

        // SuperAdmin SÍ puede borrar el archivo no referenciado
        $this->app['auth']->forgetGuards();
        $this->withToken($this->superAdminToken)
            ->deleteJson('/api/v1/content/media', ['path' => $path])
            ->assertStatus(204);

        Storage::disk('public')->assertMissing($path);
    }

    public function test_superadmin_cannot_delete_media_referenced_across_content_tables(): void
    {
        Storage::fake('public');

        $paths = [
            'page_image' => 'pages/ref-page-img.webp',
            'page_social' => 'pages/ref-page-social.webp',
            'page_content' => 'content/inline/ref-page-inline.webp',
            'news_image' => 'news/ref-news-img.webp',
            'post_image' => 'posts/ref-post-img.webp',
            'category_image' => 'pages/ref-cat-img.webp',
            'slide_vertical' => 'pages/ref-slide-v.webp',
            'section_image' => 'pages/ref-section-img.webp',
        ];

        foreach ($paths as $p) {
            Storage::disk('public')->put($p, 'webp-bytes');
        }

        Page::factory()->create([
            'image' => $paths['page_image'],
            'social_image' => $paths['page_social'],
            'content' => ['es' => 'Foto ![Faro](/storage/'.$paths['page_content'].')'],
        ]);
        News::factory()->create(['image' => $paths['news_image']]);
        Post::factory()->create(['image' => $paths['post_image']]);
        Category::factory()->create(['image' => $paths['category_image']]);
        Slide::factory()->create(['image' => 'pages/other.webp', 'image_vertical' => $paths['slide_vertical']]);
        Section::factory()->create(['image' => $paths['section_image']]);

        foreach ($paths as $path) {
            $this->withToken($this->superAdminToken)
                ->deleteJson('/api/v1/content/media', ['path' => $path])
                ->assertStatus(409)
                ->assertJsonPath('success', false);

            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_upload_blocks_svg_and_invalid_directories(): void
    {
        Storage::fake('public');

        $svgFile = UploadedFile::fake()->createWithContent(
            'malicious.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );

        $this->withToken($this->adminToken)->post('/api/v1/content/media', [
            'file' => $svgFile,
            'directory' => 'pages',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_delete_rejects_path_traversal_non_webp_directories_and_symlinks(): void
    {
        Storage::fake('public');

        // Directorio falso acabado en .webp
        Storage::disk('public')->makeDirectory('pages/fake-dir.webp');

        // Enlace simbólico apuntando fuera del almacenamiento
        $outsideFile = tempnam(sys_get_temp_dir(), 'chipiona-outside-');
        file_put_contents($outsideFile, 'secret');
        $symlinkPath = Storage::disk('public')->path('pages/evil-link.webp');
        @mkdir(dirname($symlinkPath), 0777, true);
        @symlink($outsideFile, $symlinkPath);

        $this->withToken($this->superAdminToken)
            ->deleteJson('/api/v1/content/media', ['path' => '../.env'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['path']);

        $this->withToken($this->superAdminToken)
            ->deleteJson('/api/v1/content/media', ['path' => 'pages/foto.jpg'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['path']);

        $this->withToken($this->superAdminToken)
            ->deleteJson('/api/v1/content/media', ['path' => 'pages/fake-dir.webp'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['path']);

        $this->withToken($this->superAdminToken)
            ->deleteJson('/api/v1/content/media', ['path' => 'pages/evil-link.webp'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['path']);

        @unlink($symlinkPath);
        @unlink($outsideFile);
    }

    public function test_cleans_up_storage_files_does_not_delete_file_when_transaction_rolls_back(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('pages/rollback.webp', 'rollback-bytes');
        Storage::disk('public')->put('pages/new.webp', 'new-bytes');

        $page = Page::factory()->create([
            'image' => 'pages/rollback.webp',
            'social_image' => null,
        ]);

        try {
            DB::transaction(function () use ($page): void {
                $page->update(['image' => 'pages/new.webp']);
                throw new \RuntimeException('Simulated rollback');
            });
        } catch (\RuntimeException) {
            // Rollback esperado
        }

        $this->flushAfterCommitCallbacks();

        Storage::disk('public')->assertExists('pages/rollback.webp');
        $this->assertSame('pages/rollback.webp', $page->fresh()->image);
    }

    public function test_cleans_up_storage_files_respects_shared_references_and_deletes_unreferenced_on_commit(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('pages/shared.webp', 'shared-bytes');
        Storage::disk('public')->put('pages/unique.webp', 'unique-bytes');
        Storage::disk('public')->put('pages/new.webp', 'new-bytes');

        // 1. Si image y social_image comparten ruta, cambiar solo image NO borra el archivo
        $sharedPage = Page::factory()->create([
            'image' => 'pages/shared.webp',
            'social_image' => 'pages/shared.webp',
        ]);
        $sharedPage->update(['image' => 'pages/new.webp']);

        // 2. Si una imagen ya no está referenciada en ningún sitio, tras el commit sí se elimina
        $uniquePage = Page::factory()->create([
            'image' => 'pages/unique.webp',
            'social_image' => null,
        ]);
        $uniquePage->update(['image' => 'pages/new.webp']);

        $this->flushAfterCommitCallbacks();

        Storage::disk('public')->assertExists('pages/shared.webp');
        Storage::disk('public')->assertMissing('pages/unique.webp');
    }

    public function test_webp_upload_reencodes_and_strips_metadata_without_passthrough(): void
    {
        Storage::fake('public');

        $tmpWebp = tempnam(sys_get_temp_dir(), 'chipiona-webp-').'.webp';
        $imagick = new Imagick;
        $imagick->newImage(80, 60, new ImagickPixel('#1e3a8a'));
        $imagick->setImageFormat('webp');
        $imagick->commentImage('SENSITIVE-EXIF-MARKER');
        $imagick->writeImage($tmpWebp);
        $imagick->clear();
        $imagick->destroy();

        $uploadedFile = new UploadedFile(
            path: $tmpWebp,
            originalName: 'foto-con-metadatos.webp',
            mimeType: 'image/webp',
            test: true,
        );

        $response = $this->withToken($this->adminToken)->post('/api/v1/content/media', [
            'file' => $uploadedFile,
            'directory' => 'pages',
            'name' => 'meta-clean',
        ], ['Accept' => 'application/json']);

        @unlink($tmpWebp);

        $response->assertStatus(201)->assertJsonPath('data.mime_type', 'image/webp');
        $storedPath = (string) $response->json('data.path');
        $storedBytes = (string) Storage::disk('public')->get($storedPath);
        $this->assertStringNotContainsString('SENSITIVE-EXIF-MARKER', $storedBytes);
    }

    /**
     * Ejecuta los callbacks pendientes de DB::afterCommit en el entorno transaccional de RefreshDatabase.
     */
    private function flushAfterCommitCallbacks(): void
    {
        if (app()->bound('db.transactions')) {
            app('db.transactions')->commit(DB::connection()->getName(), 0, 1);
        }
    }
}
