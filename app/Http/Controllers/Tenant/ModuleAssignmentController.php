<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\ModuleAssignment;
use App\Services\ExpiredTrialAccess;
use App\Services\LegacyLearningCompatibility;
use App\Support\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class ModuleAssignmentController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', ModuleAssignment::class);

        $tenantId = $request->user()->tenant_id;
        $assignments = ModuleAssignment::with([
            'user' => fn ($query) => $query->withTrashed()->select(['id', 'name', 'email']),
            'module:id,title,duration_minutes',
        ])
            ->where('tenant_id', $tenantId)
            ->orderBy('created_at', 'desc')
            ->get();

        return Inertia::render('Tenant/Assignments/Index', [
            'assignments' => $assignments,
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', ModuleAssignment::class);

        Audit::log('module.assignment_creation_blocked', null, [
            'reason' => 'course_canonical_cutover',
        ]);

        abort(409, 'Penugasan Module baru telah dihentikan. Gunakan Penugasan Course.');
    }

    public function update(Request $request, ModuleAssignment $assignment)
    {
        Gate::authorize('update', $assignment);
        app(LegacyLearningCompatibility::class)->assertMutable($assignment);
        app(ExpiredTrialAccess::class)->denyMutation($request);

        $validated = $request->validate([
            'status' => ['required', 'in:cancelled'],
            'cancellation_reason' => ['required', 'string', 'max:1000'],
            'score' => ['prohibited'],
            'pretest_score' => ['prohibited'],
            'completed_at' => ['prohibited'],
            'pretest_completed_at' => ['prohibited'],
            'cancelled_at' => ['prohibited'],
            'cancelled_by' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'learner_id' => ['prohibited'],
            'training_module_id' => ['prohibited'],
        ]);

        DB::transaction(function () use ($assignment, $validated, $request) {
            $locked = ModuleAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, ['assigned', 'in_progress'], true), 422, 'Assignment sudah berstatus terminal.');

            $locked->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $request->user()->id,
                'cancellation_reason' => trim($validated['cancellation_reason']),
            ])->save();

            Audit::log('assignment.cancelled', $locked, [
                'reason' => $locked->cancellation_reason,
                'cancelled_by' => $locked->cancelled_by,
            ]);
        });

        return redirect()->route('tenant.assignments.index')->with('success', 'Penugasan dibatalkan.');
    }
}
