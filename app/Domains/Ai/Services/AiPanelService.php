<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\DTO\AiExecutionContext;
use App\Models\AiConversation;
use App\Models\AttendanceRecord;
use App\Models\CrmClient;
use App\Models\Document;
use App\Models\Employee;
use App\Models\Task;
use App\Support\LlmOutputValidator;
use App\Support\UntrustedContext;
use Throwable;

/**
 * AI-панель (док справа): структурированные ответы для POST /ai/message.
 *
 * Наследует grounded-логику AiAssistantService (факты scope, LLM, локальный аналитик)
 * и добавляет намерения (intents): отчёты с диаграммами, таблицы, поиск, навигация.
 * Ответ — массив {ok, reply, blocks} (JSON-контракт панели).
 *
 * Решение по безопасности: панель НЕ пишет в БД от имени ИИ (create/edit только
 * как deep-link навигация) — пользователь подтверждает создание в существующем UI.
 */
class AiPanelService extends AiAssistantService
{
    /** Статусы задач → человекочитаемые подписи для диаграмм/таблиц. */
    private const TASK_LABELS = [
        'new' => 'Новые',
        'in_progress' => 'В работе',
        'review' => 'На проверке',
        'overdue' => 'Просрочено',
        'completed' => 'Выполнено',
        'cancelled' => 'Отменено',
    ];

    /* -------------------- публичный API -------------------- */

    /**
     * Ответ панели: намерения → LLM (если настроен) → сохранение в ai_conversations.
     *
     * @return array{ok: bool, reply: string, blocks: array<int, array<string, mixed>>, facts: array<string, mixed>, grounded: bool, local_only?: bool}
     */
    public function respond(Employee $asker, string $question, ?AiExecutionContext $executionContext = null): array
    {
        // настройки AI — в контексте компании спрашивающего
        $this->useCompanyOf($asker);

        try {
            $payload = $this->build($asker, $question, $executionContext);
        } catch (Throwable) {
            $payload = [
                'ok' => false,
                'reply' => 'Не удалось обработать вопрос. Попробуйте переформулировать или повторить позже.',
                'blocks' => [],
                'facts' => [],
                'grounded' => false,
            ];
        }

        $this->persist($asker, $question, $payload);

        return $payload;
    }

    /* -------------------- сборка ответа -------------------- */

    /** @return array{ok: bool, reply: string, blocks: array<int, array<string, mixed>>, facts: array<string, mixed>, grounded: bool, local_only?: bool} */
    protected function build(Employee $asker, string $question, ?AiExecutionContext $executionContext = null): array
    {
        $facts = $this->collectFacts($asker);
        $local = $this->localResponse($asker, $question, $facts);

        $reply = $local['reply'] ?? null;
        $blocks = $local['blocks'] ?? [];
        // D6: детерминированные команды (память) не переопределяются LLM
        $localOnly = (bool) ($local['local_only'] ?? false);
        $grounded = false;

        $sourceItems = [];

        if (! $localOnly && $this->llmEnabled()) {
            $llmText = null;
            $llmBlocks = null;
            // память диалога: предыдущие реплики уходят в контекст LLM (S10)
            $history = $this->historyMessages($asker);
            // D4 (RAG): релевантные фрагменты документов компании
            $rag = $this->ragContext($asker, $question);
            if ($this->llmAnswerPanel($facts, $question, $history, $llmText, $llmBlocks, false, $rag, $asker, $sourceItems, $executionContext)) {
                $reply = $llmText;
                $grounded = true;
                // grounded-приоритет: блоки из локальных намерений (на фактах) важнее
                // блоков, придуманных LLM; LLM-блоки — только когда намерение не сработало.
                if ($blocks === [] && is_array($llmBlocks)) {
                    $blocks = $llmBlocks;
                }
            }
        }

        if ($reply === null) {
            // неизвестный вопрос: детерминированный разбор фактов + подсказки-ссылки
            $reply = $this->localAnalyst($facts, $question);
        }

        // Детерминированные команды (Bumi, память, инсайты) не получают
        // общие подсказки: их ответ уже закончен, даже если блоков нет.
        if ($blocks === [] && ! $localOnly) {
            $blocks = $this->hintActions($asker);
        }

        // AI-02: источники видны пользователю через уже существующий блок ai.blocks.
        if ($sourceItems !== []) {
            $blocks[] = [
                'type' => 'sources',
                'context' => __('Источники ответа, подтверждённые данными'),
                'items' => $sourceItems,
            ];
        }

        $payload = [
            'ok' => true,
            'reply' => $reply,
            'blocks' => $blocks,
            'facts' => $facts,
            'grounded' => $grounded,
            'local_only' => $localOnly,
            'source_items' => $sourceItems,
        ];

        // AI-03: локальные/LLM-черновики задач получают устойчивый план и ссылку
        // на согласование. Бизнес-объекты на этом этапе не создаются.
        return $this->withActionPlan($asker, $payload, $question);
    }

    /**
     * AI-03: добавить к ответу панели план действий, если в блоках есть task_draft.
     * Возвращает исходный ответ без изменений, когда исполняемых действий нет.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function withActionPlan(Employee $asker, array $payload, string $question): array
    {
        return app(AiActionPlanService::class)->decorateDraft($asker, $payload, $question, 'panel');
    }

    /** История + аудит — как в AiAssistantService::ask(), но с блоками в query_used. */
    protected function persist(Employee $asker, string $question, array $payload): void
    {
        try {
            $storedQuestion = $this->sensitiveData->redactForStorage($question);
            $storedReply = $this->sensitiveData->redactForStorage((string) $payload['reply']);
            $conversation = AiConversation::create([
                'employee_id' => $asker->id,
                'question' => $storedQuestion,
                'answer' => $storedReply,
                'query_used' => $this->sensitiveData->redactPayload([
                    'facts' => $payload['facts'],
                    'blocks' => $payload['blocks'],
                    // AI-02: источники сохраняются и для панели
                    'source_items' => $payload['source_items'] ?? [],
                    // AI-03: связь ответа с планом согласования
                    'action_plan_id' => $payload['action_plan_id'] ?? null,
                    'approval_url' => $payload['approval_url'] ?? null,
                ]),
                // честный флаг: true — есть подтверждённые источники
                'grounded' => (bool) ($payload['grounded'] ?? false),
            ]);

            if ($asker->user !== null) {
                $this->audit->log($asker->user, 'ai.asked', 'ai_conversation', $conversation->id, null, [
                    'question' => $storedQuestion,
                    'llm' => (bool) ($payload['grounded'] ?? false),
                    'channel' => 'panel',
                ]);
            }

            // D3: LLM настроен, но синхронно не ответил — фоновый повтор в очереди;
            // D6: детерминированные локальные команды (память) не ретраим
            if (! (bool) ($payload['grounded'] ?? false) && ! (bool) ($payload['local_only'] ?? false)) {
                $this->queueRetry($conversation, panel: true);
            }
        } catch (Throwable) {
            // история не должна ломать ответ пользователю
        }
    }

    /* -------------------- намерения (intents) -------------------- */

    /** @param array<string, mixed> $facts */
    protected function localResponse(Employee $asker, string $question, array $facts): ?array
    {
        $q = mb_strtolower($question);

        foreach ([
            fn (): ?array => $this->intentMemory($asker, $question),
            fn (): ?array => $this->intentBumi($asker, $question, $facts),
            fn (): ?array => $this->intentCrm($asker, $question, $q),
            fn (): ?array => $this->intentLateAttendees($asker, $question),
            fn (): ?array => $this->intentGuide($asker, $q),
            fn (): ?array => $this->intentTemplateCatalog($asker, $q),
            fn (): ?array => $this->intentTaskEvidence($asker, $q, $facts),
            fn (): ?array => $this->intentSearch($asker, $question, $q),
            fn (): ?array => $this->intentCreateEdit($asker, $q),
            fn (): ?array => $this->intentDocGenerator($asker, $q, $facts),
            fn (): ?array => $this->intentAttendance($asker, $q, $facts),
            fn (): ?array => $this->intentTasks($asker, $q, $facts),
            fn (): ?array => $this->intentHeadcount($asker, $q, $facts),
            fn (): ?array => $this->intentLeaves($asker, $q, $facts),
            fn (): ?array => $this->intentInsights($asker, $q, $facts),
            fn (): ?array => $this->intentSummaryReport($asker, $q, $facts),
            fn (): ?array => $this->intentNavigate($asker, $q),
        ] as $intent) {
            $result = $intent();
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Bumi CRM: узкий read-only/draft-only слой поверх данных CRM.
     * Никаких mutation-инструментов и отправки сообщений из панели.
     */
    protected function intentCrm(Employee $asker, string $question, string $q): ?array
    {
        if ($asker->user === null) {
            return null;
        }

        $canView = $this->permissions->check($asker->user, 'crm.view') !== false;
        $canManage = $this->permissions->check($asker->user, 'crm.manage') !== false;
        if (! $canView && ! $canManage) {
            return null;
        }

        /** @var BumiCrmCopilotService $crm */
        $crm = app(BumiCrmCopilotService::class);

        if ($canView && preg_match('/(?:воронк|стади|прогноз|сводк[а-я]* по сдел|сдел[а-я]* по стади|сколько открытых сдел)/iu', $q)) {
            $data = $crm->pipelineInsights($asker);
            $rows = array_map(static fn (array $stage): array => [
                $stage['name'],
                (string) $stage['count'],
                self::crmMoney($stage['amount']),
                $stage['probability'].'%',
            ], $data['stages']);

            $blocks = [];
            if ($rows !== []) {
                $blocks[] = [
                    'type' => 'chart',
                    'title' => __('Открытые сделки по стадиям'),
                    'data' => array_map(static fn (array $stage): array => [
                        'label' => $stage['name'],
                        'value' => $stage['count'],
                    ], $data['stages']),
                ];
                $blocks[] = ['type' => 'table', 'title' => __('Стадии CRM'), 'rows' => $rows];
            }
            $blocks[] = [
                'type' => 'actions',
                'items' => [$this->action(__('Открыть воронку'), (string) $data['url'], 'ti-filter')],
            ];

            return [
                'reply' => sprintf(
                    __('В воронке %d открытых сделок на %s; прогноз по вероятностям стадий — %s. Застарелых сделок (более %d дней) — %d.'),
                    $data['open_deals'],
                    self::crmMoney($data['open_amount']),
                    self::crmMoney($data['weighted_forecast']),
                    $data['stale_days'],
                    $data['stale_deals'],
                ),
                'blocks' => $blocks,
            ];
        }

        if ($canView && preg_match('/(?:застря|застарел|давн[оыя]|без движен|просроченн[а-я]* сдел|stale)/iu', $q)) {
            $data = $crm->staleDeals($asker, 5);
            if ($data['count'] === 0) {
                return [
                    'reply' => sprintf(__('Застарелых сделок (более %d дней) нет.'), $data['stale_days']),
                    'blocks' => [],
                ];
            }

            $rows = array_map(static fn (array $deal): array => [
                $deal['title'],
                (string) ($deal['client'] ?? '—'),
                $deal['stage'],
                self::crmMoney($deal['amount']),
                $deal['days_stale'].' '.__('дн.'),
            ], $data['items']);

            return [
                'reply' => sprintf(__('Нашёл %d сделок без движения более %d дней.'), $data['count'], $data['stale_days']),
                'blocks' => [
                    ['type' => 'table', 'title' => __('Застарелые сделки'), 'rows' => $rows],
                    [
                        'type' => 'actions',
                        'items' => [$this->action(__('Открыть сделки'), (string) $data['url'], 'ti-alert-triangle')],
                    ],
                    $this->crmSourcesBlock($data),
                ],
            ];
        }

        if (preg_match('/(?:черновик|follow.?up|фоллоу|письм[оа] клиенту|напомнить клиенту)/iu', $q)) {
            if (! $canView || ! $canManage) {
                return [
                    'reply' => __('Для черновика нужны права на просмотр и ведение CRM. Данные не изменены.'),
                    'blocks' => [],
                ];
            }

            $clientId = $this->crmClientFromQuestion($asker, $question);
            if ($clientId === null) {
                return [
                    'reply' => __('Не нашёл клиента по названию в вашей компании. Уточните название — черновик не создан.'),
                    'blocks' => [],
                ];
            }

            $data = $crm->followUpDraft($asker, $clientId);

            return [
                'reply' => (string) $data['message'],
                'blocks' => [
                    ['type' => 'text', 'title' => __('Черновик (не отправлен)'), 'content' => (string) $data['draft']],
                    [
                        'type' => 'actions',
                        'items' => [$this->action(__('Открыть карточку клиента'), (string) $data['confirm_url'])],
                    ],
                    $this->crmSourcesBlock($data),
                ],
            ];
        }

        if ($canView && preg_match('/(?:истори[а-я]* клиент|по клиенту|карточк[а-я]* клиент|клиент[а-я]+[^?!]*сдел)/iu', $q)) {
            $clientId = $this->crmClientFromQuestion($asker, $question);
            if ($clientId === null) {
                return [
                    'reply' => __('Не нашёл клиента по названию в вашей компании. Уточните название.'),
                    'blocks' => [],
                ];
            }

            $data = $crm->clientHistory($asker, $clientId);
            $dealRows = array_map(static fn (array $deal): array => [
                $deal['title'],
                $deal['stage'],
                self::crmMoney($deal['amount']),
            ], $data['deals']);
            $activityRows = array_map(static fn (array $activity): array => [
                $activity['kind'],
                $activity['subject'],
                (string) ($activity['due_at'] ?? '—'),
                $activity['completed'] ? __('выполнено') : __('открыто'),
            ], $data['activities']);

            $blocks = [];
            if ($dealRows !== []) {
                $blocks[] = ['type' => 'table', 'title' => __('Сделки клиента'), 'rows' => $dealRows];
            }
            if ($activityRows !== []) {
                $blocks[] = ['type' => 'table', 'title' => __('Активности клиента'), 'rows' => $activityRows];
            }
            $blocks[] = [
                'type' => 'actions',
                'items' => [
                    $this->action(__('Карточка клиента'), (string) $data['url'], 'ti-user'),
                    $this->action(__('Сделки CRM'), (string) route('crm.deals.index', ['q' => $data['client']['name']]), 'ti-filter'),
                ],
            ];
            $blocks[] = $this->crmSourcesBlock($data);

            return [
                'reply' => __(
                    'Клиент :name: открытых сделок — :open, в работе :pending активностей. Ниже факты из CRM.',
                    [
                        'name' => $data['client']['name'],
                        'open' => $data['metrics']['deals_open'],
                        'pending' => $data['metrics']['activities_pending'],
                    ],
                ),
                'blocks' => $blocks,
            ];
        }

        return null;
    }

    /**
     * Bumi: локальные команды над архивом (подписи, шаблоны, черновики, файлы).
     * Ответ детерминированный — LLM и общие подсказки не нужны.
     *
     * @param  array<string, mixed>  $facts
     */
    protected function intentBumi(Employee $asker, string $question, array $facts): ?array
    {
        // Сводный отчёт — отдельный детерминированный intent с таблицей и
        // ссылками на раздел отчётов, его не заменяем файловым экспортом.
        if (preg_match('/(?:сводный|общий|полная|комплексный)\s+(?:отчёт|отчет|сводка)/iu', $question)) {
            return null;
        }

        $result = app(BumiActions::class)->prepare(
            $asker,
            $question,
            $facts,
            fn (string $prompt): ?string => $this->writeText($asker, $prompt),
        );

        return $result === null ? null : $result + ['local_only' => true];
    }

    /** Кто опоздал сегодня: имена + ссылка на журнал (данные из БД, не LLМ). */
    protected function intentLateAttendees(Employee $asker, string $question): ?array
    {
        if (! preg_match('/^кто\s+(?:сегодня\s+)?опозда/iu', trim($question))) {
            return null;
        }

        $records = AttendanceRecord::query()
            ->whereDate('date', today())
            ->where('late_minutes', '>', 0)
            ->whereHas('employee', fn ($q) => $q->where('company_id', $asker->company_id))
            ->with('employee')
            ->orderByDesc('late_minutes')
            ->get();

        $rows = $records->map(static function (AttendanceRecord $record): array {
            $employee = $record->employee;

            return [
                trim(($employee?->last_name ?? '').' '.($employee?->first_name ?? '')),
                (string) (int) $record->late_minutes,
            ];
        })->all();

        $blocks = [['type' => 'table', 'title' => 'Опоздавшие сегодня', 'rows' => $rows]];
        if ($asker->user !== null && $this->permissions->check($asker->user, 'attendance.view')) {
            $blocks[] = ['type' => 'actions', 'items' => [
                $this->action('Открыть посещаемость', route('attendance.index'), 'ti-calendar'),
            ]];
        }

        return [
            'reply' => $rows === []
                ? 'Сегодня опоздавших нет.'
                : sprintf('Сегодня опоздали %d сотрудника. Список и минуты — ниже.', count($rows)),
            'blocks' => $blocks,
            'local_only' => true,
        ];
    }

    /** «Укажи, где находятся документы» — навигация-подсказка с пометкой guide. */
    protected function intentGuide(Employee $asker, string $q): ?array
    {
        if (! preg_match('/(?:укажи|подскажи|где находятся|где найти|где искать)/iu', $q)) {
            return null;
        }
        if (! $this->mentions($q, ['документ', 'задач', 'отпуск', 'посещаем'])) {
            return null;
        }

        $items = [];
        $map = [
            ['документ', 'documents.view', 'documents.index', 'Документы', 'ti-file'],
            ['задач', 'tasks.view', 'tasks.index', 'Задачи', 'ti-checkbox'],
            ['отпуск', 'leaves.view', 'schedules.leaves', 'Отпуска', 'ti-plane'],
            ['посещаем', 'attendance.view', 'attendance.index', 'Посещаемость', 'ti-calendar'],
        ];
        foreach ($map as [$keyword, $permission, $route, $label, $icon]) {
            if (! $this->mentions($q, [$keyword])) {
                continue;
            }
            if ($asker->user === null || ! $this->permissions->check($asker->user, $permission)) {
                continue;
            }
            $items[] = $this->action($label, route($route), $icon);
        }
        if ($items === []) {
            return null;
        }

        return [
            'reply' => 'Нужен раздел системы — откройте его по ссылке ниже.',
            'blocks' => [['type' => 'actions', 'title' => 'Раздел системы', 'guide' => true, 'items' => $items]],
            'local_only' => true,
        ];
    }

    /** Каталог шаблонов Bumi: отдельная команда, не конфликтует с экспортом. */
    protected function intentTemplateCatalog(Employee $asker, string $q): ?array
    {
        if (! preg_match('/(?:покажи|покажите|выведи|открой|каталог)\s+(?:мне\s+)?(?:каталог\s+)?шаблон/iu', $q)) {
            return null;
        }

        return [
            'reply' => 'Каталог шаблонов: выберите вид материала, номер и укажите данные.',
            'blocks' => [['type' => 'templates']],
            'local_only' => true,
        ];
    }

    /** Подтверждение источников для фактологических вопросов по задачам. */
    protected function intentTaskEvidence(Employee $asker, string $q, array $facts): ?array
    {
        if (! preg_match('/^какие\s+задачи\s+просрочен/iu', $q)) {
            return null;
        }

        $stats = is_array($facts['tasks'] ?? null) ? $facts['tasks'] : [];
        $rows = [];
        foreach (['overdue' => 'Просрочено', 'in_progress' => 'В работе', 'completed' => 'Выполнено'] as $status => $label) {
            $rows[] = [$label, (string) (int) ($stats[$status] ?? 0)];
        }

        return [
            'reply' => 'Просроченные задачи по данным системы; источник и цифры — ниже.',
            'blocks' => [
                BumiSources::snapshot($asker, ['tasks'], $facts),
                ['type' => 'table', 'title' => 'Задачи', 'rows' => $rows],
            ],
            'local_only' => true,
        ];
    }

    /**
     * D6 (AI Memory): «запомни X» / «забудь X» / «что помнишь» — управление
     * долговременной памятью ассистента о сотруднике (только явные команды).
     */
    protected function intentMemory(Employee $asker, string $question): ?array
    {
        // regex на оригинальном вопросе (/iu — регистронезависимо): ключи и значения
        // памяти сохраняются с исходным регистром пользователя
        if (preg_match('/(?:^|\s)(?:что\s+(?:ты\s+)?помнишь|вспомни|покажи\s+память|моя\s+память)/ui', $question)) {
            $memories = $this->memory->recall($asker);

            if ($memories->isEmpty()) {
                return [
                    'reply' => 'Я пока ничего о вас не помню. Скажите, например: «Запомни: мой проект — Альфа».',
                    'blocks' => [],
                    'local_only' => true,
                ];
            }

            $rows = $memories->map(static fn ($m): array => [(string) $m->memory_key, (string) $m->memory_value])->all();

            return [
                'reply' => sprintf('Я помню о вас %d записей. Что-то можно забыть командой «забудь …».', $memories->count()),
                'blocks' => [['type' => 'table', 'title' => 'Память ассистента', 'rows' => $rows]],
                'local_only' => true,
            ];
        }

        if (preg_match('/(?:^|\s)(?:забудь|забыть|удали\s+из\s+памяти)\s*:?\s*(.{0,})$/ui', $question, $m)) {
            $key = trim($m[1], " \t.,!?:;\"'«»");

            if (mb_strlen($key) < 2) {
                return [
                    'reply' => 'Что забыть? Напишите: «забудь …» — ключ записи из памяти.',
                    'blocks' => [],
                    'local_only' => true,
                ];
            }

            $removed = $this->memory->forget($asker, $key);

            return [
                'reply' => $removed
                    ? sprintf('Запись «%s» удалена из памяти.', $this->memory->normalizeKey($key))
                    : sprintf('Записи «%s» и так нет в памяти.', $this->memory->normalizeKey($key)),
                'blocks' => [],
                'local_only' => true,
            ];
        }

        if (preg_match('/(?:^|\s)(?:запомни|запомнить|сохрани|сохранить)\s*:?\s*(.{2,})$/ui', $question, $m)) {
            $payload = trim($m[1], " \t.,!?:;\"'«»");

            // «ключ — значение» / «ключ: значение» / «ключ = значение»
            $key = $payload;
            $value = $payload;
            if (preg_match('/^(.{2,64}?)\s*(?:—|–|=|:)\s*(.{1,})$/u', $payload, $p)) {
                $key = trim($p[1]);
                $value = trim($p[2]);
            }

            $memory = $this->memory->remember($asker, $key, $value);

            if ($memory === null) {
                return [
                    'reply' => 'Не удалось запомнить — проверьте формулировку («запомни: ключ — значение»).',
                    'blocks' => [],
                    'local_only' => true,
                ];
            }

            return [
                'reply' => sprintf('Запомнил: %s — %s.', $memory->memory_key, $memory->memory_value),
                'blocks' => [['type' => 'table', 'title' => 'Память обновлена', 'rows' => [
                    [$memory->memory_key, $memory->memory_value],
                ]]],
                'local_only' => true,
            ];
        }

        return null;
    }

    /** «найди X» / «найди: X» / «поиск X» — поиск по сотрудникам, задачам, документам. */
    protected function intentSearch(Employee $asker, string $question, string $q): ?array
    {
        if (! preg_match('/(?:^|\s)(?:найди|найти|поиск|find|search)\s*:?\s*(.{2,})$/ui', $q, $m)) {
            return null;
        }

        $needle = trim($m[1], " \t.,!?:;\"'«»");
        // «найди задачу BM-142» → ищем по номеру BM-142, а не по всей фразе.
        $needle = trim((string) preg_replace(
            '/^(?:задач[уаыи]?|документ\w*|сотрудник\w*|человек\w*|заявк\w*|дело|№|#)\s*/iu',
            '',
            $needle,
        )) ?: $needle;
        $display = trim($question, " \t.,!?:;\"'«»");
        if (mb_strlen($needle) < 2 || $asker->user === null) {
            return null;
        }

        $found = [];
        $counts = ['Сотрудники' => 0, 'Задачи' => 0, 'Документы' => 0];

        if ($this->permissions->check($asker->user, 'employees.view')) {
            $access = $this->analytics->accessibleEmployees($asker->user, 'employees.view');
            $employees = $access['employees']
                ->filter(static fn (Employee $e) => str_contains(
                    mb_strtolower(trim($e->last_name.' '.$e->first_name.' '.(string) $e->middle_name.' '.$e->employee_no)),
                    $needle,
                ))
                ->take(5);
            $counts['Сотрудники'] = $employees->count();
            foreach ($employees as $e) {
                $found[] = $this->action(
                    'Сотрудник: '.trim($e->last_name.' '.$e->first_name),
                    route('employees.show', $e),
                    'ti-user',
                );
            }
        }

        if ($this->permissions->check($asker->user, 'tasks.view')) {
            $access = $this->analytics->accessibleEmployees($asker->user, 'tasks.view');
            $ids = $access['employees']->pluck('id')->all();
            $tasks = Task::query()
                // company-scope = «вся моя компания» (межтенантная изоляция поиска)
                ->where('company_id', $asker->company_id)
                ->where(fn ($w) => $w->where('title', 'like', "%{$needle}%")->orWhere('number', 'like', "%{$needle}%"))
                ->when($access['scope_value'] !== 'company', fn ($w) => $w
                    ->whereHas('assignments', fn ($a) => $a->whereIn('employee_id', $ids)->limit(1)))
                ->orderByDesc('id')
                ->limit(5)
                ->get();
            $counts['Задачи'] = $tasks->count();
            foreach ($tasks as $t) {
                $found[] = $this->action('Задача: '.$t->title, route('tasks.show', $t), 'ti-checkbox');
            }
        }

        if ($this->permissions->check($asker->user, 'documents.view')) {
            $access = $this->analytics->accessibleEmployees($asker->user, 'documents.view');
            $ids = $access['employees']->pluck('id')->all();
            $documents = Document::query()
                ->where('company_id', $asker->company_id)
                ->where(fn ($w) => $w->where('title', 'like', "%{$needle}%")
                    ->orWhere('document_number', 'like', "%{$needle}%")
                    ->orWhere('reg_number', 'like', "%{$needle}%"))
                ->when($access['scope_value'] !== 'company', fn ($w) => $w
                    ->where(fn ($s) => $s->whereIn('author_id', $ids)
                        ->orWhereHas('signatureRequests', fn ($r) => $r->whereIn('signer_id', $ids))))
                ->orderByDesc('id')
                ->limit(5)
                ->get();
            $counts['Документы'] = $documents->count();
            foreach ($documents as $d) {
                $found[] = $this->action('Документ: '.$d->title, route('documents.show', $d), 'ti-file');
            }
        }

        if ($found === []) {
            return [
                'reply' => 'По запросу «'.$needle.'» ничего не нашёл в данных, доступных вам.',
                'blocks' => [],
            ];
        }

        $parts = [];
        foreach ($counts as $label => $n) {
            if ($n > 0) {
                $parts[] = mb_strtolower($label).': '.$n;
            }
        }

        return [
            'reply' => sprintf('Нашёл результаты по запросу «%s» — %s. Открывайте ссылками ниже.', $needle, implode(', ', $parts)),
            'blocks' => [['type' => 'actions', 'title' => 'Найдено ('.$display.')', 'items' => $found]],
        ];
    }

    /** «создай задачу» / «измени задачу» — только навигация, БД не трогаем. */
    protected function intentCreateEdit(Employee $asker, string $q): ?array
    {
        if (! $this->mentions($q, ['задач', 'таск'])) {
            return null;
        }

        if ($this->mentions($q, ['создай', 'создать', 'заведи', 'добавь', 'новую', 'новая'])) {
            if ($asker->user === null || ! $this->permissions->check($asker->user, 'tasks.view')) {
                return ['reply' => 'Для создания задач нужен доступ к задачам.', 'blocks' => []];
            }

            // modal #newTask на /tasks/mine — JS панели откроет его по хешу #new-task
            return [
                'reply' => 'Открою форму создания задачи на странице «Мои задачи». Подтвердите данные и нажмите «Создать задачу» — ИИ не пишет в систему без вашего подтверждения.',
                'blocks' => [['type' => 'actions', 'items' => [
                    $this->action('Перейти к созданию задачи', route('tasks.mine').'#new-task', 'ti-plus'),
                ]]],
            ];
        }

        if ($this->mentions($q, ['измени', 'изменить', 'редакт', 'обнови', 'поправь'])) {
            if ($asker->user === null || ! $this->permissions->check($asker->user, 'tasks.view')) {
                return ['reply' => 'Для изменения задач нужен доступ к задачам.', 'blocks' => []];
            }

            return [
                'reply' => 'Откройте нужную задачу — и я подсказываю поля в чате; изменения вы подтверждаете в самой задаче.',
                'blocks' => [['type' => 'actions', 'items' => [
                    $this->action('Открыть список задач', route('tasks.index'), 'ti-list'),
                ]]],
            ];
        }

        return null;
    }

    /**
     * D6 (Doc Generator): «сформируй справку/приказ/служебную записку» —
     * детерминированный черновик из фактов как блок type=text.
     * Без записи в БД (консистентно с D5): пользователь создаёт документ
     * из шаблонов в существующем UI.
     *
     * @param  array<string, mixed>  $facts
     */
    protected function intentDocGenerator(Employee $asker, string $q, array $facts): ?array
    {
        if (! $this->mentions($q, ['справк', 'приказ', 'служебн', 'записк'])) {
            return null;
        }

        if (! $this->mentions($q, ['сформируй', 'сформировать', 'составь', 'составить', 'сгенерируй', 'выпиши', 'подготовь', 'напиши', 'создай документ'])) {
            return null;
        }

        $title = 'Служебная записка';
        if ($this->mentions($q, ['справк'])) {
            $title = 'Справка';
        } elseif ($this->mentions($q, ['приказ'])) {
            $title = 'Приказ';
        }

        $lines = [];
        $date = now()->format('d.m.Y');

        $lines[] = $title.' о деятельности';
        $lines[] = 'по состоянию на '.$date;
        $lines[] = '';
        $lines[] = 'Сведения (по данным системы):';

        if (is_array($headcount = $facts['headcount'] ?? null)) {
            $lines[] = sprintf('1. Численность: активных %d из %d сотрудников в области доступа.', $headcount['active'], $headcount['total']);
        }
        if (is_array($a = $facts['attendance_today'] ?? null)) {
            $lines[] = sprintf('2. Посещаемость сегодня: на месте %d из %d, опоздали %d, удалённо %d, без отметок %d.', $a['present'], $a['total'], $a['late'], $a['remote'], $a['absent_from_schedule']);
        } elseif (is_array($my = $facts['my_attendance_today'] ?? null)) {
            $lines[] = sprintf('2. Посещаемость сегодня: отметка «%s», приход %s, опоздание %d мин.', $my['status'], $my['clock_in_at'] ?? '—', $my['late_minutes']);
        }
        if (is_array($tasks = $facts['tasks'] ?? $facts['my_tasks'] ?? null) && $tasks !== []) {
            $total = array_sum(array_map('intval', $tasks));
            $lines[] = sprintf('3. Задачи: всего в статусах %d, выполнено %d, просрочено %d.', $total, (int) ($tasks['completed'] ?? 0), (int) ($tasks['overdue'] ?? 0));
        }
        if (is_array($leaves = $facts['leaves'] ?? null)) {
            $lines[] = sprintf('4. Отпуска: ожидает решения %d, согласовано %d.', (int) ($leaves['pending'] ?? 0), (int) ($leaves['approved'] ?? 0));
        }

        $lines[] = '';
        $lines[] = 'Документ подготовлен ИИ-ассистентом как черновик и требует проверки.';

        $blocks = [['type' => 'text', 'title' => 'Черновик: '.$title, 'content' => implode("\n", $lines)]];

        $actions = [];
        if ($asker->user !== null) {
            if ($this->permissions->check($asker->user, 'documents.templates.view')) {
                $actions[] = $this->action('Создать из шаблона', route('documents.templates'), 'ti-file');
            }
            if ($this->permissions->check($asker->user, 'documents.view')) {
                $actions[] = $this->action('Открыть документы', route('documents.index'), 'ti-files');
            }
        }
        if ($actions !== []) {
            $blocks[] = ['type' => 'actions', 'items' => $actions];
        }

        return [
            'reply' => sprintf('Черновик «%s» подготовлен (текст ниже). В систему ничего не записано — откройте шаблоны и подтвердите создание.', $title),
            'blocks' => $blocks,
            'local_only' => true,
        ];
    }

    /** Посещаемость: диаграмма + таблица + ссылки. @param array<string, mixed> $facts */
    protected function intentAttendance(Employee $asker, string $q, array $facts): ?array
    {
        if (! $this->mentions($q, ['посещаем', 'опоздан', 'на месте', 'присутст', 'приход', 'отметк', 'табел', 'прогул', 'удалённ', 'удаленн'])) {
            return null;
        }

        $blocks = [];
        $parts = [];

        if (is_array($a = $facts['attendance_today'] ?? null)) {
            $parts[] = sprintf(
                'Сегодня на месте %d из %d: опоздали %d, удалённо %d, без отметок %d.',
                $a['present'], $a['total'], $a['late'], $a['remote'], $a['absent_from_schedule'],
            );
            $blocks[] = [
                'type' => 'chart',
                'title' => 'Посещаемость сегодня',
                'data' => [
                    ['label' => 'На месте', 'value' => (int) $a['present']],
                    ['label' => 'Опоздали', 'value' => (int) $a['late']],
                    ['label' => 'Удалённо', 'value' => (int) $a['remote']],
                    ['label' => 'Без отметок', 'value' => (int) $a['absent_from_schedule']],
                ],
            ];
            $blocks[] = [
                'type' => 'table',
                'title' => 'Посещаемость сегодня',
                'rows' => [
                    ['На месте', (string) $a['present']],
                    ['Опоздали', (string) $a['late']],
                    ['Удалённо', (string) $a['remote']],
                    ['Без отметок', (string) $a['absent_from_schedule']],
                    ['Всего в области доступа', (string) $a['total']],
                ],
            ];
        } elseif (is_array($my = $facts['my_attendance_today'] ?? null)) {
            $parts[] = sprintf('Ваша отметка сегодня: %s (приход %s, опоздание %d мин).', $my['status'], $my['clock_in_at'] ?? '—', $my['late_minutes']);
            $blocks[] = [
                'type' => 'table',
                'title' => 'Ваша посещаемость сегодня',
                'rows' => [
                    ['Статус', (string) $my['status']],
                    ['Приход', (string) ($my['clock_in_at'] ?? '—')],
                    ['Опоздание, мин', (string) $my['late_minutes']],
                ],
            ];
        } elseif (($facts['scope'] ?? null) !== 'own') {
            $parts[] = 'Сегодня отметок в вашей области доступа нет.';
        } else {
            $parts[] = 'Сегодня у вас нет отметок.';
        }

        $actions = [];
        if ($asker->user !== null) {
            if ($this->permissions->check($asker->user, 'attendance.view')) {
                $actions[] = $this->action('Открыть посещаемость', route('attendance.index'), 'ti-calendar');
            }
            if ($this->permissions->check($asker->user, 'attendance.live.view')) {
                $actions[] = $this->action('Живая посещаемость', route('attendance.live'), 'ti-broadcast');
            }
            if ($this->mentions($q, ['отчёт', 'отчет', 'построй']) && $this->permissions->check($asker->user, 'reports.view')) {
                $actions[] = $this->action('Отчёт по посещаемости', route('reports.attendance'), 'ti-report');
            }
        }
        if ($actions !== []) {
            $blocks[] = ['type' => 'actions', 'items' => $actions];
        }

        return ['reply' => implode(' ', $parts), 'blocks' => $blocks];
    }

    /** Задачи: диаграмма по статусам + сводная таблица + ссылки. @param array<string, mixed> $facts */
    protected function intentTasks(Employee $asker, string $q, array $facts): ?array
    {
        if (! $this->mentions($q, ['задач', 'таск', 'поручен', 'просроч', 'дедлайн'])) {
            return null;
        }

        $stats = $facts['tasks'] ?? $facts['my_tasks'] ?? null;
        if (! is_array($stats)) {
            return ['reply' => 'Задачи в вашем scope недоступны.', 'blocks' => []];
        }

        $normalized = [];
        foreach ($stats as $status => $cnt) {
            $normalized[(string) $status] = (int) $cnt;
        }

        $total = array_sum($normalized);
        $completed = $normalized['completed'] ?? 0;
        $overdue = $normalized['overdue'] ?? 0;

        if ($total === 0) {
            return [
                'reply' => 'Открытых задач в вашем scope нет.',
                'blocks' => [['type' => 'table', 'title' => 'Задачи', 'rows' => [['Всего', '0']]]],
            ];
        }

        $chart = [];
        foreach (self::TASK_LABELS as $status => $label) {
            $chart[] = ['label' => $label, 'value' => $normalized[$status] ?? 0];
        }
        foreach ($normalized as $status => $cnt) {
            if (! array_key_exists($status, self::TASK_LABELS)) {
                $chart[] = ['label' => ucfirst((string) $status), 'value' => $cnt];
            }
        }

        $blocks = [
            ['type' => 'chart', 'title' => 'Задачи по статусам', 'data' => $chart],
            ['type' => 'table', 'title' => 'Сводка по задачам', 'rows' => [
                ['Всего', (string) $total],
                ['В работе', (string) ($normalized['in_progress'] ?? 0)],
                ['На проверке', (string) ($normalized['review'] ?? 0)],
                ['Просрочено', (string) $overdue],
                ['Выполнено', (string) $completed],
            ]],
        ];

        $actions = [];
        if ($asker->user !== null) {
            if ($this->permissions->check($asker->user, 'tasks.view')) {
                $actions[] = $this->action('Открыть задачи', route('tasks.index'), 'ti-checkbox');
                if ($overdue > 0) {
                    $actions[] = $this->action('Только просроченные', route('tasks.overdue'), 'ti-alarm');
                }
            }
            if ($this->mentions($q, ['отчёт', 'отчет', 'построй']) && $this->permissions->check($asker->user, 'reports.view')) {
                $actions[] = $this->action('Отчёт по задачам', route('reports.tasks'), 'ti-report');
            }
        }
        if ($actions !== []) {
            $blocks[] = ['type' => 'actions', 'items' => $actions];
        }

        $reply = sprintf('Задач в области доступа: %d — выполнено %d, просрочено %d.', $total, $completed, $overdue);
        if ($this->mentions($q, ['отчёт', 'отчет', 'построй'])) {
            $reply .= ' Диаграмма и сводка — ниже, полный отчёт доступен по ссылке.';
        }

        return ['reply' => $reply, 'blocks' => $blocks];
    }

    /** Численность: общий итог + диаграмма по отделам. @param array<string, mixed> $facts */
    protected function intentHeadcount(Employee $asker, string $q, array $facts): ?array
    {
        if (! $this->mentions($q, ['числен', 'сотрудник', 'штат', 'людей', 'человек', 'работников', 'персонал', 'кадр'])) {
            return null;
        }

        $headcount = $facts['headcount'] ?? null;
        if (! is_array($headcount)) {
            return [
                'reply' => 'Общая численность недоступна в вашем scope — доступны только личные данные.',
                'blocks' => [],
            ];
        }

        $blocks = [];
        $reply = sprintf('Численность: активных %d из %d в области доступа.', $headcount['active'], $headcount['total']);

        if ($asker->user !== null && $this->permissions->check($asker->user, 'analytics.view')) {
            $access = $this->analytics->accessibleEmployees($asker->user, 'analytics.view');
            $rows = $this->analytics->hrByDepartment($access['employees']);

            if ($rows !== []) {
                $chart = [];
                $table = [];
                foreach (array_slice($rows, 0, 12) as $row) {
                    $chart[] = ['label' => (string) $row['name'], 'value' => (int) $row['headcount']];
                    $table[] = [(string) $row['name'], (string) $row['headcount']];
                }
                $table[] = ['Итого', (string) $headcount['total']];
                $blocks[] = ['type' => 'chart', 'title' => 'Численность по отделам', 'data' => $chart];
                $blocks[] = ['type' => 'table', 'title' => 'Кадровый срез', 'rows' => $table];
                $reply .= ' Разбивка по подразделениям — ниже.';
            }
        }

        $actions = [];
        if ($asker->user !== null) {
            if ($this->permissions->check($asker->user, 'employees.view')) {
                $actions[] = $this->action('Открыть сотрудников', route('employees.index'), 'ti-users');
            }
            if ($this->permissions->check($asker->user, 'analytics.view')) {
                $actions[] = $this->action('Аналитика', route('analytics.index'), 'ti-chart-dots');
            }
        }
        if ($actions !== []) {
            $blocks[] = ['type' => 'actions', 'items' => $actions];
        }

        return ['reply' => $reply, 'blocks' => $blocks];
    }

    /** Заявки на отпуск: таблица статусов + ссылка. @param array<string, mixed> $facts */
    protected function intentLeaves(Employee $asker, string $q, array $facts): ?array
    {
        if (! $this->mentions($q, ['отпуск', 'отпускн', 'vacation'])) {
            return null;
        }

        $leaves = $facts['leaves'] ?? [];

        $rows = [
            ['Ожидает решения', (string) ($leaves['pending'] ?? 0)],
            ['Согласовано', (string) ($leaves['approved'] ?? 0)],
            ['Отклонено', (string) ($leaves['rejected'] ?? 0)],
        ];
        $total = (int) ($leaves['pending'] ?? 0) + (int) ($leaves['approved'] ?? 0) + (int) ($leaves['rejected'] ?? 0);

        $blocks = [['type' => 'table', 'title' => 'Заявки на отпуск', 'rows' => $rows]];

        $actions = [];
        if ($asker->user !== null && $this->permissions->check($asker->user, 'leaves.view')) {
            $actions[] = $this->action('Открыть отпуска', route('schedules.leaves'), 'ti-plane');
        }
        if ($actions !== []) {
            $blocks[] = ['type' => 'actions', 'items' => $actions];
        }

        $reply = $total === 0
            ? 'Заявок на отпуск в вашем scope нет.'
            : sprintf('Заявки на отпуск: ожидает %d, согласовано %d, отклонено %d.', $leaves['pending'] ?? 0, $leaves['approved'] ?? 0, $leaves['rejected'] ?? 0);

        return ['reply' => $reply, 'blocks' => $blocks];
    }

    /**
     * D6 (AI Insights): «на что обратить / что не так / инсайты / сводка дня» —
     * детерминированные наблюдения по фактам с учётом scope.
     *
     * @param  array<string, mixed>  $facts
     */
    protected function intentInsights(Employee $asker, string $q, array $facts): ?array
    {
        if (! $this->mentions($q, ['инсайт', 'на что обратить', 'что не так', 'что пошло', 'аномал', 'сводк дня', 'сводку дня', 'обратить внимани', 'порекомендуй'])) {
            return null;
        }

        $insights = [];
        $actions = [];
        $own = ($facts['scope'] ?? null) === 'own';

        $tasks = $facts['tasks'] ?? $facts['my_tasks'] ?? null;
        if (is_array($tasks)) {
            $overdue = (int) ($tasks['overdue'] ?? 0);
            $review = (int) ($tasks['review'] ?? 0);
            if ($overdue > 0) {
                $insights[] = sprintf('Просрочено задач: %d — стоит пересмотреть дедлайны.', $overdue);
            }
            if ($review > 0) {
                $insights[] = sprintf('Задач ждут проверки: %d — закройте цикл ревью.', $review);
            }
            if (! $own && $asker->user !== null && $overdue > 0 && $this->permissions->check($asker->user, 'tasks.view')) {
                $actions[] = $this->action('Просроченные задачи', route('tasks.overdue'), 'ti-alarm');
            }
        }

        if (is_array($a = $facts['attendance_today'] ?? null)) {
            if ((int) $a['late'] > 0) {
                $insights[] = sprintf('Сегодня опоздали: %d — обратите внимание на дисциплину.', $a['late']);
            }
            if ((int) $a['absent_from_schedule'] > 0) {
                $insights[] = sprintf('Без отметок прихода: %d из %d по графику.', $a['absent_from_schedule'], $a['total']);
            }
            if ((int) $a['late'] > 0 && $asker->user !== null && $this->permissions->check($asker->user, 'attendance.view')) {
                $actions[] = $this->action('Посещаемость', route('attendance.index'), 'ti-calendar');
            }
        } elseif (($facts['my_attendance_today'] ?? null) === 'нет отметки' && $asker->user !== null && $this->permissions->check($asker->user, 'attendance.view')) {
            $insights[] = 'У вас нет отметки прихода за сегодня.';
            $actions[] = $this->action('Отметить посещаемость', route('attendance.index'), 'ti-calendar');
        }

        if (is_array($leaves = $facts['leaves'] ?? null) && (int) ($leaves['pending'] ?? 0) > 0) {
            $insights[] = sprintf('Заявок на отпуск ждут решения: %d — согласуйте заранее.', $leaves['pending']);
            if ($asker->user !== null && $this->permissions->check($asker->user, 'leaves.view')) {
                $actions[] = $this->action('Заявки на отпуск', route('schedules.leaves'), 'ti-plane');
            }
        }

        if ($insights === []) {
            return [
                'reply' => 'Критичных отклонений не вижу: задачи в работе, посещаемость в норме, срочных заявок нет.',
                'blocks' => [],
                'local_only' => true,
            ];
        }

        $numbered = [];
        foreach ($insights as $index => $insight) {
            $numbered[] = ($index + 1).'. '.$insight;
        }

        $blocks = [[
            'type' => 'text',
            'title' => 'На что обратить внимание',
            'content' => implode("\n", $numbered),
        ]];

        if ($actions !== []) {
            $blocks[] = ['type' => 'actions', 'title' => 'Быстрые действия', 'items' => $actions];
        }

        return [
            'reply' => 'Вижу '.count($insights).' '.(count($insights) === 1 ? 'место' : 'места').' для внимания: '.implode(' ', $insights),
            'blocks' => $blocks,
            'local_only' => true,
        ];
    }

    /**
     * D6 (AI Reports): «построй сводный отчёт» — сводный блок по ключевым
     * метрикам (chart + table) со ссылками на раздел отчётов.
     *
     * @param  array<string, mixed>  $facts
     */
    protected function intentSummaryReport(Employee $asker, string $q, array $facts): ?array
    {
        if (! $this->mentions($q, ['сводный отчёт', 'сводный отчет', 'общий отчёт', 'общий отчет', 'сводка по компании', 'полная сводка', 'комплексный отчёт'])) {
            return null;
        }

        $headcount = $facts['headcount'] ?? null;
        $a = $facts['attendance_today'] ?? null;

        if (! is_array($headcount) || ! is_array($a)) {
            return [
                'reply' => 'Сводный отчёт по компании недоступен в вашем scope — доступны только личные данные. Обратитесь к руководителю или используйте личные отчёты.',
                'blocks' => [],
            ];
        }

        $tasks = is_array($facts['tasks'] ?? null) ? $facts['tasks'] : [];
        $leaves = is_array($facts['leaves'] ?? null) ? $facts['leaves'] : [];
        $tasksTotal = array_sum(array_map('intval', $tasks));

        $chart = [
            ['label' => 'Активные сотрудники', 'value' => (int) $headcount['active']],
            ['label' => 'На месте сегодня', 'value' => (int) $a['present']],
            ['label' => 'Опоздали сегодня', 'value' => (int) $a['late']],
            ['label' => 'Задач в работе', 'value' => (int) ($tasks['in_progress'] ?? 0)],
            ['label' => 'Просрочено задач', 'value' => (int) ($tasks['overdue'] ?? 0)],
            ['label' => 'Отпуска ждут решения', 'value' => (int) ($leaves['pending'] ?? 0)],
        ];

        $blocks = [
            ['type' => 'chart', 'title' => 'Сводный отчёт: ключевые показатели', 'data' => $chart],
            ['type' => 'table', 'title' => 'Сводный отчёт', 'rows' => [
                ['Численность (активных / всего)', $headcount['active'].' / '.$headcount['total']],
                ['Посещаемость сегодня', $a['present'].' из '.$a['total']],
                ['Опоздали сегодня', (string) $a['late']],
                ['Без отметок', (string) $a['absent_from_schedule']],
                ['Задачи (всего / в работе)', $tasksTotal.' / '.(int) ($tasks['in_progress'] ?? 0)],
                ['Просрочено задач', (string) ($tasks['overdue'] ?? 0)],
                ['Заявки на отпуск (ждут / согласовано)', (int) ($leaves['pending'] ?? 0).' / '.(int) ($leaves['approved'] ?? 0)],
            ]],
        ];

        $actions = [];
        if ($asker->user !== null) {
            if ($this->permissions->check($asker->user, 'reports.view')) {
                $actions[] = $this->action('Все отчёты', route('reports.index'), 'ti-report');
                $actions[] = $this->action('Отчёт по кадрам', route('reports.hr'), 'ti-users');
            }
            if ($this->permissions->check($asker->user, 'analytics.view')) {
                $actions[] = $this->action('Аналитика', route('analytics.index'), 'ti-chart-dots');
            }
        }
        if ($actions !== []) {
            $blocks[] = ['type' => 'actions', 'items' => $actions];
        }

        $reply = sprintf(
            'Сводка по компании: активных %d из %d, сегодня на месте %d (опоздали %d), задач в работе %d, просрочено %d, отпусков ждут %d.',
            $headcount['active'], $headcount['total'], $a['present'], $a['late'],
            (int) ($tasks['in_progress'] ?? 0), (int) ($tasks['overdue'] ?? 0), (int) ($leaves['pending'] ?? 0),
        );

        return ['reply' => $reply, 'blocks' => $blocks];
    }

    /** «открой/перейди к X» — чистая навигация по словарю. */
    protected function intentNavigate(Employee $asker, string $q): ?array
    {
        if ($asker->user === null) {
            return null;
        }

        if (! $this->mentions($q, ['открой', 'открыть', 'перейди', 'перейти', 'покажи', 'зайди', 'переходи'])) {
            return null;
        }

        $map = [
            ['kw' => ['посещаем', 'табел'], 'perm' => 'attendance.view', 'route' => 'attendance.index', 'label' => 'Посещаемость', 'icon' => 'ti-calendar'],
            ['kw' => ['мои задачи'], 'perm' => 'tasks.view', 'route' => 'tasks.mine', 'label' => 'Мои задачи', 'icon' => 'ti-list-check'],
            ['kw' => ['задач', 'таск'], 'perm' => 'tasks.view', 'route' => 'tasks.index', 'label' => 'Задачи', 'icon' => 'ti-checkbox'],
            ['kw' => ['отпуск'], 'perm' => 'leaves.view', 'route' => 'schedules.leaves', 'label' => 'Отпуска', 'icon' => 'ti-plane'],
            ['kw' => ['сотрудник', 'штат', 'кадр'], 'perm' => 'employees.view', 'route' => 'employees.index', 'label' => 'Сотрудники', 'icon' => 'ti-users'],
            ['kw' => ['документ'], 'perm' => 'documents.view', 'route' => 'documents.index', 'label' => 'Документы', 'icon' => 'ti-file'],
            ['kw' => ['аналит'], 'perm' => 'analytics.view', 'route' => 'analytics.index', 'label' => 'Аналитика', 'icon' => 'ti-chart-dots'],
            ['kw' => ['отчёт', 'отчет'], 'perm' => 'reports.view', 'route' => 'reports.index', 'label' => 'Отчёты', 'icon' => 'ti-report'],
            ['kw' => ['график', 'расписан'], 'perm' => 'schedules.view', 'route' => 'schedules.index', 'label' => 'Графики работы', 'icon' => 'ti-calendar-event'],
            ['kw' => ['дашборд', 'главн', 'домой'], 'perm' => null, 'route' => 'dashboard', 'label' => 'Главная', 'icon' => 'ti-home'],
        ];

        foreach ($map as $entry) {
            if (! $this->mentions($q, $entry['kw'])) {
                continue;
            }
            if ($entry['perm'] !== null && ! $this->permissions->check($asker->user, $entry['perm'])) {
                continue;
            }

            return [
                'reply' => 'Перехожу в раздел «'.$entry['label'].'».',
                'blocks' => [['type' => 'actions', 'items' => [
                    $this->action('Открыть: '.$entry['label'], route($entry['route']), $entry['icon']),
                ]]],
            ];
        }

        return null;
    }

    /* -------------------- подсказки -------------------- */

    /** Чипы-подсказки для неизвестного вопроса (только разделы, куда есть доступ). */
    protected function hintActions(Employee $asker): array
    {
        if ($asker->user === null) {
            return [];
        }

        $items = [];
        if ($this->permissions->check($asker->user, 'attendance.view')) {
            $items[] = $this->action('Посещаемость', route('attendance.index'), 'ti-calendar');
        }
        if ($this->permissions->check($asker->user, 'tasks.view')) {
            $items[] = $this->action('Задачи', route('tasks.index'), 'ti-checkbox');
        }
        if ($this->permissions->check($asker->user, 'analytics.view')) {
            $items[] = $this->action('Аналитика', route('analytics.index'), 'ti-chart-dots');
        }
        if ($this->permissions->check($asker->user, 'reports.view')) {
            $items[] = $this->action('Отчёты', route('reports.index'), 'ti-report');
        }

        if ($items === []) {
            return [];
        }

        return [['type' => 'actions', 'title' => 'Попробуйте', 'items' => $items]];
    }

    /** Текст для черновиков Bumi: только если LLM настроен, иначе null. */
    protected function writeText(Employee $asker, string $prompt): ?string
    {
        if (! $this->llmEnabled()) {
            return null;
        }

        $credentials = $this->providers->credentials();
        $baseUrl = $credentials['base_url'];
        $apiKey = $credentials['api_key'];
        $model = $credentials['model'];

        $message = $this->postWithTools([
            ['role' => 'system', 'content' => 'Ты Bumi. Верни только готовый текст без пояснений и разметки.'],
            ['role' => 'user', 'content' => $prompt],
        ], $baseUrl, $apiKey, $model, $this->syncTimeout($credentials['timeout']), $asker, $this->contextBuilder->build($asker, 'ai.panel'), $credentials);

        $content = $message['content'] ?? null;

        return is_string($content) && trim($content) !== '' ? trim($content) : null;
    }

    /* -------------------- LLM с блоками -------------------- */

    /**
     * Ответ LLM + опциональные блоки в fenced-json после текста.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     * @param  array<int, array{document_id: int, title: string, number: string, score: float, content: string}>  $rag
     *
     * @param-out string|null $answerText
     * @param-out array<int, array<string, mixed>>|null $blocks
     * @param-out array<int, array{type: string, label: string, url?: string}> $sourceItems
     */
    protected function llmAnswerPanel(array $facts, string $question, array $history = [], ?string &$answerText = null, ?array &$blocks = null, bool $background = false, array $rag = [], ?Employee $asker = null, ?array &$sourceItems = null, ?AiExecutionContext $executionContext = null): bool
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
            .'Учитывай предыдущие реплики диалога: уточнения и местоимения относи к уже заданным вопросам. '
            .'Отвечай на русском, коротко. В конце ответа МОЖНО добавить ровно один fenced-блок ```json '
            .'с объектом {"blocks":[{"type":"chart","title":"...","data":[{"label":"...","value":0}]},'
            .'{"type":"table","title":"...","rows":[["...","..."]]},'
            .'{"type":"actions","items":[{"label":"...","url":"/path","icon":"ti-..."}]},'
            .'{"type":"text","title":"...","content":"..."}]} — '
            .'только если данные блоков полностью берутся из фактов. URL — относительные (начинаются с /). '
            .'Больше ничего после json-блока не пиши.'
            .UntrustedContext::RULE
            .$this->injectionWarning($question, $rag, $history)
            .$this->ragSystemMessage($rag)
            .$this->memoryContext($asker);

        // Роль и сценарий страницы приходят сервером (BumiRoleService), а не
        // из клиентского флага. Сценарий — данные, поэтому обёрнут отдельно.
        $bumiRole = app(BumiRoleService::class)->current();
        $system .= "\n".$bumiRole->instructions()
            .($bumiRole->pageData() !== ''
                ? "\n".UntrustedContext::wrap('bumi_page', $bumiRole->pageData())
                : '');

        $executionContext ??= $asker !== null
            ? $this->contextBuilder->build($asker, $background ? 'ai.panel.retry' : 'ai.panel')
            : null;
        $message = $this->postWithTools([
            ['role' => 'system', 'content' => $system],
            ['role' => 'system', 'content' => 'Факты: '.UntrustedContext::wrap('facts', (string) json_encode($facts, JSON_UNESCAPED_UNICODE))],
            ...array_slice($history, -12),
            ['role' => 'user', 'content' => $question],
        ], $baseUrl, $apiKey, $model, $timeout, $asker, $executionContext, $credentials);

        $content = $message['content'] ?? null;
        if (! is_string($content) || trim($content) === '') {
            return false;
        }

        $content = app(LlmOutputValidator::class)->validate($content)['text'];
        if ($content === '') {
            return false;
        }

        $blocks = null;
        $operation = null;
        if (preg_match('/```json\s*(.+?)\s*```/su', $content, $m)) {
            $decoded = json_decode($m[1], true);
            if (is_array($decoded)) {
                if (is_array($decoded['operation'] ?? null)) {
                    $operation = $decoded['operation'];
                }
                if (is_array($decoded['blocks'] ?? null)) {
                    $blocks = $this->sanitizeBlocks($decoded['blocks']);
                }
            }
            $content = trim(preg_replace('/```json\s*.+?\s*```/su', '', $content) ?? $content);
        }
        if ($operation === null && is_array($message['operation'] ?? null)) {
            $operation = $message['operation'];
        }

        // Свободная формулировка → модель предлагает операцию → тот же локальный
        // разбор команд Bumi (никаких записей в БД без подтверждения формы).
        if ($operation !== null && $asker !== null) {
            $prepared = app(BumiActions::class)->fromOperation(
                $asker,
                $operation,
                $question,
                $facts,
                fn (string $prompt): ?string => $this->writeText($asker, $prompt),
            );
            if (is_array($prepared) && ($prepared['blocks'] ?? []) !== []) {
                $blocks = $prepared['blocks'];
                $answerText = (string) ($prepared['reply'] ?? 'Готово.');
                $ragSources = [];
                $answerText = AiGrounding::applyRagCitations($rag, $answerText, $ragSources);
                $sourceItems = AiGrounding::merge(
                    AiGrounding::normalize(is_array($message['source_items'] ?? null) ? $message['source_items'] : []),
                    $ragSources,
                );

                return $sourceItems !== [];
            }
        }

        if (trim($content) === '' && $blocks === null) {
            return false;
        }

        $answerText = trim($content) !== '' ? trim($content) : 'Готово — данные ниже.';
        $ragSources = [];
        $answerText = AiGrounding::applyRagCitations($rag, $answerText, $ragSources);
        $sourceItems = AiGrounding::merge(
            AiGrounding::normalize(is_array($message['source_items'] ?? null) ? $message['source_items'] : []),
            $ragSources,
        );

        return $sourceItems !== [];
    }

    /**
     * D3: фоновый повтор панели — LLM-ответ с разбором fenced-json блоки.
     * Локальные блоки приоритетнее (как в build()), поэтому в query_used
     * добавляются только когда сохранённых блоков нет.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array<string, mixed>|null
     */
    protected function retryLlmUpdate(AiConversation $conversation, array $facts, array $history): ?array
    {
        $answer = null;
        $blocks = null;
        $employee = Employee::find($conversation->employee_id);
        $rag = $employee !== null
            ? $this->ragContext($employee, (string) $conversation->question)
            : [];

        $sourceItems = [];
        if (! $this->llmAnswerPanel($facts, (string) $conversation->question, $history, $answer, $blocks, true, $rag, $employee, $sourceItems)) {
            return null; // AI-05: без источников повтор не повышает grounded
        }

        $stored = is_array($conversation->query_used) ? $conversation->query_used : [];
        if ($blocks !== null && is_array($stored['facts'] ?? null) && ($stored['blocks'] ?? []) === []) {
            $stored['blocks'] = $blocks;
        }

        if ($sourceItems !== []) {
            $stored['source_items'] = $sourceItems;
            $storedBlocks = is_array($stored['blocks'] ?? null) ? $stored['blocks'] : [];
            $hasSources = false;
            foreach ($storedBlocks as $storedBlock) {
                if (is_array($storedBlock) && ($storedBlock['type'] ?? null) === 'sources') {
                    $hasSources = true;
                    break;
                }
            }
            if (! $hasSources) {
                $storedBlocks[] = [
                    'type' => 'sources',
                    'context' => __('Источники ответа, подтверждённые данными'),
                    'items' => $sourceItems,
                ];
            }
            $stored['blocks'] = $storedBlocks;
        }

        return ['answer' => $answer, 'grounded' => true, 'query_used' => $stored];
    }

    /** Строгая санитизация блоков от LLM (типы, размеры, длины, URL). */
    protected function sanitizeBlocks(array $raw): array
    {
        $out = [];

        foreach ($raw as $block) {
            if (count($out) >= 6) {
                break;
            }
            if (! is_array($block) || ! isset($block['type']) || ! is_string($block['type'])) {
                continue;
            }

            $title = isset($block['title']) && is_string($block['title'])
                ? mb_substr($block['title'], 0, 80)
                : null;

            if ($block['type'] === 'chart') {
                $data = [];
                if (is_array($block['data'] ?? null)) {
                    foreach (array_slice($block['data'], 0, 20) as $row) {
                        if (is_array($row) && isset($row['label'], $row['value']) && is_scalar($row['value'])) {
                            $value = (float) $row['value'];
                            if ($value >= 0 && is_finite($value)) {
                                $data[] = [
                                    'label' => mb_substr((string) $row['label'], 0, 60),
                                    'value' => $value,
                                ];
                            }
                        }
                    }
                }
                if ($data !== []) {
                    $chart = ['type' => 'chart', 'data' => $data];
                    if ($title !== null) {
                        $chart['title'] = $title;
                    }
                    $out[] = $chart;
                }
            } elseif ($block['type'] === 'table') {
                $rows = [];
                if (is_array($block['rows'] ?? null)) {
                    foreach (array_slice($block['rows'], 0, 20) as $row) {
                        if (is_array($row)) {
                            $cells = [];
                            foreach (array_slice($row, 0, 3) as $cell) {
                                $cells[] = mb_substr(is_scalar($cell) ? (string) $cell : '', 0, 80);
                            }
                            if ($cells !== []) {
                                $rows[] = $cells;
                            }
                        }
                    }
                }
                if ($rows !== []) {
                    $out[] = ['type' => 'table', 'title' => $title, 'rows' => $rows];
                }
            } elseif ($block['type'] === 'actions') {
                $items = [];
                if (is_array($block['items'] ?? null)) {
                    foreach (array_slice($block['items'], 0, 8) as $item) {
                        if (! is_array($item) || ! isset($item['label'], $item['url']) || ! is_string($item['url'])) {
                            continue;
                        }
                        $url = $item['url'];
                        if (! str_starts_with($url, '/') || str_starts_with($url, '//') || preg_match('/[\s<>"\']/', $url)) {
                            continue;
                        }
                        $icon = isset($item['icon']) && is_string($item['icon']) && preg_match('/^[a-z0-9-]+$/', $item['icon'])
                            ? $item['icon']
                            : 'ti-arrow-right';
                        $items[] = [
                            'label' => mb_substr((string) $item['label'], 0, 60),
                            'url' => mb_substr($url, 0, 200),
                            'icon' => $icon,
                        ];
                    }
                }
                if ($items !== []) {
                    $out[] = ['type' => 'actions', 'title' => $title, 'items' => $items];
                }
            } elseif ($block['type'] === 'text') {
                // D6: текстовый блок (черновики документов) — plain text без разметки
                $content = isset($block['content']) && is_string($block['content'])
                    ? trim(preg_replace('/<[^>]*>/u', '', $block['content']) ?? $block['content'])
                    : '';
                if ($content !== '') {
                    $text = ['type' => 'text', 'content' => mb_substr($content, 0, 4000)];
                    if ($title !== null) {
                        $text['title'] = $title;
                    }
                    $out[] = $text;
                }
            }
        }

        return $out;
    }

    /* -------------------- помощники -------------------- */

    private static function crmMoney(float|int $amount): string
    {
        return number_format((float) $amount, 2, ',', ' ');
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function crmSourcesBlock(array $data): array
    {
        $items = [];
        foreach (is_array($data['sources'] ?? null) ? $data['sources'] : [] as $source) {
            if (! is_array($source) || ! isset($source['label'], $source['url'])) {
                continue;
            }
            $items[] = [
                'label' => (string) $source['label'],
                'url' => $this->relativeUrl((string) $source['url']),
            ];
        }

        return [
            'type' => 'sources',
            'context' => __('Источники ответа, подтверждённые данными CRM'),
            'items' => $items,
        ];
    }

    /** Клиент ищется только по названию из компании вызывающего. */
    private function crmClientFromQuestion(Employee $asker, string $question): ?int
    {
        $clients = CrmClient::query()
            ->where('company_id', $asker->company_id)
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'name']);

        foreach ($clients as $client) {
            if (mb_stripos($question, (string) $client->name) !== false) {
                return (int) $client->id;
            }
        }

        return $clients->count() === 1 ? (int) $clients->first()?->id : null;
    }

    /**
     * Кнопка-ссылка для блоков панели.
     *
     * URL нормализуется к относительному пути: рендер панели (ai-panel.js)
     * показывает только локальные ссылки (первый символ «/»), а route()
     * возвращает абсолютный URL с хостом.
     *
     * @return array{label: string, url: string, icon: string}
     */
    protected function action(string $label, string $url, string $icon = 'ti-arrow-right'): array
    {
        return ['label' => $label, 'url' => $this->relativeUrl($url), 'icon' => $icon];
    }

    /** Абсолютный URL → путь с query/fragment; относительный — без изменений. */
    protected function relativeUrl(string $url): string
    {
        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            return $url;
        }

        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['path'])) {
            return '/';
        }

        $path = $parts['path'];
        if (isset($parts['query'])) {
            $path .= '?'.$parts['query'];
        }
        if (isset($parts['fragment'])) {
            $path .= '#'.$parts['fragment'];
        }

        return $path;
    }
}
