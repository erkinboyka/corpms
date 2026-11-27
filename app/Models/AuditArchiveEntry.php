<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P2-4: запись архива — неизменяемый снимок строки audit_logs.
 * Повторяет паттерн неизменяемости DocumentVersion.
 */
class AuditArchiveEntry extends Model
{
    protected $table = 'audit_archive_entries';

    protected $guarded = [];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (AuditArchiveEntry $entry): void {
            throw new LogicException(__('Архивная запись аудита неизменяема'));
        });

        static::deleting(function (AuditArchiveEntry $entry): void {
            throw new LogicException(__('Архивная запись аудита неизменяема'));
        });
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'source_created_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AuditArchiveBatch::class, 'batch_id');
    }
}
