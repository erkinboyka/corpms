<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Support\OutboundEndpointGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * FIN-02: курсы валют из внешнего HTTP-источника. Конвертация — только в базовую
 * валюту компании; валюты у legacy-документов (счета, бюджеты) не выдумываются.
 *
 * Договор источника (жёстко проверяется):
 *   GET {CORPMS_FX_ENDPOINT}?date=YYYY-MM-DD&base=USD&quote=TJS
 *   заголовок X-Api-Key, если задан CORPMS_FX_API_KEY;
 *   HTTP 2xx + JSON ровно с четырьмя полями:
 *   {"date":"2026-11-28","base":"USD","quote":"TJS","rate":12.3456}
 *
 * date — точная дата запроса (Y-m-d), base/quote — точные заглавные коды ISO,
 * rate — положительное конечное JSON-число (не строка). Любой иной ответ,
 * сетевая ошибка, не-2xx, неразрешённый хост или выключенный fx => null.
 * Кэшируются только успешные корректные курсы по (компания, дата, пара, адрес);
 * просроченных/других дат подстановки нет — при отсутствии курса UI покажет «—».
 */
final class ExchangeRateService
{
    private const CACHE_PREFIX = 'fx:rate:v1';

    public function rate(string $from, string $to, string $date, int $companyId): ?float
    {
        try {
            $from = strtoupper(trim($from));
            $to = strtoupper(trim($to));
            $date = trim($date);

            if (! $this->isCurrencyCode($from) || ! $this->isCurrencyCode($to)
                || ! $this->isIsoDate($date) || $companyId <= 0) {
                return null;
            }

            // Тождественная валюта — не запрос к провайдеру и не «курс 1» из кэша.
            if ($from === $to) {
                return 1.0;
            }

            if ((bool) config('fx.enabled', false) !== true) {
                return null;
            }

            $endpoint = trim((string) config('fx.endpoint', ''));
            $allowedHosts = config('fx.allowed_hosts', []);
            if ($endpoint === '' || ! is_array($allowedHosts) || $allowedHosts === []
                || ! OutboundEndpointGuard::isAllowed($endpoint, $allowedHosts)) {
                return null;
            }

            // Ключ чистый (определён аргументами) и разделит тенантов/источники.
            $key = self::CACHE_PREFIX.':company'.$companyId.':'.$from.'-'.$to.':'.$date.':'.substr(sha1($endpoint), 0, 12);
            $cached = Cache::get($key);
            if (is_float($cached) && is_finite($cached) && $cached > 0) {
                return $cached;
            }

            $rate = $this->fetch($endpoint, $from, $to, $date);
            if ($rate !== null) {
                Cache::put($key, $rate, max(1, (int) config('fx.cache_ttl', 3600)));
            }

            return $rate;
        } catch (Throwable) {
            return null;
        }
    }

    public function convert(float $amount, string $from, string $to, string $date, int $companyId): ?float
    {
        try {
            if (! is_finite($amount)) {
                return null;
            }

            $rate = $this->rate($from, $to, $date, $companyId);

            return $rate === null ? null : round($amount * $rate, 2);
        } catch (Throwable) {
            return null;
        }
    }

    private function fetch(string $endpoint, string $from, string $to, string $date): ?float
    {
        $request = Http::timeout(max(1, (int) config('fx.timeout', 5)))
            ->withoutRedirecting()
            ->acceptJson();

        $apiKey = trim((string) config('fx.api_key', ''));
        if ($apiKey !== '') {
            $request = $request->withHeaders(['X-Api-Key' => $apiKey]);
        }

        $response = $request->get($endpoint, ['date' => $date, 'base' => $from, 'quote' => $to]);
        if (! $response->successful()) {
            return null;
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return null;
        }

        $actualKeys = array_keys($payload);
        $expectedKeys = ['date', 'base', 'quote', 'rate'];
        sort($actualKeys);
        sort($expectedKeys);
        if ($actualKeys !== $expectedKeys) {
            return null;
        }

        if (! is_string($payload['date']) || $payload['date'] !== $date
            || ! is_string($payload['base']) || $payload['base'] !== $from
            || ! is_string($payload['quote']) || $payload['quote'] !== $to) {
            return null;
        }

        $rate = $payload['rate'];
        if ((! is_int($rate) && ! is_float($rate)) || ! is_finite((float) $rate) || (float) $rate <= 0) {
            return null;
        }

        return (float) $rate;
    }

    private function isCurrencyCode(string $code): bool
    {
        return preg_match('/^[A-Z]{3}$/', $code) === 1;
    }

    private function isIsoDate(string $date): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return false;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $date)->format('Y-m-d') === $date;
    }
}
