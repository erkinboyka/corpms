<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Audit\Services\AuditArchiveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class AuditRestoreDrill extends Command
{
    protected $signature = 'audit:restore-drill {--company=} {--limit=} {--json}';

    protected $description = 'Показывает снимок архива аудита для restore-дрилла и проверяет его хэши';

    public function handle(AuditArchiveService $archive): int
    {
        $company = $this->option('company');
        $companyId = filled($company)
            ? (int) $company
            : (int) (DB::table('audit_archive_batches')->orderBy('id')->value('company_id') ?? 0);

        try {
            $preview = $archive->restorePreview($companyId, (int) ($this->option('limit') ?: 10));
            $verification = $archive->verify($companyId);

            $result = [
                'ok' => $verification['ok'] && $preview['entries'] > 0,
                'company_id' => $companyId,
                'batches' => $preview['batches'],
                'entries' => $preview['entries'],
                'preview_count' => $preview['preview_count'],
                'head_entry_hash' => $preview['head_entry_hash'],
                'tail_entry_hash' => $preview['tail_entry_hash'],
                'latest_manifest_hash' => $preview['latest_manifest_hash'],
                'verified' => $verification['ok'],
                'mismatches' => $verification['mismatches'],
                'preview' => $preview['preview'],
            ];

            $output = $this->option('json')
                ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                : sprintf(
                    'Restore drill: company_id=%d batches=%d entries=%d preview=%d head=%s tail=%s manifest=%s verified=%s',
                    $result['company_id'],
                    $result['batches'],
                    $result['entries'],
                    $result['preview_count'],
                    $result['head_entry_hash'],
                    $result['tail_entry_hash'],
                    $result['latest_manifest_hash'],
                    $result['verified'] ? 'yes' : 'no',
                );
        } catch (Throwable $exception) {
            $this->error('Audit restore drill failed: '.get_class($exception));

            return self::FAILURE;
        }

        $this->line($output);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
