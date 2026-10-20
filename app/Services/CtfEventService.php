<?php

namespace App\Services;

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Models\CtfEvent;
use App\Models\User;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CtfEventService
{
    public function __construct(private readonly TenantEntitlement $entitlement) {}

    public function createDraft(
        User $actor,
        CtfEventMode $mode,
        string $title,
        ?string $description,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): CtfEvent {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true);
        $title = trim($title);
        if ($title === '' || $endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'event' => 'Judul dan rentang waktu Event tidak valid.',
            ]);
        }

        return DB::transaction(function () use ($actor, $mode, $title, $description, $startsAt, $endsAt): CtfEvent {
            $this->setTransactionContext($actor);
            $event = CtfEvent::query()->create([
                'tenant_id' => $actor->tenant_id,
                'mode' => $mode,
                'title' => $title,
                'description' => $description === null ? null : trim($description),
                'status' => CtfEventStatus::Draft,
                'starts_at' => $this->databaseTimestamp($startsAt),
                'ends_at' => $this->databaseTimestamp($endsAt),
                'created_by' => $actor->id,
            ]);
            Audit::logAs($actor, 'ctf.event.created', $event, ['mode' => $mode->value]);

            return $event;
        });
    }

    public function schedule(User $actor, CtfEvent $event): CtfEvent
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: true, event: $event);

        return DB::transaction(function () use ($actor, $event): CtfEvent {
            $this->setTransactionContext($actor);
            $locked = CtfEvent::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless($locked->status === CtfEventStatus::Draft, 409, 'Hanya Event draft yang dapat dijadwalkan.');

            $challenges = DB::table('ctf_event_challenges')
                ->where('tenant_id', $locked->tenant_id)
                ->where('event_id', $locked->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'challenge_id', 'challenge_version_id', 'points_snapshot']);
            if ($challenges->isEmpty()) {
                throw ValidationException::withMessages(['challenges' => 'Event harus memiliki minimal satu Challenge.']);
            }
            foreach ($challenges as $challenge) {
                $ready = (bool) DB::scalar('SELECT public.ctf_event_version_ready(?, ?)', [
                    $challenge->challenge_id,
                    $challenge->challenge_version_id,
                ]);
                if (! $ready || (int) $challenge->points_snapshot < 1) {
                    throw ValidationException::withMessages(['challenges' => 'Semua Challenge harus memakai Published Version dengan verifier yang siap.']);
                }
            }

            $locked->forceFill([
                'status' => CtfEventStatus::Scheduled,
                'scheduled_at' => $this->databaseTimestamp(now()),
                'scheduled_by' => $actor->id,
            ])->save();
            Audit::logAs($actor, 'ctf.event.scheduled', $locked, [
                'challenge_ids' => $challenges->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ]);

            return $locked->fresh();
        });
    }

    public function reconcileTimeState(User $actor, CtfEvent $event, ?CarbonInterface $at = null): CtfEvent
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: false, event: $event);
        $instant = CarbonImmutable::instance($at ?? now())->utc();

        return DB::transaction(function () use ($actor, $event, $instant): CtfEvent {
            $this->setTransactionContext($actor);
            $locked = CtfEvent::query()->lockForUpdate()->findOrFail($event->id);
            if (in_array($locked->status, [CtfEventStatus::Completed, CtfEventStatus::Cancelled], true)) {
                return $locked;
            }

            if ($locked->status === CtfEventStatus::Scheduled && $instant->greaterThanOrEqualTo($locked->ends_at)) {
                $locked->forceFill([
                    'status' => CtfEventStatus::Completed,
                    'completed_at' => $this->databaseTimestamp($instant),
                ])->save();
                Audit::logAs($actor, 'ctf.event.completed', $locked, ['from' => CtfEventStatus::Scheduled->value]);
            } elseif ($locked->status === CtfEventStatus::Scheduled && $instant->greaterThanOrEqualTo($locked->starts_at)) {
                $locked->forceFill([
                    'status' => CtfEventStatus::Active,
                    'activated_at' => $this->databaseTimestamp($instant),
                ])->save();
                Audit::logAs($actor, 'ctf.event.activated', $locked, ['from' => CtfEventStatus::Scheduled->value]);
            } elseif ($locked->status === CtfEventStatus::Active && $instant->greaterThanOrEqualTo($locked->ends_at)) {
                $locked->forceFill([
                    'status' => CtfEventStatus::Completed,
                    'completed_at' => $this->databaseTimestamp($instant),
                ])->save();
                Audit::logAs($actor, 'ctf.event.completed', $locked, ['from' => CtfEventStatus::Active->value]);
            }

            return $locked->fresh();
        });
    }

    public function cancel(User $actor, CtfEvent $event, string $reason): CtfEvent
    {
        $this->authorizeTenantAdmin($actor, requireEntitlement: false, event: $event);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['cancellation_reason' => 'Alasan pembatalan wajib diisi dan maksimal 2000 karakter.']);
        }

        return DB::transaction(function () use ($actor, $event, $reason): CtfEvent {
            $this->setTransactionContext($actor);
            $locked = CtfEvent::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless(in_array($locked->status, [CtfEventStatus::Draft, CtfEventStatus::Scheduled, CtfEventStatus::Active], true), 409, 'Event terminal tidak dapat dibatalkan.');
            $from = $locked->status->value;
            $locked->forceFill([
                'status' => CtfEventStatus::Cancelled,
                'cancelled_at' => $this->databaseTimestamp(now()),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ])->save();
            Audit::logAs($actor, 'ctf.event.cancelled', $locked, ['from' => $from]);

            return $locked->fresh();
        });
    }

    private function authorizeTenantAdmin(User $actor, bool $requireEntitlement, ?CtfEvent $event = null): void
    {
        abort_unless($actor->is_active && $actor->deleted_at === null && $actor->isTenantAdmin() && $actor->tenant_id !== null, 403);
        abort_unless($event === null || $event->tenant_id === $actor->tenant_id, 403);
        if ($requireEntitlement) {
            abort_unless($actor->tenant !== null && $this->entitlement->hasFeature($actor->tenant, 'ctf'), 403);
        }
    }

    private function setTransactionContext(User $actor): void
    {
        DB::statement("SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', ?, true), set_config('TimeZone', 'UTC', true)", [
            (string) $actor->tenant_id,
            (string) $actor->id,
            $actor->role->value,
        ]);
    }

    private function databaseTimestamp(CarbonInterface $timestamp): string
    {
        return CarbonImmutable::instance($timestamp)->utc()->toIso8601String();
    }
}
