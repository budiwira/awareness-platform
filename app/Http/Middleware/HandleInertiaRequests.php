<?php

namespace App\Http\Middleware;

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

        if ($request->user() && $request->user()->tenant) {
            $entitlement = app(TenantEntitlement::class);
            $tenant = $request->user()->tenant;

            $entitlements = [
                'features' => $entitlement->getEntitledFeatures($tenant),
                'module_ids' => $entitlement->getEntitledModuleIds($tenant),
            ];
            $trialLifecycle = app(TrialLifecycleReadModel::class)->forTenant($tenant);
        }

        return array_merge(parent::share($request), [
            'auth' => [
                'user' => $request->user() ? array_merge(
                    $request->user()->only(['id', 'name', 'email', 'avatar_path']),
                    [
                        'role' => $request->user()->role->value,
                        'role_label' => ucwords(str_replace('_', ' ', $request->user()->role->value)),
                        'tenant_id' => $request->user()->tenant_id,
                        'tenant_name' => $request->user()->tenant?->name,
                    ]
                ) : null,
            ],
            'entitlements' => $entitlements,
            'trial_lifecycle' => $trialLifecycle,
            'unread' => $request->user() ? $request->user()->unreadNotifications()->count() : 0,
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
        ]);
    }
}
