<?php

namespace App\Services;

use App\Enums\TtxSessionStatus;
use App\Models\TtxSession;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TtxSessionAccessService
{
    public const UNAVAILABLE_MESSAGE = 'Tabletop tidak tersedia pada paket organisasi saat ini. Data session tetap tersimpan dan dapat dilanjutkan jika akses Tabletop diaktifkan kembali.';

    public function __construct(private TenantEntitlement $entitlement) {}

    public function hasCurrentEntitlement(User $actor): bool
    {
        return $actor->tenant !== null
            && $this->entitlement->hasFeature($actor->tenant, 'ttx');
    }

    public function canReadRuntime(User $actor, TtxSession $session): bool
    {
        return in_array($session->status, [TtxSessionStatus::Completed, TtxSessionStatus::Cancelled], true)
            || $this->hasCurrentEntitlement($actor);
    }

    public function authorizeRuntimeRead(User $actor, TtxSession $session): void
    {
        abort_unless($this->canReadRuntime($actor, $session), 403, self::UNAVAILABLE_MESSAGE);
    }

    public function authorizeMutation(User $actor): void
    {
        abort_unless($this->hasCurrentEntitlement($actor), 403, self::UNAVAILABLE_MESSAGE);
    }

    /** @return Collection<int, covariant array{id: int, title: string, scenario: ?string, status: string, scheduled_at: ?string}> */
    public function discovery(User $actor): Collection
    {
        abort_unless($actor->is_active && $actor->deleted_at === null && $actor->tenant_id !== null, 403);

        $sessions = [];
        foreach (DB::select('SELECT * FROM ttx_runtime_discover_sessions()') as $session) {
            $id = $session->id ?? null;
            $title = $session->title ?? null;
            $scenario = $session->scenario ?? null;
            $status = $session->status ?? null;
            $scheduledAt = $session->scheduled_at ?? null;

            if ((! is_int($id) && (! is_string($id) || ! ctype_digit($id)))
                || ! is_string($title)
                || ($scenario !== null && ! is_string($scenario))
                || ! is_string($status)
                || ($scheduledAt !== null && ! is_string($scheduledAt))) {
                throw new \UnexpectedValueException('Invalid TTX discovery projection returned by the database.');
            }

            $sessions[] = [
                'id' => (int) $id,
                'title' => $title,
                'scenario' => $scenario,
                'status' => $status,
                'scheduled_at' => $scheduledAt,
            ];
        }

        return collect($sessions);
    }

    public function canDiscover(User $actor, TtxSession $session): bool
    {
        return $this->discovery($actor)->contains(
            fn (array $candidate): bool => $candidate['id'] === $session->id,
        );
    }

    /** @return array{id: int, title: string, scenario: ?string, status: string, scheduled_at: ?string} */
    public function unavailableProjection(TtxSession $session): array
    {
        return [
            'id' => $session->id,
            'title' => $session->title,
            'scenario' => is_array($session->exercise_snapshot)
                ? ($session->exercise_snapshot['title'] ?? null)
                : null,
            'status' => $session->status->value,
            'scheduled_at' => $session->scheduled_at?->toISOString(),
        ];
    }
}
