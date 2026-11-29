<?php

declare(strict_types=1);

/**
 * FIN-02: внешний источник курсов валют.
 *
 * Выключен по умолчанию: без CORPMS_FX_ENABLED=true поведение финансовых
 * отчётов не меняется (конвертации нет, курсы не запрашиваются).
 * Адрес — installation-level: список хостов задаётся администратором инсталляции,
 * tenant не может подставить произвольный адрес.
 */
return [
    'enabled' => (bool) env('CORPMS_FX_ENABLED', false),

    'endpoint' => trim((string) env('CORPMS_FX_ENDPOINT', '')),

    'api_key' => (string) env('CORPMS_FX_API_KEY', ''),

    // Разделённый список хостов; пустое значение = все запросы запрещены.
    'allowed_hosts' => array_values(array_filter(array_map(
        static fn (mixed $host): string => strtolower(trim((string) $host)),
        preg_split('/[\s,;]+/', (string) env('CORPMS_FX_ALLOWED_HOSTS', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [],
    ))),

    'timeout' => max(1, (int) env('CORPMS_FX_TIMEOUT', 5)),

    'cache_ttl' => max(1, (int) env('CORPMS_FX_CACHE_TTL', 3600)),
];
