<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $campaign_id
 * @property int $user_id
 * @property string $token
 * @property string $status
 * @property Carbon|null $clicked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PhishingCampaign $campaign
 * @property-read User $user
 */
class PhishingTarget extends Model
{
    use HasFactory;

    protected $fillable = [
        'campaign_id',
        'user_id',
        'token',
        'status',
        'clicked_at',
    ];

    protected $casts = [
        'clicked_at' => 'datetime',
    ];

    /**
     * Restrict reporting to a recorded click that belongs to the tenant and
     * occurred outside a draft campaign. Historical rows remain unchanged.
     */
    public function scopeRecordedClickEvidence(Builder $query, string $tenantId): Builder
    {
        return $query
            ->where('status', 'clicked')
            ->whereNotNull('clicked_at')
            ->whereHas('campaign', fn (Builder $campaign) => $campaign
                ->where('tenant_id', $tenantId)
                ->where('status', '!=', 'draft'))
            ->whereHas('user', fn (Builder $user) => $user
                ->where('tenant_id', $tenantId));
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(PhishingCampaign::class, 'campaign_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
