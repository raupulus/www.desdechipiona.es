<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Filament\Admin\Pages\ViewLogs;
use App\Models\User;
use App\Support\SafeRedirect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Tests de regresión de la Oleada 1 de auditoría de seguridad:
 * - [AUD-02] Validación estricta de extensión `.log`, contención de directorio y symlinks en logs.
 * - [AUD-03] Bloqueo de Open Redirect con `/\`, `//`, caracteres de control y hosts externos.
 * - [AUD-16] Validación de host de avatar Telegram y regeneración de sesión.
 */
class AuditWave1SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_safe_redirect_blocks_backslash_protocol_relative_and_external_urls(): void
    {
        $request = Request::create('https://desdechipiona.es/lang/es', 'GET');
        config(['app.url' => 'https://desdechipiona.es']);

        $home = route('home');

        $this->assertSame($home, SafeRedirect::toLocalUrl($request, '/\\evil.com'));
        $this->assertSame($home, SafeRedirect::toLocalUrl($request, '//evil.com'));
        $this->assertSame($home, SafeRedirect::toLocalUrl($request, 'https://evil.com/phishing'));
        $this->assertSame($home, SafeRedirect::toLocalUrl($request, 'javascript:alert(1)'));
        $this->assertSame($home, SafeRedirect::toLocalUrl($request, "/news\r\nSet-Cookie: a=b"));
        $this->assertSame('/news?page=2', SafeRedirect::toLocalUrl($request, '/news?page=2'));
        $this->assertSame('https://desdechipiona.es/pages/faro', SafeRedirect::toLocalUrl($request, 'https://desdechipiona.es/pages/faro'));
    }

    public function test_language_switch_and_telegram_callback_block_backslash_open_redirect(): void
    {
        $this->from('/\\evil.com')
            ->get(route('language.switch', 'en'))
            ->assertRedirect(route('home'));

        $botToken = '123456:TEST_BOT_TOKEN_FOR_AUDIT';
        config(['services.telegram.bot_token' => $botToken]);

        $signedData = [
            'auth_date' => (string) time(),
            'first_name' => 'Ana',
            'id' => '987654321',
            'photo_url' => 'https://evil.example.com/tracker.png',
        ];
        ksort($signedData);
        $checkString = collect($signedData)->map(fn ($v, $k) => "{$k}={$v}")->implode("\n");
        $hash = hash_hmac('sha256', $checkString, hash('sha256', $botToken, true));

        $query = array_merge($signedData, [
            'hash' => $hash,
            'return' => '/\\evil.com',
        ]);

        $this->get(route('social.telegram.callback', $query))
            ->assertRedirect(route('home'));

        $identity = session('public_social_identity');
        $this->assertIsArray($identity);
        $this->assertSame('telegram', $identity['provider']);
        $this->assertNull($identity['avatar']);
    }

    public function test_telegram_callback_accepts_official_telegram_avatar_host(): void
    {
        $botToken = '123456:TEST_BOT_TOKEN_FOR_AUDIT';
        config(['services.telegram.bot_token' => $botToken]);

        $signedData = [
            'auth_date' => (string) time(),
            'first_name' => 'Pepe',
            'id' => '123456789',
            'photo_url' => 'https://t.me/i/userpic/320/pepe.jpg',
        ];
        ksort($signedData);
        $checkString = collect($signedData)->map(fn ($v, $k) => "{$k}={$v}")->implode("\n");
        $hash = hash_hmac('sha256', $checkString, hash('sha256', $botToken, true));

        $this->get(route('social.telegram.callback', array_merge($signedData, [
            'hash' => $hash,
            'return' => '/news',
        ])))->assertRedirect('/news');

        $this->assertSame('https://t.me/i/userpic/320/pepe.jpg', session('public_social_identity.avatar'));
    }

    public function test_log_download_and_view_logs_reject_non_log_files_and_symlinks(): void
    {
        $superAdmin = User::factory()->create([
            'role' => Role::SuperAdmin,
            'is_active' => true,
        ]);

        // .gitignore existe dentro de storage/logs/ pero NO es un archivo .log
        $this->actingAs($superAdmin)
            ->get(route('admin.logs.download', ['filename' => '.gitignore']))
            ->assertStatus(403);

        // Symlink .log dentro de storage/logs/ apuntando fuera debe rechazarse con 403
        $symlinkPath = storage_path('logs/audit-symlink-test.log');
        @unlink($symlinkPath);
        symlink(base_path('composer.json'), $symlinkPath);

        try {
            $this->actingAs($superAdmin)
                ->get(route('admin.logs.download', ['filename' => 'audit-symlink-test.log']))
                ->assertStatus(403);

            $this->actingAs($superAdmin);
            Livewire::test(ViewLogs::class)
                ->call('viewLog', '.gitignore')
                ->assertSet('selectedLog', null);

            Livewire::test(ViewLogs::class)
                ->call('viewLog', 'audit-symlink-test.log')
                ->assertSet('selectedLog', null);
        } finally {
            @unlink($symlinkPath);
        }
    }

    public function test_web_csp_frame_src_allows_google_maps_embeds(): void
    {
        $response = $this->get(route('home'));
        $response->assertOk();

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://maps.google.com', $csp);
        $this->assertStringContainsString('https://www.google.com', $csp);
    }
}
