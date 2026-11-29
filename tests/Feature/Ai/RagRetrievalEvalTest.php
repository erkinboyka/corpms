<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Domains\Ai\Eval\RagRetrievalEvaluator;
use App\Models\Company;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * RAG-01: воспроизводимая оценка retrieval с метриками recall@k/MRR,
 * проверкой tenant-изоляции и откатом тестовых данных.
 */
class RagRetrievalEvalTest extends TestCase
{
    use RefreshDatabase;

    /** Fixture детерминирован, не использует сеть и не закрывает качество embeddings. */
    public function test_fixture_report_is_deterministic_and_isolated(): void
    {
        $report = app(RagRetrievalEvaluator::class)->run('fixture');

        self::assertSame('fixture', $report['mode']);
        self::assertSame(3, $report['k']);
        self::assertSame(6, $report['summary']['cases']);
        self::assertSame(6, $report['summary']['passed']);
        self::assertSame(0, $report['summary']['failed']);
        self::assertSame(4, $report['summary']['positive_cases']);
        self::assertSame(1.0, $report['summary']['recall_at_k']);
        self::assertSame(1.0, $report['summary']['mrr']);
        self::assertSame(1.0, $report['summary']['tenant_negative']);
        self::assertStringContainsString('не подтверждает качество реального embeddings-провайдера', (string) $report['note']);

        foreach ($report['cases'] as $case) {
            self::assertTrue($case['sources_ok'], $case['id']);
            self::assertFalse($case['tenant_leak'], $case['id']);
            self::assertTrue($case['passed'], $case['id']);
        }

        foreach (['a-foreign-negative', 'b-foreign-negative'] as $negativeId) {
            $negative = collect($report['cases'])->firstWhere('id', $negativeId);
            self::assertNotNull($negative);
            self::assertSame([], $negative['ranked_keys']);
            self::assertNull($negative['rank']);
        }

        self::assertSame('A:leave', collect($report['cases'])->firstWhere('id', 'a-leave')['ranked_keys'][0]);
        self::assertSame('B:procurement', collect($report['cases'])->firstWhere('id', 'b-procurement')['ranked_keys'][0]);
    }

    /** Фикстуры создаются в транзакции и не остаются в рабочей БД. */
    public function test_fixture_data_is_rolled_back(): void
    {
        app(RagRetrievalEvaluator::class)->run('fixture');

        self::assertFalse(Company::query()->where('code', 'like', 'rag-eval%')->exists());
        self::assertFalse(Document::query()->where('document_number', 'like', 'RAG-EVAL-%')->exists());
    }

    /** Отчёт пишется валидным JSON по указанному пути. */
    public function test_report_is_written_as_valid_json(): void
    {
        $evaluator = app(RagRetrievalEvaluator::class);
        $report = $evaluator->run('fixture');
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bumi-rag-eval-'.Str::lower(Str::random(10)).'.json';

        try {
            self::assertSame($path, $evaluator->writeReport($report, $path));
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            self::assertEquals($report['summary'], $decoded['summary']);
            self::assertEquals($report['cases'], $decoded['cases']);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /** Artisan-команда печатает метрики и сохраняет отчёт. */
    public function test_artisan_command_runs_fixture_evaluation(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bumi-rag-cmd-'.Str::lower(Str::random(10)).'.json';

        try {
            $this->artisan('rag:evaluate', [
                '--mode' => 'fixture',
                '--k' => 2,
                '--output' => $path,
            ])
                ->expectsOutputToContain('RAG eval [fixture, k=2]: 6/6 passed')
                ->assertSuccessful();

            self::assertFileExists($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_unknown_mode_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Неизвестный режим RAG eval');

        app(RagRetrievalEvaluator::class)->run('magic');
    }
}
