<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CancelAwarenessProgramRequest;
use App\Http\Requests\Tenant\CompleteAwarenessProgramRequest;
use App\Http\Requests\Tenant\ScheduleAwarenessProgramRequest;
use App\Http\Requests\Tenant\StoreAwarenessProgramRequest;
use App\Http\Requests\Tenant\UpdateAwarenessProgramRequest;
use App\Models\AwarenessProgram;
use App\Services\AwarenessProgramReadModel;
use App\Services\AwarenessProgramService;
use App\Services\ExpiredTrialAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AwarenessProgramController extends Controller
{
    public function __construct(
        private readonly AwarenessProgramService $programs,
        private readonly AwarenessProgramReadModel $readModel,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Tenant/AwarenessPrograms/Index', $this->readModel->index(
            $request->user(), $request->string('status')->toString(), $request->string('search')->toString(),
        ));
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Tenant/AwarenessPrograms/Create', [
            'options' => $this->readModel->formOptions($request->user()),
        ]);
    }

    public function store(StoreAwarenessProgramRequest $request): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $program = $this->programs->create($request->user(), $request->validated(), $request->validated('course_ids'));

        return redirect()->route('tenant.awareness-programs.show', $program)->with('success', 'Draft Awareness Program berhasil dibuat.');
    }

    public function show(Request $request, AwarenessProgram $awarenessProgram): Response
    {
        return Inertia::render('Tenant/AwarenessPrograms/Show', [
            'program' => $this->readModel->detail($request->user(), $awarenessProgram),
            'options' => $this->readModel->formOptions($request->user()),
        ]);
    }

    public function update(UpdateAwarenessProgramRequest $request, AwarenessProgram $awarenessProgram): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $this->programs->updateDraft($request->user(), $awarenessProgram, $request->validated(), $request->validated('course_ids'));

        return back()->with('success', 'Draft Awareness Program diperbarui.');
    }

    public function schedule(ScheduleAwarenessProgramRequest $request, AwarenessProgram $awarenessProgram): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $this->programs->schedule($request->user(), $awarenessProgram);

        return back()->with('success', 'Awareness Program berhasil dijadwalkan.');
    }

    public function cancel(CancelAwarenessProgramRequest $request, AwarenessProgram $awarenessProgram): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $this->programs->cancel($request->user(), $awarenessProgram, $request->string('cancellation_reason')->toString());

        return back()->with('success', 'Awareness Program dibatalkan. Konfigurasi dan riwayat tetap disimpan.');
    }

    public function complete(CompleteAwarenessProgramRequest $request, AwarenessProgram $awarenessProgram): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $this->programs->complete($request->user(), $awarenessProgram);

        return back()->with('success', 'Awareness Program diselesaikan secara administratif. Bukti pembelajaran tetap tersedia.');
    }
}
