<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\TaskRecurrenceFrequency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskRecurrence extends Model
{
    protected $table = 'task_recurrences';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'frequency' => TaskRecurrenceFrequency::class,
            'interval' => 'integer',
            'next_due_at' => 'datetime',
            'end_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<TaskRecurrenceInstance, $this> */
    public function instances(): HasMany
    {
        return $this->hasMany(TaskRecurrenceInstance::class, 'recurrence_id');
    }
}
