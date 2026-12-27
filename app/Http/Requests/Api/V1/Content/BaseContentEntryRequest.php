<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Content;

use App\Contracts\ContentCollectionHandler;
use App\Services\ContentIngestion\ContentIngestionRegistry;
use Illuminate\Foundation\Http\FormRequest;

/**
 * FormRequest base compartido para validar payloads JSON de ingesta (`POST`/`PUT`/`PATCH`)
 * delegando las reglas concretas al handler de la colección activa.
 */
abstract class BaseContentEntryRequest extends FormRequest
{
    /**
     * La autorización administrativa se verifica en el middleware y las Policies del controlador.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Resuelve de forma segura las reglas de la colección para el modo solicitado.
     *
     * @return array<string, mixed>
     */
    protected function resolveRules(bool $isCreate, bool $isPatch): array
    {
        $handler = $this->resolveHandlerSafely();

        return $handler !== null ? $handler->validationRules($isCreate, $isPatch) : [];
    }

    /**
     * Mensajes de validación en español.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'locale.in' => 'El idioma solicitado no está soportado (permitidos: es, en).',
            'slug.required' => 'El campo slug es obligatorio.',
            'slug.regex' => 'El slug debe estar en minúsculas y kebab-case (solo letras, números y guiones).',
            'slug.not_in' => 'El slug indicado está reservado por la plataforma y no puede utilizarse.',
            'title.required' => 'El título es obligatorio.',
            'content.required' => 'El contenido en Markdown es obligatorio.',
            'status.in' => 'El estado indicado no es válido para esta colección.',
            'youtube_url.regex' => 'La URL de YouTube no tiene un formato válido.',
            'extra.youtube_url.regex' => 'La URL de YouTube no tiene un formato válido.',
            'text.required' => 'El texto del refrán es obligatorio.',
            'related_pages.*.exists' => 'Alguna de las páginas relacionadas indicadas no existe.',
            'extra.related_pages.*.exists' => 'Alguna de las páginas relacionadas indicadas no existe.',
            'related_page.exists' => 'La página relacionada indicada no existe.',
        ];
    }

    /**
     * Parámetros de cuerpo descriptivos para la documentación Scribe.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function contractBodyParameters(bool $isCreate, bool $isPatch): array
    {
        return [
            'locale' => [
                'description' => 'Idioma del contenido (`es` o `en`, por defecto `es`). También puedes pasar objetos `{"es": "...", "en": "..."}` en los campos traducibles.',
                'example' => 'es',
            ],
            'slug' => [
                'description' => $isCreate
                    ? 'Slug único en kebab-case (obligatorio en `pages`, `news` y `posts`).'
                    : 'Opcional en actualización; manda el identificador de la ruta.',
                'example' => 'faro-de-chipiona-historia',
            ],
            'title' => [
                'description' => $isPatch
                    ? 'Título de la entrada (cadena para `locale` u objeto `{es, en}`; opcional en PATCH).'
                    : 'Título de la entrada (cadena para `locale` u objeto `{es, en}`).',
                'example' => 'El Faro de Chipiona: historia y construcción',
            ],
            'excerpt' => [
                'description' => 'Extracto o resumen editorial (alias aceptado: `description`).',
                'example' => 'Historia documentada de la construcción del Faro de Chipiona por Jaime Font en el siglo XIX.',
            ],
            'content' => [
                'description' => $isPatch
                    ? 'Cuerpo principal en Markdown (saneado contra XSS y códigos internos `[F-XXXX]`; opcional en PATCH).'
                    : 'Cuerpo principal en Markdown (saneado contra XSS y códigos internos `[F-XXXX]`).',
                'example' => "## 1. El pulso del lugar\n\nTexto divulgativo y riguroso sobre Chipiona.",
            ],
            'status' => [
                'description' => 'Estado: `draft` o `published` en `pages`/`news`/`posts`; `pending`, `approved` o `rejected` en `proverbs`.',
                'example' => 'draft',
            ],
            'is_active' => [
                'description' => 'Indica si el contenido está activo públicamente cuando `status = published`.',
                'example' => true,
            ],
            'featured' => [
                'description' => 'Marca la entrada como destacada.',
                'example' => false,
            ],
            'image' => [
                'description' => 'Ruta relativa `.webp` en disco público obtenida mediante `POST /api/v1/content/media` (alias: `cover_path`).',
                'example' => 'pages/faro-chipiona-a1b2c3d4e5.webp',
            ],
            'social_image' => [
                'description' => 'Ruta relativa `.webp` 1200x630 en disco público para Open Graph (`pages` y `news`).',
                'example' => 'pages/faro-chipiona-og-a1b2c3d4e5.webp',
            ],
            'categories' => [
                'description' => 'Slugs o nombres de categorías asociadas (`pages`, `news`, `posts`).',
                'example' => ['historia', 'patrimonio-maritimo'],
            ],
            'related_pages' => [
                'description' => 'Slugs de páginas enciclopédicas relacionadas (`pages` y `news`).',
                'example' => ['corrales-de-pesca-chipiona'],
            ],
            'seo' => [
                'description' => 'Metadatos SEO (`title`, `description`, `keywords`). En PATCH conserva las subclaves omitidas.',
                'example' => [
                    'title' => 'El Faro de Chipiona — Desde Chipiona',
                    'description' => 'Historia y datos de archivo del Faro de Chipiona.',
                ],
            ],
            'extra' => [
                'description' => 'Campos específicos de Chipiona (también aceptados en nivel raíz): `content_group`, `historical_era`, `period_label`, `year_start`, `year_end`, `evidence_level`, `evidence_note`, `source_references`, `latitude`, `longitude`, `location_name`, `youtube_url`, `social_image`, `related_pages`.',
                'example' => [
                    'content_group' => 'monumentos',
                    'historical_era' => 'contemporanea',
                    'year_start' => 1863,
                    'year_end' => 1867,
                    'evidence_level' => 'consolidado',
                    'latitude' => 36.7366,
                    'longitude' => -6.4416,
                    'location_name' => 'Punta del Perro, Chipiona',
                ],
            ],
        ];
    }

    /**
     * Resuelve el handler de la colección actual sin fallar al inspeccionar la clase desde Scribe.
     */
    private function resolveHandlerSafely(): ?ContentCollectionHandler
    {
        $collection = $this->route('collection');
        if (! is_string($collection) || $collection === '') {
            return null;
        }

        return app(ContentIngestionRegistry::class)->resolve($collection);
    }
}
