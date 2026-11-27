<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\MarketingRecipientStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketingCampaignRecipient extends Model
{
    protected $table = 'marketing_campaign_recipients';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => MarketingRecipientStatus::class];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class, 'campaign_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(CrmClient::class, 'client_id');
    }
}
