<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AuditLogController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user();
        abort_unless(in_array($actor->role, [UserRole::SuperAdmin, UserRole::TenantAdmin], true), 403);

        $logs = AuditLog::query()
            ->when($actor->role === UserRole::TenantAdmin, fn ($query) => $query->where('tenant_id', $actor->tenant_id))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $actorNames = User::query()
            ->whereIn('id', $logs->getCollection()->pluck('actor_user_id')->filter())
            ->pluck('name', 'id');

        $logs->through(fn (AuditLog $log): array => [
            'id' => $log->id,
            'action' => $log->action,
            'actor_name' => $log->actor_user_id === null
                ? 'Sistem'
                : ($actorNames[$log->actor_user_id] ?? 'Pengguna tidak aktif'),
            'scope' => $log->tenant_id === null ? 'Platform' : 'Organisasi',
            'subject_type' => $log->subject_type === null
                ? null
                : class_basename($log->subject_type),
            'created_at' => $log->created_at?->toIso8601String(),
        ]);

        return Inertia::render('AuditLogs/Index', [
            'logs' => $logs,
            'scopeLabel' => $actor->role === UserRole::SuperAdmin ? 'Platform' : 'Organisasi',
        ]);
    }
}
