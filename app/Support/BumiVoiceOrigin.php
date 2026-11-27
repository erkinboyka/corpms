<?php

declare(strict_types=1);

namespace App\Support;

/**
 * P1-4: нормализация origin'ов голосового relay Bumi.
 *
 * Локальная разработка по http сохраняет прежнее поведение: http-relay на
 * localhost разрешён. На HTTPS-сайте http-relay не используется никогда —
 * iframe с небезопасным origin блокируется как активный mixed content.
 */
final class BumiVoiceOrigin
{
    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /** Привести строку к origin (scheme://host[:port]); '' — некорректное значение. */
    public static function normalize(mixed $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $parts = parse_url($value);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        $host = strtolower((string) $parts['host']);
        if ($host === '') {
            return '';
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return '';
        }
        if ($port !== null && $port === self::DEFAULT_PORTS[$scheme]) {
            $port = null;
        }

        return $scheme.'://'.$host.($port !== null ? ':'.$port : '');
    }

    public static function isSecure(string $origin): bool
    {
        return str_starts_with(strtolower($origin), 'https://');
    }

    public static function isLoopback(string $origin): bool
    {
        $host = strtolower((string) (parse_url($origin)['host'] ?? ''));

        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            || str_ends_with($host, '.localhost');
    }

    /** Разрешён ли relay для заданного origin'а приложения. */
    public static function trusted(string $relayOrigin, string $appOrigin): bool
    {
        if ($relayOrigin === '' || $appOrigin === '') {
            return false;
        }
        if (self::isSecure($appOrigin)) {
            // HTTPS-страница не может встроить http-iframe без mixed content.
            return self::isSecure($relayOrigin);
        }

        // Локальный http-realm сохраняет прежнее поведение: relay на localhost доверен.
        return self::isSecure($relayOrigin) || self::isLoopback($relayOrigin);
    }

    /** Нормализованный relay URL: '' если он небезопасен для production-origin. */
    public static function relayUrl(mixed $rawUrl, mixed $appUrl): string
    {
        $relay = self::normalize($rawUrl);
        $app = self::normalize($appUrl);

        return self::trusted($relay, $app) ? $relay : '';
    }

    /**
     * Белый список родительских origin для iframe relay.
     * Origin приложения добавляется всегда; на HTTPS-сайте http-вхождения
     * исключаются, даже если они остались в env от локальной разработки.
     *
     * @return list<string>
     */
    public static function parentOrigins(mixed $rawOrigins, mixed $appUrl): array
    {
        $app = self::normalize($appUrl);
        $values = is_array($rawOrigins)
            ? $rawOrigins
            : (preg_split('/[\s,;]+/', (string) $rawOrigins, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $origins = $app !== '' ? [$app] : [];

        foreach ($values as $value) {
            $origin = self::normalize($value);
            if ($origin === '') {
                continue;
            }
            if (self::isSecure($app) && ! self::isSecure($origin)) {
                continue;
            }

            $origins[] = $origin;
        }

        return array_values(array_unique($origins));
    }

    /** @param list<string> $allowed */
    public static function allowedParent(string $parent, array $allowed, bool $requestIsSecure): string
    {
        $parent = self::normalize($parent);
        if ($parent === '' || ! in_array($parent, $allowed, true)) {
            return '';
        }
        if ($requestIsSecure && ! self::isSecure($parent)) {
            return '';
        }

        return $parent;
    }
}
