<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTrialOnboardingIsComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isTenantAdmin() || $user->tenant_id === null) {
            return $next($request);
        }

        if ($request->routeIs('trial.onboarding.*', 'logout', 'profile.*')) {
            return $next($request);
        }

        $tenant = Tenant::query()->find($user->tenant_id);
        $requiresOnboarding = $tenant !== null
            && $tenant->onboarding_completed_at === null
            && $tenant->subscriptions()->where('kind', 'trial')->where('status', 'active')->exists();

        if ($requiresOnboarding) {
            return redirect()->route('trial.onboarding.show');
        }

        return $next($request);
    }
}
