<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CancelTtxSessionRequest;
use App\Http\Requests\Tenant\RemoveTtxSessionFacilitatorRequest;
use App\Http\Requests\Tenant\StoreTtxSessionFacilitatorRequest;
use App\Models\TtxActionItem;
use App\Models\TtxExercise;
use App\Models\TtxPlaybook;
use App\Models\TtxSession;
use App\Models\TtxSessionResponse;
use App\Models\TtxSessionTeam;
use App\Models\User;
use App\Services\TtxSessionAccessService;
use App\Services\TtxSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class TtxSessionController extends Controller
{
    public function store(Request $request, TtxExercise $exercise, TtxSessionService $service)
    {
        Gate::authorize('create', TtxSession::class);
        abort_unless($exercise->tenant_id === $request->user()->tenant_id, 403);
        app(TtxSessionAccessService::class)->authorizeMutation($request->user());
        $data = $request->validate([
            'playbook_id' => ['required', 'integer', Rule::exists('ttx_playbooks', 'id')->where('tenant_id', $request->user()->tenant_id)->where('is_active', true)],
            'title' => ['required', 'string', 'max:255'],
            'scheduled_at' => ['nullable', 'date'],
        ]);
        $playbook = TtxPlaybook::query()->where('tenant_id', $request->user()->tenant_id)->findOrFail($data['playbook_id']);
        $session = $service->create($request->user(), $exercise, $data['title'], isset($data['scheduled_at']) ? new \DateTimeImmutable($data['scheduled_at']) : null, $playbook);

        return redirect()->route('tenant.ttx.sessions.prepare', $session);
    }

    public function index(Request $request, TtxSessionService $service)
    {
        Gate::authorize('viewAny', TtxSession::class);

        $access = app(TtxSessionAccessService::class);
        $hasCurrentEntitlement = $access->hasCurrentEntitlement($request->user());
        $sessions = ($hasCurrentEntitlement
            ? collect($service->index($request->user()))
            : $access->discovery($request->user())->map(fn (array $session): array => [
                ...$session,
                'facilitator_name' => $request->user()->name,
                'participant_count' => null,
                'team_count' => null,
                'action_label' => 'Lihat status akses',
                'action_url' => $this->sessionActionUrl($session['status'], $session['id']),
            ]))
            ->map(fn (array $session): array => [
                ...$session,
                'access_available' => in_array($session['status'], ['completed', 'cancelled'], true) || $hasCurrentEntitlement,
            ])->all();

        return Inertia::render('Tenant/Ttx/Sessions/Index', [
            'sessions' => $sessions,
            'ttx_available' => $hasCurrentEntitlement,
            'access_message' => $hasCurrentEntitlement ? null : TtxSessionAccessService::UNAVAILABLE_MESSAGE,
            'scenarios' => ! $hasCurrentEntitlement ? [] : TtxExercise::query()
                ->where('tenant_id', $request->user()->tenant_id)
                ->whereHas('injects')
                ->orderBy('title')
                ->get(['id', 'title', 'playbook_id'])
                ->map(fn (TtxExercise $exercise) => ['id' => $exercise->id, 'title' => $exercise->title, 'recommended_playbook_id' => $exercise->playbook_id]),
            'playbooks' => ! $hasCurrentEntitlement ? [] : TtxPlaybook::query()
                ->where('tenant_id', $request->user()->tenant_id)
                ->where('is_active', true)
                ->orderBy('title')
                ->get(['id', 'title'])
                ->map(fn (TtxPlaybook $playbook) => ['id' => $playbook->id, 'title' => $playbook->title]),
        ]);
    }

    public function show(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('view', $session);
        app(TtxSessionAccessService::class)->authorizeRuntimeRead($request->user(), $session);

        return response()->json($service->readModel($request->user(), $session));
    }

    public function prepare(Request $request, TtxSession $session, TtxSessionService $service)
    {
        abort_unless($request->user()->isTenantAdmin(), 403);
        if ($response = $this->unavailableRuntimeResponse($request, $session)) {
            return $response;
        }
        Gate::authorize('prepare', $session);
        $payload = $service->preparationReadModel($request->user(), $session);

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return Inertia::render(
            'Tenant/Ttx/Sessions/Prepare',
            $payload
        );
    }

    public function storeFacilitator(StoreTtxSessionFacilitatorRequest $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('manageFacilitators', $session);
        $this->requireActiveTtxEntitlement($request);
        $service->addCoFacilitator($request->user(), $session, (int) $request->validated('user_id'));

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()), 201);
    }

    public function removeFacilitator(RemoveTtxSessionFacilitatorRequest $request, TtxSession $session, int $user, TtxSessionService $service)
    {
        Gate::authorize('manageFacilitators', $session);
        $this->requireActiveTtxEntitlement($request);
        $service->removeCoFacilitator($request->user(), $session, $user);

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()));
    }

    public function assign(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('assign', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate(['user_id' => ['required', 'integer'], 'team_id' => ['required', 'integer']]);
        $participant = User::whereKey($data['user_id'])->firstOrFail();
        $team = TtxSessionTeam::whereKey($data['team_id'])->firstOrFail();
        $service->assignParticipant($request->user(), $session, $participant, $team);

        if ($request->expectsJson()) {
            return response()->json($service->preparationReadModel($request->user(), $session->fresh()));
        }

        return back();
    }

    public function storeTeam(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('assign', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'not_regex:/^\s*$/'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $service->createTeam($request->user(), $session, $data['name'], $data['description'] ?? null);

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()), 201);
    }

    public function removeTeam(Request $request, TtxSession $session, int $team, TtxSessionService $service)
    {
        Gate::authorize('assign', $session);
        $this->requireActiveTtxEntitlement($request);
        $service->removeTeam($request->user(), $session, $team);

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()));
    }

    public function updateTeamResponsibilities(Request $request, TtxSession $session, int $team, TtxSessionService $service)
    {
        Gate::authorize('assign', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate([
            'responsibilities' => ['nullable', 'string', 'max:5000'],
        ]);
        $service->updateTeamResponsibilities($request->user(), $session, $team, $data['responsibilities']);

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()));
    }

    public function storeResponsibilityAssignment(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('assign', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate([
            'team_id' => ['required', 'integer'],
            'playbook_phase_key' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]+$/'],
            'role' => ['required', 'string', Rule::in(['primary', 'support'])],
        ]);
        $service->assignResponsibility(
            $request->user(),
            $session,
            (int) $data['team_id'],
            $data['playbook_phase_key'],
            $data['role']
        );

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()), 201);
    }

    public function updateResponsibilityAssignment(Request $request, TtxSession $session, int $assignment, TtxSessionService $service)
    {
        Gate::authorize('assign', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate([
            'role' => ['required', 'string', Rule::in(['primary', 'support'])],
            'team_id' => ['sometimes', 'required', 'integer'],
        ]);

        $service->updateResponsibilityAssignment($request->user(), $session, $assignment, $data['role'], isset($data['team_id']) ? (int) $data['team_id'] : null);

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()));
    }

    public function removeResponsibilityAssignment(Request $request, TtxSession $session, int $assignment, TtxSessionService $service)
    {
        Gate::authorize('assign', $session);
        $this->requireActiveTtxEntitlement($request);
        $service->removeResponsibilityAssignment($request->user(), $session, $assignment);

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()));
    }

    public function remove(Request $request, TtxSession $session, int $participant, TtxSessionService $service)
    {
        Gate::authorize('prepare', $session);
        $this->requireActiveTtxEntitlement($request);
        $service->removeParticipant($request->user(), $session, $participant);

        return response()->json($service->preparationReadModel($request->user(), $session->fresh()));
    }

    public function ready(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('prepare', $session);
        $this->requireActiveTtxEntitlement($request);
        $session = $service->markReady($request->user(), $session);

        return response()->json($service->preparationReadModel($request->user(), $session));
    }

    public function start(TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('start', $session);
        $this->requireActiveTtxEntitlement(request());

        return response()->json($service->readModel(request()->user(), $service->start(request()->user(), $session)));
    }

    public function advance(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('advance', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate([
            'expected_active_inject_id' => ['required', 'integer', 'min:1'],
            'confirm_incomplete' => ['sometimes', 'boolean'],
        ]);

        return response()->json($service->advanceInject(
            $session,
            $request->user(),
            (bool) ($data['confirm_incomplete'] ?? false),
            (int) $data['expected_active_inject_id'],
        ));
    }

    public function pause(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('pause', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        return response()->json($service->readModel(
            $request->user(),
            $service->pause($request->user(), $session, $data['reason'] ?? null),
        ));
    }

    public function resume(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('resume', $session);
        $this->requireActiveTtxEntitlement($request);

        return response()->json($service->readModel(
            $request->user(),
            $service->resume($request->user(), $session),
        ));
    }

    public function cancel(CancelTtxSessionRequest $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('cancel', $session);
        $this->requireActiveTtxEntitlement($request);
        $cancelled = $service->cancel(
            $request->user(),
            $session,
            (string) $request->validated('cancellation_reason'),
        );

        return response()->json($service->readModel($request->user(), $cancelled));
    }

    public function console(Request $request, TtxSession $session)
    {
        abort_unless($request->user()->isTenantAdmin(), 403);
        if ($response = $this->unavailableRuntimeResponse($request, $session)) {
            return $response;
        }
        Gate::authorize('facilitate', $session);

        return Inertia::render('Tenant/Ttx/Sessions/FacilitatorConsole', [
            'sessionId' => $session->id,
        ]);
    }

    public function workspace(Request $request, TtxSession $session)
    {
        abort_unless($request->user()->role === UserRole::User, 403);
        if ($response = $this->unavailableRuntimeResponse($request, $session)) {
            return $response;
        }
        Gate::authorize('participate', $session);

        return Inertia::render('Tenant/Ttx/Sessions/ParticipantWorkspace', [
            'sessionId' => $session->id,
        ]);
    }

    public function debrief(Request $request, TtxSession $session, TtxSessionService $service)
    {
        abort_unless($request->user()->isTenantAdmin(), 403);
        if ($response = $this->unavailableRuntimeResponse($request, $session)) {
            return $response;
        }
        Gate::authorize('debrief', $session);
        $payload = $service->debriefReadModel($request->user(), $session);

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return Inertia::render('Tenant/Ttx/Sessions/Debrief', [
            'sessionId' => $session->id,
        ]);
    }

    public function result(TtxSession $session)
    {
        Gate::authorize('debrief', $session);
        abort_unless($session->status->value === 'completed', 409);

        return Inertia::render('Tenant/Ttx/Sessions/Debrief', [
            'sessionId' => $session->id,
            'resultMode' => true,
        ]);
    }

    public function participantResult(TtxSession $session)
    {
        Gate::authorize('participate', $session);
        abort_unless($session->status->value === 'completed', 409);

        return Inertia::render('Tenant/Ttx/Sessions/ParticipantWorkspace', [
            'sessionId' => $session->id,
            'resultMode' => true,
        ]);
    }

    public function updateEvaluation(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('debrief', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate([
            'evaluations' => ['required', 'array', 'min:1', 'max:6'],
            'evaluations.*.dimension' => ['required', 'string', 'distinct', Rule::in(array_keys(TtxSessionService::EVALUATION_DIMENSIONS))],
            'evaluations.*.rating' => ['required', 'string', Rule::in(array_keys(TtxSessionService::EVALUATION_RATINGS))],
            'evaluations.*.evidence' => ['nullable', 'string', 'max:5000'],
            'evaluations.*.finding' => ['nullable', 'string', 'max:5000'],
        ]);
        $service->updateEvaluation($request->user(), $session, $data['evaluations']);

        return response()->json($service->debriefReadModel($request->user(), $session->fresh()));
    }

    public function storeActionItem(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('debrief', $session);
        $this->requireActiveTtxEntitlement($request);
        $item = $service->createActionItem($request->user(), $session, $this->validateActionItem($request));

        return response()->json($item, 201);
    }

    public function updateActionItem(Request $request, TtxSession $session, TtxActionItem $actionItem, TtxSessionService $service)
    {
        Gate::authorize('debrief', $session);
        abort_unless($actionItem->session_id === $session->id, 404);
        $this->requireActiveTtxEntitlement($request);
        $item = $service->updateActionItem($request->user(), $session, $actionItem, $this->validateActionItem($request));

        return response()->json($item);
    }

    public function updateAfterActionSummary(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('debrief', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate([
            'overall_summary' => ['required', 'string', 'max:10000'],
            'strengths' => ['required', 'string', 'max:10000'],
            'improvement_areas' => ['required', 'string', 'max:10000'],
            'key_lessons' => ['required', 'string', 'max:10000'],
        ]);
        $service->updateAfterActionSummary($request->user(), $session, $data);

        return response()->json($service->debriefReadModel($request->user(), $session->fresh()));
    }

    public function complete(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('debrief', $session);
        $this->requireActiveTtxEntitlement($request);
        $completed = $service->complete($request->user(), $session);

        return response()->json($service->debriefReadModel($request->user(), $completed));
    }

    public function storeResponse(Request $request, TtxSession $session, TtxSessionService $service)
    {
        Gate::authorize('respond', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate($this->responseRules($session, true));
        $response = $service->storeResponse($request->user(), $session, (int) $data['session_inject_id'], $data);

        return response()->json($service->participantResponseReadModel($request->user(), $session, $response), 201);
    }

    public function updateResponse(Request $request, TtxSession $session, TtxSessionResponse $response, TtxSessionService $service)
    {
        abort_unless($response->session_id === $session->id, 404);
        Gate::authorize('respond', $session);
        $this->requireActiveTtxEntitlement($request);
        $data = $request->validate($this->responseRules($session, false));
        $updated = $service->updateResponse($request->user(), $session, $response->id, (int) $data['expected_revision'], $data);

        return response()->json($service->participantResponseReadModel($request->user(), $session, $updated));
    }

    private function validateActionItem(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255', 'not_regex:/^\s*$/'],
            'owner' => ['required', 'string', 'max:255', 'not_regex:/^\s*$/'],
            'priority' => ['required', 'string', Rule::in(['low', 'medium', 'high'])],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['required', 'string', Rule::in(['open', 'completed'])],
            'capability_code' => ['nullable', 'string', Rule::in(['EX-1', 'EX-2', 'EX-3', 'EX-4', 'EX-5', 'EX-6'])],
            'playbook_phase_key' => ['nullable', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]+$/'],
            'category' => ['nullable', 'string', Rule::in(['corrective_action', 'playbook_improvement'])],
        ]);
    }

    private function requireActiveTtxEntitlement(Request $request): void
    {
        app(TtxSessionAccessService::class)->authorizeMutation($request->user());
    }

    private function unavailableRuntimeResponse(Request $request, TtxSession $session)
    {
        $access = app(TtxSessionAccessService::class);
        if ($access->canReadRuntime($request->user(), $session)) {
            return null;
        }

        abort_unless(
            $session->wasResolvedThroughRuntimeDiscovery()
                || $access->canDiscover($request->user(), $session),
            403,
        );

        if ($request->expectsJson()) {
            abort(403, TtxSessionAccessService::UNAVAILABLE_MESSAGE);
        }

        return Inertia::render('Tenant/Ttx/Sessions/Unavailable', [
            'session' => $access->unavailableProjection($session),
            'message' => TtxSessionAccessService::UNAVAILABLE_MESSAGE,
            'backUrl' => $request->user()->isTenantAdmin()
                ? route('tenant.ttx.sessions.index')
                : route('user.ttx.index'),
        ]);
    }

    private function responseRules(TtxSession $session, bool $creating): array
    {
        $required = ['required', 'string', 'max:10000', 'not_regex:/^\s*$/'];
        $optional = ['nullable', 'string', 'max:10000'];

        return [
            ...($creating
                ? ['session_inject_id' => ['required', 'integer']]
                : ['expected_revision' => ['required', 'integer', 'min:1']]),
            'decision' => $required,
            'rationale' => $session->response_contract_version >= 2 ? $required : $optional,
            'owner' => $optional,
            'immediate_actions' => $session->response_contract_version >= 2 ? $required : $optional,
            'coordination_handoff' => $session->response_contract_version >= 2 ? $required : $optional,
            'escalation' => $optional,
            'unknowns' => $optional,
            'notes' => $optional,
        ];
    }

    private function sessionActionUrl(string $status, int $sessionId): string
    {
        return match ($status) {
            'draft' => route('tenant.ttx.sessions.prepare', $sessionId),
            'debrief' => route('tenant.ttx.sessions.debrief', $sessionId),
            'completed' => route('tenant.ttx.sessions.result', $sessionId),
            'cancelled' => route('tenant.ttx.sessions.debrief', $sessionId),
            default => route('tenant.ttx.sessions.console', $sessionId),
        };
    }
}
