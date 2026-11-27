<?php

declare(strict_types=1);

namespace App\Domains\Integrations\Jobs;

use App\Domains\Integrations\Services\WebhookDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** P2-2: одна доставка = одна запись webhook_deliveries и до 3 попыток. */
final class DeliverWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries;

    public function __construct(public int $deliveryId)
    {
        $this->tries = max(1, (int) config('integrations.webhook.max_attempts', 3));
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [5, 30, 120];
    }

    public function handle(WebhookDispatcher $dispatcher): void
    {
        $dispatcher->deliver($this->deliveryId);
    }

    public function failed(Throwable $exception): void
    {
        // Сообщение exception может содержать адрес/секрет — в журнал пишем
        // только факт исчерпания попыток.
        app(WebhookDispatcher::class)->finalizeFailure(
            $this->deliveryId,
            __('Webhook delivery failed after :n attempts', ['n' => $this->tries]),
        );
    }
}
