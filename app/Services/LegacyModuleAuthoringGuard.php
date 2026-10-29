<?php

namespace App\Services;

use App\Models\TrainingModule;
use Illuminate\Validation\ValidationException;

class LegacyModuleAuthoringGuard
{
    public function assertMutable(TrainingModule $module): void
    {
        if ($module->assignments()->exists()) {
            throw ValidationException::withMessages([
                'legacy_module' => 'Module yang sudah pernah ditugaskan dibekukan untuk menjaga bukti dan runtime legacy.',
            ]);
        }
    }
}
