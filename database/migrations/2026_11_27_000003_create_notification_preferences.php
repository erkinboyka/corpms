<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1-3: пользовательские настройки доставки уведомлений и очередь дайджестов.
 *
 * type = '*' — правила по умолчанию для канала. Конкретный тип имеет приоритет.
 * Критические типы (OTP, блокировка 2FA) настройками не перекрываются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('channel', 16);
            // '*' вместо NULL: уникальный индекс должен работать и в MySQL,
            // где несколько NULL в unique-индексе не считаются дублями.
            $table->string('type', 64)->default('*');
            $table->boolean('enabled')->default(true);
            $table->string('digest_mode', 16)->default('instant'); // instant / daily
            $table->string('quiet_from', 5)->nullable();           // H:i
            $table->string('quiet_to', 5)->nullable();             // H:i
            $table->timestamp('muted_until')->nullable();
            $table->string('timezone_override', 64)->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'channel', 'type'], 'notif_pref_employee_channel_type_unique');
            $table->index('employee_id', 'notif_pref_employee_idx');
        });

        Schema::create('notification_digest_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('type', 64);
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->timestamp('available_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['employee_id', 'channel', 'available_at'], 'notif_digest_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_digest_items');
        Schema::dropIfExists('notification_preferences');
    }
};
