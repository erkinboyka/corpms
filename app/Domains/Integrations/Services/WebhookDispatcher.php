<?php

declare(strict_types=1);

namespace App\Domains\Integrations\Services;

use App\Domains\Audit\Services\AuditService;
use App\Domains\Integrations\Jobs\DeliverWebhook;
use App\Models\PayrollPeriod;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Shared\Enums\PayrollPeriodStatus;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * P2-2: исходящие подписанные webhook'и.
 *
 * Envelope полностью совместим с проверкой BumiWebhookVerifier:
 * HMAC-SHA256 по «timestamp \n nonce \n raw body», окно свежести 300 сек,
 * nonce одноразовый в течение 660 сек. Ни secret, ни адрес в логи не пишутся.
 */
final class WebhookDispatcher
{
    public const EVENTS = ['payroll.approved', 'payroll.paid'];

    public const HEADER_TIMESTAMP = 'X-CorpMS-Timestamp';

    public const HEADER_NONCE = 'X-CorpMS-Nonce';

    public const HEADER_SIGNATURE = 'X-CorpMS-Signature';

    public const TIMESTAMP_WINDOW_SECONDS = 300;

    public const REPLAY_TTL_SECONDS = 660;

    public function __construct(protected AuditService $audit) {}

    /**Вызывается из слушателя изменения статуса PayrollPeriod (только approve/pay). */
    public function payrollStatusChanged(PayrollPeriod $period): void
    {
        if (! $period->wasChanged('status')) {
            return;
        }

        $event = match ($period->status) {
            PayrollPeriodStatus::Approved => 'payroll.approved',
            PayrollPeriodStatus::Paid => 'payroll.paid',
            default => null,
        };
        if ($event === null) {
            return;
        }

        $companyId = (int) $period->company_id;

        WebhookSubscription::query()
            ->where('company_id', $companyId)
            ->where('enabled', true)
            ->get()
            ->filter(fn (WebhookSubscription $subscription): bool => $subscription->supports($event))
            ->each(function (WebhookSubscription $subscription) use ($period, $event, $companyId): void {
                $timestamp = $period->updated_at?->getTimestamp() ?? now()->getTimestamp();
                $eventId = 'evt_'.$subscription->id.'_'.$period->id.'_'.$event.'_'.$timestamp;

                if (WebhookDelivery::query()->where('event_id', $eventId)->exists()) {
                    return;
                }

                $payload = [
                    'event' => $event,
                    'event_id' => $eventId,
                    'created_at' => $period->updated_at?->toIso8601String() ?? now()->toIso8601String(),
                    'data' => [
                        'payroll_period' => [
                            'id' => $period->id,
                            'period_start' => $period->period_start->toDateString(),
                            'period_end' => $period->period_end->toDateString(),
                            'status' => $period->status->value,
                            'gross_amount' => number_format((float) $period->gross_amount, 2, '.', ''),
                            'net_amount' => number_format((float) $period->net_amount, 2, '.', ''),
                        ],
                    ],
                ];

                $delivery = WebhookDelivery::query()->create([
                    'company_id' => $companyId,
                    'subscription_id' => $subscription->id,
                    'event' => $event,
                    'event_id' => $eventId,
                    'payload' => $payload,
                    'status' => 'queued',
                    'attempts' => 0,
                ]);

                DeliverWebhook::dispatch($delivery->id);

                $this->audit->log(null, 'webhook.dispatched', 'webhook_delivery', $delivery->id, null, [
                    'event' => $event,
                    'subscription_id' => $subscription->id,
                    'company_id' => $companyId,
                ], null, $companyId);
            });
    }

    /** Успешная/неуспешная попытка доставки; вызывается заданием. */
    public function deliver(int $deliveryId): void
    {
        $delivery = WebhookDelivery::query()->with('subscription')->findOrFail($deliveryId);
        if ($delivery->status === 'delivered') {
            return;
        }

        $subscription = $delivery->subscription;
        if ($subscription === null) {
            throw new RuntimeException('Webhook subscription is unavailable');
        }

        $secret = $subscription->secret();
        $body = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->getTimestamp();
        $nonce = 'corpms_'.bin2hex(random_bytes(16));
        $signature = self::sign($secret, $timestamp, $nonce, $body);

        $delivery->increment('attempts');
        $attempts = (int) $delivery->fresh()->attempts;

        try {
            /** @var Response $response */
            $response = Http::timeout((int) config('integrations.webhook.timeout', 8))
                ->withoutRedirecting()
                ->withHeaders([
                    self::HEADER_TIMESTAMP => $timestamp,
                    self::HEADER_NONCE => $nonce,
                    self::HEADER_SIGNATURE => $signature,
                ])
                ->withBody($body, 'application/json')
                ->post($subscription->url);
        } catch (Throwable $exception) {
            $this->setFailure($delivery, $attempts, 'network error');

            throw new RuntimeException('Webhook delivery failed: network error', 0, $exception);
        }

        if (! $response->successful()) {
            $status = $response->status();
            $this->setFailure($delivery, $attempts, 'HTTP '.$status);

            // Тело ответа намеренно не сохраняем: оно может содержать secret/токены.
            throw new RuntimeException('Webhook delivery failed: HTTP '.$status);
        }

        $delivery->forceFill([
            'status' => 'delivered',
            'response_status' => $response->status(),
            'error' => null,
            'delivered_at' => now(),
        ])->save();

        $this->audit->log(null, 'webhook.delivered', 'webhook_delivery', $delivery->id, null, [
            'event' => $delivery->event,
            'response_status' => $response->status(),
            'company_id' => (int) $delivery->company_id,
        ], null, (int) $delivery->company_id);
    }

    public function finalizeFailure(int $deliveryId, string $message): void
    {
        $delivery = WebhookDelivery::query()->find($deliveryId);
        if ($delivery === null || $delivery->status === 'delivered') {
            return;
        }

        $delivery->forceFill([
            'status' => 'failed',
            'error' => mb_substr($message, 0, 255),
        ])->save();

        $this->audit->log(null, 'webhook.failed', 'webhook_delivery', $deliveryId, null, [
            'event' => $delivery->event,
            'company_id' => (int) $delivery->company_id,
        ], null, (int) $delivery->company_id);
    }

    /**
     * Зеркальная проверка envelope для приёмника: та же формула HMAC и окна,
     * что у BumiWebhookVerifier, плюс одноразовый nonce.
     *
     * @param  array<string, string>  $headers
     */
    public function verifyEnvelope(WebhookSubscription $subscription, array $headers, string $body): bool
    {
        $timestamp = trim((string) ($headers[self::HEADER_TIMESTAMP] ?? $headers[strtolower(self::HEADER_TIMESTAMP)] ?? ''));
        $nonce = trim((string) ($headers[self::HEADER_NONCE] ?? $headers[strtolower(self::HEADER_NONCE)] ?? ''));
        $signature = trim((string) ($headers[self::HEADER_SIGNATURE] ?? $headers[strtolower(self::HEADER_SIGNATURE)] ?? ''));

        if (preg_match('/^\d{9,10}$/', $timestamp) !== 1
            || preg_match('/^[A-Za-z0-9_-]{16,128}$/', $nonce) !== 1
            || ! str_starts_with($signature, 'sha256=')) {
            return false;
        }
        if (abs(now()->getTimestamp() - (int) $timestamp) > self::TIMESTAMP_WINDOW_SECONDS) {
            return false;
        }

        if (! hash_equals(self::sign($subscription->secret(), $timestamp, $nonce, $body), $signature)) {
            return false;
        }

        $nonceKey = 'integrations:webhook:nonce:'.$subscription->id.':'.hash('sha256', $nonce);

        return Cache::add($nonceKey, 1, self::REPLAY_TTL_SECONDS);
    }

    public static function sign(string $secret, string $timestamp, string $nonce, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp."\n".$nonce."\n".$body, $secret);
    }

    private function setFailure(WebhookDelivery $delivery, int $attempts, string $error): void
    {
        $max = max(1, (int) config('integrations.webhook.max_attempts', 3));
        $delivery->forceFill([
            'status' => $attempts >= $max ? 'failed' : 'retrying',
            'error' => mb_substr($error, 0, 255),
        ])->save();

        if ($attempts >= $max) {
            $this->audit->log(null, 'webhook.failed', 'webhook_delivery', $delivery->id, null, [
                'event' => $delivery->event,
                'company_id' => (int) $delivery->company_id,
            ], null, (int) $delivery->company_id);
        }
    }
}
