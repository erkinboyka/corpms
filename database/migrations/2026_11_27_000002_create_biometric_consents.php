<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P0-4: единая запись согласия на обработку биометрии.
     *
     * История сохраняется: выдача создаёт новую активную запись, отзыв
     * закрывает предыдущую. Версия политики фиксируется в самой записи —
     * старое согласие не даёт права после обновления политики.
     */
    public function up(): void
    {
        Schema::create('biometric_consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('policy_version', 32);
            $table->enum('status', ['active', 'revoked'])->default('active');
            $table->timestamp('granted_at');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 32)->default('admin');
            $table->string('evidence_ref', 255)->nullable();
            $table->text('note')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'employee_id', 'status']);
            $table->index(['employee_id', 'policy_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_consents');
    }
};
