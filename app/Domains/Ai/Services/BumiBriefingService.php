<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\DTO\BumiBriefing;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\User;
use App\Shared\Enums\BumiMood;
use App\Support\PermissionService;
use Illuminate\Support\Str;

/**
 * Собирает брифинг только из данных, которые уже подготовил DashboardController.
 * Никаких новых запросов от имени ИИ и никаких записей в БД: Bumi объясняет
 * факты, показывает, что изменилось относительно доступной истории, и ведёт
 * в существующие разделы по понятным deep-link. Изменения данных выполняются
 * только целевыми контроллерами после обычного подтверждения пользователя.
 */
class BumiBriefingService
{
    public function __construct(protected PermissionService $permissions) {}

    /**
     * @param  array<string, mixed>  $data  данные views dashboard
     */
    public function build(Employee $employee, array $data): BumiBriefing
    {
        $user = $employee->user instanceof User ? $employee->user : auth()->user();
        $allowed = fn (string $permission): bool => $user instanceof User
            && $this->permissions->check($user, $permission);

        $trend = $this->trendContext($data);
        $taskStatuses = is_array($data['myTasksByStatus'] ?? null) ? $data['myTasksByStatus'] : [];
        $taskTotal = array_sum($taskStatuses);
        $taskClosed = (int) ($taskStatuses['completed'] ?? 0);
        $taskReason = $taskTotal > 0
            ? __('Закрыто :done из :total; осталось :open.', [
                'done' => $taskClosed,
                'total' => $taskTotal,
                'open' => max(0, $taskTotal - $taskClosed),
            ])
            : __('По задачам пока нет данных.');
        $taskConfidence = $taskTotal > 0 ? 0.9 : 0.55;

        $attendance = is_array($data['attendance'] ?? null) ? $data['attendance'] : [];
        $attendanceReason = __('Отметок сегодня: :today; :delta', [
            'today' => (int) ($trend['today'] ?? 0),
            'delta' => $this->deltaReason((int) ($trend['today'] ?? 0), $trend['baseline'], $trend['days']),
        ]);
        $attendanceConfidence = $trend['days'] >= 3 ? 0.85 : 0.6;

        $items = [];
        $confidences = [];
        $add = static function (
            string $icon,
            string $label,
            string $value,
            string $routeOrUrl,
            string $tone,
            string $hint,
            string $reason,
            float $confidence,
            ?array $action,
        ) use (&$items, &$confidences): void {
            $items[] = [
                'icon' => $icon,
                'label' => $label,
                'value' => $value,
                'url' => str_starts_with($routeOrUrl, '/') ? $routeOrUrl : route($routeOrUrl, [], false),
                'tone' => $tone,
                'hint' => $hint,
                'reason' => $reason,
                'confidence' => round(max(0.0, min(1.0, $confidence)), 2),
                'action' => $action,
            ];
            $confidences[] = $confidence;
        };

        $tasksUrl = route('tasks.mine', [], false);
        $canViewTasks = (bool) ($data['canViewTasks'] ?? false);
        $overdue = (int) ($data['overdue'] ?? 0);
        if ($canViewTasks && $overdue > 0) {
            $add('clock-exclamation', __('Просроченные задачи'), (string) $overdue, $tasksUrl, 'danger',
                __('Их надо закрыть или перенести.'), $taskReason, $taskConfidence,
                ['label' => __('Разобрать'), 'url' => $tasksUrl]);
        }

        $signatures = (int) ($data['waitingSignatures'] ?? 0);
        if ($allowed('documents.view') && $signatures > 0) {
            $signaturesUrl = route('documents.mine', [], false);
            $add('signature', __('Документы на подпись'), (string) $signatures, $signaturesUrl, 'warning',
                __('Подпись ждёт только вас.'),
                __('Ожидают вашей подписи: :count. Сейчас это самый быстрый путь разблокировать документы.', ['count' => $signatures]),
                0.85, ['label' => __('Подписать'), 'url' => $signaturesUrl]);
        }

        $approvals = (int) ($data['waitingApprovals'] ?? 0);
        if ($allowed('documents.approve') && $approvals > 0) {
            $approvalsUrl = route('documents.index', [], false);
            $add('file-check', __('На согласовании'), (string) $approvals, $approvalsUrl, 'info',
                __('Решение руководителя снимает блокировку.'),
                __('На согласовании: :count. Пока решения нет, документы не идут дальше.', ['count' => $approvals]),
                0.85, ['label' => __('Согласовать'), 'url' => $approvalsUrl]);
        }

        $leaves = $data['pendingLeaves'] ?? null;
        if ($leaves !== null && (int) $leaves > 0 && $allowed('leaves.approve')) {
            $leavesUrl = route('schedules.leaves', [], false);
            $add('calendar-event', __('Заявки на отпуск'), (string) (int) $leaves, $leavesUrl, 'info',
                __('Пока не решены, график неполный.'),
                __('Без решения: :count заявок, поэтому график команды неполный.', ['count' => (int) $leaves]),
                0.85, ['label' => __('Решить заявку'), 'url' => $leavesUrl]);
        }

        /** @var AttendanceRecord|null $today */
        $today = $data['todayRecord'] ?? null;
        $attendanceRoute = $allowed('attendance.view') ? 'attendance.index' : 'schedules.mine';
        $attendanceUrl = route($attendanceRoute, [], false);
        if ($today === null) {
            $add('fingerprint', __('Нет отметки о приходе'), '—', $attendanceUrl, 'warning',
                __('Без отметки день не посчитается.'),
                __('Вашей отметки сегодня нет. :reason', ['reason' => $attendanceReason]),
                $attendanceConfidence, ['label' => __('Открыть журнал'), 'url' => $attendanceUrl]);
        } elseif ((int) ($today->late_minutes ?? 0) > 0) {
            $add('clock', __('Опоздание сегодня'), (int) $today->late_minutes.' '.__('мин'), $attendanceUrl, 'warning',
                __('Причина уже зафиксирована в журнале.'),
                __('Опоздание :minutes мин зафиксировано в журнале. :reason', [
                    'minutes' => (int) $today->late_minutes,
                    'reason' => $attendanceReason,
                ]),
                $attendanceConfidence, ['label' => __('Проверить журнал'), 'url' => $attendanceUrl]);
        }

        if ($attendance !== [] && $allowed('analytics.view') && (int) ($attendance['late'] ?? 0) > 0) {
            $arrived = (int) ($attendance['present'] ?? 0) + (int) ($attendance['late'] ?? 0) + (int) ($attendance['remote'] ?? 0);
            $late = (int) $attendance['late'];
            $percent = $arrived > 0 ? (int) round(100 * $late / $arrived) : 0;
            $attendanceUrl = route('attendance.index', [], false);
            $add('users', __('Опоздали в команде'), (string) $late, $attendanceUrl, 'info',
                __('Это сводка по доступному вам Scope.'),
                __('Опоздали :late из :arrived (:percent%). :reason', [
                    'late' => $late,
                    'arrived' => $arrived,
                    'percent' => $percent,
                    'reason' => $attendanceReason,
                ]),
                $attendanceConfidence, ['label' => __('Посмотреть'), 'url' => $attendanceUrl]);
        }

        if ($canViewTasks && $overdue === 0) {
            $next = collect($data['upcomingTasks'] ?? [])->first(static fn ($task): bool => data_get($task, 'deadline') !== null);
            if ($next !== null) {
                $title = Str::limit(trim((string) data_get($next, 'title', '')), 46);
                if ($title !== '') {
                    $taskUrl = route('tasks.show', data_get($next, 'id'), false);
                    $deadline = (string) data_get($next, 'deadline', '');
                    $add('calendar-check', __('Ближайшая задача'), $title, $taskUrl, 'info',
                        __('Дедлайн рядом — держу в уме.'),
                        __('Это следующая задача с дедлайном (:deadline) в доступном вам списке.', [
                            'deadline' => Str::limit($deadline, 24),
                        ]),
                        0.8, ['label' => __('Открыть задачу'), 'url' => $taskUrl]);
                }
            }
        }

        $topContributor = $this->topContributor($allowed, $data);
        $confidence = $confidences === []
            ? ($trend['days'] >= 3 || $taskTotal > 0 ? 0.85 : 0.5)
            : round(array_sum($confidences) / count($confidences), 2);
        if ($trend['days'] >= 4) {
            $confidence = round(min(1.0, $confidence + 0.05), 2);
        }
        $explanation = __('Источники: задачи, документы, посещаемость; сравнение по тренду за :days дн. '
            .'Уверенность показывает полноту данных, а не вероятность ответа LLM. '
            .'Bumi не изменяет данные: действие выполняется в целевом разделе после подтверждения.', [
                'days' => $trend['days'],
            ]);

        if ($items !== []) {
            return new BumiBriefing(
                BumiMood::Thinking,
                'warning',
                __('Есть на что посмотреть. Я разложил по порядку — начнём с первого.'),
                __('Собрал :count пункта по вашим данным. Первый — самый важный.', ['count' => count($items)]),
                $items,
                $topContributor,
                $confidence,
                $explanation,
            );
        }

        return new BumiBriefing(
            BumiMood::Proud,
            'success',
            __('Всё спокойно. Я проверил данные — можно двигаться дальше.'),
            __('Срочных действий нет. Если что-то изменится — скажу первым.'),
            [],
            $topContributor,
            $confidence,
            $explanation,
        );
    }

    /**
     * Сравнение с уже имеющимся 7-дневным трендом дашборда — без новых запросов.
     *
     * @param  array<string, mixed>  $data
     * @return array{today: int, baseline: float|null, days: int}
     */
    private function trendContext(array $data): array
    {
        $rows = collect(is_array($data['trend'] ?? null) ? $data['trend'] : [])
            ->filter(static fn ($row): bool => is_array($row))
            ->values();

        if ($rows->count() < 2) {
            return ['today' => 0, 'baseline' => null, 'days' => $rows->count()];
        }

        $today = (int) ($rows->last()['count'] ?? 0);
        $prior = $rows->slice(0, -1);
        $baseline = $prior->isNotEmpty()
            ? round($prior->avg(static fn (array $row): int => (int) ($row['count'] ?? 0)), 1)
            : null;

        return ['today' => $today, 'baseline' => $baseline, 'days' => $rows->count()];
    }

    private function deltaReason(int $current, ?float $baseline, int $days): string
    {
        $comparisonDays = max(1, $days - 1);
        if ($baseline === null || $baseline <= 0) {
            return __('сравнение с прошлыми днями недоступно');
        }

        $difference = $current - $baseline;
        if (abs($difference) < 0.05) {
            return __('столько же, как в среднем за :days дн.', ['days' => $comparisonDays]);
        }

        $delta = number_format(abs($difference), 1, ',', ' ');

        return $difference > 0
            ? __('на :delta больше среднего за :days дн. (было :baseline)', [
                'delta' => $delta, 'days' => $comparisonDays, 'baseline' => $baseline,
            ])
            : __('на :delta меньше среднего за :days дн. (было :baseline)', [
                'delta' => $delta, 'days' => $comparisonDays, 'baseline' => $baseline,
            ]);
    }

    /**
     * Лидер по действиям берётся только из уже собранного audit-среза и только
     * для пользователя с правом audit.view (tenant-фильтр сделал контроллер).
     *
     * @param  callable(string): bool  $allowed
     * @param  array<string, mixed>  $data
     * @return array{name: string, count: int, url: string}|null
     */
    private function topContributor(callable $allowed, array $data): ?array
    {
        if (! $allowed('audit.view@company')) {
            return null;
        }

        // Контроллер передаёт Collection; collect() одинаково принимает и её, и array.
        $rows = collect($data['userActivity'] ?? [])
            ->filter(static fn ($row): bool => is_array($row) && (int) ($row['cnt'] ?? 0) > 0);

        /** @var array<string, mixed>|null $top */
        $top = $rows->sortByDesc(static fn (array $row): int => (int) $row['cnt'])->first();
        if ($top === null) {
            return null;
        }

        $name = trim((string) ($top['name'] ?? ''));
        if ($name === '') {
            return null;
        }

        return [
            'name' => $name,
            'count' => (int) $top['cnt'],
            'url' => route('audit.index', [], false),
        ];
    }
}
