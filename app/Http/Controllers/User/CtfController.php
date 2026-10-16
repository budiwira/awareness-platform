<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\CtfChallenge;
use App\Models\CtfSolve;
use App\Services\ExpiredTrialAccess;
use App\Services\TenantEntitlement;
use App\Services\UserAccessManager;
use App\Support\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class CtfController extends Controller
{
    public function index(Request $request)
    {
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }

        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $tenant || ! $entitlement->hasFeature($tenant, 'ctf')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Fitur CTF Terkunci',
                'message' => 'Organisasi Anda belum mengaktifkan fitur Capture The Flag.',
                'cta' => 'Hubungi admin organisasi untuk upgrade',
            ])->toResponse(request())->setStatusCode(403);
        }

        // Per-user feature access check
        if (! app(UserAccessManager::class)->hasFeatureAccess($request->user(), 'ctf')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Akses Dibatasi',
                'message' => 'Admin telah membatasi akses Anda ke fitur CTF.',
                'cta' => 'Hubungi admin organisasi',
            ])->toResponse(request())->setStatusCode(403);
        }

        $solves = CtfSolve::where('user_id', $request->user()->id)
            ->get()
            ->keyBy('challenge_id');

        $challenges = CtfChallenge::where('is_active', true)
            ->where('status', 'published')
            ->whereNotNull('current_published_version_id')
            ->orderBy('points')
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'title' => $c->title,
                'description' => $c->description,
                'category' => $c->category,
                'difficulty' => $c->difficulty,
                'points' => $c->points,
                'hint' => $c->hint,
                'solved' => $solves->has($c->id),
                'solved_points' => $solves->get($c->id)?->points,
            ]);

        return Inertia::render('User/Ctf/Index', ['challenges' => $challenges]);
    }

    public function submit(Request $request, CtfChallenge $challenge)
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $tenant = $request->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $tenant || ! $entitlement->hasFeature($tenant, 'ctf')) {
            abort(403, 'Organisasi Anda belum mengaktifkan fitur CTF.');
        }

        // Per-user feature access check
        if (! app(UserAccessManager::class)->hasFeatureAccess($request->user(), 'ctf')) {
            abort(403, 'Admin telah membatasi akses Anda ke fitur CTF.');
        }

        if (! $challenge->is_active || $challenge->status !== 'published' || ! $challenge->current_published_version_id) {
            return redirect()->route('user.ctf.index');
        }

        $validated = $request->validate([
            'flag' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();

        $already = CtfSolve::where('user_id', $user->id)
            ->where('challenge_id', $challenge->id)
            ->exists();

        if ($already) {
            return redirect()->route('user.ctf.index');
        }

        // Verifikasi server-side: trim + case-insensitive
        $correct = $challenge->verifiesLegacyFlag($validated['flag']);

        if (! $correct) {
            Audit::log('ctf.failed_attempt', $challenge);

            return redirect()->back()->withErrors(['flag' => 'Flag salah. Coba lagi.']);
        }

        $grader = DB::connection('pgsql_ctf_grader');
        $created = $grader->transaction(function () use ($grader, $user, $challenge): int {
            $grader->select(
                "SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true)",
                [(string) $user->tenant_id, (string) $user->id],
            );

            return $grader->table('ctf_solves')->insertOrIgnore([
                'user_id' => $user->id,
                'tenant_id' => $user->tenant_id,
                'challenge_id' => $challenge->id,
                'challenge_version_id' => $challenge->current_published_version_id,
                'points' => $challenge->points,
                'awarded_points_snapshot' => $challenge->points,
                'grading_version' => 'legacy-bcrypt-v1',
                'provenance' => 'legacy_runtime',
                'solved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        if ($created === 0) {
            return redirect()->route('user.ctf.index');
        }

        Audit::log('ctf.solved', $challenge, ['points' => $challenge->points]);

        return redirect()->route('user.ctf.index');
    }
}
