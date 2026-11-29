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

        $leaderboard = $users->map(function (User $u) use ($scores) {
            $scoreData = $scores->get($u->id);

            return [
                'id' => $u->id,
                'name' => $u->name,
                'avatar_path' => $u->avatar_path,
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

        // Ambil top 20
        $top20 = $leaderboard->take(20);

        // Cari posisi current user
        $currentUserPosition = null;
        $currentUserData = null;

        foreach ($leaderboard as $index => $entry) {
            if ($entry['id'] === $user->id) {
                $currentUserPosition = $index + 1;
                $currentUserData = $entry;
                break;
            }
        }

        if ($currentUserData === null && $user->show_on_leaderboard) {
            $currentScore = $scores->get($user->id) ?? $this->awarenessScore->forLearner($user);
            if ($currentScore['status'] === 'unassessed') {
                $currentUserData = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'avatar_path' => $user->avatar_path,
                    'score' => 0,
                    'status' => 'unassessed',
                    'display' => 'Belum Dinilai',
                ];
            }
        }

        return Inertia::render('User/Leaderboard', [
            'leaderboard' => $top20,
            'currentUserPosition' => $currentUserPosition,
            'currentUserData' => $currentUserData,
            'totalParticipants' => $leaderboard->count(),
            'totalEligibleRankedParticipants' => $leaderboard->count(),
            'totalOptedInPopulation' => $users->count(),
        ]);
    }
}
