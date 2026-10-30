<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ModuleAssignment;
use App\Models\User;

class LegacyLearningNavigationReadModel
{
    public function __construct(
        private LegacyLearningCompatibility $compatibility,
        private ExpiredTrialAccess $expiredTrialAccess,
        private UserAccessManager $accessManager,
    ) {}

    /**
     * @return array{has_active: bool, has_history: bool}
     */
    public function forUser(?User $user): array
    {
        $projection = [
            'has_active' => false,
            'has_history' => false,
        ];

        if ($user?->role !== UserRole::User || ! $user->tenant) {
            return $projection;
        }

        $baseQuery = ModuleAssignment::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id);
        $this->compatibility->constrainToPreCutover($baseQuery);

        $projection['has_history'] = (clone $baseQuery)
            ->whereIn('status', ['completed', 'cancelled'])
            ->exists();

        if ($this->expiredTrialAccess->expired($user->tenant)) {
            return $projection;
        }

        $activeModuleIds = (clone $baseQuery)
            ->whereIn('status', ['assigned', 'in_progress'])
            ->pluck('training_module_id')
            ->unique();

        $projection['has_active'] = $activeModuleIds->contains(
            fn (int $moduleId): bool => $this->accessManager->hasModuleAccessById($user, $moduleId)
        );

        return $projection;
    }
}
