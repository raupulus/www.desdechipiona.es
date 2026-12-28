<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SocialPublication;
use App\Models\User;

/**
 * Política de autorización para la cola e historial de difusión en redes sociales.
 */
class SocialPublicationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, SocialPublication $publication): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, SocialPublication $publication): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, SocialPublication $publication): bool
    {
        return $user->isAdmin();
    }
}
