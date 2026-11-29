<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'employment_type')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->string('employment_type', 24)->default('full_time')->after('status');
            });
        }

        Schema::create('employee_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('event_type', 32);
            $table->date('effective_from');
            $table->json('from_state')->nullable();
            $table->json('to_state')->nullable();
            $table->string('order_no', 64)->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('event_id', 64)->nullable();
            $table->char('payload_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'event_id']);
            $table->index(['company_id', 'employee_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_history');

        if (Schema::hasColumn('employees', 'employment_type')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->dropColumn('employment_type');
            });
        }
    }
};
