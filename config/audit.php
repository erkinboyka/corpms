<?php

declare(strict_types=1);

/*
 * P2-4: аудит с долгосрочным хранением (tamper-evident archive).
 *
 * Все значения задаются через .env.example (P2-4). Секрет HMAC не имеет
 * значения по умолчанию: сервис использует APP_KEY только как fallback,
 * чтобы локальная установка без AUDIT_ARCHIVE_HASH_SECRET не падала.
 */
return [
    'active_retention_days' => max(1, (int) env('AUDIT_ACTIVE_RETENTION_DAYS', 365)),

    'archive_retention_days' => max(1, (int) env('AUDIT_ARCHIVE_RETENTION_DAYS', 1825)),

    'batch_size' => min(max((int) env('AUDIT_ARCHIVE_BATCH_SIZE', 5000), 1), 50000),

    'hash_secret' => (string) env('AUDIT_ARCHIVE_HASH_SECRET', ''),
];
