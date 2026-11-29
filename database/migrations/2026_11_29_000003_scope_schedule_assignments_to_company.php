<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('schedule_assignments', 'company_id')) {
            return;
        }

        Schema::table('schedule_assignments', function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id')->nullable()->after('id');
            $table->index(['company_id', 'employee_id', 'effective_from']);
        });

        DB::table('schedule_assignments')
            ->select(['id', 'employee_id'])
            ->whereNull('company_id')
            ->orderBy('id')
            ->chunkById(200, function ($assignments): void {
                foreach ($assignments as $assignment) {
                    $companyId = DB::table('employees')->where('id', $assignment->employee_id)->value('company_id');
                    if ($companyId !== null) {
                        DB::table('schedule_assignments')->where('id', $assignment->id)->update(['company_id' => $companyId]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('schedule_assignments', 'company_id')) {
            return;
        }

        Schema::table('schedule_assignments', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'employee_id', 'effective_from']);
            $table->dropColumn('company_id');
        });
    }
};
