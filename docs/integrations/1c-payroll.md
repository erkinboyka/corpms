# 1C: зарплата и публичный API (P2-2a)

Реализован **обмен файлами и JSON через версионированный API**, а не-native протокол 1C.

## Экспорт ведомости

- Web: `GET /payroll/periods/{period}/export` (право `payroll.view`) — legacy CSV.
- API: `GET /api/v1/payroll/periods/{period}/export` (Bearer `api_...` с ability `payroll.view`) — детерминированный JSON.
- Общая бизнес-логика: `App\Domains\Integrations\Services\PayrollExportService`.
- Видимость строк — пересечение RBAC-scope (`own`/`department`/`company`) и `company_id` владельца токена. Чужие ID — 404, чужая компания не попадает в итоги.

### CSV (совместимость с существующим importer)

- UTF-8 BOM (`EF BB BF`), разделитель `;`, двойные кавычки как в `fputcsv`.
- Заголовок: `Таб.№;Сотрудник;Компонент;Тип;Расчёт;Кол-во;Ставка;Сумма;Источник`.
- Итоговые строки: `ИТОГО начислено`, `ИТОГО удержано`, `К выплате`.
- Числа: `number_format($value, 2, '.', '')` (точка как десятичный разделитель).

### JSON (новая точка для интеграций)

```json
{
  "schema_version": "1.1",
  "jurisdiction": "TJ",
  "currency": "TJS",
  "period": {"id": 12, "period_start": "2026-10-01", "period_end": "2026-10-31", "status": "calculated"},
  "tax_data": [{
    "employee_no": "E-1", "component_code": "TAX", "rate": "10.00",
    "amount": "500.00", "provided_at": "2026-11-28T12:00:00+00:00"
  }],
  "totals": {"gross": "5120.00", "deductions": "1500.00", "net": "3620.00", "employees": 1},
  "lines": [{
    "employee_no": "E-1",
    "employee": "Сидоров Иван",
    "component": "Оклад",
    "component_code": "SALARY",
    "kind": "earning",
    "calculation": "fixed",
    "quantity": "1.00",
    "rate": "5000.00",
    "amount": "5000.00",
    "source": "auto"
  }]
}
```

### Соответствие полей

| CSV | JSON | Источник |
|---|---|---|
| `Таб.№` | `lines[].employee_no` | `employees.employee_no` |
| `Сотрудник` | `lines[].employee` | `last_name . ' ' . first_name` |
| `Компонент` | `lines[].component` | `salary_components.name` |
| `Тип` | `lines[].kind` | `salary_components.kind` (`earning`/`deduction`) |
| `Расчёт` | `lines[].calculation` | `salary_components.calculation` |
| `Кол-во` | `lines[].quantity` | `payroll_lines.quantity` |
| `Ставка` | `lines[].rate` | `payroll_lines.rate` |
| `Сумма` | `lines[].amount` | `payroll_lines.amount` |
| `Источник` | `lines[].source` | `payroll_lines.source` (`auto`/`manual`) |
| `ИТОГО начислено` | `totals.gross` | сумма линий `earning` |
| `ИТОГО удержано` | `totals.deductions` | сумма линий `deduction` |
| `К выплате` | `totals.net` | `gross - deductions` |

`component_code` в JSON — устойчивый идентификатор для сопоставления с планом счетов 1C; в CSV его нет по соображениям обратной совместимости. Суммы — строки с двумя знаками, чтобы исключить потери точности и зависимость от locale.

### REG-01: налоги как данные документа

- `jurisdiction` = `TJ`, `currency` = `TJS`; конкретные ставки и правила начисления налогов Таджикистана не утверждены.
- `tax_data[].rate` — справочная ставка из документа; `tax_data[].amount` — введённая сумма удержания. Сервис **никогда** не выводит сумму из ставки.
- Налоговые данные видны только для сотрудников, попавших в RBAC/tenant-visibility экспорта; CSV-формат не менялся, чтобы не ломать существующий importer.
- В ведомости данные вводятся через `POST /payroll/periods/{period}/tax-data` (`payroll.manage@company`), создают/обновляют `source=manual` строку и аудит `payroll.tax_data.saved`.
- `schema_version` повышена до `1.1` добавочными полями; старые consumer'ы, читающие только `period`/`totals`/`lines`, совместимы.

## Токены

`POST /api/v1/tokens` в веб-сессии администратора (`integrations.manage`) выдаёт `api_...`; в ответе токен показывается один раз, в БД хранится SHA-256. Возможности токена — подмножество прав выпустившего (`employees.view`, `payroll.view`, `integrations.manage`) с его scope. Отзыв: `DELETE /api/v1/tokens/{token}`. Все мутации требуют заголовок `Idempotency-Key`.

## Webhook'и

События `payroll.approved` и `payroll.paid` доставляются подписанными POST-запросами. Подпись совместима с `BumiWebhookVerifier`:

```
X-CorpMS-Timestamp: <unix seconds>
X-CorpMS-Nonce: <random 16+ chars>
X-CorpMS-Signature: sha256=HMAC_SHA256(secret, timestamp + "\n" + nonce + "\n" + raw_body)
```

Окно свежести — 300 сек, повтор nonce блокируется 660 сек. Адрес должен быть https, хост — в `INTEGRATIONS_WEBHOOK_ALLOWED_HOSTS`, без IP-литералов и приватных DNS. Попытки: `INTEGRATIONS_WEBHOOK_MAX_ATTEMPTS` (по умолчанию 3), backoff 5/30/120 сек. Журнал доставки хранится в `webhook_deliveries`; секрет в лог/аудит не пишется.

## Ограничения

- Нативный COM-протокол 1C, обмен контейнерами и полный план обмена **НЕ реализованы**. Интеграция ограничена CSV/JSON + webhook.
- Нет автоматической загрузки начислений из 1C в систему: только выгрузка.
- Webhook требует ручной настройки allowlist хостов на уровне установки.
