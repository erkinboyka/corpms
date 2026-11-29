<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FIN-02: базовая валюта компании — единственная валюта консолидации.
     * Юрлица/филиалы пока не моделируются, поэтому legacy-строки получают TJS.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('base_currency', 3)->default('TJS')->after('timezone');
        });

        DB::table('companies')
            ->whereNull('base_currency')
            ->orWhere('base_currency', '')
            ->update(['base_currency' => 'TJS']);

        DB::table('companies')->update(['base_currency' => DB::raw('UPPER(base_currency)')]);
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('base_currency');
        });
    }
};
