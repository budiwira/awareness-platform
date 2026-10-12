<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TtxSessionFacilitator extends Model
{
    public $timestamps = false;

    protected $fillable = ['tenant_id', 'ttx_session_id', 'user_id', 'assigned_by', 'assigned_at'];

    protected $casts = ['assigned_at' => 'datetime'];

    /** @return BelongsTo<TtxSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(TtxSession::class, 'ttx_session_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }
}
