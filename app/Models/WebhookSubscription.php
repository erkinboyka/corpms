<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;
use Throwable;

/**
 * P2-2: подписка на исходящие события. Секрет шифруется в БД и возвращается
 * только при создании/ротации; в лог и ответы он не попадает.
 */
class WebhookSubscription extends Model
{
    protected $table = 'webhook_subscriptions';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'enabled' => 'boolean',
            'secret_rotated_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'subscription_id');
    }

    public function secret(): string
    {
        try {
            $secret = decrypt((string) $this->secret_encrypted);
        } catch (Throwable) {
            throw new RuntimeException('Webhook secret is unavailable');
        }

        return (string) $secret;
    }

    /** @param list<string> $events */
    public function supports(string $event): bool
    {
        return $this->enabled && in_array($event, $this->events ?? [], true);
    }
}
