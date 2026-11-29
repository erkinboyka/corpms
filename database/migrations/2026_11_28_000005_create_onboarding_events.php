<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ONB-01: явный replay-ключ для событий онбординга.
 *
 * Уникальность (company_id, event_id) защищает от параллельного повтора
 * start/run/retry/revoke; result хранит компактный ответ для повтора
 * без повторного выполнения побочных эффектов.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboarding_events', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('event_id', 120);
            $table->foreignId('flow_id')->nullable()->constrained('onboarding_flows')->cascadeOnDelete();
            $table->string('operation', 24);
            $table->string('step_key', 32)->nullable();
            $table->json('result')->nullable();
            $table->timestamp('replayed_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'event_id']);
            $table->index(['company_id', 'flow_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_events');
    }
};
