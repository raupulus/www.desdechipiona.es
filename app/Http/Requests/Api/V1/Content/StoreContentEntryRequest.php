<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Content;

/**
 * FormRequest para crear una entrada en `POST /api/v1/content/{collection}`.
 */
class StoreContentEntryRequest extends BaseContentEntryRequest
{
    /**
     * Reglas de validación para creación completa.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->resolveRules(isCreate: true, isPatch: false);
    }

    /**
     * Parámetros de cuerpo documentados para Scribe.
     *
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return $this->contractBodyParameters(isCreate: true, isPatch: false);
    }
}
