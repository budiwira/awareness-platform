<?php

namespace App\Services;

use App\Models\ModuleAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use LogicException;
use Throwable;

class LegacyLearningCompatibility
{
    /**
     * @param  Builder<ModuleAssignment>  $query
     * @return Builder<ModuleAssignment>
     */
    public function constrainToPreCutover(Builder $query): Builder
    {
        return $query->where('created_at', '<=', $this->cutoverAt());
    }

    public function cutoverAt(): CarbonImmutable
    {
        $configured = config('securaware.legacy_learning.cutover_at');

        try {
            if (! is_string($configured) || trim($configured) === '') {
                throw new LogicException('Legacy learning cutover timestamp is not configured.');
            }

            return CarbonImmutable::parse($configured);
        } catch (Throwable $exception) {
            throw new LogicException('Legacy learning cutover timestamp is invalid.', previous: $exception);
        }
    }

    public function isPreCutover(ModuleAssignment $assignment): bool
    {
        return $assignment->created_at !== null
            && $assignment->created_at->lessThanOrEqualTo($this->cutoverAt());
    }

    public function isHistorical(ModuleAssignment $assignment): bool
    {
        return in_array($assignment->status, ['completed', 'cancelled'], true);
    }

    public function assertReadable(ModuleAssignment $assignment): void
    {
        abort_unless($this->isPreCutover($assignment), 404, 'Training legacy tidak tersedia.');
    }

    public function assertMutable(ModuleAssignment $assignment): void
    {
        $this->assertReadable($assignment);
        abort_unless(in_array($assignment->status, ['assigned', 'in_progress'], true), 422, 'Riwayat training legacy bersifat baca-saja.');
    }
}
