<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Policy de autorización para la gestión de tokens de API en el panel Filament.
 *
 * Un administrador (`admin`) puede ver, emitir y revocar únicamente sus propios tokens.
 * Solo un `superadmin` puede ver, emitir o revocar tokens pertenecientes a otros usuarios.
 * Los tokens son inmutables: nunca se editan (`update` siempre devuelve `false`).
 */
class ApiTokenPolicy
{
    use HandlesAuthorization;

    /**
     * Determina si el usuario puede ver el listado de tokens.
     */
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determina si el usuario puede consultar un token concreto.
     */
    public function view(User $user, ApiToken $token): bool
    {
        if (! $user->isAdmin()) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return $this->belongsToUser($user, $token) && ! $this->belongsToSuperAdmin($token);
    }

    /**
     * Determina si el usuario puede emitir nuevos tokens.
     */
    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Los tokens de API son inmutables: nunca se actualizan, se revocan y reemiten.
     */
    public function update(User $user, ApiToken $token): bool
    {
        return false;
    }

    /**
     * Determina si el usuario puede revocar un token concreto.
     */
    public function delete(User $user, ApiToken $token): bool
    {
        return $this->view($user, $token);
    }

    /**
     * Determina si el usuario puede revocar tokens en lote (autorizado registro a registro).
     */
    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Comprueba si el token pertenece directamente al usuario indicado.
     */
    private function belongsToUser(User $user, ApiToken $token): bool
    {
        return $token->tokenable_type === User::class
            && (int) $token->tokenable_id === (int) $user->id;
    }

    /**
     * Comprueba si el token pertenece a una cuenta con rol SuperAdmin (incluyendo cuentas en papelera).
     */
    private function belongsToSuperAdmin(ApiToken $token): bool
    {
        if ($token->tokenable_type !== User::class) {
            return false;
        }

        $owner = $token->relationLoaded('tokenable') ? $token->getRelation('tokenable') : null;
        if (! $owner instanceof User) {
            $owner = User::withTrashed()->find($token->tokenable_id);
        }

        return $owner instanceof User && $owner->isSuperAdmin();
    }
}
