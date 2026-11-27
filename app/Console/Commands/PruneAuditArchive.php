<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Audit\Services\AuditArchiveService;
use Illuminate\Console\Command;
use Throwable;

class PruneAuditArchive extends Command
{
    protected $signature = 'audit:archive:prune {--dry-run}';

    protected $description = 'Удаляет батчи архива аудита, старшие срока хранения';

    public function handle(AuditArchiveService $archive): int
    {
        try {
            $result = $archive->pruneExpired((bool) $this->option('dry-run'));
        } catch (Throwable $exception) {
            $this->error('Audit archive prune failed: '.get_class($exception));

            return self::FAILURE;
        }

        $this->line(sprintf(
            'Audit prune: dry_run=%s batches=%d entries=%d cutoff=%s',
            $result['dry_run'] ? 'yes' : 'no',
            $result['batches'],
            $result['entries'],
            $result['cutoff'],
        ));

        return self::SUCCESS;
    }
}
