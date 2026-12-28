<?php

namespace Tests\Feature\Web;

use App\Models\News;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TelegramSocialIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_telegram_callback_verifies_hmac_and_sets_session_identity(): void
    {
        $botToken = '123456789:TEST_TELEGRAM_BOT_SECRET_TOKEN';
        config([
            'services.telegram.bot_username' => 'DesdeChipionaBot',
            'services.telegram.bot_token' => $botToken,
        ]);

        $payload = [
            'id' => '987654321',
            'first_name' => 'María',
            'last_name' => 'Gómez',
            'username' => 'mariachipiona',
            'photo_url' => 'https://t.me/i/userpic/320/maria.jpg',
            'auth_date' => (string) time(),
        ];

        $payload['hash'] = $this->signTelegramPayload($payload, $botToken);
        $payload['return'] = url('/suggestions');

        $response = $this->get(route('social.telegram.callback', $payload));

        $response->assertRedirect(url('/suggestions'));
        $response->assertSessionHas('public_social_identity', [
            'provider' => 'telegram',
            'id' => '987654321',
            'name' => 'María Gómez',
            'email' => null,
            'avatar' => 'https://t.me/i/userpic/320/maria.jpg',
        ]);
    }

    public function test_invalid_telegram_hash_is_rejected_and_does_not_authenticate(): void
    {
        $botToken = '123456789:TEST_TELEGRAM_BOT_SECRET_TOKEN';
        config([
            'services.telegram.bot_username' => 'DesdeChipionaBot',
            'services.telegram.bot_token' => $botToken,
        ]);

        $payload = [
            'id' => '987654321',
            'first_name' => 'Atacante',
            'auth_date' => (string) time(),
            'hash' => str_repeat('a', 64),
            'return' => url('/proverbs'),
        ];

        $response = $this->get(route('social.telegram.callback', $payload));

        $response->assertRedirect(url('/proverbs'));
        $response->assertSessionMissing('public_social_identity');
        $response->assertSessionHas('error');
    }

    public function test_expired_telegram_auth_date_is_rejected(): void
    {
        $botToken = '123456789:TEST_TELEGRAM_BOT_SECRET_TOKEN';
        config([
            'services.telegram.bot_username' => 'DesdeChipionaBot',
            'services.telegram.bot_token' => $botToken,
        ]);

        $payload = [
            'id' => '987654321',
            'first_name' => 'Juan',
            'auth_date' => (string) (time() - 90000),
        ];
        $payload['hash'] = $this->signTelegramPayload($payload, $botToken);

        $response = $this->get(route('social.telegram.callback', $payload));

        $response->assertRedirect(route('home'));
        $response->assertSessionMissing('public_social_identity');
        $response->assertSessionHas('error');
    }

    public function test_telegram_callback_prevents_open_redirect(): void
    {
        $botToken = '123456789:TEST_TELEGRAM_BOT_SECRET_TOKEN';
        config([
            'services.telegram.bot_username' => 'DesdeChipionaBot',
            'services.telegram.bot_token' => $botToken,
        ]);

        $payload = [
            'id' => '11223344',
            'username' => 'vecino',
            'auth_date' => (string) time(),
        ];
        $payload['hash'] = $this->signTelegramPayload($payload, $botToken);
        $payload['return'] = 'https://evil.example.com/phish';

        $response = $this->get(route('social.telegram.callback', $payload));

        $response->assertRedirect(route('home'));
        $response->assertSessionHas('public_social_identity.name', '@vecino');
    }

    public function test_social_banner_renders_telegram_widget_when_configured(): void
    {
        config([
            'services.telegram.bot_username' => 'DesdeChipionaBot',
            'services.telegram.bot_token' => '123456789:TEST_TELEGRAM_BOT_SECRET_TOKEN',
        ]);

        $response = $this->get(route('suggestions.create'));

        $response->assertOk();
        $response->assertSee('https://telegram.org/js/telegram-widget.js?22', false);
        $response->assertSee('data-telegram-login-button="DesdeChipionaBot"', false);
        $response->assertSee('var botId = "123456789";', false);
        $response->assertDontSee('TEST_TELEGRAM_BOT_SECRET_TOKEN', false);
    }

    public function test_news_and_page_views_render_telegram_button_in_both_corrections_and_comments_without_duplicating_script(): void
    {
        config([
            'services.telegram.bot_username' => 'DesdeChipionaBot',
            'services.telegram.bot_token' => '123456789:TEST_TELEGRAM_BOT_SECRET_TOKEN',
        ]);

        $news = News::factory()->published()->create();
        $newsResponse = $this->get(route('news.show', $news->slug));
        $newsResponse->assertOk();
        $newsHtml = $newsResponse->getContent();

        $this->assertSame(2, substr_count($newsHtml, 'data-telegram-login-button="DesdeChipionaBot"'));
        $this->assertSame(1, substr_count($newsHtml, 'https://telegram.org/js/telegram-widget.js?22'));
        $this->assertStringNotContainsString('TEST_TELEGRAM_BOT_SECRET_TOKEN', $newsHtml);
        $this->assertStringContainsString('https://oauth.telegram.org', (string) $newsResponse->headers->get('Content-Security-Policy'));

        $page = Page::factory()->published()->create();
        $pageResponse = $this->get(route('pages.show', $page->slug));
        $pageResponse->assertOk();
        $pageHtml = $pageResponse->getContent();

        $this->assertSame(2, substr_count($pageHtml, 'data-telegram-login-button="DesdeChipionaBot"'));
        $this->assertSame(1, substr_count($pageHtml, 'https://telegram.org/js/telegram-widget.js?22'));
        $this->assertStringNotContainsString('TEST_TELEGRAM_BOT_SECRET_TOKEN', $pageHtml);
    }

    /**
     * Firma un payload de prueba siguiendo la especificación oficial de Telegram Login Widget.
     *
     * @param  array<string, string>  $data
     */
    private function signTelegramPayload(array $data, string $botToken): string
    {
        ksort($data);
        $parts = [];
        foreach ($data as $key => $value) {
            $parts[] = $key.'='.$value;
        }
        $secretKey = hash('sha256', $botToken, true);

        return hash_hmac('sha256', implode("\n", $parts), $secretKey);
    }
}
