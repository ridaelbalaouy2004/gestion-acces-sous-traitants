<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('company_machinery', function (Blueprint $table): void {
            $table->unique(['company_id', 'serial_number'], 'cm_company_serial_uq');
        });

        Schema::table('company_toolings', function (Blueprint $table): void {
            $table->unique(['company_id', 'serial_number'], 'ct_company_serial_uq');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_toolings', function (Blueprint $table): void {
            $table->dropUnique('ct_company_serial_uq');
        });

        Schema::table('company_machinery', function (Blueprint $table): void {
            $table->dropUnique('cm_company_serial_uq');
        });
    }
};
