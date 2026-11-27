<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiConversation extends Model
{
    protected $table = 'ai_conversations';

    protected $guarded = []; // Octane-safe: строгие fillable добавим по мере BR-проверок

    /**
     * tenant-ключ обязателен для всей истории AI: если вызывающий код его не
     * передал (старый путь создания), выводим из сотрудника. Иначе строка
     * выпадет из historyFor() и будет недоступна даже автору.
     */
    protected static function booted(): void
    {
        static::creating(function (self $conversation): void {
            if ($conversation->company_id !== null || $conversation->employee_id === null) {
                return;
            }

            $conversation->company_id = Employee::query()
                ->whereKey((int) $conversation->employee_id)
                ->value('company_id');
        });
    }

    protected function casts(): array
    {
        return [
            'grounded' => 'bool',
            'query_used' => 'array',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
