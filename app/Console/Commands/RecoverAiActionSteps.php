<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Ai\Services\AiActionExecutor;
use App\Models\AiActionStep;
use App\Shared\Enums\AiActionStepStatus;
use Illuminate\Console\Command;

/**
 * Ручное восстановление зависших/упавших шагов AI Actions.
 *
 * Идемпотентность обеспечивается executor'ом: уже выполненный шаг возвращает
 * no-op, а tenant и права перепроверяются на каждом вызове. Команда не ставит
 * дубли в очередь — она вызывает тот же безопасный путь исполнения напрямую.
 */
final class RecoverAiActionSteps extends Command
{
    protected $signature = 'corpms:ai-action-recover {--step=} {--limit=20} {--dry-run}';

    protected $description = 'Безопасное восстановление шагов AI Actions без повторной записи выполненных действий';

    public function handle(AiActionExecutor $executor): int
    {
        $limit = max(1, min(100, (int) $this->option('limit')));
        $stepId = (int) ($this->option('step') ?? 0);

        $query = AiActionStep::query()
            ->when($stepId > 0, fn ($q) => $q->whereKey($stepId))
            ->when($stepId === 0, fn ($q) => $q->whereIn('status', [
                AiActionStepStatus::Approved->value,
                AiActionStepStatus::Queued->value,
                AiActionStepStatus::Failed->value,
            ])->whereColumn('attempts', '<', 'max_attempts'))
            ->orderBy('id')
            ->limit($stepId > 0 ? 1 : $limit);

        if ($this->option('dry-run')) {
            foreach ($query->get() as $step) {
                $this->line('step #'.$step->id.': '.$step->status->value.' ('.$step->attempts.'/'.$step->max_attempts.')');
            }

            return self::SUCCESS;
        }

        $executed = 0;
        $skipped = 0;
        $errors = 0;

        foreach ($query->get() as $step) {
            $result = $executor->execute($step);
            if (($result['noop'] ?? false) === true) {
                $skipped++;
                $this->line('step #'.$step->id.': пропущен ('.(string) ($result['reason'] ?? 'noop').')');

                continue;
            }
            if (($result['ok'] ?? false) === true) {
                $executed++;
                $this->line('step #'.$step->id.': выполнен');

                continue;
            }
            $errors++;
            $this->warn('step #'.$step->id.': '.((string) ($result['error'] ?? (string) ($result['reason'] ?? 'failed'))));
        }

        $this->info('Выполнено: '.$executed.'; пропущено: '.$skipped.'; ошибок: '.$errors);

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
