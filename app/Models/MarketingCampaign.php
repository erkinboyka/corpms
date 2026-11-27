<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\MarketingCampaignStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingCampaign extends Model
{
    protected $table = 'marketing_campaigns';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => MarketingCampaignStatus::class,
            'audience' => 'array',
            'scheduled_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<MarketingCampaignRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(MarketingCampaignRecipient::class, 'campaign_id');
    }
}
