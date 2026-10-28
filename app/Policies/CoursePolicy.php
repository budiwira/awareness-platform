<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\User;

class CoursePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isPlatformAuthor($user);
    }

    public function view(User $user, Course $course): bool
    {
        return $this->isPlatformAuthor($user);
    }

    public function create(User $user): bool
    {
        return $this->isPlatformAuthor($user);
    }

    public function update(User $user, Course $course): bool
    {
        return $this->isPlatformAuthor($user);
    }

    public function manageEntitlements(User $user, Course $course): bool
    {
        return $this->isPlatformAuthor($user);
    }

    public function retire(User $user, Course $course): bool
    {
        return $this->isPlatformAuthor($user);
    }

    private function isPlatformAuthor(User $user): bool
    {
        return $user->is_active
            && $user->deleted_at === null
            && $user->role === UserRole::SuperAdmin;
    }
}
