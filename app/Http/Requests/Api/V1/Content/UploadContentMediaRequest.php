<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Content;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validación de subida de imágenes en la API de ingesta (`/api/v1/content/media`).
 * Solo acepta imágenes raster seguras (JPEG, PNG, WebP) que se convierten a WebP sin EXIF.
 */
class UploadContentMediaRequest extends FormRequest
{
    /**
     * La autorización administrativa la garantiza el middleware de la ruta.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la subida multimedia.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKb = (int) config('content_ingestion.media.max_file_size_kb', 10240);
        $allowedDirectories = (array) config('content_ingestion.media.allowed_directories', [
            'pages',
            'news',
            'posts',
            'content/inline',
        ]);

        return [
            'file' => [
                'required',
                'file',
                'max:'.$maxKb,
                'mimes:jpeg,jpg,png,webp',
                'mimetypes:image/jpeg,image/png,image/webp',
            ],
            'directory' => ['nullable', 'string', Rule::in($allowedDirectories)],
            'name' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * Mensajes de validación en español.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Debes adjuntar un archivo de imagen en el campo file.',
            'file.mimes' => 'Solo se admiten imágenes JPEG, PNG o WebP (SVG y otros formatos están bloqueados).',
            'file.mimetypes' => 'El tipo MIME del archivo no es una imagen segura permitida.',
            'directory.in' => 'El directorio indicado no es válido. Usa pages, news, posts o content/inline.',
        ];
    }

    /**
     * Parámetros de cuerpo documentados para Scribe.
     *
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'file' => [
                'description' => 'Archivo de imagen a subir (JPEG, PNG o WebP, máx. 10 MB). Se convierte automáticamente a WebP sin EXIF.',
            ],
            'directory' => [
                'description' => 'Directorio destino en almacenamiento público (`pages`, `news`, `posts`, `content/inline`). Por defecto `content/inline`.',
                'example' => 'pages',
            ],
            'name' => [
                'description' => 'Nombre base opcional para el archivo WebP resultante (se normaliza a slug).',
                'example' => 'faro-de-chipiona-portada',
            ],
        ];
    }
}
