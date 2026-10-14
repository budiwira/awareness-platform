<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\TtxPlaybook;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

class TtxPlaybookService
{
    public function __construct(private readonly TenantEntitlement $entitlement) {}

    /** @param array{title: string, description?: string|null, content?: string|null} $data */
    public function create(User $actor, array $data, string $requestId): TtxPlaybook
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($actor, $data, $requestId): TtxPlaybook {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["ttx-playbook:{$actor->tenant_id}:{$requestId}"]);

            $existingAudit = AuditLog::query()
                ->where('tenant_id', $actor->tenant_id)
                ->where('actor_user_id', $actor->id)
                ->where('action', 'ttx.playbook_created')
                ->where('properties->request_id', $requestId)
                ->first();

            if ($existingAudit !== null) {
                return TtxPlaybook::query()
                    ->where('tenant_id', $actor->tenant_id)
                    ->findOrFail((int) $existingAudit->subject_id);
            }

            $playbook = TtxPlaybook::create([
                'tenant_id' => $actor->tenant_id,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'content' => $data['content'] ?? null,
                'is_active' => true,
            ]);

            Audit::logAs($actor, 'ttx.playbook_created', $playbook, [
                'playbook_id' => $playbook->id,
                'request_id' => $requestId,
            ]);

            return $playbook;
        });
    }

    /** @param array{title: string, description?: string|null, content?: string|null} $data */
    public function update(User $actor, TtxPlaybook $playbook, array $data): bool
    {
        $this->authorize($actor, $playbook);

        return DB::transaction(function () use ($actor, $playbook, $data): bool {
            $locked = TtxPlaybook::query()
                ->where('tenant_id', $actor->tenant_id)
                ->lockForUpdate()
                ->findOrFail($playbook->id);
            $locked->fill([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'content' => $data['content'] ?? null,
            ]);
            $changedFields = array_keys($locked->getDirty());

            if ($changedFields === []) {
                return false;
            }

            $locked->save();
            Audit::logAs($actor, 'ttx.playbook_updated', $locked, [
                'playbook_id' => $locked->id,
                'changed_fields' => $changedFields,
            ]);

            return true;
        });
    }

    public function setActive(User $actor, TtxPlaybook $playbook, bool $active): bool
    {
        $this->authorize($actor, $playbook);

        return DB::transaction(function () use ($actor, $playbook, $active): bool {
            $locked = TtxPlaybook::query()
                ->where('tenant_id', $actor->tenant_id)
                ->lockForUpdate()
                ->findOrFail($playbook->id);

            if ($locked->is_active === $active) {
                return false;
            }

            $locked->update(['is_active' => $active]);
            Audit::logAs($actor, $active ? 'ttx.playbook_reactivated' : 'ttx.playbook_deactivated', $locked, [
                'playbook_id' => $locked->id,
                'changed_fields' => ['is_active'],
            ]);

            return true;
        });
    }

    private function authorize(User $actor, ?TtxPlaybook $playbook = null): void
    {
        abort_unless(
            $actor->is_active
                && $actor->isTenantAdmin()
                && $actor->tenant_id !== null
                && ($playbook === null || $playbook->tenant_id === $actor->tenant_id),
            403,
        );
        abort_unless($actor->tenant !== null && $this->entitlement->hasFeature($actor->tenant, 'ttx'), 403, 'Organisasi Anda belum mengaktifkan fitur TTX.');
    }
}
