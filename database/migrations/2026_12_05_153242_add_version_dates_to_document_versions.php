<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, array{
     *     documents: string,
     *     versions: string,
     *     foreign_key: string,
     *     legacy_dates: array<string, string>
     * }>
     */
    private const DOCUMENT_TABLES = [
        [
            'documents' => 'company_documents',
            'versions' => 'company_document_versions',
            'foreign_key' => 'company_document_id',
            'legacy_dates' => ['expires_at' => 'expires_at'],
        ],
        [
            'documents' => 'company_employee_documents',
            'versions' => 'company_employee_document_versions',
            'foreign_key' => 'company_employee_document_id',
            'legacy_dates' => ['expires_at' => 'expires_at'],
        ],
        [
            'documents' => 'company_machinery_documents',
            'versions' => 'company_machinery_document_versions',
            'foreign_key' => 'company_machinery_document_id',
            'legacy_dates' => [
                'issued_at' => 'issued_at',
                'expires_at' => 'expires_at',
            ],
        ],
        [
            'documents' => 'company_tooling_documents',
            'versions' => 'company_tooling_document_versions',
            'foreign_key' => 'company_tooling_document_id',
            'legacy_dates' => [
                'issued_at' => 'issued_at',
                'expires_at' => 'expires_at',
            ],
        ],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (self::DOCUMENT_TABLES as $tables) {
            $addIssuedAt = ! Schema::hasColumn($tables['versions'], 'issued_at');
            $addExpiresAt = ! Schema::hasColumn($tables['versions'], 'expires_at');

            if ($addIssuedAt || $addExpiresAt) {
                Schema::table($tables['versions'], function (Blueprint $table) use ($addIssuedAt, $addExpiresAt): void {
                    if ($addIssuedAt) {
                        $table->date('issued_at')->nullable();
                    }

                    if ($addExpiresAt) {
                        $table->date('expires_at')->nullable();
                    }
                });
            }

            $this->copyLegacyDatesToCurrentVersion($tables);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::DOCUMENT_TABLES as $tables) {
            $this->copyCurrentVersionDatesToLegacyDocument($tables);

            $dropIssuedAt = Schema::hasColumn($tables['versions'], 'issued_at');
            $dropExpiresAt = Schema::hasColumn($tables['versions'], 'expires_at');

            if ($dropIssuedAt || $dropExpiresAt) {
                Schema::table($tables['versions'], function (Blueprint $table) use ($dropIssuedAt, $dropExpiresAt): void {
                    $columns = [];

                    if ($dropIssuedAt) {
                        $columns[] = 'issued_at';
                    }

                    if ($dropExpiresAt) {
                        $columns[] = 'expires_at';
                    }

                    $table->dropColumn($columns);
                });
            }
        }
    }

    /**
     * @param  array{
     *     documents: string,
     *     versions: string,
     *     foreign_key: string,
     *     legacy_dates: array<string, string>
     * }  $tables
     */
    private function copyLegacyDatesToCurrentVersion(array $tables): void
    {
        DB::table($tables['documents'])
            ->orderBy('id')
            ->chunkById(100, function ($documents) use ($tables): void {
                foreach ($documents as $document) {
                    $legacyDates = [];

                    foreach ($tables['legacy_dates'] as $legacyColumn => $versionColumn) {
                        $legacyDates[$legacyColumn] = $document->{$legacyColumn};
                    }

                    if (collect($legacyDates)->every(fn ($date): bool => $date === null)) {
                        continue;
                    }

                    $currentVersion = DB::table($tables['versions'])
                        ->where($tables['foreign_key'], $document->id)
                        ->where('is_current', true)
                        ->orderByDesc('version')
                        ->orderByDesc('id')
                        ->first();

                    if ($currentVersion === null) {
                        Log::warning('Legacy document dates were retained because no current version exists.', [
                            'document_table' => $tables['documents'],
                            'document_id' => $document->id,
                            'dates' => $legacyDates,
                        ]);

                        continue;
                    }

                    foreach ($tables['legacy_dates'] as $legacyColumn => $versionColumn) {
                        if ($legacyDates[$legacyColumn] === null || $currentVersion->{$versionColumn} !== null) {
                            continue;
                        }

                        DB::table($tables['versions'])
                            ->where('id', $currentVersion->id)
                            ->whereNull($versionColumn)
                            ->update([$versionColumn => $legacyDates[$legacyColumn]]);
                    }
                }
            });
    }

    /**
     * @param  array{
     *     documents: string,
     *     versions: string,
     *     foreign_key: string,
     *     legacy_dates: array<string, string>
     * }  $tables
     */
    private function copyCurrentVersionDatesToLegacyDocument(array $tables): void
    {
        DB::table($tables['documents'])
            ->orderBy('id')
            ->chunkById(100, function ($documents) use ($tables): void {
                foreach ($documents as $document) {
                    $currentVersion = DB::table($tables['versions'])
                        ->where($tables['foreign_key'], $document->id)
                        ->where('is_current', true)
                        ->orderByDesc('version')
                        ->orderByDesc('id')
                        ->first();

                    if ($currentVersion === null) {
                        continue;
                    }

                    $legacyDates = [];

                    foreach ($tables['legacy_dates'] as $legacyColumn => $versionColumn) {
                        if ($currentVersion->{$versionColumn} !== null) {
                            $legacyDates[$legacyColumn] = $currentVersion->{$versionColumn};
                        }
                    }

                    if ($legacyDates !== []) {
                        DB::table($tables['documents'])
                            ->where('id', $document->id)
                            ->update($legacyDates);
                    }
                }
            });
    }
};
