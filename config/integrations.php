<?php

declare(strict_types=1);

/**
 * P2-2: публичный API, исходящие webhook'и и экспорт для 1C.
 *
 * Все внешние адреса настраиваются installation-level: tenant не может
 * отправить подписанный запрос на произвольный внутренний адрес.
 */
return [
    'webhook' => [
        // Разделённый список хостов; пустое значение = исходящие webhook'и запрещены.
        'allowed_hosts' => array_values(array_filter(array_map(
            static fn (mixed $host): string => strtolower(trim((string) $host)),
            preg_split('/[\s,;]+/', (string) env('INTEGRATIONS_WEBHOOK_ALLOWED_HOSTS', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        ))),
        'timeout' => max(1, (int) env('INTEGRATIONS_WEBHOOK_TIMEOUT', 8)),
        'max_attempts' => max(1, (int) env('INTEGRATIONS_WEBHOOK_MAX_ATTEMPTS', 3)),
    ],

    'api_token' => [
        'ttl_days' => max(1, (int) env('INTEGRATIONS_API_TOKEN_TTL_DAYS', 365)),
    ],
];
