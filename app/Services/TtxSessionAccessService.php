<?php

namespace App\Services;

use App\Enums\TtxSessionStatus;
use App\Models\TtxSession;
use App\Models\User;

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
        return $session->status === TtxSessionStatus::Completed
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
