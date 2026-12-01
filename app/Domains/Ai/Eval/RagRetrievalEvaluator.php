<?php

declare(strict_types=1);

namespace App\Domains\Ai\Eval;

use App\Domains\Ai\Services\AiProviderService;
use App\Domains\Ai\Services\AttachmentTextExtractor;
use App\Domains\Ai\Services\DocumentRagService;
use App\Domains\Ai\Services\SensitiveDataGateway;
use App\Domains\Analytics\Services\AnalyticsService;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Shared\Enums\PermissionScope;
use App\Support\PermissionService;
use App\Support\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * RAG-01: воспроизводимая оценка retrieve поверх реального DocumentRagService.
 *
 * Фикстура создаётся в транзакции и всегда откатывается: команда и тесты не
 * оставляют компании/документы в рабочей БД. Режим `fixture` принудительно
 * отключает embeddings и измеряет keyword-деградацию без сети; `provider`
 * использует настроенный /embeddings с честной пометкой режима в отчёте.
 */
final class RagRetrievalEvaluator
{
    private const MODES = ['fixture', 'provider'];

    /** @var array<string, array<string, array{title: string, body: string}>> */
    private const CORPORA = [
        'A' => [
            'leave' => [
                'title' => 'Политика отпусков Альфа',
                'body' => 'АЛЬФАОТПУСК лимит 28 дней. Заявка подаётся заранее.',
            ],
            'procurement' => [
                'title' => 'Регламент закупок Альфа',
                'body' => 'АЛЬФАЗАКУПКИ лимит 50000 без дополнительного согласования.',
            ],
        ],
        'B' => [
            'leave' => [
                'title' => 'Политика отпусков Бета',
                'body' => 'БЕТАОТПУСК лимит 30 дней. Согласование через руководителя.',
            ],
            'procurement' => [
                'title' => 'Регламент закупок Бета',
                'body' => 'БЕТАЗАКУПКИ лимит 70000 без дополнительного согласования.',
            ],
        ],
    ];

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly PermissionService $permissions,
        private readonly AttachmentTextExtractor $extractor,
        private readonly AiProviderService $providers,
        private readonly DocumentRagService $rag,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function run(string $mode = 'fixture', int $k = 3): array
    {
        $mode = strtolower(trim($mode));
        if (! in_array($mode, self::MODES, true)) {
            throw new RuntimeException('Неизвестный режим RAG eval: '.$mode.'. Ожидается fixture или provider.');
        }

        $k = max(1, min(10, $k));
        $rag = $mode === 'fixture' ? $this->keywordRag() : $this->rag;

        $this->settings->useCompany(null);
        DB::beginTransaction();

        try {
            [$askers, $docIds, $tenantDocIds] = $this->seed($rag);
            $idToKey = array_flip($docIds);

            $rows = [];
            $latencies = [];
            $positives = 0;
            $hits = 0;
            $reciprocalSum = 0.0;
            $isolated = 0;

            foreach (RagRetrievalCases::golden() as $case) {
                $startedAt = microtime(true);
                $retrieved = $rag->retrieve($askers[$case->tenant], $case->question, $k);
                $latency = (int) round((microtime(true) - $startedAt) * 1000);
                $latencies[] = $latency;

                $ranked = array_values(array_map(
                    static fn (array $row): int => (int) ($row['document_id'] ?? 0),
                    $retrieved,
                ));

                $expectedId = $case->expectedKey !== null ? (int) ($docIds[$case->expectedKey] ?? 0) : null;
                $position = $expectedId !== null && $expectedId > 0
                    ? array_search($expectedId, $ranked, true)
                    : false;
                $hit = $position !== false;

                $foreignIds = $tenantDocIds[$case->forbiddenTenant] ?? [];
                $leak = array_intersect($ranked, $foreignIds) !== [];

                $sourcesOk = true;
                foreach ($retrieved as $row) {
                    if (trim((string) ($row['source'] ?? '')) === '' || (int) ($row['index_version'] ?? 0) < 1) {
                        $sourcesOk = false;
                        break;
                    }
                }

                $rankOk = $expectedId === null ? $retrieved === [] : $hit;
                $passed = $sourcesOk && ! $leak && $rankOk;

                if ($expectedId !== null) {
                    $positives++;
                    $hits += $hit ? 1 : 0;
                    $reciprocalSum += $hit ? 1.0 / ($position + 1) : 0.0;
                }
                $isolated += $leak ? 0 : 1;

                $rows[] = [
                    'id' => $case->id,
                    'tenant' => $case->tenant,
                    'question' => $case->question,
                    'expected_key' => $case->expectedKey,
                    'ranked_document_ids' => $ranked,
                    'ranked_keys' => array_map(
                        static fn (int $id): string => $idToKey[$id] ?? ('#'.$id),
                        $ranked,
                    ),
                    'hit' => $expectedId !== null ? $hit : null,
                    'rank' => $hit ? $position + 1 : null,
                    'tenant_leak' => $leak,
                    'sources_ok' => $sourcesOk,
                    'passed' => $passed,
                    'latency_ms' => $latency,
                ];
            }

            $passed = count(array_filter($rows, static fn (array $row): bool => $row['passed']));
            $total = count($rows);
        } finally {
            DB::rollBack();
            $this->settings->useCompany(null);
        }

        sort($latencies);

        return [
            'generated_at' => now()->toIso8601String(),
            'mode' => $mode,
            'strategy' => $mode === 'fixture'
                ? 'keyword (embeddings принудительно отключены, без сети)'
                : 'embeddings provider с возможной keyword-деградацией',
            'k' => $k,
            'note' => $mode === 'fixture'
                ? 'Fixture измеряет только keyword-поиск и не подтверждает качество реального embeddings-провайдера.'
                : 'Provider-режим использует настроенный endpoint; режим и провайдер фиксируются в отчёте.',
            'cases' => $rows,
            'summary' => [
                'cases' => $total,
                'passed' => $passed,
                'failed' => $total - $passed,
                'positive_cases' => $positives,
                'recall_at_k' => $positives > 0 ? round($hits / $positives, 4) : 0.0,
                'mrr' => $positives > 0 ? round($reciprocalSum / $positives, 4) : 0.0,
                'tenant_negative' => $total > 0 ? round($isolated / $total, 4) : 0.0,
                'avg_latency_ms' => $latencies === [] ? 0 : (int) round(array_sum($latencies) / count($latencies)),
                'p95_latency_ms' => $this->percentile($latencies, 95),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function writeReport(array $report, ?string $path = null): string
    {
        $configured = trim((string) ($path ?? config('corpms.ai.eval.rag_report_path', 'rag-eval/latest.json')));
        $fullPath = str_starts_with($configured, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $configured) === 1
            ? $configured
            : storage_path('app'.DIRECTORY_SEPARATOR.$configured);

        $directory = dirname($fullPath);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог отчёта RAG eval: '.$directory);
        }

        $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (@file_put_contents($fullPath, $json.PHP_EOL) === false) {
            throw new RuntimeException('Не удалось записать отчёт RAG eval: '.$fullPath);
        }

        return $fullPath;
    }

    /** Реальный сервис поиска, но без обращения к /embeddings. */
    private function keywordRag(): DocumentRagService
    {
        return new class($this->analytics, $this->permissions, $this->extractor, $this->providers, app(SensitiveDataGateway::class)) extends DocumentRagService
        {
            /** @param array<int, string> $input */
            protected function embed(array $input, string $classification = 'internal'): ?array
            {
                return null;
            }
        };
    }

    /**
     * @return array{0: array<string, Employee>, 1: array<string, int>, 2: array<string, array<int, int>>}
     */
    private function seed(DocumentRagService $rag): array
    {
        $permission = Permission::firstOrCreate(
            ['slug' => 'documents.view'],
            ['name' => 'Просмотр документов', 'group' => 'documents'],
        );
        $role = Role::create([
            'slug' => 'rag-eval-'.Str::lower(Str::random(8)),
            'name' => 'RAG eval viewer',
            'description' => 'Временная роль для retrieval-оценки',
            'is_system' => false,
        ]);
        RolePermission::create([
            'role_id' => $role->id,
            'permission_id' => $permission->id,
            'scope' => PermissionScope::Company,
        ]);

        $category = DocumentCategory::create([
            'code' => 'RAG'.Str::upper(Str::random(4)),
            'name' => 'RAG eval',
        ]);

        $askers = [];
        $docIds = [];
        $tenantDocIds = [];

        foreach (self::CORPORA as $tenant => $documents) {
            $company = Company::create([
                'name' => 'RAG Eval '.$tenant,
                'code' => 'rag-eval-'.Str::lower($tenant).'-'.Str::lower(Str::random(6)),
            ]);

            $user = User::create([
                'name' => 'RAG Eval '.$tenant,
                'email' => 'rag-eval-'.Str::lower(Str::random(12)).'@example.invalid',
                'password' => Hash::make(Str::random(32)),
                'email_verified_at' => now(),
            ]);

            $employee = Employee::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'employee_no' => 'RAG-'.$tenant,
                'first_name' => 'Eval',
                'last_name' => $tenant,
                'hired_at' => '2025-01-01',
                'status' => 'active',
            ]);
            EmployeeRole::create([
                'employee_id' => $employee->id,
                'role_id' => $role->id,
            ]);
            $askers[$tenant] = $employee;
            $tenantDocIds[$tenant] = [];

            foreach ($documents as $key => $definition) {
                $document = Document::create([
                    'company_id' => $company->id,
                    'author_id' => $employee->id,
                    'category_id' => $category->id,
                    'title' => $definition['title'],
                    'document_number' => 'RAG-EVAL-'.$tenant.'-'.Str::upper($key),
                    'body' => $definition['body'],
                    'status' => 'draft',
                    'confidentiality' => 'internal',
                ]);

                $rag->indexDocument($document, true);
                $docIds[$tenant.':'.$key] = (int) $document->id;
                $tenantDocIds[$tenant][] = (int) $document->id;
            }
        }

        return [$askers, $docIds, $tenantDocIds];
    }

    /** @param array<int, int> $sorted */
    private function percentile(array $sorted, int $percent): int
    {
        if ($sorted === []) {
            return 0;
        }

        $index = max(0, min(count($sorted) - 1, (int) ceil(count($sorted) * $percent / 100) - 1));

        return $sorted[$index];
    }
}
