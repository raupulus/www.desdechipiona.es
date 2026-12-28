<?php

declare(strict_types=1);

namespace App\Services\SocialPublishing\Drivers;

use App\Contracts\SocialChannelDriver;
use App\Enums\SocialChannel;
use App\Services\SocialPublishing\SocialMessage;
use App\Services\SocialPublishing\SocialPublishResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Driver oficial de publicación en canales/grupos de Telegram mediante Bot API.
 * Reutiliza el bot principal (`TELEGRAM_BOT_TOKEN`) y transcodifica en memoria las
 * imágenes WebP locales a JPEG para cumplir con las restricciones de `sendPhoto` sin
 * almacenar archivos no-WebP en disco.
 */
class TelegramChannelDriver implements SocialChannelDriver
{
    private const MAX_PHOTO_CAPTION = 1024;

    private const MAX_TEXT_LENGTH = 4096;

    public function channel(): SocialChannel
    {
        return SocialChannel::Telegram;
    }

    public function isConfigured(): bool
    {
        return $this->botToken() !== '' && $this->channelId() !== '';
    }

    /**
     * Publica el mensaje en el canal de Telegram configurado.
     */
    public function publish(SocialMessage $message): SocialPublishResult
    {
        $token = $this->botToken();
        $chatId = $this->channelId();

        if ($token === '' || $chatId === '') {
            return SocialPublishResult::fail('Telegram no está configurado: faltan TELEGRAM_BOT_TOKEN o TELEGRAM_CHANNEL_ID.');
        }

        $replyMarkup = json_encode([
            'inline_keyboard' => [[
                [
                    'text' => $message->ctaLabel,
                    'url' => $message->url,
                ],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $jpegBytes = $this->resolvePhotoAsJpegBytes($message);

            if ($jpegBytes !== null) {
                $caption = $this->formatHtml($message, self::MAX_PHOTO_CAPTION);
                $response = Http::timeout(15)
                    ->attach('photo', $jpegBytes, 'cover.jpg')
                    ->post("https://api.telegram.org/bot{$token}/sendPhoto", [
                        'chat_id' => $chatId,
                        'caption' => $caption,
                        'parse_mode' => 'HTML',
                        'reply_markup' => $replyMarkup,
                    ]);
            } else {
                $text = $this->formatHtml($message, self::MAX_TEXT_LENGTH);
                $response = Http::timeout(15)
                    ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                        'chat_id' => $chatId,
                        'text' => $text,
                        'parse_mode' => 'HTML',
                        'reply_markup' => $replyMarkup,
                        'link_preview_options' => [
                            'is_disabled' => false,
                            'url' => $message->url,
                            'prefer_large_media' => true,
                        ],
                    ]);
            }

            if (! $response->successful()) {
                $description = (string) ($response->json('description') ?? $response->body());

                return SocialPublishResult::fail(
                    'Telegram API HTTP '.$response->status().': '.Str::limit($description, 400),
                    ['http_status' => $response->status()]
                );
            }

            $body = $response->json();
            if (! is_array($body) || ! ($body['ok'] ?? false)) {
                $description = is_array($body) ? (string) ($body['description'] ?? 'Respuesta inesperada de Telegram') : 'Respuesta inválida de Telegram';

                return SocialPublishResult::fail(Str::limit($description, 400));
            }

            $messageId = isset($body['result']['message_id']) ? (string) $body['result']['message_id'] : null;
            $externalUrl = $this->buildPublicMessageUrl($chatId, $messageId);

            return SocialPublishResult::ok(
                externalId: $messageId,
                externalUrl: $externalUrl,
                meta: ['method' => $jpegBytes !== null ? 'sendPhoto' : 'sendMessage']
            );
        } catch (Throwable $e) {
            Log::warning('Error al publicar contenido en Telegram', [
                'url' => $message->url,
                'error' => $e->getMessage(),
            ]);

            return SocialPublishResult::fail(Str::limit($e->getMessage(), 500));
        }
    }

    /**
     * Genera la previsualización legible en HTML de Telegram para el panel Filament.
     */
    public function formatPreview(SocialMessage $message): string
    {
        $limit = $message->imagePath !== null ? self::MAX_PHOTO_CAPTION : self::MAX_TEXT_LENGTH;

        return $this->formatHtml($message, $limit);
    }

    /**
     * Construye el texto formateado con HTML seguro de Telegram respetando el límite de caracteres.
     */
    public function formatHtml(SocialMessage $message, int $maxLength): string
    {
        $badge = '<b>'.$this->escapeHtml($message->badge).'</b>';
        $title = '<b>'.$this->escapeHtml($message->title).'</b>';
        $meta = $message->metaLine !== null && $message->metaLine !== ''
            ? '<i>'.$this->escapeHtml($message->metaLine).'</i>'
            : null;
        $tags = $message->hashtags !== []
            ? $this->escapeHtml(implode(' ', $message->hashtags))
            : null;

        $summary = $message->summary !== null && trim($message->summary) !== ''
            ? trim($message->summary)
            : null;

        $assemble = function (?string $summaryText) use ($badge, $title, $meta, $tags): string {
            $blocks = [$badge, $title];

            if ($summaryText !== null && $summaryText !== '') {
                $blocks[] = $this->escapeHtml($summaryText);
            }

            if ($meta !== null) {
                $blocks[] = $meta;
            }

            if ($tags !== null) {
                $blocks[] = $tags;
            }

            return implode("\n\n", $blocks);
        };

        $output = $assemble($summary);

        if (mb_strlen($output) > $maxLength && $summary !== null) {
            $withoutSummary = $assemble(null);
            $available = $maxLength - mb_strlen($withoutSummary) - 6;

            if ($available > 30) {
                $output = $assemble(Str::limit($summary, $available));
            } else {
                $output = $withoutSummary;
            }
        }

        if (mb_strlen($output) > $maxLength) {
            $compact = $badge."\n\n".'<b>'.$this->escapeHtml(Str::limit($message->title, max(40, $maxLength - mb_strlen($badge) - 20))).'</b>';
            $output = mb_substr($compact, 0, $maxLength);
        }

        return $output;
    }

    /**
     * Convierte una imagen local WebP (o JPEG/PNG en tests) a bytes JPEG en memoria para `sendPhoto`.
     * Nunca escribe archivos temporales no-WebP en disco.
     */
    private function resolvePhotoAsJpegBytes(SocialMessage $message): ?string
    {
        $path = $message->imagePath;
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $absolutePath = $this->resolveLocalPath($path);
        if ($absolutePath === null || ! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return null;
        }

        $extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));

        // Si ya fuera JPEG por cualquier test sintético, leer directamente
        if (in_array($extension, ['jpg', 'jpeg'], true)) {
            $raw = file_get_contents($absolutePath);

            return is_string($raw) && $raw !== '' ? $raw : null;
        }

        if ($extension === 'webp') {
            return $this->transcodeWebpToJpegInMemory($absolutePath);
        }

        return null;
    }

    /**
     * Resuelve una ruta relativa de `storage/app/public` o `public/images/` a ruta absoluta segura.
     */
    private function resolveLocalPath(string $relativePath): ?string
    {
        $clean = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if ($clean === '' || str_contains($clean, '..') || str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://')) {
            return null;
        }

        if (str_starts_with($clean, 'images/')) {
            $candidate = public_path($clean);

            return is_file($candidate) ? $candidate : null;
        }

        if (Storage::disk('public')->exists($clean)) {
            return Storage::disk('public')->path($clean);
        }

        return null;
    }

    /**
     * Transcodifica en memoria un archivo WebP a bytes JPEG usando GD o Imagick.
     */
    private function transcodeWebpToJpegInMemory(string $absolutePath): ?string
    {
        if (function_exists('imagecreatefromwebp') && function_exists('imagejpeg')) {
            $source = @imagecreatefromwebp($absolutePath);
            if ($source !== false) {
                $width = imagesx($source);
                $height = imagesy($source);
                $canvas = imagecreatetruecolor($width, $height);

                if ($canvas !== false) {
                    $white = imagecolorallocate($canvas, 255, 255, 255);
                    if ($white !== false) {
                        imagefilledrectangle($canvas, 0, 0, $width, $height, $white);
                    }
                    imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);

                    ob_start();
                    $ok = imagejpeg($canvas, null, 88);
                    $bytes = ob_get_clean();

                    imagedestroy($canvas);
                    imagedestroy($source);

                    if ($ok && is_string($bytes) && $bytes !== '') {
                        return $bytes;
                    }
                } else {
                    imagedestroy($source);
                }
            }
        }

        if (class_exists(\Imagick::class)) {
            try {
                $imagick = new \Imagick($absolutePath);
                $imagick->setImageBackgroundColor('white');
                $imagick = $imagick->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
                $imagick->setImageFormat('jpeg');
                $imagick->setImageCompressionQuality(88);
                $bytes = $imagick->getImageBlob();
                $imagick->clear();
                $imagick->destroy();

                return is_string($bytes) && $bytes !== '' ? $bytes : null;
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Construye el enlace público al mensaje cuando el canal tiene `@username` público.
     */
    private function buildPublicMessageUrl(string $chatId, ?string $messageId): ?string
    {
        if ($messageId === null || ! str_starts_with($chatId, '@')) {
            return null;
        }

        $username = ltrim($chatId, '@');

        return $username !== '' ? "https://t.me/{$username}/{$messageId}" : null;
    }

    /**
     * Escapa caracteres especiales para el subconjunto HTML soportado por Telegram Bot API.
     */
    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Token del bot principal configurado en `.env`.
     */
    private function botToken(): string
    {
        return trim((string) config('services.telegram.bot_token', ''));
    }

    /**
     * Identificador del canal o grupo destino (Setting en `/admin` o fallback a `.env`).
     */
    private function channelId(): string
    {
        $fromSetting = trim((string) setting('social_telegram_channel_id', ''));
        if ($fromSetting !== '') {
            return $fromSetting;
        }

        return trim((string) config('services.telegram.channel_id', ''));
    }
}
