<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\User;
use App\Services\CompanyBulkEntryRowApprovalService;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyBulkEntrySchema;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CompanyBulkEntryArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_schema_requires_identifiers_and_normalizes_the_three_modules(): void
    {
        $schema = app(CompanyBulkEntrySchema::class);
        $documentTypes = [
            CompanyDocument::TYPE_LISTE_PERSONNEL,
            CompanyDocument::TYPE_LISTE_MATERIEL,
            CompanyDocument::TYPE_LISTE_OUTILLAGE,
        ];

        foreach ($documentTypes as $documentType) {
            $module = $schema->moduleForDocumentType($documentType);
            $definitions = $schema->definitionsForDocumentType($documentType);
            $rules = $schema->rules($module);

            $this->assertSame(array_keys($definitions), array_keys($rules));

            foreach ($definitions as $field => $definition) {
                $this->assertSame(in_array('required', $rules[$field], true), $definition['required']);
            }
        }

        $this->assertNotEmpty($schema->errors(CompanyBulkEntryBatch::MODULE_EMPLOYEES, [
            'last_name' => 'Doe',
            'first_name' => 'Jane',
            'position' => 'Technicienne',
        ]));
        $this->assertNotEmpty($schema->errors(CompanyBulkEntryBatch::MODULE_MACHINERY, [
            'designation' => 'Pelle',
            'category' => 'Terrassement',
        ]));
        $this->assertNotEmpty($schema->errors(CompanyBulkEntryBatch::MODULE_TOOLING, [
            'designation' => 'Perceuse',
            'category' => 'Électroportatif',
            'quantity' => 1,
        ]));

        foreach ([
            [CompanyBulkEntryBatch::MODULE_EMPLOYEES, 'cin', [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'position' => 'Technicienne',
            ]],
            [CompanyBulkEntryBatch::MODULE_MACHINERY, 'serial_number', [
                'designation' => 'Pelle',
                'category' => 'Terrassement',
            ]],
            [CompanyBulkEntryBatch::MODULE_TOOLING, 'serial_number', [
                'designation' => 'Perceuse',
                'category' => 'Électroportatif',
                'quantity' => 1,
            ]],
        ] as [$module, $identifier, $data]) {
            foreach ([null, '', '   '] as $emptyIdentifier) {
                $this->assertNotEmpty($schema->errors($module, [
                    ...$data,
                    $identifier => $emptyIdentifier,
                ]));
            }
        }

        $employee = $schema->validate(CompanyBulkEntryBatch::MODULE_EMPLOYEES, [
            'last_name' => ' Doe ',
            'first_name' => ' Jane ',
            'cin' => ' ab123456 ',
            'position' => ' Technicienne ',
        ]);
        $machinery = $schema->validate(CompanyBulkEntryBatch::MODULE_MACHINERY, [
            'designation' => 'Pelle',
            'category' => 'Terrassement',
            'serial_number' => ' eng-001 ',
        ]);
        $tooling = $schema->validate(CompanyBulkEntryBatch::MODULE_TOOLING, [
            'designation' => 'Perceuse',
            'category' => 'Électroportatif',
            'serial_number' => ' outil-001 ',
            'quantity' => '2.0',
        ]);

        $this->assertSame('AB123456', $employee['cin']);
        $this->assertSame('ENG-001', $machinery['serial_number']);
        $this->assertSame('OUTIL-001', $tooling['serial_number']);
        $this->assertSame('2', $tooling['quantity']);
    }

    public function test_approved_row_rejects_foreign_wrong_module_and_multiple_business_links(): void
    {
        $company = $this->makeCompany();
        $otherCompany = $this->makeCompany();
        $author = User::factory()->create();
        $batch = app(CompanyBulkEntryRowWorkflowService::class)->createBatch(
            $company,
            $author,
            CompanyBulkEntryBatch::MODULE_MACHINERY,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $row = app(CompanyBulkEntryRowWorkflowService::class)->createRow($batch, $author, [
            'designation' => 'Engin en attente',
            'category' => 'Transport',
            'serial_number' => 'LINK-001',
        ]);
        $sameCompanyMachinery = $company->machinery()->create([
            'designation' => 'Engin final',
            'category' => 'Transport',
            'serial_number' => 'LINK-002',
        ]);
        $foreignMachinery = $otherCompany->machinery()->create([
            'designation' => 'Engin étranger',
            'category' => 'Transport',
            'serial_number' => 'LINK-003',
        ]);
        $sameCompanyEmployee = $company->employees()->create([
            'first_name' => 'Amina',
            'last_name' => 'Amrani',
            'cin' => 'AB123456',
        ]);

        foreach ([
            [
                'status' => CompanyBulkEntryRow::STATUS_APPROVED,
                'company_machinery_id' => $foreignMachinery->getKey(),
            ],
            [
                'status' => CompanyBulkEntryRow::STATUS_APPROVED,
                'company_employee_id' => $sameCompanyEmployee->getKey(),
            ],
            [
                'status' => CompanyBulkEntryRow::STATUS_APPROVED,
                'company_employee_id' => $sameCompanyEmployee->getKey(),
                'company_machinery_id' => $sameCompanyMachinery->getKey(),
            ],
        ] as $invalidLinks) {
            try {
                $row->fresh()->forceFill($invalidLinks)->save();
                $this->fail('Invalid business-record links must not be persisted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('business_record', $exception->errors());
            }
        }

        $this->assertNull($row->fresh()->company_employee_id);
        $this->assertNull($row->fresh()->company_machinery_id);
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $row->fresh()->status);
    }

    public function test_serial_number_uniqueness_is_company_scoped_and_legacy_nulls_remain_allowed(): void
    {
        $firstCompany = $this->makeCompany();
        $secondCompany = $this->makeCompany();

        $firstCompany->machinery()->create([
            'designation' => 'Engin 1',
            'category' => 'Transport',
            'serial_number' => 'MACH-001',
        ]);
        $secondCompany->machinery()->create([
            'designation' => 'Engin autre société',
            'category' => 'Transport',
            'serial_number' => 'MACH-001',
        ]);

        foreach (['Engin historique 1', 'Engin historique 2', 'Engin historique 3', 'Engin historique 4'] as $designation) {
            $firstCompany->machinery()->create([
                'designation' => $designation,
                'category' => 'Transport',
                'serial_number' => null,
            ]);
        }

        $this->assertSame(4, CompanyMachinery::query()
            ->where('company_id', $firstCompany->getKey())
            ->whereNull('serial_number')
            ->count());
        $firstCompany->toolings()->create([
            'designation' => 'Outil 1',
            'category' => 'Mesure',
            'serial_number' => 'TOOL-001',
            'quantity' => 1,
        ]);
        $secondCompany->toolings()->create([
            'designation' => 'Outil autre société',
            'category' => 'Mesure',
            'serial_number' => 'TOOL-001',
            'quantity' => 1,
        ]);
        $this->assertSame(2, CompanyTooling::query()->count());

        try {
            $firstCompany->machinery()->create([
                'designation' => 'Doublon',
                'category' => 'Transport',
                'serial_number' => 'MACH-001',
            ]);
            $this->fail('A duplicate serial number in one company should be rejected.');
        } catch (QueryException) {
            $this->assertDatabaseCount('company_machinery', 6);
        }

        try {
            $firstCompany->toolings()->create([
                'designation' => 'Doublon outillage',
                'category' => 'Mesure',
                'serial_number' => 'TOOL-001',
                'quantity' => 1,
            ]);
            $this->fail('A duplicate tooling serial number in one company should be rejected.');
        } catch (QueryException) {
            $this->assertDatabaseCount('company_toolings', 2);
        }
    }

    public function test_rows_are_staged_and_approval_creates_each_business_record_once_with_document_placeholders(): void
    {
        $company = $this->makeCompany();
        $author = User::factory()->create();
        $reviewer = User::factory()->create();
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $approval = app(CompanyBulkEntryRowApprovalService::class);

        $rows = [
            [
                CompanyBulkEntryBatch::MODULE_EMPLOYEES,
                ['first_name' => 'Amina', 'last_name' => 'Amrani', 'cin' => 'AB123456', 'position' => 'Conductrice'],
                'company_employees',
                'company_employee_id',
                count(CompanyEmployeeDocument::allTypes()),
            ],
            [
                CompanyBulkEntryBatch::MODULE_MACHINERY,
                ['designation' => 'Grue', 'category' => 'Levage', 'serial_number' => 'GR-001'],
                'company_machinery',
                'company_machinery_id',
                count(CompanyMachineryDocument::allTypes()),
            ],
            [
                CompanyBulkEntryBatch::MODULE_TOOLING,
                ['designation' => 'Perceuse', 'category' => 'Électroportatif', 'serial_number' => 'OUT-001', 'quantity' => 1],
                'company_toolings',
                'company_tooling_id',
                count(CompanyToolingDocument::standardTypes()),
            ],
        ];

        foreach ($rows as [$module, $data, $table, $targetColumn, $documentCount]) {
            $batch = $workflow->createBatch(
                $company,
                $author,
                $module,
                CompanyBulkEntryBatch::SOURCE_MANUAL,
            );
            $row = $workflow->createRow($batch, $author, $data);

            $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $row->status);
            $this->assertDatabaseCount($table, 0);

            $workflow->submitRow($row, $author);
            $approvedRow = $approval->approve($row, $reviewer);

            $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $approvedRow->status);
            $this->assertNotNull($approvedRow->{$targetColumn});
            $this->assertDatabaseHas($table, [
                'id' => $approvedRow->{$targetColumn},
                'company_id' => $company->getKey(),
                'status' => 'draft',
            ]);
            $documentTable = str_replace(
                ['company_employees', 'company_machinery', 'company_toolings'],
                ['company_employee_documents', 'company_machinery_documents', 'company_tooling_documents'],
                $table,
            );
            $this->assertDatabaseCount($documentTable, $documentCount);

            $approval->approve($approvedRow, $reviewer);
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas('company_bulk_entry_row_histories', [
                'row_id' => $approvedRow->getKey(),
                'action' => 'approved',
                'to_status' => CompanyBulkEntryRow::STATUS_APPROVED,
            ]);
        }
    }

    public function test_replayed_row_creation_is_idempotent_for_a_client_key(): void
    {
        $company = $this->makeCompany();
        $author = User::factory()->create();
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $batch = $workflow->createBatch(
            $company,
            $author,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $data = [
            'first_name' => 'Mina',
            'last_name' => 'Ali',
            'cin' => 'AB123456',
            'position' => 'Technicienne',
        ];

        $row = $workflow->createRow($batch, $author, $data, idempotencyKey: 'manual-row-key-1');
        $workflow->submitRow($row, $author);
        $replayedRow = $workflow->createRow($batch, $author, $data, idempotencyKey: 'manual-row-key-1');

        $this->assertSame($row->getKey(), $replayedRow->getKey());
        $this->assertDatabaseCount('company_bulk_entry_rows', 1);
        $this->assertDatabaseCount('company_bulk_entry_row_histories', 2);
    }

    public function test_return_requires_a_reason_and_corrections_are_audited_before_resubmission(): void
    {
        $company = $this->makeCompany();
        $author = User::factory()->create();
        $reviewer = User::factory()->create();
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $batch = $workflow->createBatch(
            $company,
            $author,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $row = $workflow->createRow($batch, $author, [
            'first_name' => 'Mina',
            'last_name' => 'Ali',
            'cin' => 'AB123456',
            'position' => 'Technicienne',
        ]);
        $workflow->submitRow($row, $author);

        try {
            $workflow->returnRow($row, $reviewer, '  ');
            $this->fail('A return reason is mandatory.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $returnedRow = $workflow->returnRow($row, $reviewer, 'Corriger le poste.');
        $correctedRow = $workflow->correctRow($returnedRow, $author, [
            'first_name' => 'Mina',
            'last_name' => 'Ali',
            'cin' => 'AB123456',
            'position' => 'Cheffe d’équipe',
        ]);

        $this->assertSame(CompanyBulkEntryRow::STATUS_RETURNED, $correctedRow->status);
        $this->assertSame('Corriger le poste.', $correctedRow->return_reason);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $correctedRow->getKey(),
            'action' => 'corrected',
        ]);

        $resubmittedRow = $workflow->submitRow($correctedRow, $author);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $resubmittedRow->status);
        $this->assertNull($resubmittedRow->return_reason);
    }

    public function test_excel_source_version_is_company_scoped_and_cannot_create_duplicate_batches(): void
    {
        $company = $this->makeCompany();
        $otherCompany = $this->makeCompany();
        $author = User::factory()->create();
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => 'Liste du personnel',
            'status' => CompanyDocument::STATUS_PENDING,
            'file_name' => 'personnel.xlsx',
            'file_path' => 'companies/personnel.xlsx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
        $version = $document->versions()->create([
            'version' => 1,
            'file_name' => 'personnel.xlsx',
            'file_path' => 'companies/personnel-v1.xlsx',
            'uploaded_by' => $author->getKey(),
            'uploaded_at' => now(),
            'is_current' => true,
        ]);
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);

        $batch = $workflow->createBatch(
            $company,
            $author,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_EXCEL,
            $version,
        );

        $this->assertSame($document->getKey(), $batch->source_document_id);
        $this->assertSame($version->getKey(), $batch->source_document_version_id);
        $this->assertSame('personnel.xlsx', $batch->source_file_name);

        $rowData = [
            'first_name' => 'Sara',
            'last_name' => 'El Amrani',
            'cin' => 'CD85001',
            'position' => 'Technicienne',
        ];
        $sourceRow = $workflow->createRow($batch, $author, $rowData, sourceRowNumber: 2);
        $sourceReplay = $workflow->createRow(
            $batch,
            $author,
            $rowData,
            sourceRowNumber: 2,
            idempotencyKey: 'excel-row-replay',
        );
        $this->assertSame($sourceRow->getKey(), $sourceReplay->getKey());

        try {
            $workflow->createRow($batch, $author, [
                ...$rowData,
                'first_name' => 'Different',
            ], sourceRowNumber: 2);
            $this->fail('A source row number cannot be reused with different data.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_row_number', $exception->errors());
        }

        try {
            $workflow->createBatch(
                $company,
                $author,
                CompanyBulkEntryBatch::MODULE_EMPLOYEES,
                CompanyBulkEntryBatch::SOURCE_EXCEL,
                $version,
            );
            $this->fail('A source document version must only be used by one batch.');
        } catch (QueryException) {
            $this->assertDatabaseCount('company_bulk_entry_batches', 1);
        }

        try {
            $workflow->createBatch(
                $otherCompany,
                $author,
                CompanyBulkEntryBatch::MODULE_EMPLOYEES,
                CompanyBulkEntryBatch::SOURCE_EXCEL,
                $version,
            );
            $this->fail('A source version belonging to another company must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_document_version_id', $exception->errors());
        }
    }

    public function test_duplicate_serial_approval_rolls_back_without_creating_partial_records(): void
    {
        $company = $this->makeCompany();
        $company->machinery()->create([
            'designation' => 'Engin existant',
            'category' => 'Transport',
            'serial_number' => ' dup-001 ',
        ]);
        $author = User::factory()->create();
        $reviewer = User::factory()->create();
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $batch = $workflow->createBatch(
            $company,
            $author,
            CompanyBulkEntryBatch::MODULE_MACHINERY,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $row = $workflow->createRow($batch, $author, [
            'designation' => 'Engin en attente',
            'category' => 'Transport',
            'serial_number' => 'dup-001',
        ]);
        $workflow->submitRow($row, $author);

        try {
            app(CompanyBulkEntryRowApprovalService::class)->approve($row, $reviewer);
            $this->fail('A same-company duplicate serial number must not be approved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.serial_number', $exception->errors());
        }

        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        $this->assertDatabaseCount('company_machinery', 1);
        $this->assertDatabaseCount('company_machinery_documents', 0);
    }

    public function test_duplicate_cin_approval_compares_trimmed_case_insensitive_values(): void
    {
        $company = $this->makeCompany();
        $company->employees()->create([
            'first_name' => 'Employée historique',
            'last_name' => 'Amrani',
            'cin' => ' ab123456 ',
        ]);
        $author = User::factory()->create();
        $reviewer = User::factory()->create();
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $batch = $workflow->createBatch(
            $company,
            $author,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $row = $workflow->createRow($batch, $author, [
            'first_name' => 'Nouvelle',
            'last_name' => 'Employée',
            'cin' => 'AB123456',
            'position' => 'Technicienne',
        ]);
        $workflow->submitRow($row, $author);

        try {
            app(CompanyBulkEntryRowApprovalService::class)->approve($row, $reviewer);
            $this->fail('A normalized same-company CIN duplicate must not be approved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('data.cin', $exception->errors());
        }

        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        $this->assertDatabaseCount('company_employees', 1);
    }

    private function makeCompany(): Company
    {
        $provider = User::factory()->create();

        return $provider->companies()->create([
            'name' => 'Entreprise '.fake()->unique()->numerify('####'),
            'activity' => 'Construction',
            'assignment' => 'Chantier test',
            'status' => Company::STATUS_VALIDATED,
        ]);
    }
}
