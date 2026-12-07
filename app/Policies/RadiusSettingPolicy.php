<?php

namespace App\Policies;

use App\Models\User;

/**
 * Restricts global FreeRADIUS settings management to store owners only.
 */
class RadiusSettingPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isOwner();
    }

    public function update(User $user): bool
    {
        return $user->isOwner();
    }

    public function testConnection(User $user): bool
    {
        return $user->isOwner();
    }
}
