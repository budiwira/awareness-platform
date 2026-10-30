<?php

namespace App\Http\Controllers;

use App\Models\PhishingTarget;
use App\Services\PhishingCourseRemediationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PhishingTrapController extends Controller
{
    public function show(Request $request, string $token)
    {
        abort_unless(strlen($token) === 64 && ctype_alnum($token), 404);
        $this->clearDatabaseActorContext();

        $redemption = DB::selectOne('SELECT * FROM redeem_phishing_target(?)', [$token]);

        if (! $redemption) {
            abort(404);
        }

        DB::statement("SELECT set_config('app.user_id', ?, false), set_config('app.role', 'tenant_admin', false), set_config('app.tenant_id', ?, false)", [
            (string) $redemption->remediation_actor_id,
            (string) $redemption->tenant_id,
        ]);

        try {
            $target = PhishingTarget::query()->findOrFail((int) $redemption->target_id);
            $remedialAssigned = app(PhishingCourseRemediationService::class)->assign($target);
        } finally {
            $this->clearDatabaseActorContext();
        }

        return Inertia::render('Public/PhishingTeaching', [
            'campaignTitle' => (string) $redemption->campaign_title,
            'remedialAssigned' => $remedialAssigned,
        ]);
    }

    private function clearDatabaseActorContext(): void
    {
        DB::statement("SELECT set_config('app.user_id', '', false), set_config('app.role', '', false), set_config('app.tenant_id', '', false)");
    }
}
