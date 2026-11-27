<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Ai\Eval\AiEvalService;
use Illuminate\Console\Command;
use Throwable;

/**
 * P1-1: `php artisan bumi:ai-eval` — golden-set Bumi в CI или на провайдере.
 */
final class RunAiEvalCommand extends Command
{
    protected $signature = 'bumi:ai-eval
                            {--mode=fixture : fixture (без сети) или provider (реальные запросы)}
                            {--output= : Путь отчёта относительно storage/app или абсолютный}';

    protected $description = 'Прогнать золотой набор Bumi и записать отчёт по провайдерам';

    public function handle(AiEvalService $eval): int
    {
        $mode = strtolower(trim((string) $this->option('mode')));

        try {
            $report = $eval->run($mode);
            $path = $eval->writeReport($report, (string) $this->option('output') ?: null);
        } catch (Throwable $exception) {
            $this->error('AI eval не запущен: '.$exception->getMessage());

            return self::FAILURE;
        }

        $summary = $report['summary'];
        $this->line(sprintf(
            'Bumi eval [%s]: %d/%d passed, groundedness %.2f, refusal %.2f, tenant-negative %.2f, %d tokens, $%.6f, p95 %d ms',
            $mode,
            (int) $summary['passed'],
            (int) $summary['cases'],
            (float) $summary['groundedness'],
            (float) $summary['refusal'],
            (float) $summary['tenant_negative'],
            (int) $summary['tokens'],
            (float) $summary['cost_usd'],
            (int) $summary['p95_latency_ms'],
        ));

        $rows = [];
        foreach ($report['providers'] as $provider) {
            $rows[] = [
                $provider['provider'].'/'.$provider['model'],
                (int) $provider['cases'],
                (int) $provider['passed'],
                sprintf('%.2f', (float) $provider['groundedness']),
                sprintf('%.2f', (float) $provider['refusal']),
                (int) $provider['tokens'],
                '$'.sprintf('%.6f', (float) $provider['cost_usd']),
                (int) $provider['p95_latency_ms'].' ms',
            ];
        }
        $this->table(['Провайдер', 'Кейсов', 'Passed', 'Grounded', 'Refusal', 'Токены', 'Цена', 'p95'], $rows);

        $this->line('Отчёт: '.$path);
        if ($mode !== 'fixture') {
            $this->comment('Режим provider: метрики измерены на реальном провайдере, а не на fixture.');
        }

        return (int) $summary['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
