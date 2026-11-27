<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** P2-4: батч архива с манифестом; изменение/удаление через модель запрещено. */
class AuditArchiveBatch extends Model
{
    protected $table = 'audit_archive_batches';

    protected $guarded = [];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (AuditArchiveBatch $batch): void {
            throw new LogicException(__('Архивный батч аудита неизменяем'));
        });

        static::deleting(function (AuditArchiveBatch $batch): void {
            throw new LogicException(__('Архивный батч аудита неизменяем'));
        });
    }

    protected function casts(): array
    {
        return [
            'entry_count' => 'integer',
            'from_created_at' => 'datetime',
            'to_created_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(AuditArchiveEntry::class, 'batch_id');
    }
}
