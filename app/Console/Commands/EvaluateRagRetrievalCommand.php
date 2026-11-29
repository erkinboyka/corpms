<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Ai\Eval\RagRetrievalEvaluator;
use Illuminate\Console\Command;
use Throwable;

/**
 * RAG-01: `php artisan rag:evaluate` — воспроизводимая оценка retrieval.
 */
final class EvaluateRagRetrievalCommand extends Command
{
    protected $signature = 'rag:evaluate
                            {--mode=fixture : fixture (keyword, без сети) или provider (embeddings)}
                            {--k=3 : сколько документов отдавать в ответе (1–10)}
                            {--output= : путь JSON-отчёта относительно storage/app или абсолютный}';

    protected $description = 'Оценить качество RAG-retrieval на фиксированном наборе и записать отчёт';

    public function handle(RagRetrievalEvaluator $evaluator): int
    {
        try {
            $mode = strtolower(trim((string) $this->option('mode')));
            $k = (int) $this->option('k');
            $report = $evaluator->run($mode, $k);
            $path = $evaluator->writeReport($report, (string) $this->option('output') ?: null);
        } catch (Throwable $exception) {
            $this->error('RAG eval не запущен: '.$exception->getMessage());

            return self::FAILURE;
        }

        $summary = $report['summary'];
        $this->line(sprintf(
            'RAG eval [%s, k=%d]: %d/%d passed, recall@%d %.2f, MRR %.2f, tenant-negative %.2f, p95 %d ms',
            $report['mode'],
            (int) $report['k'],
            (int) $summary['passed'],
            (int) $summary['cases'],
            (int) $report['k'],
            (float) $summary['recall_at_k'],
            (float) $summary['mrr'],
            (float) $summary['tenant_negative'],
            (int) $summary['p95_latency_ms'],
        ));

        $rows = [];
        foreach ($report['cases'] as $case) {
            $rows[] = [
                $case['id'],
                $case['tenant'],
                (string) ($case['expected_key'] ?? 'negative'),
                implode(',', $case['ranked_keys']),
                $case['tenant_leak'] ? 'ДА' : 'нет',
                $case['passed'] ? 'passed' : 'FAILED',
                (int) $case['latency_ms'].' ms',
            ];
        }
        $this->table(['Кейс', 'Tenant', 'Ожидаемый', 'Top-k', 'Утечка', 'Итог', 'Latency'], $rows);

        $this->line('Стратегия: '.(string) $report['strategy']);
        $this->comment((string) $report['note']);
        $this->line('Отчёт: '.$path);

        return (int) $summary['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
