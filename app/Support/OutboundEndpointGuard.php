<?php

declare(strict_types=1);

namespace App\Support;

/**
 * SEC-08 для tenant-настраиваемых адресов: исходящие подписанные webhook'и.
 *
 * Отличается от AiEndpointGuard тем, что https обязателен, а хост обязан
 * входить в installation-level allowlist. IP-литералы, localhost и DNS-имена,
 * резолвящиеся в приватные/loopback/link-local адреса, отклоняются.
 * Для зарезервированных тестовых доменов (.test/.example/.invalid) DNS не
 * запрашивается: они не маршрутизируются в Internet.
 */
final class OutboundEndpointGuard
{
    private const RESERVED_TEST_TLDS = ['test', 'example', 'invalid'];

    private const RESERVED_EXAMPLE_DOMAINS = ['example.com', 'example.net', 'example.org'];

    /**
     * @param  array<int, string>|null  $allowedHosts  явный allowlist (например, из fx.php); null — integrations.webhook
     */
    public static function isAllowed(string $url, ?array $allowedHosts = null): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return false;
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));
        $literal = trim($host, '[]');
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        $allowed = self::allowedHosts($allowedHosts);
        if ($allowed === [] || ! self::hostMatches($host, $allowed)) {
            return false;
        }

        return self::isReservedHost($host) || self::resolvesToPublicAddresses($host);
    }

    /**
     * @param  array<int, string>|string|null  $configured  явный список хостов; null — конфиг webhook'ов
     * @return array<int, string>
     */
    public static function allowedHosts(array|string|null $configured = null): array
    {
        if ($configured === null) {
            $configured = config('integrations.webhook.allowed_hosts', []);
        }
        if (is_array($configured)) {
            $hosts = $configured;
        } else {
            $hosts = preg_split('/[\s,;]+/', (string) $configured, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $host): string => strtolower(trim((string) $host)),
            $hosts,
        ))));
    }

    /** @param array<int, string> $allowed */
    private static function hostMatches(string $host, array $allowed): bool
    {
        foreach ($allowed as $pattern) {
            $pattern = strtolower(ltrim($pattern, '.'));
            if ($pattern === '') {
                continue;
            }
            if (str_starts_with($pattern, '*.')) {
                $suffix = substr($pattern, 2);
                if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                    return true;
                }
            } elseif ($host === $pattern) {
                return true;
            }
        }

        return false;
    }

    private static function isReservedHost(string $host): bool
    {
        foreach (self::RESERVED_TEST_TLDS as $tld) {
            if (str_ends_with($host, '.'.$tld)) {
                return true;
            }
        }

        foreach (self::RESERVED_EXAMPLE_DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }

    private static function resolvesToPublicAddresses(string $host): bool
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];

        if (is_array($records)) {
            foreach ($records as $record) {
                foreach (['ip', 'ipv6'] as $field) {
                    if (isset($record[$field]) && is_string($record[$field])) {
                        $addresses[] = $record[$field];
                    }
                }
            }
        }

        if ($addresses === []) {
            $fallback = @gethostbynamel($host);
            $addresses = is_array($fallback) ? $fallback : [];
        }

        if ($addresses === []) {
            return false; // fail closed
        }

        foreach ($addresses as $address) {
            if (self::isPrivateIp((string) $address)) {
                return false;
            }
        }

        return true;
    }

    private static function isPrivateIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
