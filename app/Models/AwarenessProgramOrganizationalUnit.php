<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AwarenessProgramOrganizationalUnit extends Model
{
    protected $guarded = ['id', 'tenant_id', 'awareness_program_id'];

    /** @return BelongsTo<AwarenessProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(AwarenessProgram::class, 'awareness_program_id');
    }

    /** @return BelongsTo<OrganizationalUnit, $this> */
    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class);
    }
}
