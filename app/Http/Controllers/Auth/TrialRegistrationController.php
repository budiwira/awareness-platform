<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\TrialProvisioningException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\StoreTrialRegistrationRequest;
use App\Services\TrialProvisioningService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class TrialRegistrationController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'initialView' => 'signup',
        ]);
    }

    public function store(StoreTrialRegistrationRequest $request, TrialProvisioningService $provisioning): RedirectResponse
    {
        try {
            $user = $provisioning->provision($request->safe()->only(['name', 'email', 'password']));
        } catch (TrialProvisioningException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'email' => 'Pendaftaran trial belum dapat diproses. Silakan coba lagi nanti.',
            ]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        try {
            event(new Registered($user));
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('verification.notice')->with('status', 'verification-delivery-failed');
        }

        return redirect()->route('verification.notice');
    }
}
