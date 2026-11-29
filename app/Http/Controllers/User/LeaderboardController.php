<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Scoring\AwarenessScoreProjection;
use Illuminate\Http\Request;
use Inertia\Inertia;

class LeaderboardController extends Controller
{
    public function __construct(
        private AwarenessScoreProjection $awarenessScore,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $tenant = $user->tenant;

        // Ambil semua user dalam tenant (hanya yang show_on_leaderboard = true)
        // Eager load relasi untuk hindari N+1 saat compute AwarenessScore per user
        $users = User::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'user')
            ->where('is_active', true)
            ->where('show_on_leaderboard', true)
            ->get();

        $scores = $this->awarenessScore->forLearners($users);

        $ranked = $users->map(function (User $u) use ($scores) {
            $scoreData = $scores->get($u->id);

            return [
                'id' => $u->id,
                'name' => $u->name,
                'score' => $scoreData['overall'],
                'status' => $scoreData['status'],
                'display' => $scoreData['display'],
            ];
        })->filter(fn (array $entry): bool => $entry['status'] === 'assessed')
            ->sort(function (array $left, array $right): int {
                return ($right['score'] <=> $left['score'])
                    ?: strcasecmp($left['name'], $right['name'])
                    ?: ($left['id'] <=> $right['id']);
            })->values();

        // Cari posisi current user
        $currentUserPosition = null;
        $currentUserData = null;

        foreach ($ranked as $index => $entry) {
            if ($entry['id'] === $user->id) {
                $currentUserPosition = $index + 1;
                $currentUserData = [
                    'name' => $entry['name'],
                    'score' => $entry['score'],
                    'status' => $entry['status'],
                    'display' => $entry['display'],
                ];
                break;
            }
        }

        if ($currentUserData === null && $user->show_on_leaderboard) {
            $currentScore = $scores->get($user->id) ?? $this->awarenessScore->forLearner($user);
            if ($currentScore['status'] === 'unassessed') {
                $currentUserData = [
                    'name' => $user->name,
                    'score' => 0,
                    'status' => 'unassessed',
                    'display' => 'Belum Dinilai',
                ];
            }
        }

        $publicLeaderboard = $ranked->take(20)->values()->map(
            fn (array $entry, int $index): array => [
                'rank' => $index + 1,
                'name' => $entry['name'],
                'score' => $entry['score'],
            ]
        );

        return Inertia::render('User/Leaderboard', [
            'leaderboard' => $publicLeaderboard,
            'currentUserPosition' => $currentUserPosition,
            'currentUserData' => $currentUserData,
            'totalParticipants' => $ranked->count(),
            'totalEligibleRankedParticipants' => $ranked->count(),
            'totalOptedInPopulation' => $users->count(),
        ]);
    }
}
