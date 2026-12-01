<?php

declare(strict_types=1);

namespace App\Domains\DashboardGen\Services;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Domains\Ai\Services\AiContextBuilder;
use App\Domains\Ai\Services\AiToolRegistry;
use App\Domains\Audit\Services\AuditService;
use App\Models\BiChatMessage;
use App\Models\BiDashboard;
use App\Models\Employee;
use App\Models\User;
use App\Support\AuditArgumentRedactor;
use App\Support\TenantGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Диалог Bumi с текущим BI-дашбордом (команда /bi).
 *
 * Отличается от обычного AI-панеля тем, что инструменты меняют дашборд, а не
 * возвращают черновики. Дашборд фиксируется маршрутом, все изменения пишут
 * undo-снимки в сообщение и проходят tenant/Gate проверки.
 */
class BiAnalystChat
{
    public function __construct(
        private readonly AiClient $ai,
        private readonly AiToolRegistry $tools,
        private readonly AuditService $audit,
        private readonly SchemaInspector $schemaInspector,
        private readonly WidgetCatalog $catalog,
        private readonly AiContextBuilder $contextBuilder,
    ) {}

    /**
     * @return array{ok: bool, id: ?int, text: string, effects: list<array<string, mixed>>, undoable: bool, needs_confirmation: bool, confirm_url: ?string, error: ?string}
     */
    public function reply(User $user, BiDashboard $dashboard, string $question): array
    {
        $asker = $user->employee;
        \assert($asker instanceof Employee);

        TenantGuard::ensure($dashboard, $asker);
        Gate::authorize('update', $dashboard);

        $history = $dashboard->chatMessages()
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->reverse()
            ->map(static fn (BiChatMessage $message): array => [
                'role' => $message->role === 'assistant' ? 'assistant' : 'user',
                'content' => mb_substr((string) $message->content, 0, 1000),
            ])
            ->values()
            ->all();

        /** @var BiChatMessage $userMessage */
        $userMessage = $dashboard->chatMessages()->create([
            'company_id' => (int) $dashboard->company_id,
            'user_id' => $user->id,
            'role' => 'user',
            'content' => $question,
        ]);

        $executionContext = $this->executionContext($asker, $dashboard);
        $tools = $this->tools->toolsFor($asker, 'bi', $executionContext);
        $schema = $this->schemaInspector->schema((array) config('dashboard_gen.tables', []));

        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($dashboard, $schema)],
            ...$history,
            ['role' => 'user', 'content' => $question],
        ];

        $context = new BiToolContext($dashboard);
        $effects = [];
        $proposals = [];
        $text = null;
        $error = null;

        try {
            if ($tools === []) {
                throw new RuntimeException('Инструменты BI недоступны: проверьте настройки AI и права на управление дашбордом.');
            }

            $first = $this->ai->chatWithTools($messages, $tools);

            if ($first['error'] !== null) {
                throw new RuntimeException($first['error']);
            }

            $calls = array_slice($first['tool_calls'], 0, 3);

            if ($calls === []) {
                $text = $first['content'];
            } else {
                $messages[] = [
                    'role' => 'assistant',
                    'content' => $first['content'] ?? '',
                    'tool_calls' => $calls,
                ];

                foreach ($calls as $call) {
                    $name = (string) ($call['function']['name'] ?? '');
                    $decoded = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                    $arguments = is_array($decoded) ? $decoded : [];
                    $result = $this->tools->execute($asker, $name, $arguments, $context, $executionContext);
                    $pending = is_array($result['result'] ?? null)
                        && ($result['result']['needs_confirmation'] ?? false) === true;

                    $effects[] = [
                        'tool' => $name,
                        'ok' => $result['ok'],
                        ...($result['ok']
                            ? ['result' => $result['result']]
                            : [
                                'error' => $result['error'],
                                ...($pending ? [
                                    'needs_confirmation' => true,
                                    'summary' => (string) ($result['result']['summary'] ?? ''),
                                ] : []),
                            ]),
                    ];

                    if ($pending) {
                        // Аргументы остаются только в payload сообщения: в LLM
                        // они не уходят до явного подтверждения пользователем.
                        $proposals[] = [
                            'tool' => $name,
                            'fingerprint' => (string) ($result['result']['fingerprint'] ?? ''),
                            'summary' => (string) ($result['result']['summary'] ?? ''),
                            'args' => is_array($result['result']['args'] ?? null) ? $result['result']['args'] : [],
                        ];

                        continue;
                    }

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) ($call['id'] ?? Str::random(8)),
                        'content' => json_encode($result, JSON_UNESCAPED_UNICODE) ?: '{}',
                    ];
                }

                if ($proposals !== []) {
                    $text = __('Bumi подготовила изменения дашборда. Подтвердите их, чтобы применить.');
                } else {
                    $second = $this->ai->chatWithTools($messages, []);
                    $text = $second['error'] === null ? $second['content'] : null;
                }
            }
        } catch (Throwable $e) {
            report($e);
            $error = $e->getMessage();
        }

        if ($text === null || trim($text) === '') {
            $summaries = [];

            foreach ($effects as $effect) {
                if (($effect['ok'] ?? false) === true && is_array($effect['result'] ?? null)) {
                    $summaries[] = (string) ($effect['result']['text'] ?? '');
                }
            }

            $text = $summaries !== []
                ? implode(' ', array_filter($summaries))
                : ($error !== null
                    ? 'Не удалось изменить дашборд: '.$error
                    : 'Не удалось подобрать изменение по вашему запросу. Уточните, какой виджет и какую метрику нужно показать.');
        }

        $payload = [
            'effects' => $effects,
            'undo' => $context->undo,
        ];
        if ($proposals !== []) {
            $payload['proposals'] = $proposals;
            $payload['needs_confirmation'] = true;
        }

        /** @var BiChatMessage $reply */
        $reply = $dashboard->chatMessages()->create([
            'company_id' => (int) $dashboard->company_id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => mb_substr(trim($text), 0, 4000),
            'payload' => $payload,
        ]);

        $this->audit->log($user, 'bi.chat.asked', 'bi_dashboard', $dashboard->id, null, [
            'question' => mb_substr($question, 0, 500),
            'tools' => array_column($effects, 'tool'),
        ]);

        return [
            'ok' => $error === null,
            'id' => (int) $reply->id,
            'text' => (string) $reply->content,
            'effects' => $effects,
            'undoable' => $context->undo !== [],
            'needs_confirmation' => $proposals !== [],
            'confirm_url' => $proposals !== []
                ? route('bi.chat.approve', ['dashboard' => $dashboard, 'message' => $reply])
                : null,
            'error' => $error,
        ];
    }

    /**
     * P0-3: явное подтверждение подготовленных изменений.
     *
     * Аргументы берутся из сохранённого payload сообщения, а не из запроса:
     * клиент передаёт только message id. Повторный вызов идемпотентен и не
     * исполняет действия второй раз.
     *
     * @return array<string, mixed>
     */
    public function confirm(User $user, BiDashboard $dashboard, BiChatMessage $message): array
    {
        $asker = $user->employee;
        \assert($asker instanceof Employee);

        TenantGuard::ensure($dashboard, $asker);
        Gate::authorize('update', $dashboard);

        if ((int) $message->dashboard_id !== (int) $dashboard->id || $message->role !== 'assistant') {
            abort(404, __('Сообщение не относится к дашборду'));
        }

        // Блокировка сообщения исключает двойное применение одного и того же
        // подтверждения при параллельных запросах.
        return DB::transaction(function () use ($user, $asker, $dashboard, $message): array {
            /** @var BiChatMessage $locked */
            $locked = BiChatMessage::query()
                ->whereKey($message->id)
                ->lockForUpdate()
                ->firstOrFail();

            $payload = is_array($locked->payload) ? $locked->payload : [];

            if ((int) ($locked->user_id ?? 0) !== (int) $user->id) {
                abort(403, __('Подтвердить изменения может только автор запроса'));
            }

            // Повторный вызов идемпотентен: после применения proposals удалены,
            // поэтому проверка confirmed_at должна идти раньше проверки флага.
            if (($payload['confirmed_at'] ?? null) !== null) {
                return [
                    'ok' => true,
                    'id' => (int) $locked->id,
                    'text' => (string) $locked->content,
                    'effects' => is_array($payload['effects'] ?? null) ? $payload['effects'] : [],
                    'undoable' => ($payload['undo'] ?? []) !== [],
                    'already_confirmed' => true,
                    'error' => null,
                ];
            }

            $proposals = is_array($payload['proposals'] ?? null) ? $payload['proposals'] : [];
            if (($payload['needs_confirmation'] ?? false) !== true || $proposals === []) {
                abort(422, __('У сообщения нет ожидающих подтверждений'));
            }

            $context = new BiToolContext($dashboard);
            $executionContext = $this->executionContext($asker, $dashboard);
            foreach ($proposals as $proposal) {
                if (is_array($proposal)) {
                    $context->approve((string) ($proposal['fingerprint'] ?? ''));
                }
            }

            $effects = [];
            foreach ($proposals as $proposal) {
                if (! is_array($proposal)) {
                    continue;
                }

                $tool = (string) ($proposal['tool'] ?? '');
                $args = is_array($proposal['args'] ?? null) ? $proposal['args'] : [];
                $result = $this->tools->execute($asker, $tool, $args, $context, $executionContext);
                $effects[] = [
                    'tool' => $tool,
                    'ok' => $result['ok'],
                    ...($result['ok']
                        ? ['result' => $result['result']]
                        : ['error' => $result['error']]),
                ];
            }

            $payload['effects'] = $effects;
            $payload['undo'] = $context->undo;
            $payload['confirmed_at'] = now()->toIso8601String();
            $payload['confirmed_by'] = (int) $user->id;
            unset($payload['needs_confirmation'], $payload['proposals']);

            $summaries = [];
            foreach ($effects as $effect) {
                if (($effect['ok'] ?? false) === true && is_array($effect['result'] ?? null)) {
                    $summaries[] = (string) ($effect['result']['text'] ?? '');
                }
            }
            $text = $summaries !== [] ? implode(' ', array_filter($summaries)) : __('Подтверждённые изменения применены.');

            $locked->forceFill([
                'content' => mb_substr($text, 0, 4000),
                'payload' => $payload,
            ])->save();

            $redactor = app(AuditArgumentRedactor::class);
            $this->audit->log($user, 'bi.chat.approved', 'bi_dashboard', $dashboard->id, null, [
                'message_id' => (int) $locked->id,
                'actions' => array_map(static function (mixed $proposal) use ($redactor): array {
                    $item = is_array($proposal) ? $proposal : [];

                    return [
                        'tool' => (string) ($item['tool'] ?? ''),
                        'fingerprint' => (string) ($item['fingerprint'] ?? ''),
                        'args' => $redactor->redact(is_array($item['args'] ?? null) ? $item['args'] : []),
                    ];
                }, $proposals),
            ]);

            return [
                'ok' => true,
                'id' => (int) $locked->id,
                'text' => $text,
                'effects' => $effects,
                'undoable' => $context->undo !== [],
                'already_confirmed' => false,
                'error' => null,
            ];
        });
    }

    /**
     * Откат всех изменений, сделанных одним ответом Bumi.
     *
     * @return array{message: string, refresh: bool}
     */
    public function undo(User $user, BiDashboard $dashboard, BiChatMessage $message): array
    {
        $asker = $user->employee;
        \assert($asker instanceof Employee);

        TenantGuard::ensure($dashboard, $asker);
        Gate::authorize('update', $message);

        return DB::transaction(function () use ($user, $dashboard, $message): array {
            /** @var BiChatMessage $locked */
            $locked = BiChatMessage::query()
                ->whereKey($message->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->undone_at !== null) {
                throw ValidationException::withMessages(['message' => __('Этот ответ уже отменён.')]);
            }

            $undos = array_reverse(is_array($locked->payload['undo'] ?? null) ? $locked->payload['undo'] : []);

            foreach ($undos as $undo) {
                $this->revert($dashboard, is_array($undo) ? $undo : []);
            }

            if ($undos !== []) {
                $dashboard->increment('version');
            }

            $locked->forceFill(['undone_at' => now()])->save();

            $this->audit->log($user, 'bi.chat.undone', 'bi_dashboard', $dashboard->id, null, [
                'message_id' => $locked->id,
                'operations' => count($undos),
            ]);

            return ['message' => 'Изменения Bumi отменены.', 'refresh' => true];
        });
    }

    /** Context is derived from the authorized route model, never from LLM arguments. */
    private function executionContext(Employee $asker, BiDashboard $dashboard): AiExecutionContext
    {
        return $this->contextBuilder->build($asker, 'bi.dashboard', 'bi_dashboard', (int) $dashboard->id);
    }

    /** @param array<string, mixed> $undo */
    private function revert(BiDashboard $dashboard, array $undo): void
    {
        $kind = (string) ($undo['kind'] ?? '');

        if ($kind === 'delete_widget') {
            $dashboard->widgets()->whereKey((int) ($undo['widget_id'] ?? 0))->delete();

            return;
        }

        if ($kind === 'restore_widget') {
            $widget = $dashboard->widgets()->whereKey((int) ($undo['widget_id'] ?? 0))->first();

            if ($widget !== null && is_array($undo['attributes'] ?? null)) {
                $widget->forceFill($undo['attributes'])->save();
            }

            return;
        }

        if ($kind === 'restore_filters') {
            $filters = is_array($undo['filters'] ?? null) ? $undo['filters'] : [];

            if (($undo['target'] ?? 'dashboard') === 'widget') {
                $widget = $dashboard->widgets()->whereKey((int) ($undo['widget_id'] ?? 0))->first();
                if ($widget !== null) {
                    $widget->forceFill(['filters' => $filters])->save();
                }

                return;
            }

            $dashboard->forceFill(['filters' => $filters])->save();
        }
    }

    /** @return array{ok: bool, rating: int} */
    public function rate(User $user, BiChatMessage $message, int $rating): array
    {
        $asker = $user->employee;
        \assert($asker instanceof Employee);

        TenantGuard::ensureRelated($message, $asker, ['dashboard']);
        Gate::authorize('rate', $message);

        $message->forceFill(['rating' => $rating])->save();

        $this->audit->log($user, 'bi.chat.rated', 'bi_chat_message', $message->id, null, [
            'rating' => $rating,
        ]);

        return ['ok' => true, 'rating' => $rating];
    }

    /**
     * @param  array<string, array<string, array{type: string, samples?: list<string>}>>  $schema
     */
    private function systemPrompt(BiDashboard $dashboard, array $schema): string
    {
        $widgets = $dashboard->widgets()
            ->orderBy('position')
            ->get(['id', 'title', 'widget_family', 'widget_type'])
            ->map(static fn ($widget): array => [
                'id' => (int) $widget->id,
                'title' => (string) $widget->title,
                'family' => $widget->widget_family,
                'type' => $widget->widget_type,
            ])
            ->all();

        $schemaText = Str::limit($this->schemaInspector->describe($schema), 6000, '');
        $catalogText = implode(', ', $this->catalog->names());

        return "Ты Bumi, BI-аналитик текущего дашборда «{$dashboard->name}». "
            ."Отвечай на языке пользователя, коротко и только по данным схемы.\n"
            .'Для изменений дашборда обязательно вызывай инструменты add_widget, update_widget или set_filter. '
            ."Никогда не пиши SQL в тексте ответа и не выдумывай значения.\n"
            .'spec — структурированная спецификация, а не SQL: {"queries":{"main":{'
            .'"from":"crm_clients","alias":"c","select":['
            ."{\"expr\":\"count\",\"as\":\"value\"}]}},\"shape\":\"counters\",\"presentation\":{}}.\n"
            .'Доступные expr: column, count, sum, avg, min, max, month, year, date, literal. '
            .'Операции в where: =, !=, >, >=, <, <=, like, in, not in, is null, is not null. '
            ."П company_id платформа фильтрует сама — не подставляй его вручную.\n"
            ."Семейства виджетов: {$catalogText}. Форма по семейству: mini-counters/table/pie/radial/funnel/treemap → "
            ."counters/rows/series_values; bar/line/radar/combo/heatmap → series_matrix; scatter → points.\n"
            .'Текущие виджеты: '.json_encode($widgets, JSON_UNESCAPED_UNICODE)."\n"
            ."Схема таблиц:\n{$schemaText}\n"
            .'Если данных не хватает — объясни, не вызывай инструмент с выдуманной колонкой.';
    }
}
