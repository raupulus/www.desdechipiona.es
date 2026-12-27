<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Content;

use App\Models\User;
use App\Rules\ValidPublicWebpPath;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validación y autorización para eliminar un archivo WebP subido vía API (`/api/v1/content/media`).
 * Coherente con las Policies editoriales de la plataforma, solo `superadmin` puede borrar medios.
 */
class DeleteContentMediaRequest extends FormRequest
{
    /**
     * Solo los usuarios con rol SuperAdmin pueden eliminar archivos multimedia del disco público.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    /**
     * Reglas de validación de la ruta a eliminar.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:500', new ValidPublicWebpPath],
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
            'path.required' => 'El campo path es obligatorio para eliminar un archivo multimedia.',
        ];
    }

    /**
     * Parámetros documentados para Scribe.
     *
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'path' => [
                'description' => 'Ruta relativa en disco público del archivo `.webp` previamente subido (p. ej. `pages/faro-abc123.webp`).',
                'example' => 'pages/faro-de-chipiona-portada-a1b2c3d4e5.webp',
            ],
        ];
    }
}
