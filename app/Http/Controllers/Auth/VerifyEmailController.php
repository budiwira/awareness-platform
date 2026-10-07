<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\TrialActivationService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(EmailVerificationRequest $request, TrialActivationService $activation): RedirectResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->intended(route('dashboard', absolute: false).'?verified=1');
        }

        $activated = DB::transaction(function () use ($request, $activation): bool {
            if (! $request->user()->markEmailAsVerified()) {
                return false;
            }

            return $activation->activate($request->user());
        });

        if ($request->user()->hasVerifiedEmail()) {
            event(new Verified($request->user()));
        }

        if ($activated) {
            return redirect()->route('trial.onboarding');
        }

        return redirect()->intended(route('dashboard', absolute: false).'?verified=1');
    }
}
