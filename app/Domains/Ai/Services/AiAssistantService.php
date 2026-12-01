<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Domains\Ai\Jobs\RetryAiAnswer;
use App\Domains\Analytics\Services\AnalyticsService;
use App\Domains\Audit\Services\AuditService;
use App\Models\AiConversation;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Support\AiEndpointGuard;
use App\Support\LlmOutputValidator;
use App\Support\PermissionService;
use App\Support\PromptInjectionScanner;
use App\Support\SettingsService;
use App\Support\UntrustedContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * AI-ассистент аналитики (п.68 ТЗ): вопросы по данным компании.
 *
 * Принцип grounded: ответ строится только на собранных фактах (scope вызывающего).
 * Если настроен OpenAI-совместимый LLM (corpms.ai.*) — факты передаются в промпт,
 * иначе работает встроенный локальный аналитик (детерминированный разбор фактов).
 * Каждый вопрос-ответ сохраняется в ai_conversations.
 */
class AiAssistantService
{
    public function __construct(
        protected AnalyticsService $analytics,
        protected PermissionService $permissions,
        protected AuditService $audit,
        protected DocumentRagService $rag,
        protected AiToolRegistry $tools,
        protected AiMemoryService $memory,
        protected AiProviderService $providers,
        protected AiContextBuilder $contextBuilder,
        protected SensitiveDataGateway $sensitiveData,
    ) {}

    public function ask(Employee $asker, string $question): AiConversation
    {
        // настройки AI (провайдер, таймауты) — в контексте компании спрашивающего
        $this->useCompanyOf($asker);

        $facts = $this->collectFacts($asker);
        // память диалога: предыдущие реплики уходят в контекст LLM (S10)
        $history = $this->historyMessages($asker);
        // D4 (RAG): релевантные фрагменты документов компании
        $rag = $this->ragContext($asker, $question);

        $llmAnswer = null;
        $sourceItems = [];
        $executionContext = $this->contextBuilder->build($asker, 'ai.workspace');
        $llmResponded = $this->llmEnabled()
            && $this->llmAnswer($facts, $question, $history, $llmAnswer, false, $rag, $asker, $sourceItems, $executionContext);

        // AI-01: непустой текст без проверяемых источников не считается grounded
        // и не подменяет детерминированный ответ по фактам.
        $grounded = $sourceItems !== [];
        $answer = $grounded ? (string) $llmAnswer : $this->localAnalyst($facts, $question);

        $queryUsed = $facts;
        $queryUsed['source_items'] = $sourceItems;
        $storedQuestion = $this->sensitiveData->redactForStorage($question);
        $storedAnswer = $this->sensitiveData->redactForStorage($answer);

        $conversation = AiConversation::create([
            'employee_id' => $asker->id,
            'company_id' => $asker->company_id,
            'question' => $storedQuestion,
            'answer' => $storedAnswer,
            'query_used' => $this->sensitiveData->redactPayload($queryUsed),
            // AI-01/AI-02: true только при сохранённых проверяемых источниках
            'grounded' => $grounded,
        ]);

        if ($asker->user !== null) {
            $this->audit->log($asker->user, 'ai.asked', 'ai_conversation', $conversation->id, null, [
                'question' => $storedQuestion,
                'llm' => $grounded,
                'grounded' => $grounded,
            ]);
        }

        // D3: sources нет (LLM не ответил или ответил без ссылок) — фоновый повтор
        if (! $grounded) {
            $this->queueRetry($conversation);
        }

        return $conversation;
    }

    public function historyFor(Employee $asker, int $limit = 20, ?int $excludeId = null): Collection
    {
        return AiConversation::query()
            ->where('company_id', $asker->company_id)
            ->where('employee_id', $asker->id)
            ->when($excludeId !== null, fn ($query) => $query->where('id', '!=', $excludeId))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Последние реплики диалога как messages для LLM (хронологически, старые раньше).
     *
     * @return array<int, array{role: string, content: string}>
     */
    protected function historyMessages(Employee $asker, int $limit = 6, ?int $excludeId = null): array
    {
        $messages = [];

        foreach ($this->historyFor($asker, $limit, $excludeId)->reverse() as $item) {
            $messages[] = ['role' => 'user', 'content' => UntrustedContext::wrap('history', (string) $item->question)];
            $messages[] = ['role' => 'assistant', 'content' => UntrustedContext::wrap('history', (string) $item->answer)];
        }

        return $messages;
    }

    /**
     * D4 (RAG): фрагменты документов для промпта LLM. Сбои поиска/индексации
     * не должны ломать ответ — тогда контекст документов просто пустой.
     *
     * @return array<int, array{document_id: int, title: string, number: string, score: float, content: string}>
     */
    protected function ragContext(Employee $asker, string $question): array
    {
        if (! $this->llmEnabled()) {
            return []; // без LLM контекст документов не используется — не тратим запросы
        }

        try {
            return $this->rag->retrieve($asker, $question);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Блок «Релевантные фрагменты документов» для системного промпта.
     *
     * @param  array<int, array{document_id: int, title: string, number: string, score: float, content: string}>  $rag
     */
    protected function ragSystemMessage(array $rag): string
    {
        if ($rag === []) {
            return '';
        }

        $lines = [];
        foreach ($rag as $index => $item) {
            $lines[] = UntrustedContext::wrap('rag:'.$item['document_id'], sprintf(
                '%d. %s (%s): %s',
                $index + 1,
                $item['title'],
                $item['number'],
                $item['content'],
            ));
        }

        return "\nРелевантные фрагменты документов компании (используй, только если они относятся к вопросу):\n"
            .implode("\n", $lines)
            ."\nЕсли ответ опирается на фрагмент, добавьте сразу после утверждения маркер [doc:N], где N — номер фрагмента из списка.";
    }

    /**
     * OWASP LLM01: доверенное предупреждение модели о подозрительных входных
     * данных. Разметка <untrusted_data> сама по себе границей безопасности
     * не является — добавляем отдельное правило, которое модель не может
     * отменить текстом внутри недоверенного блока.
     *
     * @param  array<int, array{document_id: int, content: string}>  $rag
     * @param  array<int, array{role: string, content: string}>  $history
     */
    protected function injectionWarning(string $question, array $rag, array $history): string
    {
        $texts = [$question];
        foreach ($rag as $item) {
            $texts[] = (string) ($item['content'] ?? '');
        }
        foreach ($history as $message) {
            $texts[] = (string) ($message['content'] ?? '');
        }

        return app(PromptInjectionScanner::class)->warningFor($texts);
    }

    /**
     * D6 (AI Memory): блок «Память о сотруднике» для системного промпта LLM.
     * Пустой блок — когда память не заполнена или её не удалось прочитать.
     */
    protected function memoryContext(?Employee $asker): string
    {
        if ($asker === null) {
            return '';
        }

        try {
            $block = $this->memory->contextBlock($asker);

            return trim($block) === '' ? '' : UntrustedContext::wrap('memory', $block);
        } catch (Throwable) {
            return '';
        }
    }

    /* -------------------- факты -------------------- */

    /**
     * Факты в пределах scope analytics.view (или личные данные, если права нет).
     */
    protected function collectFacts(Employee $asker): array
    {
        $canScope = $this->permissions->check($asker->user, 'analytics.view') !== false;

        if ($canScope) {
            $access = $this->analytics->accessibleEmployees($asker->user, 'analytics.view');
            $employees = $access['employees'];

            return [
                'scope' => $access['scope_value'],
                'headcount' => $this->analytics->headcount($employees),
                'attendance_today' => $this->analytics->attendanceSummary($employees),
                'tasks' => $this->analytics->taskStats($employees, exclusive: true),
                'leaves' => $this->analytics->leaveStats($employees),
            ];
        }

        // нет права на общую аналитику — отвечаем только по себе
        $ownToday = AttendanceRecord::query()
            ->where('employee_id', $asker->id)
            ->whereDate('date', today())
            ->first();

        return [
            'scope' => 'own',
            'my_attendance_today' => $ownToday === null ? __('нет отметки') : [
                'status' => $ownToday->status->value,
                'clock_in_at' => $ownToday->clock_in_at?->format('H:i'),
                'late_minutes' => $ownToday->late_minutes,
            ],
            'my_tasks' => $this->analytics->taskStats(collect([$asker]), exclusive: true),
            'leaves' => $this->analytics->leaveStats(collect([$asker])),
        ];
    }

    /* -------------------- LLM -------------------- */

    /** Контекст настроек: компания сотрудника (для web, очереди и консоли). */
    protected function useCompanyOf(Employee $employee): void
    {
        app(SettingsService::class)->useCompany(
            $employee->company_id !== null ? (int) $employee->company_id : null,
        );
    }

    protected function llmEnabled(): bool
    {
        $credentials = $this->providers->credentials();

        return $credentials['base_url'] !== ''
            && $credentials['api_key'] !== ''
            // даже унаследованная из БД настройка не должна стать SSRF-точкой
            && AiEndpointGuard::isAllowed($credentials['base_url'].'/chat/completions');
    }

    /**
     * Запрос к OpenAI-совместимому API с историей диалога в контексте.
     * D5 (tool calling): один раунд вызова инструментов — ответ модели с
     * tool_calls исполняется через AiToolRegistry, результат добавляется в
     * сообщения, затем следует второй запрос за финальным текстом.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     * @param  array<int, array{document_id: int, title: string, number: string, score: float, content: string}>  $rag
     *
     * @param-out string|null $answerText
     * @param-out array<int, array{type: string, label: string, url?: string}> $sourceItems
     */
    protected function llmAnswer(array $facts, string $question, array $history = [], ?string &$answerText = null, bool $background = false, array $rag = [], ?Employee $asker = null, ?array &$sourceItems = null, ?AiExecutionContext $executionContext = null): bool
    {
        $credentials = $this->providers->credentials();
        $baseUrl = $credentials['base_url'];
        $apiKey = $credentials['api_key'];
        $model = $credentials['model'];
        $timeout = $credentials['timeout'];
        if (! $background) {
            $timeout = $this->syncTimeout($timeout); // D3: синхронный вызов не ждёт дольше потолка
        }

        $system = 'Ты Bumi, ассистент HR-аналитики корпоративной системы. '
            .'Отвечай только на основе приведённых фактов; если фактов не хватает — скажи об этом. '
            .'Учитывай предыдущие реплики диалога: уточнения и местоимения относи к уже заданным вопросам.'
            .UntrustedContext::RULE
            .$this->injectionWarning($question, $rag, $history)
            .$this->ragSystemMessage($rag)
            .$this->memoryContext($asker);

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'system', 'content' => 'Факты: '.UntrustedContext::wrap('facts', (string) json_encode($facts, JSON_UNESCAPED_UNICODE))],
            ...array_slice($history, -12),
            ['role' => 'user', 'content' => $question],
        ];

        $executionContext ??= $asker !== null
            ? $this->contextBuilder->build($asker, $background ? 'ai.retry' : 'ai.workspace')
            : null;
        $response = $this->postWithTools($messages, $baseUrl, $apiKey, $model, $timeout, $asker, $executionContext, $credentials);
        if ($response === null) {
            return false;
        }

        $content = $response['content'] ?? null;
        if (! is_string($content) || trim($content) === '') {
            return false;
        }

        $validated = app(LlmOutputValidator::class)->validate($content);
        if ($validated['flagged']) {
            Log::warning('AI output flagged by validator', ['reasons' => $validated['reasons']]);
        }
        $answerText = $validated['text'];
        if ($answerText === '') {
            return false;
        }

        $ragSources = [];
        $answerText = AiGrounding::applyRagCitations($rag, $answerText, $ragSources);
        $toolSources = AiGrounding::normalize(
            is_array($response['source_items'] ?? null) ? $response['source_items'] : [],
        );
        $sourceItems = AiGrounding::merge($toolSources, $ragSources);

        // AI-01: успешный HTTP-ответ сам по себе grounded не означает.
        return $sourceItems !== [];
    }

    /**
     * POST /chat/completions с одним раундом tool calling (D5).
     *
     * Возвращает декодированное финальное сообщение модели или null при сбое.
     * Инструменты передаются только вызывающему, у которого есть права;
     * критические операции возвращают подтверждение (без записи в БД).
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @return array<string, mixed>|null
     */
    protected function postWithTools(array $messages, string $baseUrl, string $apiKey, string $model, int $timeout, ?Employee $asker, ?AiExecutionContext $executionContext = null, array $providerProfile = []): ?array
    {
        $tools = $asker !== null && $executionContext !== null
            ? $this->tools->toolsFor($asker, executionContext: $executionContext)
            : [];

        $outboundMessages = $this->sensitiveData->prepare($messages, $executionContext, $providerProfile);
        if ($outboundMessages === null) {
            return null;
        }

        $payload = ['model' => $model, 'messages' => $outboundMessages];
        if ($tools !== []) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        if (! AiEndpointGuard::isAllowed($baseUrl.'/chat/completions')) {
            return null;
        }

        try {
            $response = Http::withToken($apiKey)
                ->timeout($timeout)
                ->withoutRedirecting()
                ->post($baseUrl.'/chat/completions', $payload);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $message = $response->json('choices.0.message');
        if (! is_array($message)) {
            return null;
        }

        $toolCalls = is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];
        if ($toolCalls === [] || $tools === [] || $asker === null) {
            unset($message['source_items']);

            return $message;
        }

        // один раунд инструментов: выполняем вызовы модели и уходим за финальным ответом
        $messages[] = [
            'role' => 'assistant',
            'content' => $message['content'] ?? '',
            'tool_calls' => $toolCalls,
        ];

        $sourceItems = [];
        foreach ($toolCalls as $call) {
            $name = (string) data_get($call, 'function.name', '');
            $rawArguments = data_get($call, 'function.arguments', []);
            $arguments = is_string($rawArguments) ? json_decode($rawArguments, true) : $rawArguments;

            $result = $this->tools->execute($asker, $name, is_array($arguments) ? $arguments : [], executionContext: $executionContext);

            if ($result['ok'] && is_array($result['result'])) {
                array_push($sourceItems, ...BumiSources::toolItems($name, $result['result']));
            }

            // OWASP LLM01: результат инструмента — тоже недоверенные данные.
            $messages[] = [
                'role' => 'tool',
                'tool_call_id' => (string) data_get($call, 'id', ''),
                'content' => UntrustedContext::wrap(
                    'tool:'.$name,
                    (string) json_encode($result, JSON_UNESCAPED_UNICODE),
                ),
            ];
        }

        // финальный запрос уже без tools — защита от зацикливания
        try {
            $finalOutboundMessages = $this->sensitiveData->prepare($messages, $executionContext, $providerProfile);
            if ($finalOutboundMessages === null) {
                return null;
            }

            $response = Http::withToken($apiKey)
                ->timeout($timeout)
                ->withoutRedirecting()
                ->post($baseUrl.'/chat/completions', [
                    'model' => $model,
                    'messages' => $finalOutboundMessages,
                ]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $final = $response->json('choices.0.message');

        return is_array($final) ? ['source_items' => $sourceItems] + $final : null;
    }

    /* -------------------- D3: потолок ожидания и повтор в очереди -------------------- */

    /**
     * Потолок синхронного ожидания LLM, сек (corpms.ai.sync_timeout).
     * 0/отрицательное значение — без потолка; в фоновом job не применяется.
     */
    public function syncTimeout(int $configured): int
    {
        $cap = (int) config('corpms.ai.sync_timeout', 8);

        return $cap > 0 ? min($configured, $cap) : $configured;
    }

    /**
     * LLM настроен, но синхронный вызов не дал grounded-ответа —
     * повтор уходит в очередь (worker `php artisan queue:work`).
     */
    protected function queueRetry(AiConversation $conversation, bool $panel = false): void
    {
        if (! $this->llmEnabled()) {
            return;
        }

        try {
            RetryAiAnswer::dispatch($conversation->id, $panel);
        } catch (Throwable) {
            // очередь недоступна — ответ пользователя уже готов, запрос не роняем
        }
    }

    /**
     * Фоновый повтор LLM-вызова (D3): обновляет answer и grounded диалога.
     *
     * @return bool true — LLM ответил, диалог обновлён
     */
    public function retryLlm(AiConversation $conversation): bool
    {
        $employee = Employee::find($conversation->employee_id);
        if ($employee === null) {
            return false;
        }

        // фоновый вызов не должен оживить диалог другой компании, даже если
        // в очередь попал чужой id (tenant-контекст проверяется повторно).
        if ($conversation->company_id !== null && $employee->company_id !== null
            && (int) $conversation->company_id !== (int) $employee->company_id) {
            return false;
        }

        // фоновый вызов вне HTTP: контекст компании — из сотрудника диалога,
        // чтобы LLM-настройки читались из переопределений его компании
        $this->useCompanyOf($employee);

        if (! $this->llmEnabled()) {
            return false;
        }

        $facts = $this->collectFacts($employee);
        // текущий диалог исключаем из истории — иначе его фолбэк-ответ
        // попадёт в контекст повторного вызова
        $history = $this->historyMessages($employee, 6, $conversation->id);

        $update = $this->retryLlmUpdate($conversation, $facts, $history);
        if ($update === null) {
            return false;
        }

        $conversation->update($update);

        if ($employee->user !== null) {
            $this->audit->log($employee->user, 'ai.retried', 'ai_conversation', $conversation->id, null, [
                'question' => (string) $conversation->question,
                'llm' => true,
            ]);
        }

        return true;
    }

    /**
     * Повторный LLM-вызов → массив обновления диалога (или null при сбое).
     * Переопределяется панелью (дополнительно разбирает fenced-json блоки).
     *
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array<string, mixed>|null
     */
    protected function retryLlmUpdate(AiConversation $conversation, array $facts, array $history): ?array
    {
        $answer = null;
        $employee = Employee::find($conversation->employee_id);
        $rag = $employee !== null
            ? $this->ragContext($employee, (string) $conversation->question)
            : [];

        $sourceItems = [];
        if (! $this->llmAnswer($facts, (string) $conversation->question, $history, $answer, true, $rag, $employee, $sourceItems)) {
            return null; // AI-05: источники не найдены — ответ и флаг не обновляем
        }

        $stored = $conversation->query_used;
        if (! is_array($stored)) {
            $stored = [];
        }
        $stored['source_items'] = $sourceItems;

        return ['answer' => $answer, 'grounded' => true, 'query_used' => $stored];
    }

    /* -------------------- локальный аналитик -------------------- */

    /**
     * Без LLM: детерминированный ответ на основе фактов.
     */
    protected function localAnalyst(array $facts, string $question): string
    {
        $q = mb_strtolower($question);
        $lines = [];

        if ($this->mentions($q, [__('опоздан'), __('посещаем'), __('приход'), __('на месте'), __('присутст')])) {
            $a = $facts['attendance_today'] ?? null;
            if (is_array($a)) {
                $lines[] = sprintf(
                    'Сегодня на месте %d из %d, опоздали %d, удалённо %d, без отметок %d.',
                    $a['present'], $a['total'], $a['late'], $a['remote'], $a['absent_from_schedule'],
                );
            } elseif (is_array($facts['my_attendance_today'] ?? null)) {
                $me = $facts['my_attendance_today'];
                $lines[] = sprintf('Ваша отметка сегодня: %s (приход %s, опоздание %d мин).', $me['status'], $me['clock_in_at'] ?? '—', $me['late_minutes']);
            } else {
                $lines[] = __('Сегодня у вас нет отметок.');
            }
        }

        if ($this->mentions($q, [__('задач'), __('таск'), __('поручен')])) {
            $tasks = $facts['tasks'] ?? $facts['my_tasks'] ?? [];
            if ($tasks !== []) {
                $parts = [];
                foreach (['new' => __('новых'), 'in_progress' => __('в работе'), 'review' => __('на проверке'), 'overdue' => __('просрочено'), 'completed' => __('завершено')] as $k => $label) {
                    if (($tasks[$k] ?? 0) > 0) {
                        $parts[] = $label.': '.$tasks[$k];
                    }
                }
                if ($parts !== []) {
                    $lines[] = 'Задачи — '.implode(', ', $parts).'.';
                } else {
                    $lines[] = __('Открытых задач нет.');
                }
            } else {
                $lines[] = __('Открытых задач нет.');
            }
        }

        if ($this->mentions($q, [__('отпуск'), __('отпуска'), 'vacation'])) {
            $leaves = $facts['leaves'] ?? [];
            if ($leaves !== []) {
                $lines[] = sprintf('Заявки на отпуск: ожидает %d, согласовано %d, отклонено %d.', $leaves['pending'] ?? 0, $leaves['approved'] ?? 0, $leaves['rejected'] ?? 0);
            } else {
                $lines[] = __('Заявок на отпуск нет.');
            }
        }

        if ($this->mentions($q, [__('сотрудник'), __('числен'), __('штат'), __('людей'), __('человек'), __('работников')])) {
            $headcount = $facts['headcount'] ?? null;
            if (is_array($headcount)) {
                $lines[] = sprintf('Численность: активных %d из %d в области доступа.', $headcount['active'], $headcount['total']);
            }
        }

        if ($lines === []) {
            $lines[] = 'Какой результат вам нужен? Могу найти документ на подпись, подготовить задачу с дедлайном или построить диаграмму. Укажите название документа, условия задачи или данные для графика.';
        }

        return implode(' ', $lines);
    }

    protected function mentions(string $lowerQuestion, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($lowerQuestion, $needle)) {
                return true;
            }
        }

        return false;
    }
}
