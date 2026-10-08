<?php

namespace App\Services;

use App\Models\PackageRequest;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;

class TrialLifecycleReadModel
{
    /**
     * @return array{
     *   subscription_type: string,
     *   lifecycle_state: string,
     *   package_name: string|null,
     *   started_at: string|null,
     *   expires_at: string|null,
     *   days_remaining: int|null,
     *   user_limit: int|null,
     *   users_used: int,
     *   pending_request: array{package_name: string, requested_at: string, note: string|null}|null
     * }
     */
    public function forTenant(Tenant $tenant): array
    {
        $now = now();
        $current = $tenant->currentSubscription();
        $current?->loadMissing('package');
        $trial = Subscription::query()
            ->with('package')
            ->where('tenant_id', $tenant->id)
            ->where('kind', 'trial')
            ->latest('id')
            ->first();
        $subscription = $current?->kind === 'standard' ? $current : ($trial ?? $current);
        $pending = PackageRequest::query()
            ->with('package')
            ->where('tenant_id', $tenant->id)
            ->where('status', 'pending')
            ->latest('created_at')
            ->first();

        return [
            'subscription_type' => $subscription === null ? 'none' : $subscription->kind,
            'lifecycle_state' => $this->state($subscription, $current, $now),
            'package_name' => $subscription?->package?->name,
            'started_at' => $subscription?->started_at?->toIso8601String(),
            'expires_at' => $subscription?->ends_at?->toIso8601String(),
            'days_remaining' => $this->daysRemaining($subscription, $now),
            'user_limit' => $subscription?->package?->max_users,
            'users_used' => User::query()
                ->where('tenant_id', $tenant->id)
                ->whereNull('deleted_at')
                ->count(),
            'pending_request' => $pending ? [
                'package_name' => $pending->package->name,
                'requested_at' => $pending->created_at->toIso8601String(),
                'note' => $pending->note,
            ] : null,
        ];
    }

    public function isExpiredTrial(Tenant $tenant): bool
    {
        return $this->forTenant($tenant)['lifecycle_state'] === 'expired';
    }

    private function state(?Subscription $subscription, ?Subscription $current, Carbon $now): string
    {
        if ($subscription === null) {
            return 'none';
        }

        if ($subscription->kind === 'standard' && $current?->is($subscription)) {
            return 'active';
        }

        if ($subscription->status === 'pending_verification') {
            return 'pending_verification';
        }

        if ($subscription->status === 'cancelled') {
            return 'cancelled';
        }

        if ($subscription->status === 'active' && $subscription->ends_at !== null && $now->greaterThanOrEqualTo($subscription->ends_at)) {
            return 'expired';
        }

        return $subscription->status;
    }

    private function daysRemaining(?Subscription $subscription, Carbon $now): ?int
    {
        if ($subscription?->kind !== 'trial' || $subscription->status !== 'active' || $subscription->ends_at === null) {
            return null;
        }

        if ($now->greaterThanOrEqualTo($subscription->ends_at)) {
            return 0;
        }

        return max(1, (int) ceil(($subscription->ends_at->getTimestamp() - $now->getTimestamp()) / 86400));
    }
}
