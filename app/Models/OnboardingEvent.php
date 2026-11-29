<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ONB-01: записанный результат события онбординга для идемпотентного replay. */
class OnboardingEvent extends Model
{
    protected $table = 'onboarding_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'replayed_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(OnboardingFlow::class);
    }
}
