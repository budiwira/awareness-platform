<?php

namespace App\Http\Middleware;

use App\Models\Subscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTrialEmailIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->hasVerifiedEmail() && $user->tenant_id !== null) {
            $isTrialRegistrant = Subscription::where('tenant_id', $user->tenant_id)
                ->where('kind', 'trial')
                ->exists();

            if ($isTrialRegistrant) {
                return redirect()->route('verification.notice');
            }
        }

        return $next($request);
    }
}
