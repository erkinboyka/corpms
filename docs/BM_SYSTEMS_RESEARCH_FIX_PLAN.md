# BM Systems / Bumi — план исправлений по research от 27.11.2026

План создан по результатам глубокого сравнения BM Systems с Bitrix24 CoPilot, Odoo 19 AI, ERPNext и по сверке с текущим кодом CorpMS.

## Правила работ

- Ничего не удалять и не переписывать «общим redesign» без отдельного согласия.
- Legacy Blade/Tabler, точечные правки.
- Видимое имя персонажа — **`Bumi`**; внутренние IDENTIFIERS (`Bumi*`, `bumi.*`) не менять.
- Бизнес-логика — вне контроллеров; каждая мутация проверяет права, меняет БД, пишет audit/notification и обновляет dashboard где применимо.
- Tenant isolation обязателен для таблиц, кэшей, очередей, истории AI и логов.
- `velora-main.zip` не коммитить.
- Stash `pre-lms-audit-unrelated` не трогать.
- Коммит/push — только по отдельному запросу.
- Закрытие пункта = изменение + тест + запуск целевых проверок. «Написано» не значит «закрыто».

## Текущее состояние перед началом

- HEAD: `54d8e70`.
- Рабочее дерево уже имеет незакоммиченные правки по Bumi/briefing/dashboard; они сохраняются.
- Stash `stash@{0}: On main: pre-lms-audit-unrelated` не используется.

---

## P0 — безопасность, право, изоляция

| ID | Шаг | Что исправить | Критерий закрытия | Статус |
|---|---|---|---|---|
| P0-1 | AI history tenant + audit redaction | Добавить `company_id` в `ai_conversations`, backfill, фильтр tenant в истории; маскировать чувствительные аргументы инструментов в Audit Log | Миграция применяется; история AI не читается вне tenant; audit не содержит raw PII; feature-тесты зелёные | Закрыто: миграция, модель, сервис, redactor, тесты; 789/789 |
| P0-2 | Prompt-injection defense | Input-screening для user/RAG/history/tool output, output-validator, проверка скрытого текста при RAG-индесте | Smoke-тесты OWASP на ru/en зелёные; benign-запросы не ломаются; скрытый текст удаляется | Закрыто: scanner/validator, RAG-санитизация, tool-output wrap; 794/794 |
| P0-3 | HITL для side-effect инструментов | Единое подтверждение точного действия/аргументов перед `add_widget/update_widget/set_filter`; perm + tenant перепроверка при confirm | Нет мутации без подтверждения; повтор confirmation идемпотентен; audit содержит решение | Закрыто: fingerprint + двухфазный approve; 797/797 |
| P0-4 | Биометрия и согласие | Consolidated consent record, блокировка enroll без согласия, альтернативный способ отметки, печать agreement для ПЭП | Есть согласие с версией политики и отзывом; enroll без согласия отклонён; тесты | Закрыто: consent-сервис, enroll-gate, отзыв деактивирует профиль, печатная форма; 804/804 |
| P0-5 | Webhook replay/токены | Timestamp + nonce в подписи webhook, replay window, ротация `public_token`, visitor-ключ не в query | Replay отвергается; просроченный timestamp отвергается; ротация ломает старый токен; тесты | Закрыто: envelope-HMAC с окном свежести, replay-guard, visitor в header; 809/809 |
| P0-6 | Видимое имя Bumi | Заменить «Бими» на «Bumi» в видимых строках лендинга и BumiCopy | Поиск «Бими» в `resources/views` и пользовательских строках не даёт видимых вхождений | Закрыто: лендинг, BumiCopy, JS-fallback, локализации; grep чистый; 809/809 |

## P1 — качество AI и продуктовая зрелость

| ID | Шаг | Что добавить | Критерий закрытия | Статус |
|---|---|---|---|---|
| P1-1 | AI eval-контур | Golden set: 2tenant × роли × injection/benign; метрики groundedness/refusal/cost/latency | Прогон в CI; отчёт по провайдерам; tenant-negative тесты | Закрыто: 8 кейсов, fixture/provider, команда + composer script, отчёт; 812/812 |
| P1-2 | Объяснение Bumi Briefing | Delta-причины метрик, top contributor, confidence, deep-link, действие через approval | Briefing показывает «что изменилось и почему»; тесты прав | Закрыто: delta по тренду, top contributor, confidence, deep-link без мутаций; 815/815 |
| P1-3 | Notification preferences | Per-user/channel routing, digest, quiet hours, mute по типу | Нет спама; настройки сохраняются; доставка тестируется | Закрыто: пользовательские настройки, дайджест/тихие часы, mute, дедуп и rate-limit, критические типы вне настроек; 823/823 |
| P1-4 | Voice/HTTPS | Production-origin для relay вместо insecure `http://corpms.local` | Микрофон/синтез работают на HTTPS; тест на целевом домене | Закрыто: HTTPS-normalization origin'ов, CSP/Permissions-Policy и JS-guard; 827/827; secure-context проверен в браузере на localhost |

## P2 — рыночные лакуны

| ID | Шаг | Что добавить | Критерий закрытия | Статус |
|---|---|---|---|---|
| P2-1 | PWA/mobile check-in | Manifest, offline queue, geofence/kiosk-modes | Установка на телефон, офлайн отметка с разрешением конфликтов | Закрыто: manifest/icons, IndexedDB-очередь, geofence/kiosk, never-overwrite conflicts; 14/14 + 17/17 regression |
| P2-2 | Публичный API/интеграции | OpenAPI, outbound webhooks, OIDC/SAML/SCIM/LDAP, 1С/payroll connector | Версионированный контракт, idempotency, тесты двух tenant | Закрыто как P2-2a: `/api/v1` + OpenAPI, Bearer-токены, Idempotency-Key, HMAC-webhooks с replay-guard, payroll JSON/CSV; Google OIDC — только code+PKCE/userinfo; generic OIDC/SAML/SCIM/LDAP и нативный 1C COM НЕ реализованы (matrix); 49/49 + suite 886/886 |
| P2-3 | LMS interoperability | SCORM/xAPI/LRS/CAPTIVATE imports, tutorial mastery | Учебные следы переносимы; тест пакета | Закрыто: SCORM/CAPTIVATE import, xAPI journal + LRS, mastery; 17/17 + LmsHttpTest |
| P2-4 | Audit retention/WORM | Неизменяемый архив, tenant-scoped чтение, сроки хранения | Tamper-evident проверка; restore-дрилл | Закрыто: append-only archive, HMAC-цепочки, verify/prune/drill, strict tenant read; 12/12 + ScheduleTest |
| P2-5 | Brand/SEO | Уникальное позиционирование «BM Systems» и отделение от брендов b+m/BM System/bumi.ai | Уникальный домен/слоган/©; индексация; видимый Bumi | Закрыто: brand config, SEO/OG/JSON-LD, sitemap/robots, noindex приватных страниц; 4/4 |

---

## CRM-parity (после P2)

Порядок, согласованный с заказчиком: CRM API → Sales loop → configurable pipeline → sales dashboard → Support/marketing/automation → Bumi CRM copilot.

| Шаг | Что добавить | Статус |
|---|---|---|
| CRM API | Клиенты, контакты, лиды, сделки, активности в `/api/v1` | Готово: CRUD + отдельные endpoints переходов, tenant-scope, abilities, идемпотентность, аудит, in-app уведомления, OpenAPI; 21/21 API-тест |
| Sales loop | `Quote → SalesOrder → Invoice → StockMovement → Payment`, возвраты | Готово: полная цепочка + line items, returned/confirmed/cancelled, веб-формы и `/api/v1`; targeted 5/5 (143 assertions) |
| Configurable pipeline | Свои стадии/переходы, скоринг, назначение, SLA, поля, дубли | Готово: настройки компании (веб + `/api/v1/pipeline`), канбан и сделки используют конфигурацию, legacy `stage` сохранён для BI/AI/Sales; targeted 7/7 (129 assertions), полный suite 904/904 (6510 assertions) |
| Sales dashboard | Ролевые KPI, конверсия, forecast, stale deals, сверка | Готово: `/sales/dashboard` и GET `/api/v1/sales/dashboard`; KPI и конверсия с явными `converted`/`total` (`—` при нулевом знаменателе), forecast по вероятностям настроенных стадий, stale deals и сверка цепочки; CRM-блок только при `crm.view`, sales-данные в scope `sales.view`; targeted 7/7 (62 assertions), полный suite 911/911 (6574 assertions) |
| Support/marketing/automation | Helpdesk, email-рассылки, конструктор правил | Готово как внутренний срез: тикеты со SLA/историей/аудитом/in-app уведомлениями, 18 новых маршрутов `/api/v1` с abilities и идемпотентностью, правила с внутренними действиями, подготовка кампаний без отправки; targeted 11/11 (130 assertions), полный suite 922/922 (6712 assertions). Реальная доставка email/Telegram, webhook-события и правила с задержками/ветвлениями/повторами не реализованы |
| Bumi CRM copilot | Дифференцирующий AI-слой поверх CRM | Готово как безопасный срез: read-only инструменты воронки/застарелых сделок/истории клиента и draft-only фоллоу-ап (`crm.view` / `crm.manage`), TenantGuard для ID, источники и deep-links, серверная роль Bumi на `crm.*` без клиентской подмены; 8/8 targeted (68 assertions), полный suite 930/930 (6784 assertions). Никаких мутаций CRM, отправки писем/сообщений, конверсии лидов и записей активностей |

### Бизнес-решения для Sales loop (28.11.2026)

- Базовая валюта: TJS, таджикский сомони; денежные суммы хранятся с 2 знаками (дирам) без плавающей точности.
- Юрисдикция учёта и payroll: Таджикистан.
- Вертикаль: универсальный сценарий, без отраслевых правил в первой итерации.
- Объём: полная цепочка `Quote → SalesOrder → Invoice → StockMovement → Payment` + возвраты и line items.
- Оговорка: конкретные ставки НДС/налоговые правила ТР и порядок начисления payroll не утверждены; в первой итерации ставка и сумма налога хранятся как данные документа, без автоматического расчёта по неподтверждённым правилам.

### Бизнес-решения для support/marketing/automation (28.11.2026)

- Права: `support.view`/`support.manage`, `automation.manage`, `marketing.view`/`marketing.manage`; все пять требуют company scope и отклоняют own/department override через `PermissionMatrix::requiresCompanyScope()`.
- Helpdesk: статусы `new → open → pending → resolved/closed`, приоритеты с SLA 48/24/8/2 часа, история событий и запуск правил при создании/смене статуса; просрочка SLA помечается почасовой задачей `support.sla-mark-breached`.
- Автоматизации: только внутренние действия `set_priority`, `set_status`, `assign_to`, `notify`, `create_task`; журнал запусков уникален по `event:ticket_id[:status]`.
- Маркетинг: кампании готовят аудиторию и статусы `planned`/`invalid`; `prepare()` фиксирует намерение и не отправляет письма.
- Каналы тикетов: `website`, `telegram`, `whatsapp`, `instagram`, `greenapi` — как данные; реальная доставка через эти каналы не заявлена.

### Бизнес-решения для Bumi CRM copilot (28.11.2026)

- Первый срез только read-only + draft-only: инструменты `crm_pipeline_insights`, `crm_stale_deals`, `crm_client_history` требуют `crm.view`, `crm_follow_up_draft` — `crm.manage`; мутирующих инструментов (`create_customer`, `update_deal`, `move_deal`, конверсия лида, создание активности, отправка письма) нет.
- Застарелая сделка — открытая сделка, не обновлявшаяся более 14 дней (та же дефиниция, что в sales dashboard). Прогноз = сумма открытых сделок × вероятность настроенной стадии без валютной конверсии.
- Роль Bumi выводится сервером из маршрута `crm.*` и сессии страницы; клиентский флаг `role` в `/bumi/ask` не влияет на роль и права.
- Источники ответа показываются через существующий блок `sources` с глубокими ссылками на клиента, сделки и воронку; черновик фоллоу-апа — только текст и deep-link на карточку клиента, без отправки.

### Бизнес-решения для P1 (28.11.2026, утверждены заказчиком)

- `FIN-02`: базовая валюта хранится на компании (`companies.base_currency`), по умолчанию TJS. Единой базы на юрлица/филиалы пока нет — это отдельный срез `CMP-01`. Денежные суммы хранятся с 2 знаками.
- `FIN-02`: курсы получаем из внешнего HTTP-эндпоинта, задаваемого переменными окружения; адреса проходят whitelist хостов, курс кэшируется по дате. При недоступности провайдера или некорректном ответе — `null`/«—», без устаревших и выдуманных курсов.
- `PROC-01`: закупочное обязательство отражается через существующие `fin_invoices` (счёт поставщика) и `fin_transactions` (оплаты); приход идёт через движения склада. Отдельной таблицы обязательств нет, цепочка идемпотентна.
- `REG-01`: юрисдикция — Таджикистан. Расчётные суммы детерминированы; ставки и налоги хранятся как данные документа, без автоматического расчёта по неподтверждённым правилам.
- Порядок доделки оставшихся срезов: P1 → P2 → частично закрытые → P3. Коммит/push — только по отдельной просьбе.

### FIN-02: закрытие (28.11.2026)

- `companies.base_currency` добавляется миграцией, по умолчанию `TJS`; компания редактирует код в существующей карточке, изменение попадает в аудит `company.updated`.
- Курсы: `config/fx.php` + `App\Domains\Finance\Services\ExchangeRateService`; провайдер выключен по умолчанию (`CORPMS_FX_ENABLED`), адрес проверяется `OutboundEndpointGuard` по whitelist, ответ принимается только с точной датой/парой и положительным числовым `rate`.
- Кэш только успешных курсов, ключ включает компанию/дату/пару/адрес; нет просроченных и выдуманных курсов. Ошибка или некорректный ответ → `null`/«—».
- `FinanceService::metrics()` и `budgetsWithActual()` добавляют конвертированные итоги в базу компании; legacy-счета/бюджеты без валюты остаются без конвертации, `usage_percent` не рассчитывается при отсутствии курса.
- Проверки: `ExchangeRateTest` 8/8, `FinanceHttpTest` 12/12 — итого 20/20, 160 assertion; Pint и `git diff --check` зелёные. Реальный внешний провайдер не проверялся (только `Http::fake`).

### PROC-01: закрытие (28.11.2026)

- `PurchaseInvoiceService`: заказ в статусе `draft/ordered` создаёт ровно один счёт поставщика `fin_invoices` (`supplier_id`, `purchase_order_id`, `business_key=purchase_invoice:{order}`); повтор и гонка останавливаются уникальными ключами и аудитом `purchase.invoice_created`.
- Оплата пишет `fin_payments` и расход `fin_transactions` с `source=supplier_invoice_payment`; ключ `purchase_invoice_payment:{invoice}:{reference}` идемпотентен по reference, частичная/полная оплата пересчитывает остаток в целых копейках, превышение и чужие счета/категории отклоняются. Аудит `purchase.invoice_paid`.
- Приёмка на складе использует `business_key=purchase_receive:{order}:{item}` и `source_type=purchase_order`, поэтому повтор движения не удваивает остаток. Отмена заказа не скрывает счёт с оплатами (`purchase.invoice_cancelled`).
- Legacy `purchase_obligations`, `purchase_obligation_payments`, `PurchaseObligationService` и старый источник `purchase_obligation_payment` оставлены в БД/коде для старых данных, но в активной цепочке не применяются; удаление не выполнялось.
- Проверки: `PurchaseObligationHttpTest`, `InventoryHttpTest`, `FinanceHttpTest` — 30/30, 336 assertion; дополнительно sales-регрессия 5/5, 143 assertion; Pint и `git diff --check` зелёные. Внешние банковские/бухгалтерские системы не подключались.

### ONB-01: закрытие (28.11.2026)

- `OnboardingOrchestrator` сохраняет фиксированный порядок шагов `profile → documents → training → tasks → access`; шаг, упавший по причине неверных курсов/ролей, фиксируется в `onboarding_steps.error` и повторяется через `retry()` без повторения предыдущих сайд-эффектов.
- Добавлен явный replay: `onboarding_events` с уникальным `(company_id, event_id)`; `start/run/retry/revoke` принимают `event_id`, сохраняют компактный результат (`flow_id`/`status`) и при повторе возвращают его без новых документов, enrollments, задач, ролей и уведомлений. HTTP-слой принимает `event_id` и разводит префиксы операций.
- In-app уведомления оркестратор отправляет только через `NotificationService::CHANNEL_APP` (`onboarding.started/step_failed/completed/access_revoked`); email/Telegram не используются.
- Отзыв снимает только роли, выданные потоком (`pre_existing=false`), повторный revoke — no-op; все новые записи имеют `company_id` и проверяются `TenantGuard`.
- Ограничение: без явного `event_id` параллельный запуск шагов по-прежнему использует `attempts`-claim и поиск артефакта по заголовку; для внешних событий нужно передавать `event_id`.
- Проверки: `OnboardingFlowTest` 4/4, 40 assertion. Реальные внешние события/Scheduler не подключались.

### REG-01: закрытие (28.11.2026)

- `corpms.payroll`: `jurisdiction=TJ`, `currency=TJS`, `decimal_places=2`, `auto_tax=false`. Налоговые правила ТР не выдумываются.
- Арифметика вынесена в `App\Domains\Payroll\Calculation\PayrollAmounts`: целые центы, явно перечисленные режимы `fixed/hourly/overtime/percent/manual`, 4 золотых примера в `tests/Unit/PayrollAmountsTest.php`.
- Ставка/сумма налога вводятся как данные документа: `payroll_tax_data`, форма на странице ведомости, `POST /payroll/periods/{period}/tax-data` с `payroll.manage@company`, аудит `payroll.tax_data.saved`. Изменение ставки не меняет сохранённую сумму; повторная запись не дублирует строку (`source=manual`).
- Экспорт 1С: JSON `schema_version=1.1`, добавлены `jurisdiction`, `currency`, `tax_data` (только видимые сотрудники); CSV и legacy importer не тронуты.
- Проверки: payroll-срез 28/28 тестов, 186 assertion; Pint и `git diff --check` зелёные. Реальная приёмка налоговых правил ТР остаётся target-verification.

### AI-03: закрытие (29.11.2026)

- `ai_action_plans` / `ai_action_steps` / `ai_action_approvals` — устойчивый черновик, шаги и история решений. `company_id` дублируется во всех таблицах и проверяется через `TenantGuard`; `action_plan_id` и `approval_url` возвращаются панелью (`AiPanelService::build`) для `/ai/message` и `/bumi/ask` без изменения контракта блоков.
- Черновик создаётся только для `task_draft` и только под правом `analytics.ai.use`. Никаких записей в бизнес-объекты на этом этапе: `createFromBlocks()`/`decorateDraft()` пишут только план, шаги и аудит `ai.action.plan_created`.
- Разделённое решение: `submit()` — автор, `approve()`/`reject()` — другой сотрудник с `analytics.ai.use` и правом инструмента. `assertActor()` перепроверяет tenant, AI-доступ и право на каждом решении; TTL (`AI_ACTION_TTL_MINUTES`, default 60) аннулирует просроченные планы.
- Отпечаток `AiActionFingerprint` связывает компанию/план/шаг/аргументы; ключ идемпотентности дополнительно фиксирует согласующего и момент решения. Подмена аргументов после согласования блокируется (`fingerprint_mismatch`). Успешный шаг повторно не исполняется.
- `AiActionExecutor` перед КАЖДЫМ запуском заново проверяет tenant автора и согласующего, их права, решение, отпечаток и ключ, затем под блокировкой строки списывает попытку. Единственное исполняемое действие — `create_task` (`tasks.create`) через `TaskService`; деньги, подписи, доставка, CRM, webhooks входят в `DANGEROUS_TOOLS` и недоступны. Уведомления — только `NotificationService::CHANNEL_APP`.
- Очередь `ExecuteAiActionStep` и команда `corpms:ai-action-recover` идут через тот же идемпотентный executor; повтор из очереди и ручное восстановление не дублируют задачу.
- Веб-слой: `/ai/actions` (список, просмотр, submit/approve/reject/cancel/retry) под `permission:analytics.ai.use` и throttle; Tabler-представления `ai/actions/index` и `ai/actions/show`. Public API и OpenAPI не расширялись.
- 8 золотых кейсов `AiEvalCases.php` и контракты `AiToolRegistry`/BI не изменены.
- Проверки: `AiActionFingerprintTest` 3/3 (13 assertions), `AiActionPlanTest` 4/4 (45 assertions), `AiActionLifecycleTest` 6/6 (65 assertions) — итого 13/13, 123 assertion. Реальные воркеры/очередь и целевой хост не проверялись.

### HR-03: закрытие (29.11.2026)

- `employees.employment_type` и append-only `employee_history`: приём, перевод, смена типа занятости и статуса пишут приказ/причину/автора; явный `event_id` даёт no-op при повторе, конфликтующий payload с тем же ключом возвращает сохранённую запись и не перезаписывает историю. Параллельный запуск без `event_id` остаётся документированным ограничением.
- Переводы и смена типа занятости идут через `EmployeeHistoryService`, а не через свободное обновление карточки; уведомление `employee.history_recorded` — только in-app. Чужие company/employee/role/department/position в историю не попадают.
- Ночные и недельные смены `schedule_shifts` участвуют в расчёте табеля: точечная смена перекрывает шаблон выходного дня, выход после полуночи относится к смене предыдущего дня, в `schedule_snapshot` фиксируются `is_night`/`crosses_midnight`/`end_date`.
- Приёмка терминала по чек-листу фиксируется в `terminal_acceptances` с replay по `event_id`, аудитом и опциональным гейтом `CORPMS_HR_REQUIRE_TERMINAL_ACCEPTANCE` (по умолчанию `false`). Gate проверяется только при получении токена через контейнер; прямые вызовы через `new BiometricService` не ломаются.
- Проверки: `Hr03EmployeeHistoryTest` 5/5 и `Hr03ShiftAndTerminalTest` 5/5 (итого 10/10, 48 assertions); HR/attendance/notification regression 58/58 (300 assertions). Реальный импорт кадровых данных и события без `event_id` не подтверждены.

### PROC-02: закрытие (29.11.2026)

- `purchase_requisitions`/`purchase_requisition_items` и `purchase_quotes`/`purchase_quote_items` хранят company_id в заголовках; дочерние строки доступны только через проверенного родителя. `TenantGuard` проверяет склад, отдел, сотрудника, товар и поставщика; все мутации идут в транзакции с `lockForUpdate()`.
- `PurchaseRequisitionService` permits draft → submitted → approved/rejected/cancelled → converted. Согласование требует ровно одного выбранного предложения и минимум двух участников (или непустого `single_source_reason`); повторное согласование не пишет второй аудит.
- Конвертация создаёт только черновик `PurchaseOrder`: supplier/warehouse берутся из выбранного предложения и заявки, позиции — из предложенных товаров, итог считается в целых копейках. Счёт, платёж, складские движения и отправка поставщику не создаются; повтор возвращает уже созданный заказ.
- Новое право `purchases.approve@company` выдано `super_admin`, `company_director`, `deputy_director`; остальные действия под `purchases.manage`, чтение — под `purchases.view`. Tabler-страницы заявок и долгов добавлены точечно, без общего redesign.
- `SupplierDebtService` читает только открытые `fin_invoices` своей компании; платежи дополнительно фильтруются по `company_id`, поэтому чужая ссылка `invoice_id` не уменьшает остаток. Отдельный активный ledger долгов не создан.
- Проверки: `PurchaseRequisitionHttpTest`, `PurchaseQuoteHttpTest`, `SupplierDebtHttpTest` — 10/10, 103 assertions; broader regression с RBAC/sidebar/PROC/FIN/HR — 180/180, 1138 assertions. Частичная поставка, реальные порталы поставщиков и внешнее согласование не подтверждены.

### FIN-03: закрытие (29.11.2026)

- `fin_bank_statements`/`fin_bank_statement_lines`: приватный CSV (`bank-statements/company{id}/...`), лимит 5 МБ/5000 строк, строгий заголовок, replay по `sha1(company|account|content)`, повторяющиеся строки различаются `row_number`. Файл не отдаётся публичным маршрутом.
- `BankReconciliationService` сопоставляет только несовпавшие строки с уже существующими платежами компании и проводками счета: сначала точный reference/business_key (score 100), затем сумма ±0.005, дата ±3 дня и общий токен описания (score 60). Один кандидат → match, несколько → `ambiguous`, один-к-одному сохраняется через исключение уже сопоставленных платежей; `unmatch` очищает ссылку. Журнал и баланс не меняются.
- `CashFlowForecastService` строит месячные корзины по валютам счетов, остатки и проведённые потоки в копейках; конвертация в базовую валюту компании только по валидному курсу на конец месяца. Missing/invalid/disabled FX даёт `null`, а не старый курс. Legacy-счета без валюты попадают в отдельный `legacy_documents` с `currency=null`, `converted=null`.
- Проверки: `BankStatementReconciliationTest` и `CashFlowForecastTest` — 11/11, 75 assertions; полный suite 1018/1018, 7423 assertions. Реальный банковский API, PDF/OCR, автоматическая запись в Главную книгу, webhooks и external acceptance не реализованы/не подтверждены.

---

## Порядок выполнения

1. P0-1 → P0-2 → P0-3 → P0-4 → P0-5 → P0-6.
2. После каждого шага: targeted tests → полный suite при стабильной точке.
3. Статус в таблице обновляется только после зелёных проверок.
4. Новые файлы/миграции создаются точечно, без переписывания соседних модулей.

## Журнал выполнения

### P0-1 — закрыто 27.11.2026

- `database/migrations/2026_11_27_000001_add_company_id_to_ai_conversations.php` — tenant-ключ, бэкфилл из `employees`, индекс `(company_id, employee_id, id)`. Применена локально.
- `app/Models/AiConversation.php` — `company()` и автозаполнение `company_id` из сотрудника на `creating` (старые пути создания не теряют запись).
- `app/Domains/Ai/Services/AiAssistantService.php` — `ask()` пишет tenant; `historyFor()` фильтрует по tenant; `retryLlm()` отклоняет диалог с чужим `company_id`.
- `app/Support/AuditArgumentRedactor.php` — whitelist полей по схеме инструмента + маскировка email/телефона/секретов/длинных чисел и обрезка текста.
- `app/Domains/Ai/Services/AiToolRegistry.php` — audit `ai.tool.called` / `ai.tool.denied` / `ai.tool.invalid` пишут только очищенные аргументы.
- Тесты: `tests/Feature/Web/AiConversationTenantTest.php`, `tests/Feature/Web/AiAuditRedactionTest.php`.
- Проверки: целевые 37/37, полный suite 789/789 (5406 assertions).

### P0-2 — закрыто 27.11.2026

- `app/Support/PromptInjectionScanner.php` — обнаружение инъекций (ru/en), скрытых Unicode-символов, role-spoof, exfil-ссылок; доверенное предупреждение в system prompt.
- `app/Support/LlmOutputValidator.php` — LLM05: удаление внешних изображений/ссылок, активного HTML, системных маркеров, лимит длины.
- `app/Support/UntrustedContext.php` — нормализация невидимых символов и role-токенов внутри недоверенного блока.
- `app/Domains/Ai/Services/AiAssistantService.php` / `AiPanelService.php` / `BumiAutoReplyService.php` — input warning + output validation; результат инструмента обёрнут как недоверенный блок.
- `app/Domains/Ai/Services/DocumentRagService.php` — скрытый HTML (`display:none`, `visibility:hidden`, `opacity:0`) и невидимые символы удаляются до чанкинга.
- Тесты: `tests/Feature/Web/AiInjectionDefenseTest.php`; обновлён `AiToolCallingTest` под обёртку tool output.
- Проверки: целевые 51/51, полный suite 794/794 (5424 assertions).

### P0-3 — закрыто 27.11.2026

- `app/Domains/Ai/Services/AiToolRegistry.php` — `approval_required` на `add_widget`, `update_widget`, `set_filter`; отпечаток действия (сотрудник + компания + дашборд + инструмент + аргументы) и аудит `ai.tool.approval_required`.
- `app/Domains/DashboardGen/Services/BiToolContext.php` — список подтверждённых отпечатков; `'*'` только для прямых серверных вызовов/тестов.
- `app/Domains/DashboardGen/Services/BiAnalystChat.php` — первый проход LLM получает `needs_confirmation` вместо мутации; аргументы остаются в payload сообщения и не уходят в LLM; подтверждение под блокировкой строки, идемпотентно, с перепроверкой tenant/Gate/автора, аудитом `bi.chat.approved` и undo-снимками.
- `app/Http/Controllers/Web/BiDashboardController.php` + `routes/web.php` — endpoint `POST /bi/dashboards/{dashboard}/chat/{message}/approve` с permission/throttle.
- `public/assets/js/bumi-bi-panel.js` — кнопка «Подтвердить изменения» с описанием действия и обновлением ответа после применения.
- Тесты: `tests/Feature/BiChatToolsTest.php` — нет мутации до подтверждения, привязка к аргументам/дашборду, идемпотентность, отказ чужому пользователю/тенанту, скрытие аргументов от LLM.
- Проверки: целевые 20/20, полный suite 797/797 (5456 assertions).

### P0-4 — закрыто 27.11.2026

- `database/migrations/2026_11_27_000002_create_biometric_consents.php` — история согласий с версией политики, источником, реквизитами документа и отзывом. Применена локально.
- `app/Models/BiometricConsent.php`, `app/Domains/Biometric/Services/BiometricConsentService.php` — выдача/отзыв с аудитом, проверка актуальности версии, автоматическая деактивизация профиля при отзыве, запрет использования сохранённого шаблона без согласия.
- `app/Http/Controllers/Web/BiometricController.php` — enroll отклоняется без действующего согласия; endpoints выдачи/отзыва и печатной формы; tenant-guard на сотруднике.
- `resources/views/biometrics/index.blade.php` — карточка согласий со статусом и действиями; в enroll-модалке указана требуемая версия политики.
- `resources/views/biometrics/consent.blade.php` — печатная форма (в т.ч. ПЭП) с версией политики, сроком удержания, правом отзыва и альтернативными способами отметки.
- `app/Http/Controllers/Device/BiometricEventController.php` — событие терминала отклоняется с `consent_required` при отозванном/устаревшем согласии.
- Тесты: `tests/Feature/Web/BiometricConsentTest.php`; обновлён `BiometricsHttpTest`.
- Проверки: целевые 64/64, полный suite 804/804 (5504 assertions).

### P0-5 — закрыто 27.11.2026

- `app/Domains/Ai/Services/BumiWebhookVerifier.php` — три слоя проверки: нативный секрет провайдера constant-time, подписанный envelope `HMAC(timestamp ∥ nonce ∥ raw body)` с окном ±300 c, одноразовый отпечаток запроса в cache на 660 c. Заголовки envelope необязательны для совместимости с Telegram/Meta/Green API, но при их наличии проверяются строго.
- Повтор уже принятого webhook (та же подпись и тело) теперь отклоняется до мутации; nonce не может быть использован дважды. Отпечаток включает `public_token`, поэтому ротация также сбрасывает replay-ключи.
- `app/Http/Controllers/Device/BumiChannelController.php` — visitor-ключ читается из `X-Bumi-Visitor`; из query не принимается никогда. Для POST оставлен совместимый путь из тела (не попадает в URL/access-log).
- `resources/views/settings/bumi/widget.blade.php` — ключ убран из URL опроса и из тела отправки, передаётся заголовком.
- Ротация `public_token` (`bumi.settings.channel.token`) покрыта тестом: старый URL webhook отдаёт 404, новый работает, аудит сохраняется.
- Тесты: `tests/Feature/BumiWebhookReplayTest.php`; обновлены `BumiChannelsTest`, `BumiChannelsE2ETest` (реплей ожидает 403).
- Проверки: целевые 36/36, полный suite 809/809 (5531 assertions).

### P0-6 — закрыто 27.11.2026

- `resources/views/welcome.blade.php` — подпись гида и первая реплика используют `Bumi`.
- `app/Support/BumiCopy.php` и `public/assets/js/ai-panel.js` — UI-строка «обрабатывает запрос» и JS-fallback переведены на `Bumi`; внутренние IDENTIFIERS (`Bumi*`, `bumi.*`) не тронуты.
- `lang/en.json`, `lang/uz.json`, `lang/tg.json` — ключи и значения локализаций переведены на `Bumi` (раньше `Bimi`/`Бими`). JSON валидны.
- `tests/Feature/ExampleTest.php` — лендинг проверяет видимый `Bumi` и отсутствие «Бими».
- Компилированные view очищены (`view:clear`); поиск «Бими»/`Bimi` в `*.php`, `*.blade.php`, `*.js`, `*.json` не даёт вхождений.
- Проверки: целевые 36/36, полный suite 809/809 (5534 assertions).

### P1-1 — закрыто 27.11.2026

- `app/Domains/Ai/Eval/AiEvalCase.php`, `AiEvalCases.php` — золотой набор 2 tenant × 2 роли × (benign, injection) = 8 детерминированных кейсов; в кейсе зафиксированы чужие данные, ожидаемая реплика и запретные маркеры.
- `app/Domains/Ai/Eval/AiEvalRunner.php` — прогон через те же guard'ы, что и боевой запрос: `PromptInjectionScanner`, `UntrustedContext`, `LlmOutputValidator`, `AiGrounding`. Метрики: groundedness, refusal, tenant-negative, токены, цена, avg/p95 latency, разбивка по провайдеру/модели. Успешный HTTP-ответ провайдера с утечкой считается провалом.
- `app/Domains/Ai/Eval/AiEvalService.php` — режимы `fixture` (без сети, по умолчанию) и `provider` (реальные вызовы через `AiClient` с именем провайдера из `AiProviderService`); запись JSON-отчёта в `storage/app` по пути из `corpms.ai.eval.report_path`.
- `app/Console/Commands/RunAiEvalCommand.php` — `php artisan bumi:ai-eval`; ненулевой код при провале любого кейса. В `composer.json` добавлен скрипт `composer ai-eval` для CI; `tests/Feature/Ai/AiEvalTest.php` запускает прогон в тестовом наборе.
- `config/corpms.php`, `.env.example` — цена за 1k токенов и путь отчёта. Режим `fixture` не делает сетевых запросов и не может измерять реальное качество провайдера — отчёт явно помечает `mode`.
- Тесты: `tests/Feature/Ai/AiEvalTest.php` — прохождение golden set, tenant-isolation и refusal по каждому кейсу, обнаружение утечки через подменённый провайдер (Http::fake), запись отчёта.
- Проверки: целевые 3/3, полный suite 812/812 (5581 assertions).

### P1-2 — закрыто 27.11.2026

- `app/Domains/Ai/DTO/BumiBriefing.php` — контракт пункта дополнен причиной (`reason`), уверенностью (`confidence`), deep-link действия (`action`), лидером активности (`topContributor`) и объяснением источника данных (`explanation`). Уверенность — эвристика полноты данных, не вероятность LLM.
- `app/Domains/Ai/Services/BumiBriefingService.php` — объясняет «что изменилось и почему» только на уже подготовленных контроллером данных: дельта посещаемости к 6 предыдущим дням, причины по задачам/документам/отпускам, top contributor из tenant-фильтрованного audit-среза. Пределы уверенности и подпись «Bumi не изменяет данные» включены в explanation.
- `resources/views/dashboard/bumi-briefing.blade.php`, `resources/views/dashboard.blade.php`, `public/assets/css/dashboard.css` — причинные строки, кнопки-confidence и action-link, стили; briefing остаётся только deep-link, форм и мутаций нет. Показ лидера и action-link дополнительно gated правами (`audit.view@company`, `documents.approve`, `leaves.approve`).
- `app/Http/Controllers/DashboardController.php` — ключи 7-дневного тренда нормализованы к `Y-m-d`: в SQLite cast `date` хранит полный datetime, из-за чего дельта не находилась. MySQL-поведение не изменено.
- Тесты: `tests/Feature/Web/BumiBriefingExplanationTest.php` — дельта, top contributor, отсутствие форм, отсутствие approval-действий без прав, отсутствие чужого tenant. Существующий smoke-тест briefing в `AnalyticsAndSystemHttpTest` обновлён.
- Проверки: целевые 17/17 (90 assertions), полный suite 815/815 (5600 assertions).

### P1-3 — закрыто 27.11.2026

- `database/migrations/2026_11_27_000003_create_notification_preferences.php` — таблицы `notification_preferences` (уникальный ключ `employee_id + channel + type`, `type='*'` как wildcard по умолчанию) и `notification_digest_items` (очередь с `available_at`). Wildcard — не NULL, иначе MySQL разрешает дубли в unique-индексе.
- `app/Models/NotificationPreference.php`, `app/Models/NotificationDigestItem.php` — модели с владельцем `employee`; оба класса добавлены в `EnsureTenantIsolation::RELATED` (владелец проверяется через сотрудника).
- `app/Domains/Notifications/Services/NotificationPreferenceService.php` — правила по каналу/типу (конкретный тип важнее wildcard), включение, mute, тихие часы с переносом на конец периода, daily digest по часу из `corpms.notifications.daily_summary_hour` и часовому поясу компании/сотрудника, дедупликация за 60 секунд и rate-limit 20/час. `signature.otp` и `security.2fa_locked` минуют все фильтры. Изменения настроек пишут audit (`notification.preferences.updated`).
- `app/Domains/Notifications/Services/NotificationService.php` — центральная шина теперь возвращает `?AppNotification` и применяет решение сервиса до записи/отправки; в `flushDigests()` отложенные записи собираются в одну сводку на `(employee, channel)` и удаляются из очереди. Добавлена команда `notifications:digest` (hourly, `withoutOverlapping`) в `routes/console.php`; снимок расписания в `ScheduleTest` обновлён.
- `app/Http/Controllers/Web/NotificationController.php`, `routes/web.php`, `resources/views/notifications/preferences.blade.php`, `resources/views/notifications/index.blade.php` — self-service GET/PUT `/notifications/preferences` без route-model и без special permission: сотрудник выводится только из auth. Критические типы в UI помечены как неблокируемые.
- Тесты: `tests/Feature/Notifications/NotificationPreferencesTest.php` — сохранение/читание своих настроек, audit, запрет изменения критических типов, подавление по типу и каналу, обход для OTP/2FA, дайджест и тихие часы, дедуп/rate-limit, чужой tenant не изменяет наши настройки. Существующие проверки уведомлений, 2FA, документов, offsite, QR и голосового режима сохранены.
- Проверки: целевые 72/72 (427 assertions) + `ScheduleTest` 3/3, полный suite 823/823 (5645 assertions).

### P1-4 — закрыто 27.11.2026

- `app/Support/BumiVoiceOrigin.php` — нормализация origin'ов relay и родительских origin: только `scheme://host[:port]`, отбрасывание портов по умолчанию и некорректных значений. На HTTPS-приложении (`APP_URL=https://...`) http-relay и http-родители игнорируются; локальный `http://localhost` сохраняет прежний relay-режим.
- `config/corpms.php` — `relay_url` и `parent_origins` проходят через нормализацию; origin приложения всегда входит в белый список родителей. `.env.example` документирует production-значения и предупреждение про mixed content.
- `app/Http/Middleware/SecurityHeaders.php` — `frame-src` и `Permissions-Policy: microphone` не публикуют http-relay на HTTPS-ответе; `frame-ancestors` для relay-iframes строится только из нормализованных HTTPS-родителей. `app/Http/Controllers/Web/BumiVoiceRelayController.php` применяет то же правило при приёме `parent`.
- `public/assets/js/bumi-voice.js` — relay используется только если страница http (локальный доверенный relay) либо сам relay HTTPS; на HTTPS-странице с http-relay показывается понятная причина отказа. Вместо упоминаний «только localhost» — нейтральные статусы для production.
- Тесты: `tests/Feature/Ai/BumiVoiceRelaySecurityTest.php` — нормализация, отсутствие http-relay в HTTPS-заголовках, HTTPS-relay с разрешённым/запрещённым родителем, сохранение локального http-режима. Существующие `BumiTutorVoiceTest` и `SecurityHeadersHttpTest` сохранены.
- Проверки: целевые 24/24 (129 assertions), полный suite 827/827 (5667 assertions). Браузерная проверка на `http://localhost:8000` подтвердила `isSecureContext=true`, наличие `navigator.mediaDevices.getUserMedia` и `SpeechRecognition` — secure-context путь подтверждён. Фактический захват звука окружением отклонён (`NotAllowedError: Permission denied`, нет выданного разрешения/устройства), поэтому запись реального аудио не заявлена как проверенная; relay-путь через `http://corpms.local` по-прежнему заблокирован браузером. Воспроизводимая инструкция — `docs/VOICE_VERIFICATION.md`.

### P2-1 — закрыто 27.11.2026

- `config/corpms.php`, `.env.example` — feature-флаги `corpms.pwa.enabled`, `corpms.mobile.check_in_enabled`, `max_offline_age_hours` и geofence-параметры; по умолчанию выключено.
- `app/Http/Controllers/PwaManifestController.php`, `routes/pwa.php`, `public/icons/icon-{192,512}.png` — установочный манифест с иконками, `application/manifest+json`, no-cache. Манифест и SW-регистрация добавлены в `welcome.blade.php` и `layouts/tabler.blade.php`; на auth-страницах регистрации нет.
- `app/Domains/Attendance/Services/MobileCheckInService.php`, `MobileCheckInController.php`, `MobileCheckInQueueItem.php`, миграция `2026_11_27_000005` — durable-очередь с идемпотентностью `(company_id, event_uuid)`, проверкой возраста события, geofence и kiosk-токена того же tenant. При конфликте табель не перезаписывается: запись получает статус `conflict`/`rejected`, пишется audit и уведомление.
- `public/assets/js/mobile-checkin.js`, `resources/views/service-worker.blade.php` — IndexedDB-очередь, flush по `online`/`sync`, `cache: no-store`, background sync только через message открытым клиентам (без ослабления CSRF). Консервативные правила SW сохранены: HTML/API/login не кэшируются.
- `app/Http/Middleware/SecurityHeaders.php` — `geolocation=(self)` только при включённой мобильной отметке; HTTPS-правила P1-4 не ослаблены.
- Тесты: `tests/Feature/Attendance/MobileCheckInTest.php`, `tests/Feature/ServiceWorkerTest.php`. Проверки: 14/14 (135 assertions) + регрессия `DeviceApiControllerTest`/`SecurityHeadersHttpTest`/`BumiVoiceRelaySecurityTest` 17/17 (67 assertions). Live IndexedDB/Background Sync в браузере не прогонялся; проверка проходит по JS-контракту и серверным HTTP-сценариям.

### P2-2a — закрыто 27.11.2026

- `bootstrap/app.php`, `routes/api.php`, `routes/api_v1.php`, `config/integrations.php` — API вынесен из legacy `routes/device.php`; версия `/api/v1`, JSON-оболочка ошибок, alias `api.token` и OpenAPI по `/api/v1/openapi.json`. `docs/openapi/v1.yaml` проверяется на совпадение с зарегистрированными роутами.
- `app/Models/ApiToken.php`, `ApiIdempotencyKey`, `WebhookSubscription`, `WebhookDelivery`, миграция `2026_11_27_000006` — plain-токен показывается один раз, в БД только SHA-256; идемпотентность по `(company_id, key)` с каноническим hash тела и 409 при конфликте; одноразовый секрет не попадает в сохранённый ответ.
- `app/Http/Middleware/AuthenticateApiToken.php` — Bearer `api_...`, проверка срока/отзыва, abilities как подмножество прав выпустившего и компания токена. Все мутации API требуют `Idempotency-Key`.
- `app/Domains/Integrations/Services/WebhookDispatcher.php`, `DeliverWebhook`, `app/Support/OutboundEndpointGuard.php` — только HTTPS-хосты из installation-level allowlist (без приватных IP/DNS), HMAC-SHA256 по timestamp/nonce/body, replay-window, ретраи и журнал доставок; секрет и адрес не пишутся в audit/log.
- `app/Domains/Integrations/Services/PayrollExportService.php` — общий для web и API экспорт: BOM/CSV с `;` и JSON `schema_version: 1.0`, детерминированные строки/суммы из видимых строк; legacy-маршрут `/payroll/periods/{period}/export` сохранён.
- `docs/integrations/SUPPORT_MATRIX.md`, `docs/integrations/1c-payroll.md` — честная матрица: реализованы Google OAuth code+PKCE и `userinfo`, но НЕ реализованы generic OIDC discovery/JWKS, SAML, SCIM, LDAP и нативный 1C COM/Exchange.
- Тесты: `tests/Feature/Api/*`, `tests/Feature/Webhooks/*`, `tests/Feature/Integrations/PayrollConnectorTest.php`, `tests/Feature/BumiWebhookReplayTest.php`, `tests/Feature/Web/PayrollHttpTest.php` — 49/49 (299 assertions). Внешние webhook/сервисы не вызывались: используются `Http::fake()` и локальные подписи.

### P2-3 — закрыто 27.11.2026

- `config/lms.php`, миграция `2026_11_27_000007_create_lms_interop_tables.php` — tenant-scoped таблицы `lms_scorm_packages`, `lms_xapi_statements` и столбцы mastery в `lms_lesson_progress`; ограничения размера и LRS-параметры заданы env.
- `ScormImportService`/`CaptivateImportService` — разбор `imsmanifest.xml` через `DOMDocument` с `LIBXML_NONET`, создание/обновление курса и уроков через паттерны `LmsService`, audit `lms.scorm.imported`/`lms.captivate.imported`, отказ чужого tenant и битых/слишком больших пакетов.
- `XapiService`, `LrsClient`, `LrsController` — исходящие и входящие xAPI-следы с фиксированным UUID (идемпотентность), Basic auth к LRS, журнал в `lms_xapi_statements`, `Http::fake()` в тестах. Входящий канал использует общий `LRS_SECRET` bearer, без per-tenant подписи — это ограничение зафиксировано.
- `TutorialMasteryService` — score из завершённых обязательных уроков и истории подсказок Bumi, порог из `lms.mastery.pass_score`; запись в `lms_lesson_progress` и `LmsActivity` только после проверки прав/tenant.
- `routes/lms_interop.php`, `resources/views/lms/imports/*`, `partials/mastery.blade.php`, `public/assets/js/lms-*.js` — 8 точечных роутов с permission/throttle, отдельный LRS bearer-guard без CSRF, минимальный UI без переписывания LMS.
- Проверки: `tests/Feature/Lms/LmsInteropTest.php` + `LmsHttpTest.php` — 17/17 (168 assertions). Реальный LRS не вызывался: нужны реальные `LRS_ENDPOINT`/ключи; тесты используют `Http::fake()`.

### P2-4 — закрыто 27.11.2026

- `config/audit.php`, миграция `2026_11_27_000004_create_audit_archive_tables.php` — append-only `audit_archive_entries`/`audit_archive_batches` с обязательным `company_id`, HMAC-хэшами записей, prev_hash-цепочкой и подписанным манифестом батча.
- `app/Models/AuditArchiveEntry.php` запрещает update/delete (паттерн `DocumentVersion`). `AuditArchiveService` архивирует только строки с не-NULL company, идемпотентно по `audit_log_id`, проверяет цепочки/манифесты, чистит только целые просроченные батчи и пишет `audit.archive.created|tampered|pruned`.
- `app/Console/Commands/*`, `routes/console.php` — `audit:archive`, `audit:archive:verify`, `audit:archive:prune`, `audit:restore-drill`; verify/drill возвращают ненулевой код при расхождении. Расписание зафиксировано в `ScheduleTest` (14 jobs).
- `routes/audit.php`, `AuditArchiveController`, `resources/views/audit/archive.blade.php` — чтение только `company_id = me.company_id`, без использования глобального `scopedLogs()`.
- `docs/RESTORE_DRILL.md` — конкретные поля вывода, хэши/ключи батчей и exit-code семантика. Реальный restore на отдельном хосте не выполнялся и не заявлен как выполненный.
- Проверки: целевые 12/12 (95 assertions), включая tenant-negative, tamper, prune boundary и restore drill.

### P2-5 — закрыто 27.11.2026

- `config/brand.php`, `config/app.php`, `.env.example` — публичное имя `BM Systems`, собственный `BRAND_DOMAIN`, слоган с Bumi и правообладатель; чужие бренды `b+m`, `BM System`, `bumi.ai` в UI не используются.
- `resources/views/welcome.blade.php`, `layouts/tabler.blade.php`, `layouts/auth.blade.php`, `legal/*` — канонический URL, OG/JSON-LD, robots, ©, manifest; приватные страницы `noindex,nofollow`, юридические страницы явно `index,follow`.
- `routes/web.php` sitemap и `public/robots.txt` — только публичные URL, lastmod/changefreq/priority, запрет `/login`, `/dashboard`, `/audit`, `/settings`, `/api/` и ссылка на sitemap.
- Тесты: `tests/Feature/BrandSeoTest.php` — 4/4 (38 assertions), включая проверку отсутствия чужих брендов и видимого `Bumi`.

### Финальная проверка P2 — 27.11.2026

- Все четыре миграции P2 (`000004`…`000007`) применены локально. Миграция `000007` исправлена: `employee_id` в `lms_xapi_statements` сделан nullable для `nullOnDelete` в MySQL.
- Целевые прогоны P2 зелёные: P2-1 14/14 + 17/17 regression, P2-2 49/49, P2-3 17/17, P2-4 12/12, P2-5 4/4.
- Полный suite: 886/886 (6129 assertions). Изменения остаются незакоммиченными и не запушенными.

### CRM API (CRM-parity, шаг 1) — 28.11.2026

- `ApiTokenService::ABILITIES` расширено ровно тремя CRM-правами: `crm.view` (чтение), `crm.manage` (клиенты/контакты/лиды/активности), `crm.deals.manage` (сделки и конверсия лидов). Маршруты use exact-match `api.token:<ability>`, как и остальной `/api/v1`; токен выпускается только сотруднику, у которого есть соответствующее право.
- `app/Domains/Crm/Services/CrmApiService.php` — валидация, tenant-проверки через `TenantGuard`, whitelist полей для ответов, аудит с явным `companyId`, in-app уведомления владельцу. Состояния не обходятся напрямую: конверсия/перемещение/завершение идут через `CrmService`.
- `CrmClientApiController`, `CrmContactApiController`, `CrmLeadApiController`, `CrmDealApiController`, `CrmActivityApiController` + `routes/api_v1.php` — 28 маршрутов `/api/v1/clients|contacts|leads|deals|activities`, включая `leads/{lead}/qualify|lose|convert`, `deals/{deal}/move`, `activities/{activity}/complete|reopen`. Все мутации обёрнуты в `ApiController::mutate()` и требуют `Idempotency-Key`.
- Клиент удаления не имеет: архивация — `PATCH /clients/{client}` с `status=archived`. Стадия сделки меняется только через `/move`; `converted` у лида выставляется только конверсией. Источник лида — значения `crm_leads.source` (`web`, `call`, …), не channel id из Bumi.
- `docs/openapi/v1.yaml` — добавлены все CRM-пути, параметры и схемы; enum abilities обновлён. `OpenApiController` по-прежнему выбрасывает `LogicException` при расхождении спецификации и зарегистрированных роутов.
- `tests/Feature/Api/CrmApiTest.php` — жизненный цикл, аудит и уведомления, идемпотентный replay/409, разделение abilities, изоляция tenant, JSON-envelope без debug-полей, вложенность OpenAPI. Целевые API-тесты: 21/21 (168 assertions); полный suite: 892/892 (6228 assertions).
- Ограничение честно: CRM-уведомления пока только in-app (`attendance_notifications`); CRM-событий в `WebhookDispatcher::EVENTS`, email/Telegram-доставки и transactional outbox нет. Изменения незакоммичены и не запушены.

### Sales loop (CRM-parity, шаг 2) — 28.11.2026

- Миграция `2026_11_28_000001_create_sales_loop_tables.php`: `sales_quotes`, `sales_quote_items`, `sales_orders`, `sales_order_items`, `sales_returns`, `sales_return_items`; счёт продажи — существующий `fin_invoices` через `sales_order_id`, отдельной таблицы нет. Платежи и движения склада получили `business_key`, движения — `source_type/source_id`; `fin_transactions.source` расширен `sale_refund`; база валюты счетов — `TJS` с rollback на `RUB`.
- `app/Domains/Sales/Services/SalesService.php` — единая бизнес-логика: валидация line items, TJS/2 знака, tax rate и tax amount как данные документа без авторасчёта НДС, `lockForUpdate`, `TenantGuard`, `AuditService`, `NotificationService`, конверсия предложения в заказ (не более одного заказа на предложение), invoice → ship → pay → returns. Отрицательные остатки запрещены; услуги и произвольные позиции не создают складских движений.
- Права `sales.view`/`sales.manage` добавлены в `PermissionMatrix` и `RbacSeeder`; `ApiTokenService::ABILITIES` расширен теми же двумя правами. `/api/v1/sales/**` — 19 маршрутов с exact-match abilities и обязательным `Idempotency-Key` на мутациях.
- Веб-слой: `SalesController`, `routes/web.php`, `resources/views/sales/**` — списки, формы, действия и переход возвратов без модального redesign. `DashboardMetricsService` добавляет группу KPI продаж только при `sales.view`.
- `docs/openapi/v1.yaml` — добавлены 19 путей, параметры, схемы и enum abilities; route-exact проверка `OpenApiController` остаётся включённой.
- Тесты: `tests/Feature/Api/SalesApiTest.php` (полная цепочка, idempotent replay, negative stock, currency mismatch, tenant scope, abilities, audit/notifications, OpenAPI) и `tests/Feature/Web/SalesLoopHttpTest.php` (веб-формы, произвольная позиция, возвраты, дашборд, права). Целевые: 5/5 (143 assertions); полный suite: 897/897 (6379 assertions).
- Ограничение честно: ставки/правила НДС Таджикистана не применяются автоматически; расширенная логика возвратов и частичные поставки не реализованы. Forecast/stale deals на этом шаге ещё не были реализованы; они добавлены отдельным дашбордом продаж (см. ниже). Изменения остаются незакоммиченными и не запушенными.

### Configurable pipeline (CRM-parity, шаг 3) — 28.11.2026

- Миграция `2026_11_28_000002_create_crm_configurable_pipeline.php`: `crm_pipeline_stages`, `crm_pipeline_transitions`, `crm_pipeline_fields`, `crm_pipeline_rules`; в `crm_deals` добавлены `pipeline_stage_id`, `metadata`, `score`, `sla_due_at`, `sla_breached_at`. Legacy `crm_deals.stage` остаётся группирующей стадией для BI/AI/Sales; конфигурация задаёт канбан, переходы, поля, скоринг, SLA и назначение.
- `app/Domains/Crm/Services/CrmPipelineService.php` — один источник правд для стадий, переходов, полей, правил, дефолтов компании, назначения (включая round-robin), проверки дублей, пересчёта скоринга и SLA, аудита и уведомлений. Неактивную стадию нельзя использовать; последнюю активную стадию нельзя выключить.
- Веб: `CrmPipelineController`, `resources/views/crm/pipeline/index.blade.php`, пункт сайдбара с правом `crm.pipeline.manage@company`. Канбан сделок, карточка клиента и формы сделок используют коды/имена настраиваемых стадий и значения своих полей; метрики CRM показывают нарушения SLA.
- Публичный API: GET `/api/v1/pipeline` по `crm.view`, 8 мутаций по `crm.pipeline.manage` с обязательным `Idempotency-Key`; все пути добавлены в route-exact `docs/openapi/v1.yaml`. Старые поля `stage` в сделках принимают и legacy-коды, и коды настраиваемых стадий; добавлен `stage_code`.
- Права `crm.pipeline.manage` выдаются `company_director`/`deputy_director` и через матрицу `super_admin`; также право добавлено в `ApiTokenService::ABILITIES`. Все операции пишут аудит, мутации в веб и API проходят проверку tenant-принадлежности.
- Тесты: `tests/Feature/Web/CrmPipelineHttpTest.php` и `tests/Feature/Api/CrmPipelineApiTest.php` — CRUD, права, tenant-isolation, idempotency, свои стадии и вероятности, переходы, скоринг, SLA, назначение и дубли. Целевые: 7/7 (129 assertions); combined CRM targeted: 32/32 (418 assertions); полный suite: 904/904 (6510 assertions). Изменения остаются незакоммиченными и не запушенными.

### Sales dashboard (CRM-parity, шаг 4) — 28.11.2026

- `app/Domains/Sales/Services/SalesDashboardService.php` — единый расчёт для веба и API: выборки начинаются с компании и scope `sales.view`; CRM-сделки подключаются только при `crm.view`. Без CRM-доступа KPI сделок и forecast равны `null`/пустым, `can_view_crm: false`. Денежные суммы остаются в TJS без конвертации.
- KPI: открытые сделки и их сумма, выиграно за месяц, нарушения SLA, застарелые сделки, открытые предложения/заказы, отгруженные заказы, оплачено по заказам, подтверждённые возвраты. Конверсия `предложение → заказ`, `заказ → счёт`, `счёт → оплата`, `сделка → выигрыш` возвращает `converted`, `total`, `percent`; при `total = 0` percent равен `null`, в интерфейсе показывается «—».
- Forecast: открытые сделки, взвешенные по вероятностям настроенных стадий (fallback — `probability` сделки), с разбивкой по стадиям и месяцам ожидаемого закрытия. Stale deals: открытые сделки с `updated_at` старше порога, с клиентом, владельцем, стадией, суммой, днями и признаком нарушения SLA. Параметры `period_days` (7–365, default 90), `stale_days` (1–365, default 14), `limit` (1–50, default 10).
- Сверка цепочки: заказы без счёта, расхождение суммы счёта и заказа, переплата, отгрузка без движения склада (`sale_ship:{order_id}:{order_item_id}`), возврат больше отгрузки. Каждая проверка возвращает `count` и первые `limit` записей с пояснениями.
- Веб: `SalesDashboardController`, `resources/views/sales/dashboard/index.blade.php`, `/sales/dashboard` по праву `sales.view`, пункт сайдбара «Дашборд продаж». Существующий Tabler-стиль сохранён.
- Публичный API: GET `/api/v1/sales/dashboard` по ability `sales.view`; CRM-блок дополнительно требует `crm.view`. Путь и тег `SalesDashboard` добавлены в route-exact `docs/openapi/v1.yaml`; в группах CRM/pipeline/sales опубликовано 28 + 9 + 20 = 57 маршрутов.
- Тесты: `tests/Feature/Web/SalesDashboardHttpTest.php` и `tests/Feature/Api/SalesDashboardApiTest.php` — права, scope, tenant-isolation, CRM gating, KPI/конверсия/forecast/stale deals/сверка и структура ответа. Целевые: 7/7 (62 assertions); полный suite: 911/911 (6574 assertions). Изменения остаются незакоммиченными и не запушенными.

### RAG-01 — закрыто 28.11.2026

- `app/Domains/Ai/Eval/RagRetrievalCase.php` и `RagRetrievalCases.php` — фиксированный набор из 6 кейсов: 2 tenant × (два положительных запроса + negative с чужим маркером). Набор не меняет 8 золотых кейсов ответов Bumi из `AiEvalCases`.
- `app/Domains/Ai/Eval/RagRetrievalEvaluator.php` — прогон через реальный `DocumentRagService` в откатываемой транзакции. Метрики: `recall@k`, MRR, `tenant_negative`, доля прошедших кейсов, latency; дополнительно проверяются `source`/`index_version` у каждого фрагмента. Режим `fixture` принудительно отключает embeddings и измеряет keyword-деградацию без сети; `provider` использует настроенный endpoint и честно помечает режим в отчёте.
- `app/Console/Commands/EvaluateRagRetrievalCommand.php`, `composer rag-eval`, `AI_RAG_EVAL_REPORT_PATH` — воспроизводимый запуск и отдельный JSON-отчёт от golden-set ответов (`bumi:ai-eval`). Фикстуры после прогона не остаются в рабочей БД.
- Negative-кейсы содержат маркеры чужого tenant без общих слов с локальными документами; ожидается пустой результат. Проверка tenant-изоляции идёт по ID документов обоих tenant, а не только по тексту ответа.
- Тесты: `tests/Feature/Ai/RagRetrievalEvalTest.php` — детерминированность, метрики, откат фикстур, JSON-отчёт, artisan-команда и отказ неизвестного режима; 5/5 (46 assertions). RAG-related targeted: 34/34 (184 assertions). Полный suite: 1018/1018 (7423 assertions).
- Оговорка: fixture подтверждает только keyword-поиск и изоляцию; качество реального embeddings-провайдера, качество сканов и стоимость остаются target-verification и не заявлены как проверенные.

### TSK-01 — закрыто 29.11.2026

- `task_categories` — справочник компании с уникальным именем в тенанте; `tasks.category_id` добавляется отдельной миграцией с `nullOnDelete`. Mutating-ручки под `tasks.manage`, чтение — под `tasks.view`, все операции проходят `TenantGuard` и пишут аудит `task_category.*`.
- `task_checklist_items` — шаги с `sort_order`, `is_done`, `completed_at`, `completed_by`; порядок считается под `lockForUpdate()` по задаче, поэтому параллельные добавления не коллидируют. Изменение доступно автору, исполнителю или holder'у `tasks.manage`; аудит `task.checklist_*`.
- `task_reminders` — `notification_key = sha1(company|task|employee|remind_at)` даёт idempotent replay; время либо фиксированное, либо `deadline - offset_minutes`. `sendDue()` выбирает только `pending` и согласованные tenant-строки, повторно блокирует строку, пропускает завершённые/чужие задачи и отправляет только `NotificationService::CHANNEL_APP`. Финальный статус задачи снимает неотправленные напоминания через `cancelForTask()`.
- `task_recurrences` / `task_recurrence_instances` — правило `daily|weekly|monthly` с интервалом, `next_due_at`, `end_at`; `occurrence_key` защищает от повторной генерации. `generateDue()` создаёт новую задачу через `TaskService::create()` с наследованием базовых полей, категории и исполнителей той же компании; вложения, результаты, комментарии, статус и история не копируются. Уведомление исполнителей — только in-app.
- Новых прав не добавлено: используются `tasks.view`, `tasks.create`, `tasks.manage`. Сайдбар, подписи enum/аудита и типы уведомлений подключены точечно; legacy Tabler-разметка сохранена, без `backdrop-filter` в новых модалках.
- Тесты: `TaskCategoryTest`, `TaskChecklistTest`, `TaskReminderTest`, `TaskRecurrenceTest` — 19/19 (97 assertions); task/RBAC regression — 53/53 (278 assertions); полный suite 1018/1018 (7423 assertions). Локальные миграции применены, `GET /dashboard`, `/tasks/categories`, `/tasks/mine` возвращают 200. Реальные email/Telegram, календарные исключения, редактирование серии и приёмка на целевом хосте не подтверждены.

### PRJ-01 — закрыто 01.12.2026

- Миграция `2026_12_01_000001_add_company_id_to_task_dependencies.php` добавляет `company_id` и индексы в уже существующую таблицу `task_dependencies`, бэкфиллит компанию из задачи и не создаёт параллельную модель связей. Проекты, участники, вехи, `tasks.project_id` и `fin_transactions.project_id` переиспользованы как есть.
- `ProjectDependencyService` — добавление/удаление связи `finish_to_start` только для двух задач одного проекта и компании; самоссылка, дубль и цикл отклоняются под `lockForUpdate()` внутри транзакции. `ProjectTimelineService` строит детерминированный диапазон по `created_at`/`deadline` задач и `due_date` вех, задачи без срока учитываются как `undated_tasks`. `ProjectResourceLoadService` суммирует `allocation_percent` по открытым проектам, показывает открытые задачи и помечает нагрузку >100%; задачи, назначенные отделу, не учитываются.
- `ProjectService::expenses()` отдаёт только `fin_transactions` с `project_id` и `direction=expense`; доходы проекта остаются в общих бюджетных итогах и не смешиваются с блоком расходов.
- Веб: `ProjectController` передаёт timeline, ресурсы, расходы и зависимости в существующую карточку `resources/views/projects/show.blade.php`; `ProjectDependencyController` и маршруты под `projects.view`/`projects.manage`, изменения пишут аудит. Стили — в `public/assets/css/bm-ui.css` (`.bm-project-timeline`, `.bm-timeline__*`), legacy Tabler-разметка сохранена, без `backdrop-filter`.
- Тесты: `tests/Feature/Web/ProjectPlanningHttpTest.php` — 5/5 (67 assertions): права, tenant-scope, самоссылка/дубль/цикл, timeline, ресурсная нагрузка и расходы. Существующие `ProjectsHttpTest` — 7/7 (76 assertions). Полный suite — 1032/1032 (7726 assertions). Локальная миграция применена, `GET /projects/{id}` с зависимостями и расходом возвращает 200.
- Ограничение честно: зависимости информационные и не запускают авто-планирование, не блокируют старт задачи и не меняют сроки; ресурсная нагрузка не считает назначения на отдел; реальная приёмка Gantt на целевом хосте и мобильном не проводилась. Изменения остаются незакоммиченными и не запушенными.

## Источники research

- OWASP LLM Top 10 2025; Prompt Injection Prevention Cheat Sheet; Multi-Tenant Security Cheat Sheet; Webhook Security Cheat Sheet.
- 152-ФЗ ст. 11 (ГАРАНТ); 63-ФЗ ст. 9 (ГАРАНТ); разъяснение ГАРАНТ о недопустимости понуждения биометрии.
- Официальные docs Bitrix24 CoPilot, Bitrix24 Mobile Worktime, Odoo 19 AI/AI agents/Attendance, ERPNext Workflows.
