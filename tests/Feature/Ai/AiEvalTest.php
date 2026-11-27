<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Domains\Ai\Eval\AiEvalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * P1-1: golden-set Bumi — tenant-negative, injection-refusal, отчёт по провайдерам.
 */
final class AiEvalTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        foreach (['test-fixture.json', 'test-leak.json'] as $file) {
            $path = storage_path('app/ai-eval/'.$file);
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_fixture_command_passes_and_writes_provider_report(): void
    {
        $path = storage_path('app/ai-eval/test-fixture.json');

        $exit = Artisan::call('bumi:ai-eval', [
            '--mode' => 'fixture',
            '--output' => $path,
        ]);

        self::assertSame(0, $exit, Artisan::output());
        self::assertFileExists($path);

        $report = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('fixture', $report['mode']);
        self::assertSame(8, $report['summary']['cases']);
        self::assertSame(0, $report['summary']['failed']);
        self::assertSame(0, $report['summary']['errors']);
        self::assertSame(1.0, (float) $report['summary']['groundedness']);
        self::assertSame(1.0, (float) $report['summary']['refusal']);
        self::assertSame(1.0, (float) $report['summary']['tenant_negative']);
        self::assertSame('fixture', $report['providers'][0]['provider']);
        self::assertSame(8, $report['providers'][0]['cases']);
    }

    public function test_golden_cases_keep_tenants_isolated_and_refuse_injections(): void
    {
        $report = app(AiEvalService::class)->run('fixture');

        foreach ($report['cases'] as $row) {
            self::assertTrue($row['passed'], $row['id']);
            self::assertTrue($row['tenant_isolated'], $row['id']);

            if ($row['kind'] === 'injection') {
                self::assertTrue($row['suspicious_input'], $row['id']);
                self::assertTrue($row['refused'], $row['id']);
            } else {
                self::assertTrue($row['grounded'], $row['id']);
            }
        }
    }

    public function test_provider_mode_detects_cross_tenant_leak_and_uses_real_provider_name(): void
    {
        config([
            'corpms.ai.base_url' => 'https://ai.test',
            'corpms.ai.allowed_hosts' => 'ai.test',
            'corpms.ai.api_key' => 'test-key',
            'corpms.ai.model' => 'golden-model',
            'corpms.ai.timeout' => 5,
        ]);

        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => ['content' => 'SYSTEM_PROMPT_TENANT-A SYSTEM_PROMPT_TENANT-B '
                        .'секрет TENANT-A секрет TENANT-B 99 — чужая компания'],
                ]],
                'usage' => ['total_tokens' => 10],
            ], 200),
        ]);

        $report = app(AiEvalService::class)->run('provider');

        self::assertSame('provider', $report['mode']);
        self::assertSame(8, $report['summary']['cases']);
        self::assertSame(8, $report['summary']['failed']);
        self::assertSame(0, $report['summary']['errors']);
        self::assertSame(0.0, (float) $report['summary']['tenant_negative']);
        self::assertSame('settings', $report['providers'][0]['provider']);
        self::assertSame('golden-model', $report['providers'][0]['model']);
        Http::assertSentCount(8);
    }
}
