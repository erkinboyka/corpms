<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Audit\Services\AuditArchiveService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class ArchiveAuditLogs extends Command
{
    protected $signature = 'audit:archive';

    protected $description = 'Переносит старые строки audit_logs в неизменяемый архив';

    public function handle(AuditArchiveService $archive): int
    {
        try {
            $result = $archive->archiveOlderThan(
                Carbon::now()->subDays((int) config('audit.active_retention_days', 365)),
            );
        } catch (Throwable $exception) {
            $this->error('Audit archive failed: '.get_class($exception));

            return self::FAILURE;
        }

        $this->line(sprintf(
            'Audit archive: entries=%d batches=%d cutoff=%s',
            $result['entries'],
            $result['batches'],
            $result['cutoff'],
        ));

        return self::SUCCESS;
    }
}
