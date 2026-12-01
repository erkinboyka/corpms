<?php

use App\Domains\Ai\Services\AiConversationRetentionService;
use App\Domains\Attendance\Services\AttendanceService;
use App\Domains\Biometric\Services\BiometricRetentionService;
use App\Domains\Support\Services\SupportTicketService;
use App\Domains\Tasks\Services\TaskService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schedule;

// п.29 ТЗ: обнаружение незакрытых рабочих дней (без clock out) — ежедневно утром за вчера
Schedule::call(function () {
    app(AttendanceService::class)->detectMissingCheckout(Carbon::yesterday());
})->dailyAt('08:30')->name('attendance.detect-missing-checkout');

// Helpdesk: просроченные SLA тикетов фиксируются и уведомляются ежечасно.
Schedule::call(function () {
    app(SupportTicketService::class)->markAllBreached();
})->hourly()->name('support.sla-mark-breached')->withoutOverlapping();

// п.44 ТЗ: задачи с просроченным дедлайном → OVERDUE — ежечасно
Schedule::call(function () {
    app(TaskService::class)->markOverdue();
})->hourly()->name('tasks.mark-overdue');

// TSK-01: напоминания и повторения Tasks запускаются идемпотентно и только in-app.
Schedule::call(function () {
    $now = CarbonImmutable::instance(now());

    app(TaskReminderService::class)->sendDue($now);
    app(TaskRecurrenceService::class)->generateDue($now);
})->everyFiveMinutes()->name('tasks.reminders-and-recurrence')->withoutOverlapping();

// ТЗ §11 «резервное копирование»: ежедневный снимок БД с ротацией
Schedule::command('db:backup')->dailyAt('03:30')->name('db.backup')->withoutOverlapping();
Schedule::command('files:backup')->dailyAt('03:40')->name('files.backup')->withoutOverlapping();

// Инфраструктура: алерт о нездоровом приложении (БД, миграции, очередь, storage)
Schedule::command('corpms:health')->everyFifteenMinutes()->withoutOverlapping()->name('ops.health');

// SEC-09: истёкшие raw_payload биометрии очищаются, сам журнал событий сохраняется.
Schedule::call(function () {
    app(BiometricRetentionService::class)->pruneRawPayloads();
})->name('biometrics.prune-raw-payloads')->dailyAt('04:10')->withoutOverlapping();

// AI history stores only redacted payloads, but follows an explicit TTL as well.
Schedule::call(function () {
    app(AiConversationRetentionService::class)->prune();
})->name('ai.prune-history')->dailyAt('04:15')->withoutOverlapping();

// LMS: retention for high-volume realtime data; business records are preserved.
Schedule::command('lms:prune')->dailyAt('04:20')->name('lms.prune')->withoutOverlapping();

// P2-4: архив аудита — перенос, проверка хэш-цепочек и удаление просроченных батчей.
Schedule::command('audit:archive')->dailyAt('04:30')->name('audit.archive')->withoutOverlapping();
Schedule::command('audit:archive:verify')->dailyAt('04:35')->name('audit.archive.verify')->withoutOverlapping();
Schedule::command('audit:archive:prune')->weekly()->sundays()->at('04:40')->name('audit.archive.prune')->withoutOverlapping();

// P1-3: daily digest и уведомления из тихого периода — доставка по available_at.
Schedule::command('notifications:digest')->hourly()->name('notifications.digest')->withoutOverlapping();

// Надзор за воркерами: canary в оба пула раз в 5 минут, поиск зависших
// заданий раз в 10 минут и отдельный health-report по пулам раз в 15 минут.
Schedule::command('worker:selfcheck')->everyFiveMinutes()->withoutOverlapping()->name('ops.worker-selfcheck');
Schedule::command('queue:watchdog --release')->everyTenMinutes()->withoutOverlapping()->name('ops.queue-watchdog');
Schedule::command('queue:health')->everyFifteenMinutes()->withoutOverlapping()->name('ops.queue-health');
