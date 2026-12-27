<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Policy de autorización para la gestión de tokens de API en el panel Filament.
 *
 * Un administrador (`admin`) puede gestionar tokens propios y de usuarios no SuperAdmin.
 * Solo un `superadmin` puede ver, emitir o revocar tokens pertenecientes a otro `superadmin`.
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
        return $user->isAdmin() && ($user->isSuperAdmin() || ! $this->belongsToSuperAdmin($token));
    }

    /**
     * Determina si el usuario puede emitir nuevos tokens.
     */
    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determina si el usuario puede actualizar un token concreto.
     */
    public function update(User $user, ApiToken $token): bool
    {
        return $this->view($user, $token);
    }

    /**
     * Determina si el usuario puede revocar un token concreto.
     */
    public function delete(User $user, ApiToken $token): bool
    {
        return $this->view($user, $token);
    }

    /**
     * Determina si el usuario puede revocar tokens en lote.
     */
    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Comprueba si el token pertenece a una cuenta con rol SuperAdmin.
     */
    private function belongsToSuperAdmin(ApiToken $token): bool
    {
        if ($token->tokenable_type !== User::class) {
            return false;
        }

        $owner = $token->relationLoaded('tokenable')
            ? $token->getRelation('tokenable')
            : User::withTrashed()->find($token->tokenable_id);

        return $owner instanceof User && $owner->isSuperAdmin();
    }
}
