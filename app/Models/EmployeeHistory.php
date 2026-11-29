<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\EmployeeHistoryEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeHistory extends Model
{
    protected $table = 'employee_history';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'event_type' => EmployeeHistoryEvent::class,
            'effective_from' => 'date',
            'from_state' => 'array',
            'to_state' => 'array',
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

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'actor_id');
    }
}
