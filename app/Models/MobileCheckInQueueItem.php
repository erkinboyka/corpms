<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Запись durable-очереди мобильных отметок (P2-1).
 * Токен устройства здесь НЕ хранится — только его идентификатор.
 */
class MobileCheckInQueueItem extends Model
{
    protected $table = 'mobile_checkin_queue_items';

    protected $guarded = []; // Octane-safe: строгие fillable добавим по мере BR-проверок

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'synced_at' => 'datetime',
            'lat' => 'float',
            'lng' => 'float',
            'accuracy' => 'float',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function kioskDevice(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class, 'kiosk_device_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
