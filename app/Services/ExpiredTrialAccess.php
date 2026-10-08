<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ExpiredTrialAccess
{
    public function __construct(private TrialLifecycleReadModel $lifecycle) {}

    public function expired(?Tenant $tenant): bool
    {
        return $tenant !== null && $this->lifecycle->isExpiredTrial($tenant);
    }

    public function denyMutation(Request $request): void
    {
        abort_if(
            $this->expired($request->user()?->tenant),
            403,
            'Free Trial organisasi Anda telah berakhir. Ajukan paket untuk melanjutkan.'
        );
    }

    public function redirectBlockedGet(Request $request): ?RedirectResponse
    {
        if (! $this->expired($request->user()?->tenant)) {
            return null;
        }

        return redirect()->route($request->user()->isTenantAdmin() ? 'tenant.dashboard' : 'user.dashboard', status: 303)
            ->with('error', 'Free Trial organisasi Anda telah berakhir. Data tetap tersimpan; ajukan paket untuk mengaktifkan kembali fitur.');
    }
}
