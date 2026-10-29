<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\ModuleAssignment;
use App\Services\LegacyLearningCompatibility;
use App\Services\TenantEntitlement;
use App\Services\TrialLifecycleReadModel;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $entitlements = null;
        $trialLifecycle = null;
        $legacyLearning = ['has_records' => false];

        if ($request->user() && $request->user()->tenant) {
            $entitlement = app(TenantEntitlement::class);
            $tenant = $request->user()->tenant;

            $entitlements = [
                'features' => $entitlement->getEntitledFeatures($tenant),
                'module_ids' => $entitlement->getEntitledModuleIds($tenant),
            ];
            $trialLifecycle = app(TrialLifecycleReadModel::class)->forTenant($tenant);
        }

        if ($request->user()?->role === UserRole::User) {
            $legacyQuery = ModuleAssignment::query()
                ->where('tenant_id', $request->user()->tenant_id)
                ->where('user_id', $request->user()->id);
            app(LegacyLearningCompatibility::class)->constrainToPreCutover($legacyQuery);
            $legacyLearning['has_records'] = $legacyQuery->exists();
        }

        return array_merge(parent::share($request), [
            'auth' => [
                'user' => $request->user() ? array_merge(
                    $request->user()->only(['id', 'name', 'email', 'avatar_path']),
                    [
                        'role' => $request->user()->role->value,
                        'role_label' => $request->user()->role->label(),
                        'tenant_id' => $request->user()->tenant_id,
                        'tenant_name' => $request->user()->tenant?->name,
                    ]
                ) : null,
            ],
            'entitlements' => $entitlements,
            'trial_lifecycle' => $trialLifecycle,
            'legacy_learning' => $legacyLearning,
            'unread' => $request->user() ? $request->user()->unreadNotifications()->count() : 0,
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
        ]);
    }
}
