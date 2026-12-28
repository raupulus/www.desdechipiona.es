<?php

declare(strict_types=1);

namespace App\Services\SocialPublishing;

use App\Enums\ContentGroup;
use App\Models\News;
use App\Models\Page;
use App\Models\Post;
use App\Models\Proverb;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Construye mensajes sociales homogéneos a partir de cualquier modelo editorial de Desde Chipiona
 * aplicando la identidad editorial y etiquetas oficiales definidas en `docs/info/datos-redes.md`.
 */
class SocialMessageBuilder
{
    /**
     * Construye el mensaje normalizado para una noticia documental.
     */
    public function forNews(News $news): SocialMessage
    {
        $title = $this->cleanText((string) ($news->getTranslation('title', 'es') ?: $news->slug));
        $excerpt = $this->cleanText((string) ($news->getTranslation('excerpt', 'es') ?: ''));
        if ($excerpt === '') {
            $excerpt = $this->summarizeHtml($news->rendered_content, 240);
        }

        $metaParts = [];
        if (is_string($news->location_name) && trim($news->location_name) !== '') {
            $metaParts[] = '📍 '.trim($news->location_name);
        }

        return new SocialMessage(
            type: 'news',
            badge: '📰 Noticia · Desde Chipiona',
            title: $title,
            summary: $excerpt !== '' ? Str::limit($excerpt, 280) : null,
            url: route('news.show', $news->slug),
            ctaLabel: '📖 Leer en Desde Chipiona',
            imagePath: $news->social_image ?: $news->image,
            imageUrl: $news->social_image_url ?: $news->image_url,
            hashtags: ['#DesdeChipiona', '#Chipiona', '#HistoriaDeChipiona', '#ArchivoHistorico'],
            metaLine: $metaParts !== [] ? implode(' · ', $metaParts) : null,
        );
    }

    /**
     * Construye el mensaje normalizado para una ficha enciclopédica o patrimonial.
     */
    public function forPage(Page $page): SocialMessage
    {
        $title = $this->cleanText((string) ($page->getTranslation('title', 'es') ?: $page->slug));
        $excerpt = $this->cleanText((string) ($page->getTranslation('excerpt', 'es') ?: ''));
        if ($excerpt === '') {
            $excerpt = $this->summarizeHtml($page->rendered_content, 240);
        }

        $groupBadge = match ($page->content_group) {
            ContentGroup::Historia => '🏛️ Historia de Chipiona',
            ContentGroup::Monumentos => '🗼 Patrimonio y Monumentos',
            ContentGroup::Playas => '🏖️ Playas y Corrales',
            ContentGroup::Fauna => '🦎 Fauna y Naturaleza',
            ContentGroup::Gastronomia => '🍷 Gastronomía y Moscatel',
            ContentGroup::Personajes => '👤 Personajes de Chipiona',
            ContentGroup::Cultura => '🎭 Cultura y Tradiciones',
            default => '📜 Archivo Documental · Desde Chipiona',
        };

        $hashtags = ['#DesdeChipiona', '#HistoriaDeChipiona'];
        $groupTags = match ($page->content_group) {
            ContentGroup::Playas, ContentGroup::Fauna => ['#ChipionaNatural', '#PatrimonioAndaluz'],
            ContentGroup::Monumentos => ['#FaroDeChipiona', '#PatrimonioAndaluz'],
            default => ['#ArchivoHistorico', '#PatrimonioAndaluz'],
        };

        $metaParts = [];
        if (is_string($page->period_label) && trim($page->period_label) !== '') {
            $metaParts[] = '⏳ '.trim($page->period_label);
        }
        if (is_string($page->location_name) && trim($page->location_name) !== '') {
            $metaParts[] = '📍 '.trim($page->location_name);
        }

        return new SocialMessage(
            type: 'page',
            badge: $groupBadge,
            title: $title,
            summary: $excerpt !== '' ? Str::limit($excerpt, 280) : null,
            url: route('pages.show', $page->slug),
            ctaLabel: '📖 Leer ficha en Desde Chipiona',
            imagePath: $page->social_image ?: $page->image,
            imageUrl: $page->social_image_url ?: $page->image_url,
            hashtags: array_values(array_unique(array_merge($hashtags, $groupTags))),
            metaLine: $metaParts !== [] ? implode(' · ', $metaParts) : null,
        );
    }

    /**
     * Construye el mensaje normalizado para un refrán o dicho popular de Chipiona.
     */
    public function forProverb(Proverb $proverb): SocialMessage
    {
        $text = $this->cleanText((string) $proverb->text);
        $meaning = $this->cleanText((string) ($proverb->meaning ?? ''));

        $categoryLabel = match ($proverb->category) {
            'mar' => 'La Mar, Mareas y Corrales',
            'campo' => 'El Campo, Huerta y Moscatel',
            'vientos' => 'Vientos, Levante y Poniente',
            'fiestas' => 'Tradiciones y Fiestas',
            'vida' => 'Vida Cotidiana en el Pueblo',
            default => 'Refranero Popular',
        };

        $proverb->loadMissing('relatedPage:id,slug,title,status,is_active,published_at');
        $relatedUrl = $proverb->relatedPage?->isPublishedNow()
            ? route('pages.show', $proverb->relatedPage->slug)
            : route('proverbs.index');
        $ctaLabel = $proverb->relatedPage?->isPublishedNow()
            ? '📖 Ver ficha relacionada'
            : '🗣️ Ver refranero de Chipiona';

        $metaParts = ['🏷️ '.$categoryLabel];
        if (is_string($proverb->author_name) && trim($proverb->author_name) !== '') {
            $metaParts[] = '✍️ '.trim($proverb->author_name);
        }

        return new SocialMessage(
            type: 'proverb',
            badge: '🗣️ Refranero de Chipiona',
            title: '«'.$text.'»',
            summary: $meaning !== '' ? Str::limit($meaning, 360) : null,
            url: $relatedUrl,
            ctaLabel: $ctaLabel,
            imagePath: null,
            imageUrl: null,
            hashtags: ['#DesdeChipiona', '#RefraneroChipionero', '#PatrimonioAndaluz'],
            metaLine: implode(' · ', $metaParts),
        );
    }

    /**
     * Construye el mensaje normalizado para un artículo de blog (`Post`).
     */
    public function forPost(Post $post): SocialMessage
    {
        $title = $this->cleanText((string) ($post->getTranslation('title', 'es') ?: $post->slug));
        $excerpt = $this->cleanText((string) ($post->getTranslation('excerpt', 'es') ?: ''));
        if ($excerpt === '') {
            $excerpt = $this->summarizeHtml($post->rendered_content, 240);
        }

        $url = Route::has('blog.show')
            ? route('blog.show', $post->slug)
            : route('home');

        return new SocialMessage(
            type: 'post',
            badge: '✍️ Artículo · Desde Chipiona',
            title: $title,
            summary: $excerpt !== '' ? Str::limit($excerpt, 280) : null,
            url: $url,
            ctaLabel: '📖 Leer en Desde Chipiona',
            imagePath: $post->image,
            imageUrl: $post->image_url,
            hashtags: ['#DesdeChipiona', '#HistoriaDeChipiona', '#PatrimonioAndaluz'],
        );
    }

    /**
     * Extrae texto plano resumido desde HTML renderizado.
     */
    private function summarizeHtml(string $html, int $limit): string
    {
        $plain = $this->cleanText(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return Str::limit($plain, $limit);
    }

    /**
     * Normaliza espacios en blanco y saltos de línea.
     */
    private function cleanText(string $value): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($value));

        return is_string($normalized) ? $normalized : trim($value);
    }
}
