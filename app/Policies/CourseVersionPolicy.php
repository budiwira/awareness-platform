<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\CourseVersion;
use App\Models\User;

class CourseVersionPolicy
{
    public function view(User $user, CourseVersion $version): bool
    {
        return $this->isPlatformAuthor($user);
    }

    public function update(User $user, CourseVersion $version): bool
    {
        return $this->isPlatformAuthor($user) && $version->state === 'draft';
    }

    public function reorder(User $user, CourseVersion $version): bool
    {
        return $this->update($user, $version);
    }

    public function readiness(User $user, CourseVersion $version): bool
    {
        return $this->isPlatformAuthor($user);
    }

    public function publish(User $user, CourseVersion $version): bool
    {
        return $this->isPlatformAuthor($user);
    }

    public function delete(User $user, CourseVersion $version): bool
    {
        return $this->update($user, $version);
    }

    private function isPlatformAuthor(User $user): bool
    {
        return $user->is_active
            && $user->deleted_at === null
            && $user->role === UserRole::SuperAdmin;
    }
}
