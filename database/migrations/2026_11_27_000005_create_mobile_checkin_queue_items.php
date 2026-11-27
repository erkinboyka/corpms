<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-1: durable-очередь офлайн-отметок.
 *
 * Уникальность (company_id, event_uuid) — граница идемпотентности повторной
 * отправки. Перезапись табеля при конфликте запрещена: статус конфликта
 * фиксируется здесь же, без вызова AttendanceService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_checkin_queue_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('event_uuid', 64);
            $table->enum('direction', ['in', 'out']);
            $table->timestamp('occurred_at');
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->decimal('accuracy', 8, 2)->nullable();
            $table->foreignId('kiosk_device_id')->nullable()->constrained('biometric_devices')->nullOnDelete();
            $table->enum('status', ['pending', 'synced', 'conflict', 'rejected'])->default('pending');
            $table->string('conflict_reason', 120)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Один и тот же UUID в разных компаниях — разные события.
            $table->unique(['company_id', 'event_uuid'], 'mobile_checkin_company_event_uuid_unique');
            $table->index(['company_id', 'employee_id', 'status'], 'mobile_checkin_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_checkin_queue_items');
    }
};
