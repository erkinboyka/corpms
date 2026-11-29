<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_shifts', function (Blueprint $table): void {
            if (! Schema::hasColumn('schedule_shifts', 'is_night')) {
                $table->boolean('is_night')->default(false)->after('date');
            }
            if (! Schema::hasColumn('schedule_shifts', 'crosses_midnight')) {
                $table->boolean('crosses_midnight')->default(false)->after('is_night');
            }
        });
    }

    public function down(): void
    {
        Schema::table('schedule_shifts', function (Blueprint $table): void {
            $columns = [];
            if (Schema::hasColumn('schedule_shifts', 'crosses_midnight')) {
                $columns[] = 'crosses_midnight';
            }
            if (Schema::hasColumn('schedule_shifts', 'is_night')) {
                $columns[] = 'is_night';
            }
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
