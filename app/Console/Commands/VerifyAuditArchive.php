<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Audit\Services\AuditArchiveService;
use Illuminate\Console\Command;
use Throwable;

class VerifyAuditArchive extends Command
{
    protected $signature = 'audit:archive:verify {--company=} {--json}';

    protected $description = 'Проверяет хэш-цепочку и манифесты архива аудита';

    public function handle(AuditArchiveService $archive): int
    {
        $company = $this->option('company');
        $companyId = filled($company) ? (int) $company : null;

        try {
            $result = $archive->verify($companyId);
            $output = $this->option('json')
                ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : sprintf(
                    'Audit verify: ok=%s batches=%d entries=%d mismatches=%d checked_at=%s',
                    $result['ok'] ? 'yes' : 'no',
                    $result['batches'],
                    $result['entries'],
                    count($result['mismatches']),
                    $result['checked_at'],
                );
        } catch (Throwable $exception) {
            $this->error('Audit archive verification failed: '.get_class($exception));

            return self::FAILURE;
        }

        $this->line($output);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
