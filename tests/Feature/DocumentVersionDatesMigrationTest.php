<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DocumentVersionDatesMigrationTest extends TestCase
{
    public function test_backfills_dates_to_current_versions_without_creating_versions_and_rolls_back(): void
    {
        $connectionName = 'document_version_dates_test';
        $previousConnection = DB::getDefaultConnection();
        config([
            "database.connections.{$connectionName}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge($connectionName);
        DB::setDefaultConnection($connectionName);

        try {
            $this->createLegacyDateTables();
            $this->insertLegacyRecords();

            $migration = require database_path('migrations/2026_12_05_153242_add_version_dates_to_document_versions.php');
            $migration->up();

            $this->assertSame('2025-01-02', DB::table('company_document_versions')->where('id', 1)->value('expires_at'));
            $this->assertNull(DB::table('company_document_versions')->where('id', 2)->value('expires_at'));
            $this->assertSame('2025-02-03', DB::table('company_employee_document_versions')->where('id', 1)->value('expires_at'));
            $this->assertSame('2024-03-04', DB::table('company_machinery_document_versions')->where('id', 1)->value('issued_at'));
            $this->assertSame('2026-04-05', DB::table('company_machinery_document_versions')->where('id', 1)->value('expires_at'));
            $this->assertSame('2024-05-06', DB::table('company_tooling_document_versions')->where('id', 1)->value('issued_at'));
            $this->assertSame('2026-06-07', DB::table('company_tooling_document_versions')->where('id', 1)->value('expires_at'));
            $this->assertSame(2, DB::table('company_document_versions')->count());
            $this->assertSame('2025-02-03', DB::table('company_documents')->where('id', 2)->value('expires_at'));

            DB::table('company_document_versions')->where('id', 1)->update(['expires_at' => '2030-01-01']);
            DB::table('company_documents')->where('id', 1)->update(['expires_at' => '2031-01-01']);
            $migration->up();

            $this->assertSame('2030-01-01', DB::table('company_document_versions')->where('id', 1)->value('expires_at'));

            $migration->down();

            $this->assertFalse(Schema::hasColumn('company_document_versions', 'issued_at'));
            $this->assertFalse(Schema::hasColumn('company_document_versions', 'expires_at'));
            $this->assertSame('2030-01-01', DB::table('company_documents')->where('id', 1)->value('expires_at'));
            $this->assertSame('2025-02-03', DB::table('company_documents')->where('id', 2)->value('expires_at'));
            $this->assertSame('2024-03-04', DB::table('company_machinery_documents')->where('id', 1)->value('issued_at'));
        } finally {
            DB::setDefaultConnection($previousConnection);
            DB::purge($connectionName);
        }
    }

    private function createLegacyDateTables(): void
    {
        foreach ([
            'company_documents' => ['expires_at'],
            'company_employee_documents' => ['expires_at'],
            'company_machinery_documents' => ['issued_at', 'expires_at'],
            'company_tooling_documents' => ['issued_at', 'expires_at'],
        ] as $tableName => $dateColumns) {
            Schema::create($tableName, function (Blueprint $table) use ($dateColumns): void {
                $table->id();

                foreach ($dateColumns as $column) {
                    $table->date($column)->nullable();
                }
            });
        }

        foreach ([
            'company_document_versions' => 'company_document_id',
            'company_employee_document_versions' => 'company_employee_document_id',
            'company_machinery_document_versions' => 'company_machinery_document_id',
            'company_tooling_document_versions' => 'company_tooling_document_id',
        ] as $tableName => $foreignKey) {
            Schema::create($tableName, function (Blueprint $table) use ($foreignKey): void {
                $table->id();
                $table->unsignedBigInteger($foreignKey);
                $table->unsignedInteger('version');
                $table->boolean('is_current')->default(false);
            });
        }
    }

    private function insertLegacyRecords(): void
    {
        DB::table('company_documents')->insert([
            ['id' => 1, 'expires_at' => '2025-01-02'],
            ['id' => 2, 'expires_at' => '2025-02-03'],
        ]);
        DB::table('company_employee_documents')->insert([
            ['id' => 1, 'expires_at' => '2025-02-03'],
        ]);
        DB::table('company_machinery_documents')->insert([
            ['id' => 1, 'issued_at' => '2024-03-04', 'expires_at' => '2026-04-05'],
        ]);
        DB::table('company_tooling_documents')->insert([
            ['id' => 1, 'issued_at' => '2024-05-06', 'expires_at' => '2026-06-07'],
        ]);

        DB::table('company_document_versions')->insert([
            ['id' => 1, 'company_document_id' => 1, 'version' => 1, 'is_current' => true],
            ['id' => 2, 'company_document_id' => 1, 'version' => 2, 'is_current' => false],
        ]);
        DB::table('company_employee_document_versions')->insert([
            ['id' => 1, 'company_employee_document_id' => 1, 'version' => 1, 'is_current' => true],
        ]);
        DB::table('company_machinery_document_versions')->insert([
            ['id' => 1, 'company_machinery_document_id' => 1, 'version' => 1, 'is_current' => true],
        ]);
        DB::table('company_tooling_document_versions')->insert([
            ['id' => 1, 'company_tooling_document_id' => 1, 'version' => 1, 'is_current' => true],
        ]);
    }
}
