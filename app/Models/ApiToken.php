<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Wrapper sobre Sanctum PersonalAccessToken para gestionar tokens de API
 * desde el panel de administración Filament (`/admin/api-tokens`).
 *
 * @property int $id Identificador único del token
 * @property string $tokenable_type Clase del modelo propietario
 * @property int $tokenable_id ID del modelo propietario
 * @property string $name Nombre descriptivo del token
 * @property string $token Hash SHA-256 del token
 * @property array<int, string>|null $abilities Permisos (scopes) concedidos al token
 * @property Carbon|null $last_used_at Fecha del último uso
 * @property Carbon|null $expires_at Fecha de expiración opcional
 * @property Carbon|null $created_at Fecha de creación
 * @property Carbon|null $updated_at Fecha de actualización
 * @property-read string|null $user_name Nombre del usuario propietario
 * @property-read Model|null $tokenable Modelo propietario del token
 */
class ApiToken extends PersonalAccessToken
{
    /** @var string Tabla subyacente de Laravel Sanctum */
    protected $table = 'personal_access_tokens';

    /**
     * Devuelve el nombre del usuario propietario sin disparar consultas N+1
     * cuando la relación `tokenable` está precargada, con fallback a `User::withTrashed()`
     * si el propietario fue eliminado lógicamente y la relación precargada llegó como `null`.
     */
    public function getUserNameAttribute(): ?string
    {
        if ($this->tokenable_type !== User::class) {
            return null;
        }

        if ($this->relationLoaded('tokenable')) {
            $owner = $this->getRelation('tokenable');

            if ($owner instanceof User) {
                return $owner->name;
            }
        }

        return User::withTrashed()->whereKey($this->tokenable_id)->value('name');
    }
}
