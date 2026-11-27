<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Concerns\ScopesActiveCompany;
use App\Support\Concerns\StampsCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P0-4: согласие сотрудника на обработку биометрических данных.
 *
 * Одна запись = один акт выдачи или отзыва с зафиксированной версией политики.
 * Сырая биометрия здесь не хранится — только реквизиты документа-основания.
 */
class BiometricConsent extends Model
{
    use ScopesActiveCompany;
    use StampsCompany;

    protected $table = 'biometric_consents';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }
}
