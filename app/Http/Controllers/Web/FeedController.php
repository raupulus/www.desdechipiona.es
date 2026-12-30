<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\News;
use App\Models\Page;
use App\Models\Proverb;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Genera el feed RSS 2.0 público de Desde Chipiona (`/feed.xml`) agrupando las últimas
 * noticias, fichas documentales y refranes ya publicados (`published_at <= now()`).
 * Admite filtrado opcional por tipo (`?type=news|pages|proverbs`).
 */
class FeedController extends Controller
{
    private const MAX_ITEMS = 30;

    /**
     * Devuelve el feed RSS 2.0 en formato XML válido con cabeceras de caché HTTP.
     */
    public function index(Request $request): Response
    {
        $type = strtolower(trim((string) $request->query('type', 'all')));
        if (! in_array($type, ['all', 'news', 'pages', 'proverbs'], true)) {
            $type = 'all';
        }

        $items = collect();

        if ($type === 'all' || $type === 'news') {
            News::publishedAndActive()
                ->orderByRaw('COALESCE(published_at, created_at) DESC')
                ->orderByDesc('id')
                ->limit(self::MAX_ITEMS)
                ->get()
                ->each(function (News $news) use ($items): void {
                    $title = $this->cleanXmlText((string) ($news->getTranslation('title', 'es') ?: $news->slug));
                    $description = $this->cleanXmlText((string) ($news->getTranslation('excerpt', 'es') ?: ''));
                    if ($description === '') {
                        $description = Str::limit($this->cleanXmlText(strip_tags($news->rendered_content)), 320);
                    }

                    $publishedAt = $news->published_at ?? $news->created_at ?? now();
                    $items->push([
                        'title' => $title,
                        'link' => route('news.show', $news->slug),
                        'guid' => route('news.show', $news->slug),
                        'description' => $description,
                        'category' => 'Noticias',
                        'pubDate' => $publishedAt,
                        'timestamp' => $publishedAt->getTimestamp(),
                        'imageUrl' => $this->absoluteImageUrl($news->social_image_url ?: $news->image_url),
                    ]);
                });
        }

        if ($type === 'all' || $type === 'pages') {
            Page::publishedAndActive()
                ->orderByRaw('COALESCE(published_at, created_at) DESC')
                ->orderByDesc('id')
                ->limit(self::MAX_ITEMS)
                ->get()
                ->each(function (Page $page) use ($items): void {
                    $title = $this->cleanXmlText((string) ($page->getTranslation('title', 'es') ?: $page->slug));
                    $description = $this->cleanXmlText((string) ($page->getTranslation('excerpt', 'es') ?: ''));
                    if ($description === '') {
                        $description = Str::limit($this->cleanXmlText(strip_tags($page->rendered_content)), 320);
                    }

                    $publishedAt = $page->published_at ?? $page->created_at ?? now();
                    $items->push([
                        'title' => $title,
                        'link' => route('pages.show', $page->slug),
                        'guid' => route('pages.show', $page->slug),
                        'description' => $description,
                        'category' => $page->content_group?->label() ?? 'Archivo Documental',
                        'pubDate' => $publishedAt,
                        'timestamp' => $publishedAt->getTimestamp(),
                        'imageUrl' => $this->absoluteImageUrl($page->social_image_url ?: $page->image_url),
                    ]);
                });
        }

        if ($type === 'all' || $type === 'proverbs') {
            Proverb::approved()
                ->orderByRaw('COALESCE(published_at, created_at) DESC')
                ->orderByDesc('id')
                ->limit(self::MAX_ITEMS)
                ->get()
                ->each(function (Proverb $proverb) use ($items): void {
                    $publishedAt = $proverb->published_at ?? $proverb->created_at ?? now();
                    $proverbUrl = route('proverbs.index').'#refran-'.$proverb->id;

                    $items->push([
                        'title' => '«'.$this->cleanXmlText($proverb->text).'»',
                        'link' => $proverbUrl,
                        'guid' => $proverbUrl,
                        'description' => $this->cleanXmlText((string) ($proverb->meaning ?: 'Refrán popular del archivo oral de Chipiona.')),
                        'category' => 'Refranero Popular',
                        'pubDate' => $publishedAt,
                        'timestamp' => $publishedAt->getTimestamp(),
                        'imageUrl' => null,
                    ]);
                });
        }

        $sortedItems = $items
            ->sortByDesc('timestamp')
            ->take(self::MAX_ITEMS)
            ->values();

        /** @var Carbon $lastBuildDate */
        $lastBuildDate = $sortedItems->first()['pubDate'] ?? now();

        $siteTitle = $this->cleanXmlText((string) setting('site_title', config('app.name')));
        $siteDescription = $this->cleanXmlText((string) setting('site_description', 'Portal documental, histórico, natural y cultural sobre Chipiona (Cádiz).'));
        $selfUrl = $type === 'all'
            ? route('feed.index')
            : route('feed.index', ['type' => $type]);

        $xml = view('feed.rss', [
            'siteTitle' => $siteTitle,
            'siteDescription' => $siteDescription,
            'siteUrl' => route('home'),
            'selfUrl' => $selfUrl,
            'lastBuildDate' => $lastBuildDate,
            'items' => $sortedItems,
        ])->render();

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="feed.xml"',
            'Cache-Control' => 'public, max-age=900',
        ]);
    }

    /**
     * Decodifica entidades HTML y elimina caracteres de control prohibidos por XML 1.0.
     */
    private function cleanXmlText(string $value): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $withoutControls = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $decoded);
        $normalized = preg_replace('/\s+/u', ' ', trim((string) ($withoutControls ?? $decoded)));

        return is_string($normalized) ? $normalized : trim($decoded);
    }

    /**
     * Garantiza que `<enclosure url="...">` contenga siempre una URL HTTP/HTTPS absoluta válida.
     */
    private function absoluteImageUrl(?string $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $trimmed = trim($url);
        if (str_starts_with($trimmed, 'https://') || str_starts_with($trimmed, 'http://')) {
            return $trimmed;
        }

        return url($trimmed);
    }
}
