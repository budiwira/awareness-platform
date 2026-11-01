<?php

namespace App\Http\Controllers;

use App\Models\CtfEvent;
use App\Services\CtfEventLeaderboardProjection;
use App\Services\CtfEventRuntimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CtfEventLeaderboardController extends Controller
{
    public function __construct(
        private readonly CtfEventLeaderboardProjection $leaderboard,
        private readonly CtfEventRuntimeService $runtime,
    ) {}

    public function __invoke(Request $request, CtfEvent $event): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor === null, 401);
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        if ($actor->isUser()) {
            $this->runtime->event($actor, $event);
        }

        return response()->json($this->leaderboard->leaderboard(
            $actor,
            $event,
            (int) ($validated['page'] ?? 1),
        ));
    }
}
