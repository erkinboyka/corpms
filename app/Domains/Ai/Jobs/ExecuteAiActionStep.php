<?php

declare(strict_types=1);

namespace App\Domains\Ai\Jobs;

use App\Domains\Ai\Services\AiActionExecutor;
use App\Models\AiActionStep;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

/**
 * Исполнение одного согласованного шага. Повторные попытки queues на уровне
 * выбрасываемого исключения; сам executor дополнительно считает попытки и
 * отклоняет уже выполненные шаги, поэтому повтор не создаёт второй записи.
 */
class ExecuteAiActionStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public function __construct(public int $stepId) {}

    public function handle(AiActionExecutor $executor): void
    {
        $step = AiActionStep::query()->find($this->stepId);
        if ($step === null) {
            return;
        }

        $result = $executor->execute($step);

        if (($result['retryable'] ?? false) === true && ($result['noop'] ?? false) !== true) {
            throw new RuntimeException(__('Шаг :id не выполнен, повтор через backoff', ['id' => $this->stepId]));
        }
    }
}
