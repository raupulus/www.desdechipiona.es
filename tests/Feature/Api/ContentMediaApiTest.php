<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Models\User;
use App\Support\Auth\TokenAbilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Imagick;
use ImagickPixel;
use Tests\TestCase;

class ContentMediaApiTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create([
            'role' => Role::Admin,
            'is_active' => true,
        ]);

        $this->adminToken = $admin
            ->createToken('media-agent', [TokenAbilities::CONTENT_WRITE])
            ->plainTextToken;
    }

    public function test_upload_converts_png_to_webp_and_can_be_deleted(): void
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

        // Eliminar el archivo subido
        $this->withToken($this->adminToken)
            ->deleteJson('/api/v1/content/media', ['path' => $path])
            ->assertStatus(204);

        Storage::disk('public')->assertMissing($path);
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

    public function test_delete_rejects_path_traversal_and_non_webp_paths(): void
    {
        Storage::fake('public');

        $this->withToken($this->adminToken)
            ->deleteJson('/api/v1/content/media', ['path' => '../.env'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['path']);

        $this->withToken($this->adminToken)
            ->deleteJson('/api/v1/content/media', ['path' => 'pages/foto.jpg'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['path']);
    }
}
