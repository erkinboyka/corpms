<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Models\BumiChannel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Проверка подписи/секрета входящих webhook'ов Bumi.
 *
 * Три слоя защиты (OWASP Webhook Security Cheat Sheet):
 *  1. собственный секрет/подпись провайдера — constant-time;
 *  2. при наличии Bumi-envelope — HMAC(timestamp, nonce, body) и окно свежести;
 *  3. для всех POST — одноразовый отпечаток запроса (replay window).
 *
 * Envelope-заголовки необязательны, чтобы не ломать провайдеров, которые
 * умеют только свою подпись. Если хотя бы один из них прислан, подпись
 * проверяется строго: неверный timestamp/nonce/HMAC отклоняет запрос.
 * Ни один секрет не пишется в лог и не попадает в ответ.
 */
final class BumiWebhookVerifier
{
    /** Допустимое расхождение часов между отправителем и сервером. */
    public const TIMESTAMP_WINDOW_SECONDS = 300;

    /** Должно быть >= 2 × окно свежести: старый nonce не сможет вернуться. */
    public const REPLAY_TTL_SECONDS = 660;

    public const HEADER_TIMESTAMP = 'X-Bumi-Timestamp';

    public const HEADER_NONCE = 'X-Bumi-Nonce';

    public const HEADER_SIGNATURE = 'X-Bumi-Signature';

    public function telegram(BumiChannel $channel, Request $request): bool
    {
        $secret = $channel->credential('webhook_secret');
        $provided = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if (! $this->nativeSecret($secret, $provided) || ! $this->envelopeIfPresent($secret, $request)) {
            return false;
        }

        return $this->consumeOnce($channel, $request, 'telegram:'.$provided);
    }

    public function meta(BumiChannel $channel, Request $request): bool
    {
        $secret = $channel->credential('app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        $nativeValid = $secret !== ''
            && $signature !== ''
            && str_starts_with($signature, 'sha256=')
            && hash_equals(
                'sha256='.hash_hmac('sha256', $request->getContent(), $secret),
                $signature,
            );

        // Подписанный envelope может прийти вместо нативной подписи Meta —
        // например, от нашего прокси, который добавляет timestamp и nonce.
        if ($this->hasEnvelope($request)) {
            if (! $this->verifyEnvelope($secret, $request)) {
                return false;
            }
        } elseif (! $nativeValid) {
            return false;
        }

        return $this->consumeOnce($channel, $request, 'meta:'.$signature);
    }

    /** GET-вызов Meta App Dashboard: challenger возвращается только при верном verify_token. */
    public function metaChallenge(BumiChannel $channel, Request $request): ?string
    {
        $configured = $channel->credential('verify_token');
        $mode = (string) $request->query('hub_mode', $request->query('mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('challenge', ''));

        if ($configured === '' || ! hash_equals($configured, $token) || $mode !== 'subscribe' || $challenge === '') {
            return null;
        }

        return mb_substr($challenge, 0, 255);
    }

    /**
     * Green API присылает токен в заголовке или параметре webhook_token.
     * Параметр допустим для совместимости с панелью провайдера — сам канал
     * уже идентифицируется публичным токеном в пути.
     */
    public function greenApi(BumiChannel $channel, Request $request): bool
    {
        $secret = $channel->credential('webhook_secret');
        $provided = (string) $request->header('X-Green-API-Token', $request->query('webhook_token', $request->query('token', '')));

        if (! $this->nativeSecret($secret, $provided) || ! $this->envelopeIfPresent($secret, $request)) {
            return false;
        }

        return $this->consumeOnce($channel, $request, 'greenapi:'.$provided);
    }

    /** Простой секретный header: пустой секрет = канал не настроен. */
    private function nativeSecret(string $secret, string $provided): bool
    {
        return $secret !== '' && $provided !== '' && hash_equals($secret, $provided);
    }

    /** Envelope обязателен к корректности, если провайдер/прокси его прислал. */
    private function envelopeIfPresent(string $secret, Request $request): bool
    {
        return ! $this->hasEnvelope($request) || $this->verifyEnvelope($secret, $request);
    }

    private function hasEnvelope(Request $request): bool
    {
        return $request->hasHeader(self::HEADER_TIMESTAMP)
            || $request->hasHeader(self::HEADER_NONCE)
            || $request->hasHeader(self::HEADER_SIGNATURE);
    }

    /**
     * HMAC считается по «timestamp \n nonce \n raw body» — подмена любого
     * из трёх компонентов ломает подпись. Проверка окна — до сравнения HMAC.
     */
    private function verifyEnvelope(string $secret, Request $request): bool
    {
        $timestamp = trim((string) $request->header(self::HEADER_TIMESTAMP, ''));
        $nonce = trim((string) $request->header(self::HEADER_NONCE, ''));
        $signature = trim((string) $request->header(self::HEADER_SIGNATURE, ''));

        if ($secret === ''
            || preg_match('/^\d{9,10}$/', $timestamp) !== 1
            || preg_match('/^[A-Za-z0-9_-]{16,128}$/', $nonce) !== 1
            || ! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        if (abs(now()->getTimestamp() - (int) $timestamp) > self::TIMESTAMP_WINDOW_SECONDS) {
            return false;
        }

        $expected = 'sha256='.hash_hmac(
            'sha256',
            $timestamp."\n".$nonce."\n".$request->getContent(),
            $secret,
        );

        return hash_equals($expected, $signature);
    }

    /**
     * Одноразовый отпечаток: повтор той же подписи/тела в окне отклоняется.
     * public_token входит в ключ — после ротации старые отпечатки не действуют.
     */
    private function consumeOnce(BumiChannel $channel, Request $request, string $nativeMaterial): bool
    {
        // Для подписанного envelope уникальным является именно HMAC — он
        // включает timestamp и nonce, поэтому разные попытки не коллидируют.
        $material = $this->hasEnvelope($request)
            ? 'envelope:'.(string) $request->header(self::HEADER_SIGNATURE, '')
            : $nativeMaterial;

        $fingerprint = hash('sha256', implode("\n", [
            (string) $channel->id,
            (string) $channel->public_token,
            $material,
            $request->getContent(),
        ]));

        if (! Cache::add('bumi:webhook:replay:'.$fingerprint, 1, self::REPLAY_TTL_SECONDS)) {
            return false;
        }

        if ($this->hasEnvelope($request)) {
            $nonce = (string) $request->header(self::HEADER_NONCE, '');
            $nonceKey = 'bumi:webhook:nonce:'.$channel->id.':'.hash('sha256', $nonce);
            if (! Cache::add($nonceKey, 1, self::REPLAY_TTL_SECONDS)) {
                return false;
            }
        }

        return true;
    }
}
