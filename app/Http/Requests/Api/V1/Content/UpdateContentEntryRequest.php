<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Content;

/**
 * FormRequest para actualizar una entrada existente mediante `PUT` (completo) o `PATCH` (parcial)
 * en `/api/v1/content/{collection}/{identifier}`.
 */
class UpdateContentEntryRequest extends BaseContentEntryRequest
{
    /**
     * Reglas de validación adaptadas al verbo HTTP (`PUT` vs `PATCH`).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->resolveRules(isCreate: false, isPatch: $this->isMethod('PATCH'));
    }

    /**
     * Parámetros de cuerpo documentados para Scribe.
     *
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return $this->contractBodyParameters(isCreate: false, isPatch: $this->isMethod('PATCH'));
    }
}
