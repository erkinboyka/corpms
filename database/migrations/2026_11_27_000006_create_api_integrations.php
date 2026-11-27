<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-2a: публичный версионированный API и исходящие webhook'и.
 *
 * Токены хранятся только хэшем; подпись webhook'а шифруется в БД и
 * возвращается клиенту один раз при создании/ротации.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('name', 120);
            // Префикс только для отображения: сам токен в БД не хранится.
            $table->string('token_prefix', 24);
            $table->string('token_hash', 64)->unique();
            $table->json('abilities');
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'revoked_at'], 'api_tokens_company_revoked_idx');
        });

        Schema::create('api_idempotency_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('api_token_id')->nullable()->constrained('api_tokens')->nullOnDelete();
            $table->string('key', 255);
            $table->string('request_hash', 64);
            $table->unsignedSmallInteger('response_status');
            $table->json('response_body');
            $table->timestamps();

            // Один и тот же ключ в разных компаниях — разные записи.
            $table->unique(['company_id', 'key'], 'api_idempotency_company_key_unique');
        });

        Schema::create('webhook_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->string('url', 2048);
            $table->json('events');
            $table->boolean('enabled')->default(true);
            $table->text('secret_encrypted');
            $table->timestamp('secret_rotated_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'enabled'], 'webhook_subscriptions_company_enabled_idx');
        });

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained('webhook_subscriptions')->cascadeOnDelete();
            $table->string('event', 80);
            $table->string('event_id', 80);
            $table->json('payload');
            $table->string('status', 20)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique('event_id', 'webhook_deliveries_event_id_unique');
            $table->index(['subscription_id', 'status'], 'webhook_deliveries_subscription_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_subscriptions');
        Schema::dropIfExists('api_idempotency_keys');
        Schema::dropIfExists('api_tokens');
    }
};
