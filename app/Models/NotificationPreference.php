<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationPreference extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'bool',
            'muted_until' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function isForType(string $type): bool
    {
        return $this->type === '*' || $this->type === $type;
    }
}
