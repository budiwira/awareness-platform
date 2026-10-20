<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CtfEventTeam extends Model
{
    protected $fillable = ['tenant_id', 'event_id', 'name'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CtfEvent::class, 'event_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(CtfEventTeamMember::class, 'team_id');
    }
}
