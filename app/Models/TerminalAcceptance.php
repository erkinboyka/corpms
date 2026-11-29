<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\TerminalAcceptanceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TerminalAcceptance extends Model
{
    protected $table = 'terminal_acceptances';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => TerminalAcceptanceStatus::class,
            'checklist' => 'array',
            'accepted_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class, 'device_id');
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'accepted_by');
    }
}
