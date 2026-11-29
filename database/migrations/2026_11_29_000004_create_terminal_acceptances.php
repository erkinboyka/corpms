<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terminal_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->constrained('biometric_devices')->cascadeOnDelete();
            $table->string('serial_number', 64);
            $table->string('status', 16)->default('accepted');
            $table->json('checklist');
            $table->text('notes')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->string('event_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'event_id']);
            $table->index(['company_id', 'device_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terminal_acceptances');
    }
};
