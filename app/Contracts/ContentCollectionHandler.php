<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Contrato unificado para cada colección expuesta por la API de ingesta (`/api/v1/content/*`).
 * Cada modelo editorial (`Page`, `News`, `Post`, `Proverb`) implementa su propio handler
 * conservando un contrato HTTP homogéneo.
 */
interface ContentCollectionHandler
{
    /**
     * Clave canónica de la colección (p. ej. `pages`, `news`, `posts`, `proverbs`).
     */
    public function key(): string;

    /**
     * Etiqueta descriptiva en español para el endpoint de descubrimiento.
     */
    public function label(): string;

    /**
     * Alias aceptados en la ruta `{collection}`.
     *
     * @return array<int, string>
     */
    public function aliases(): array;

    /**
     * Clase Eloquent del modelo gestionado (utilizada para comprobación de Policies).
     *
     * @return class-string<Model>
     */
    public function modelClass(): string;

    /**
     * Metadatos descriptivos de la colección para `GET /api/v1/content/collections`.
     *
     * @return array<string, mixed>
     */
    public function describe(): array;

    /**
     * Reglas de validación específicas de la colección para `POST`, `PUT` o `PATCH`.
     *
     * @return array<string, mixed>
     */
    public function validationRules(bool $isCreate, bool $isPatch): array;

    /**
     * Estados aceptados en el filtro `?status=` de `GET /api/v1/content/{collection}`.
     *
     * @return array<int, string>
     */
    public function acceptedFilterStatuses(): array;

    /**
     * Devuelve el listado paginado de entradas (incluyendo borradores e inactivas).
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Model>
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator;

    /**
     * Busca una entrada activa (no borrada) por su identificador de ruta (`slug` o `id`).
     */
    public function findByIdentifier(string $identifier): ?Model;

    /**
     * Determina si el payload entra en conflicto con un registro existente (incluyendo papelera).
     *
     * @param  array<string, mixed>  $validated
     */
    public function hasConflict(array $validated): bool;

    /**
     * Crea una nueva entrada a partir de los datos validados.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function create(array $validated, array $rawInput, User $actor): Model;

    /**
     * Actualiza una entrada existente (`PUT` completo o `PATCH` parcial sin pisar campos omitidos).
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $rawInput
     */
    public function update(Model $record, array $validated, array $rawInput, User $actor, bool $isPatch): Model;

    /**
     * Elimina la entrada (`SoftDeletes` en modelos que lo soportan).
     */
    public function delete(Model $record): void;

    /**
     * Devuelve el identificador canónico de ruta del registro (`slug` o `id` en string).
     */
    public function routeIdentifier(Model $record): string;

    /**
     * Serializa un registro en formato resumido para listados paginados.
     *
     * @return array<string, mixed>
     */
    public function toSummaryArray(Model $record, Request $request): array;

    /**
     * Serializa un registro en formato completo para `GET`/`POST`/`PUT`/`PATCH`.
     *
     * @return array<string, mixed>
     */
    public function toDetailArray(Model $record, Request $request): array;
}
