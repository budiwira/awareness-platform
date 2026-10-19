<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Services\CtfCompetitionProjection;
use App\Services\ExpiredTrialAccess;
use App\Services\TenantEntitlement;
use App\Services\UserAccessManager;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CtfLeaderboardController extends Controller
{
    public function __construct(private CtfCompetitionProjection $competition) {}

    public function __invoke(Request $request)
    {
        if ($redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet($request)) {
            return $redirect;
        }

        $user = $request->user();
        $tenant = $user->tenant;
        if ($tenant === null) {
            abort(403);
        }

        if (! app(TenantEntitlement::class)->hasFeature($tenant, 'ctf')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Fitur CTF Terkunci',
                'message' => 'Organisasi Anda belum mengaktifkan fitur Capture The Flag.',
                'cta' => 'Hubungi admin organisasi untuk upgrade',
            ])->toResponse($request)->setStatusCode(403);
        }

        if (! app(UserAccessManager::class)->hasFeatureAccess($user, 'ctf')) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Akses Dibatasi',
                'message' => 'Admin telah membatasi akses Anda ke fitur CTF.',
                'cta' => 'Hubungi admin organisasi',
            ])->toResponse($request)->setStatusCode(403);
        }

        $optedOut = ! $user->show_on_leaderboard;
        $projection = $this->competition->leaderboard($tenant, $optedOut ? null : $user->id, 20);
        $safeEntry = static fn (array $entry): array => [
            'user_id' => $entry['user_id'],
            'display_name' => $entry['display_name'],
            'total_points' => $entry['total_points'],
            'challenges_solved' => $entry['challenges_solved'],
            'last_solved_at' => $entry['last_solved_at'],
            'rank' => $entry['rank'],
        ];

        return Inertia::render('User/Ctf/Leaderboard', [
            'entries' => array_map($safeEntry, $projection['entries']),
            'own' => $projection['own'] === null ? null : $safeEntry($projection['own']),
            'totalParticipants' => $projection['total_participants'],
            'optedOut' => $optedOut,
        ]);
    }
}
