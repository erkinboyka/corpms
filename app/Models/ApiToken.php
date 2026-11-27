<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\EmployeeStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2-2: токен публичного API. В БД хранится только SHA-256 от plain-токена,
 * поэтому утечка таблицы не даёт возможности аутентифицироваться.
 */
class ApiToken extends Model
{
    protected $table = 'api_tokens';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** Токен жив, а его владелец всё ещё активен в той же компании. */
    public function isUsable(): bool
    {
        if ($this->revoked_at !== null || $this->expires_at === null || $this->expires_at->isPast()) {
            return false;
        }

        $employee = $this->employee;
        if ($employee === null || $employee->status !== EmployeeStatus::Active) {
            return false;
        }

        return $employee->company_id !== null
            && (int) $employee->company_id === (int) $this->company_id;
    }
}
