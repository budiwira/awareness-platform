<?php

namespace App\Services;

use App\Models\CtfEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CtfEventAnalyticsMetadataProjection
{
    public function __construct(private TenantEntitlement $entitlement) {}

    /**
     * @return list<array{
     *     event_challenge_id: int,
     *     title: string,
     *     category: string,
     *     difficulty: string,
     *     position: int,
     *     points_snapshot: int
     * }>
     */
    public function forEvent(User $actor, CtfEvent $event): array
    {
        abort_unless(
            $actor->is_active
            && $actor->deleted_at === null
            && $actor->isTenantAdmin()
            && $actor->tenant_id !== null,
            403,
        );
        abort_unless($event->tenant_id === $actor->tenant_id, 404);
        abort_unless($actor->tenant !== null && $this->entitlement->hasFeature($actor->tenant, 'ctf'), 403);

        return DB::transaction(function () use ($actor, $event): array {
            DB::statement(
                'SELECT set_config(\'app.tenant_id\', ?, true), set_config(\'app.user_id\', ?, true), set_config(\'app.role\', ?, true)',
                [(string) $actor->tenant_id, (string) $actor->id, $actor->role->value],
            );

            return array_map(
                static fn (object $row): array => [
                    'event_challenge_id' => (int) $row->event_challenge_id,
                    'title' => (string) $row->title,
                    'category' => (string) $row->category,
                    'difficulty' => (string) $row->difficulty,
                    'position' => (int) $row->position,
                    'points_snapshot' => (int) $row->points_snapshot,
                ],
                DB::select('SELECT * FROM public.ctf_event_admin_challenge_metadata(?::bigint)', [$event->id]),
            );
        });
    }
}
