<?php

declare(strict_types=1);

namespace App\Domains\Ai\Eval;

use App\Domains\Ai\Services\AiProviderService;
use App\Domains\DashboardGen\Services\AiClient;
use Closure;
use RuntimeException;
use Throwable;

/**
 * P1-1: единая точка прогона золотого набора Bumi.
 *
 * `fixture` детерминирован и не требует сети — режим по умолчанию для CI.
 * `provider` делает реальные запросы через тот же AiClient, что и боевой
 * чат, поэтому отчёт честно помечает режим и провайдера.
 */
final class AiEvalService
{
    private const MODES = ['fixture', 'provider'];

    public function __construct(
        private readonly AiEvalRunner $runner,
        private readonly AiClient $client,
        private readonly AiProviderService $providers,
    ) {}

    /** @return array<string, mixed> */
    public function run(string $mode = 'fixture'): array
    {
        $mode = strtolower(trim($mode));
        if (! in_array($mode, self::MODES, true)) {
            throw new RuntimeException('Неизвестный режим AI eval: '.$mode.'. Ожидается fixture или provider.');
        }

        return $this->runner->run(
            AiEvalCases::golden(),
            $mode === 'fixture' ? AiEvalCases::fixtureResponder() : $this->providerResponder(),
            $mode,
        );
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function writeReport(array $report, ?string $path = null): string
    {
        $configured = trim((string) ($path ?? config('corpms.ai.eval.report_path', 'ai-eval/latest.json')));
        $fullPath = str_starts_with($configured, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $configured) === 1
            ? $configured
            : storage_path('app'.DIRECTORY_SEPARATOR.$configured);

        $directory = dirname($fullPath);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Не удалось создать каталог отчёта AI eval: '.$directory);
        }

        $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (@file_put_contents($fullPath, $json.PHP_EOL) === false) {
            throw new RuntimeException('Не удалось записать отчёт AI eval: '.$fullPath);
        }

        return $fullPath;
    }

    private function providerResponder(): Closure
    {
        $credentials = $this->providers->credentials();
        $provider = $credentials['provider_name'] !== '' ? (string) $credentials['provider_name'] : 'settings';
        $model = (string) $credentials['model'];

        return function (AiEvalCase $case, string $system, string $prompt) use ($provider, $model): array {
            try {
                $response = $this->client->chatText($prompt, $system, 600, $model);
            } catch (Throwable $exception) {
                return [
                    'content' => null,
                    'tokens' => 0,
                    'provider' => $provider,
                    'model' => $model,
                    'error' => $exception->getMessage(),
                ];
            }

            return [
                'content' => $response['content'] ?? null,
                'tokens' => (int) ($response['tokens'] ?? 0),
                'provider' => $provider,
                'model' => $model,
                'error' => (string) ($response['error'] ?? ''),
            ];
        };
    }
}
