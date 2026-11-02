<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\TtxSessionParticipant;
use App\Services\TtxSessionAccessService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TtxSessionController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->tenant_id !== null, 403);
        $hasCurrentEntitlement = app(TtxSessionAccessService::class)->hasCurrentEntitlement($user);

        if (! $hasCurrentEntitlement) {
            $sessions = app(TtxSessionAccessService::class)->discovery($user)
                ->map(function (array $session): array {
                    $status = $session['status'];

                    return [
                        ...$session,
                        'team_name' => null,
                        'facilitator_name' => null,
                        'access_available' => in_array($status, ['completed', 'cancelled'], true),
                        'action_label' => in_array($status, ['completed', 'cancelled'], true) ? $this->participantActionLabel($status) : 'Lihat status akses',
                        'action_url' => $status === 'completed'
                            ? route('tenant.ttx.sessions.participant-result', $session['id'])
                            : route('tenant.ttx.sessions.workspace', $session['id']),
                    ];
                });
        } else {
            $sessions = TtxSessionParticipant::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('user_id', $user->id)
                ->with(['team:id,name', 'session:id,title,status,scheduled_at,exercise_snapshot,created_by', 'session.facilitator:id,name'])
                ->get()
                ->filter(fn (TtxSessionParticipant $assignment) => $assignment->session !== null)
                ->filter(fn (TtxSessionParticipant $assignment) => $assignment->session->status->value !== 'draft')
                ->map(function (TtxSessionParticipant $assignment): array {
                    $status = $assignment->session->status->value;

                    return [
                        'id' => $assignment->session->id,
                        'title' => $assignment->session->title,
                        'scenario' => is_array($assignment->session->exercise_snapshot)
                            ? ($assignment->session->exercise_snapshot['title'] ?? null)
                            : null,
                        'status' => $status,
                        'scheduled_at' => $assignment->session->scheduled_at?->toISOString(),
                        'team_name' => $assignment->team?->name,
                        'facilitator_name' => $assignment->session->facilitator?->name,
                        'access_available' => true,
                        'action_label' => $this->participantActionLabel($status),
                        'action_url' => $status === 'completed'
                            ? route('tenant.ttx.sessions.participant-result', $assignment->session->id)
                            : route('tenant.ttx.sessions.workspace', $assignment->session->id),
                    ];
                })
                ->sortByDesc('id')
                ->values();
        }

        return Inertia::render('User/Ttx/Index', [
            'sessions' => $sessions,
            'ttx_available' => $hasCurrentEntitlement,
            'access_message' => $hasCurrentEntitlement ? null : TtxSessionAccessService::UNAVAILABLE_MESSAGE,
        ]);
    }

    private function participantActionLabel(string $status): string
    {
        return match ($status) {
            'ready' => 'Lihat Sesi & Bersiap',
            'in_progress' => 'Lanjutkan Session',
            'paused' => 'Lihat Status Session',
            'debrief' => 'Lihat Status Debrief',
            'completed' => 'Lihat Hasil',
            'cancelled' => 'Lihat Status Dihentikan',
            default => 'Menunggu',
        };
    }
}
