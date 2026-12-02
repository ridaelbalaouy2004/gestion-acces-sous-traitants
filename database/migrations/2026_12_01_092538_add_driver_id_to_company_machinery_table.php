<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_machinery', function (Blueprint $table) {
            $table->foreignId('driver_id')->nullable()
                ->constrained(table: 'company_employees', indexName: 'cm_driver_fk')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('company_machinery', function (Blueprint $table) {
            $table->dropForeign('cm_driver_fk');
            $table->dropColumn('driver_id');
        });
    }
};
