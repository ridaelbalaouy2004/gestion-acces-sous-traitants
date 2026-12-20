<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\ManagerSettings;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanyBulkEntryEmployeeSpreadsheetService;
use App\Services\CompanyBulkEntryEmployeeWorkflowService;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyListImportService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class CompanyBulkEntryEmployeeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        Storage::fake('documents_private');
    }

    public function test_excel_upload_saves_invalid_rows_as_drafts_without_creating_employees(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire Excel');
        $company = $this->makeCompany($prestataire, 'Entreprise Excel');
        $file = $this->excelFile([
            ['Amrani', 'Salma', 'Technicienne', 'A-12'],
        ], ['Nom', 'Prénom', 'Fonction / poste', 'Numéro de cadenas']);

        try {
            $response = $this->actingAs($prestataire)
                ->post(route('prestataire.employees.bulk.import'), [
                    'company_id' => $company->getKey(),
                    'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                    'file' => $file,
                ]);
        } finally {
            @unlink($file->getPathname());
        }

        $response->assertRedirect();
        $batch = CompanyBulkEntryBatch::query()->sole();
        $row = $batch->rows()->sole();

        $this->assertSame(CompanyBulkEntryBatch::SOURCE_EXCEL, $batch->source);
        $this->assertSame('personnel.xlsx', $batch->source_file_name);
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $row->status);
        $this->assertSame('Amrani', $row->data['last_name']);
        $this->assertSame('Salma', $row->data['first_name']);
        $this->assertNull($row->data['cin']);
        $this->assertSame(0, $company->employees()->count());
        $this->assertStringContainsString('Associez une colonne', (string) $row->history()->sole()->reason);
        $this->assertSame(0, $company->documents()->count());
        $this->assertNull($batch->source_document_id);
        $this->assertNull($batch->source_document_version_id);
        $this->assertSame('personnel.xlsx', $batch->source_file_name);
        Storage::disk('documents_private')->assertExists($this->sourceImportPath($batch));

        $this->actingAs($prestataire)
            ->get(route('prestataire.employees.bulk.show', $batch))
            ->assertOk()
            ->assertSee('CIN obligatoire.');
    }

    public function test_empty_excel_upload_is_rejected_without_creating_a_batch_or_employee(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire Excel vide');
        $company = $this->makeCompany($prestataire, 'Entreprise Excel vide');
        $file = $this->excelFile([], []);

        try {
            $this->actingAs($prestataire)
                ->post(route('prestataire.employees.bulk.import'), [
                    'company_id' => $company->getKey(),
                    'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                    'file' => $file,
                ])
                ->assertRedirect()
                ->assertSessionHasErrors([
                    'file' => 'Aucune ligne de données n’a été détectée.',
                ]);
        } finally {
            @unlink($file->getPathname());
        }

        $this->assertDatabaseCount('company_bulk_entry_batches', 0);
        $this->assertDatabaseCount('company_employees', 0);
    }

    public function test_submitted_employee_rows_are_managed_from_the_company_document_and_previewed_in_delegated_dossier(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire aperçu personnel');
        $otherPrestataire = $this->makeUser('prestataire', 'Autre Prestataire aperçu');
        $company = $this->makeCompany($prestataire, 'Entreprise aperçu personnel');
        $company->update(['status' => Company::STATUS_PENDING]);
        $otherCompany = $this->makeCompany($otherPrestataire, 'Entreprise autre aperçu');
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_PENDING,
        ]);
        $otherDocument = $otherCompany->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_PENDING,
        ]);
        $employees = [];

        for ($index = 1; $index <= 26; $index++) {
            $number = str_pad((string) $index, 3, '0', STR_PAD_LEFT);
            $employees[] = [
                'last_name' => 'Employe '.$number,
                'first_name' => 'Prenom '.$number,
                'cin' => 'CIN-'.$number,
                'position' => 'Agent '.$number,
                'locker_number' => 'L-'.$number,
            ];
        }

        [$batch, $rows] = $this->createSubmittedEmployeeBatch(
            $prestataire,
            $company,
            $document,
            $employees,
        );
        $this->createSubmittedEmployeeBatch(
            $otherPrestataire,
            $otherCompany,
            $otherDocument,
            [[
                'last_name' => 'Autre',
                'first_name' => 'Entreprise',
                'cin' => 'AUTRE-001',
                'position' => 'Agent',
                'locker_number' => 'L-AUTRE',
            ]],
        );
        $draftBatch = app(CompanyBulkEntryRowWorkflowService::class)->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
            sourceDocument: $document,
        );
        app(CompanyBulkEntryRowWorkflowService::class)->saveDraftRow($draftBatch, $prestataire, [
            'last_name' => 'Brouillon',
            'first_name' => 'Invisible',
            'cin' => 'BROUILLON-001',
            'position' => 'Agent',
        ]);
        $manager = $this->makePrimaryManager();

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee('Consulter les données et valider les lignes Excel')
            ->assertSee(route('gestionnaire.companies.documents.excel.review.show', [$company, $document]), false)
            ->assertDontSee('Contenu de la liste du personnel')
            ->assertDontSee('CIN-001');
        $this->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertOk()
            ->assertSee('26')
            ->assertSee('Nom')
            ->assertSee('Prénom')
            ->assertSee('CIN')
            ->assertSee('Fonction / poste')
            ->assertSee('Numéro de cadenas')
            ->assertSee('Employe 001')
            ->assertSee('CIN-001')
            ->assertDontSee('CIN-026')
            ->assertDontSee('AUTRE-001')
            ->assertDontSee('BROUILLON-001')
            ->assertSee('page=2', false);
        $delegatedUrl = route('gestionnaire.delegated.companies.show', [$prestataire, $company]);
        $delegatedResponse = $this->get($delegatedUrl)
            ->assertOk()
            ->assertSee('Contenu de la liste du personnel')
            ->assertSee('26 ligne(s) soumise(s)')
            ->assertSee('Employe 001')
            ->assertSee('CIN-001')
            ->assertSee(route('gestionnaire.employees.bulk.show', $batch), false)
            ->assertDontSee('CIN-026')
            ->assertDontSee('AUTRE-001')
            ->assertDontSee('BROUILLON-001')
            ->assertDontSee(route('gestionnaire.delegated.companies.documents.import-preview', [
                $prestataire,
                $company,
                $document,
            ]), false);
        $this->assertSame(1, substr_count((string) $delegatedResponse->getContent(), 'CIN-001'));

        $this->get($delegatedUrl.'?personnel_rows_page=2')
            ->assertOk()
            ->assertSee('CIN-026')
            ->assertDontSee('CIN-001')
            ->assertDontSee('AUTRE-001');
        $this->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]).'?page=2')
            ->assertOk()
            ->assertSee('CIN-026')
            ->assertDontSee('CIN-001')
            ->assertDontSee('AUTRE-001');
        $this->get(route('gestionnaire.delegated.companies.show', [$prestataire, $otherCompany]))
            ->assertNotFound();
        $this->get(route('gestionnaire.delegated.companies.documents.import-preview', [
            $prestataire,
            $company,
            $document,
        ]))->assertNotFound();

        $this->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertRedirect();
        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $document->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $rows[0]->fresh()->status);
        $this->assertSame(0, $company->employees()->count());

        $this->post(route('gestionnaire.employees.bulk.rows.approve', [$batch, $rows[0]]))
            ->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));
        $this->post(route('gestionnaire.employees.bulk.rows.return', [$batch, $rows[1]]), [
            'reason' => 'Vérifier le numéro de cadenas.',
        ])->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));

        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $rows[0]->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_RETURNED, $rows[1]->fresh()->status);
        $this->assertSame('Vérifier le numéro de cadenas.', $rows[1]->fresh()->return_reason);
        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $document->fresh()->status);
        $this->assertSame(1, $company->employees()->count());
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $rows[1]->getKey(),
            'reason' => 'Vérifier le numéro de cadenas.',
        ]);
        $this->assertSame(
            ['Nom', 'Prénom', 'CIN', 'Fonction / poste', 'Numéro de cadenas'],
            $this->readWorkbook($document->fresh()->file_path)[0],
        );
        $this->assertSame(
            ['Employe 001', 'Prenom 001', 'CIN-001', 'Agent 001', 'L-001'],
            $this->readWorkbook($document->fresh()->file_path)[1],
        );

        $this->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee('Consulter les données et valider les lignes Excel')
            ->assertDontSee('Vérifier le numéro de cadenas.');
        $this->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertOk()
            ->assertSee('Approuvée')
            ->assertSee('À corriger')
            ->assertSee('Vérifier le numéro de cadenas.');
        $this->get($delegatedUrl)
            ->assertOk()
            ->assertSee('Approuvée')
            ->assertSee('À corriger')
            ->assertSee('Vérifier le numéro de cadenas.');
    }

    public function test_company_excel_page_and_existing_review_routes_respect_employee_permissions(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire permissions aperçu');
        $company = $this->makeCompany($prestataire, 'Entreprise permissions aperçu');
        $company->update(['status' => Company::STATUS_PENDING]);
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_PENDING,
        ]);
        [$batch, $rows] = $this->createSubmittedEmployeeBatch(
            $prestataire,
            $company,
            $document,
            [[
                'last_name' => 'Confidentiel',
                'first_name' => 'Employe',
                'cin' => 'PRIVE-001',
                'position' => 'Agent',
                'locker_number' => 'L-PRIVE',
            ]],
        );
        $managerWithoutEmployeeView = $this->makeUser('gestionnaire', 'Gestionnaire sans lecture employés');
        $managerWithoutEmployeeView->permissions()->attach(
            Permission::query()->where('name', 'entreprises.view')->firstOrFail(),
        );
        $managerWithoutEmployeeView->assignedPrestataires()->attach($prestataire, [
            'assigned_by' => $managerWithoutEmployeeView->getKey(),
        ]);

        $this->actingAs($managerWithoutEmployeeView)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertDontSee('Contenu de la liste du personnel')
            ->assertDontSee('PRIVE-001');
        $this->get(route('gestionnaire.employees.bulk.show', $batch))
            ->assertForbidden();
        $this->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertForbidden();

        $readOnlyManager = $this->makeUser('gestionnaire', 'Gestionnaire lecture employés');
        $readOnlyManager->permissions()->attach(
            Permission::query()->whereIn('name', ['entreprises.view', 'employees.view'])->get(),
        );
        $readOnlyManager->assignedPrestataires()->attach($prestataire, [
            'assigned_by' => $readOnlyManager->getKey(),
        ]);

        $this->actingAs($readOnlyManager)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee('Consulter les données et valider les lignes Excel')
            ->assertDontSee('PRIVE-001');
        $this->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertOk()
            ->assertSee('PRIVE-001')
            ->assertDontSee('Approuver la ligne');
        $this->get(route('gestionnaire.employees.bulk.show', $batch))
            ->assertOk()
            ->assertDontSee('Approuver la ligne');
        $this->post(route('gestionnaire.employees.bulk.rows.approve', [$batch, $rows[0]]))
            ->assertForbidden();
        $this->get(route('gestionnaire.employees.bulk.export-approved', $batch))
            ->assertForbidden();
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $rows[0]->fresh()->status);
        $this->assertSame(0, $company->employees()->count());
    }

    public function test_bulk_entry_generated_workbook_remains_excluded_from_classic_import_after_batch_version_link_is_removed(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire version Bulk Entry');
        $company = $this->makeCompany($prestataire, 'Entreprise version Bulk Entry');
        $company->update(['status' => Company::STATUS_PENDING]);
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_PENDING,
        ]);
        [$batch] = $this->createSubmittedEmployeeBatch(
            $prestataire,
            $company,
            $document,
            [[
                'last_name' => 'Historique',
                'first_name' => 'Conserve',
                'cin' => 'HISTO-001',
                'position' => 'Agent',
                'locker_number' => 'L-HISTO',
            ]],
        );
        $batch->update(['source_document_version_id' => null]);
        $manager = $this->makePrimaryManager();
        $manager->permissions()->attach(
            Permission::query()->whereIn('name', ['entreprises.view', 'entreprises.validate'])->get(),
        );
        $manager->assignedPrestataires()->attach($prestataire, [
            'assigned_by' => $manager->getKey(),
        ]);

        $this->assertTrue(app(CompanyListImportService::class)->isBulkEntryEmployeeDocument($document->fresh()));
        $this->actingAs($manager)
            ->get(route('gestionnaire.delegated.companies.documents.import-preview', [
                $prestataire,
                $company,
                $document,
            ]))->assertNotFound();
        $this->post(route('gestionnaire.companies.documents.approve', [$company, $document]))
            ->assertRedirect();

        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $document->fresh()->status);
        $this->assertSame(0, $company->employees()->count());
    }

    public function test_personnel_document_card_hides_old_bulk_entry_link_and_preserves_document_actions(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire document personnel');
        $company = $this->makeCompany($prestataire, 'Entreprise document personnel');
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_PENDING,
            'file_name' => 'liste-personnel.xlsx',
            'file_path' => 'companies/'.$company->getKey().'/liste-personnel.xlsx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
        $bulkEntryUrl = route('prestataire.employees.bulk.create', [
            'company_id' => $company->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
        ]);
        $escapedBulkEntryUrl = str_replace('&', '&amp;', $bulkEntryUrl);
        $downloadUrl = route('prestataire.companies.documents.download', [$company, $document]);
        $removeUrl = route('prestataire.companies.documents.remove', [$company, $document]);
        $uploadUrl = route('prestataire.companies.documents.store', [
            'company' => $company,
            'documentType' => CompanyDocument::TYPE_LISTE_PERSONNEL,
        ]);

        $response = $this->actingAs($prestataire)
            ->get(route('prestataire.companies.show', $company));

        $response->assertOk()
            ->assertDontSee('Ajouter / Gérer la liste du personnel')
            ->assertDontSee('href="'.$escapedBulkEntryUrl.'"', false)
            ->assertSee('href="'.$downloadUrl.'"', false)
            ->assertSee('action="'.$removeUrl.'"', false)
            ->assertSee('action="'.$uploadUrl.'"', false)
            ->assertSee('Téléverser / remplacer');

        $this->get($bulkEntryUrl)
            ->assertOk()
            ->assertSee($company->name)
            ->assertSee(CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL));

        $this->get(route('prestataire.employees.index'))
            ->assertOk()
            ->assertDontSee('Ajouter / Gérer la liste du personnel');

        $this->post(route('prestataire.employees.bulk.store'), [
            'company_id' => $company->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
        ])->assertRedirect();

        $batch = CompanyBulkEntryBatch::query()->sole();
        $this->assertSame($document->getKey(), $batch->source_document_id);
        $this->assertSame('companies/'.$company->getKey().'/liste-personnel.xlsx', $document->fresh()->file_path);
        $this->assertSame(0, $document->versions()->count());
    }

    public function test_personnel_document_card_hides_legacy_batch_block_without_deleting_batch_data(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire liste historique');
        $company = $this->makeCompany($prestataire, 'Entreprise liste historique');
        $batch = app(CompanyBulkEntryRowWorkflowService::class)->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $rowWorkflow = app(CompanyBulkEntryRowWorkflowService::class);
        $legacyRow = $rowWorkflow->saveDraftRow($batch, $prestataire, [
            'last_name' => 'Amrani',
            'first_name' => 'Salma',
            'cin' => 'AB12345',
            'position' => 'Agent',
        ]);
        $rowWorkflow->submitRow($legacyRow, $prestataire);

        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertDontSee('Listes du personnel')
            ->assertDontSee('Ancienne liste non rattachée au document')
            ->assertDontSee(route('prestataire.employees.bulk.show', $batch), false);

        $this->assertModelExists($batch);
        $this->assertNull($batch->fresh()->source_document_id);
    }

    public function test_manual_and_excel_drafts_do_not_modify_the_document_record(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire document temporaire');
        $company = $this->makeCompany($prestataire, 'Entreprise document temporaire');
        $documentType = CompanyDocument::TYPE_LISTE_PERSONNEL;
        $context = [
            'company_id' => $company->getKey(),
            'document_type' => $documentType,
        ];

        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertDontSee(str_replace(
                '&',
                '&amp;',
                route('prestataire.employees.bulk.create', $context),
            ), false);
        $this->assertSame(0, $company->documents()->count());

        $this->post(route('prestataire.employees.bulk.store'), $context)
            ->assertRedirect();
        $manualBatch = CompanyBulkEntryBatch::query()->sole();
        $this->assertNull($manualBatch->source_document_id);
        $this->assertSame(0, $company->documents()->count());

        $file = $this->excelFile([
            ['Amrani', 'Salma', 'AB12345', 'Technicienne', 'A-12'],
        ]);

        try {
            $this->post(route('prestataire.employees.bulk.import'), $context + ['file' => $file])
                ->assertRedirect();
        } finally {
            @unlink($file->getPathname());
        }

        $excelBatch = CompanyBulkEntryBatch::query()->where('source', CompanyBulkEntryBatch::SOURCE_EXCEL)->sole();
        $this->assertNull($excelBatch->source_document_id);
        $this->assertNull($excelBatch->source_document_version_id);
        $this->assertSame(0, $company->documents()->where('type', $documentType)->count());
        $this->assertSame('personnel.xlsx', $excelBatch->source_file_name);
        Storage::disk('documents_private')->assertExists($this->sourceImportPath($excelBatch));
    }

    public function test_excel_is_added_to_the_document_only_when_submitted_and_the_manager_can_review_it(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire Excel document');
        $company = $this->makeCompany($prestataire, 'Entreprise Excel document');
        $manager = $this->makePrimaryManager();
        $file = $this->excelFile([
            ['Amrani', 'Salma', 'AB12345', 'Technicienne', 'A-12'],
        ]);
        $originalContents = file_get_contents($file->getPathname());

        try {
            $this->actingAs($prestataire)
                ->post(route('prestataire.employees.bulk.import'), [
                    'company_id' => $company->getKey(),
                    'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                    'file' => $file,
                ])
                ->assertRedirect();
        } finally {
            @unlink($file->getPathname());
        }

        $batch = CompanyBulkEntryBatch::query()->sole();
        $row = $batch->rows()->sole();
        $this->assertSame(0, $company->documents()->count());
        $this->assertNull($batch->source_document_id);
        $this->assertNull($batch->source_document_version_id);
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $row->status);
        $sourceImportPath = $this->sourceImportPath($batch);
        Storage::disk('documents_private')->assertExists($sourceImportPath);
        $this->assertSame($originalContents, Storage::disk('documents_private')->get($sourceImportPath));

        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertSee('Aucun fichier');
        $this->assertSame(0, $company->documents()->count());

        $submitRoute = route('prestataire.employees.bulk.rows.save', $batch);
        $rowData = [
            'last_name' => 'Amrani',
            'first_name' => 'Salma',
            'cin' => 'AB12345',
            'position' => 'Technicienne',
            'locker_number' => 'A-12',
        ];
        $this->put($submitRoute, [
            'action' => 'save',
            'rows' => [['id' => $row->getKey()] + $rowData],
        ])->assertRedirect();
        $this->assertSame(0, $company->documents()->count());
        $this->assertSame(CompanyBulkEntryBatch::STATUS_DRAFT, $batch->fresh()->status);

        $this->put($submitRoute, [
            'action' => 'submit',
            'rows' => [['id' => $row->getKey()] + $rowData],
        ])->assertRedirect(route('prestataire.employees.bulk.show', $batch));

        $batch->refresh();
        $document = $company->documents()->where('type', CompanyDocument::TYPE_LISTE_PERSONNEL)->sole();
        $version = $document->currentVersionData();
        $this->assertNotNull($version);
        $this->assertSame($version->file_path, $document->file_path);
        $this->assertSame($version->getKey(), $batch->source_document_version_id);
        $this->assertSame($document->getKey(), $batch->source_document_id);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->status);
        $this->assertSame(CompanyBulkEntryBatch::STATUS_PENDING, $batch->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        Storage::disk('documents_private')->assertExists($sourceImportPath);
        Storage::disk('documents_private')->assertExists($document->file_path);
        $this->assertSame(
            ['Nom', 'Prénom', 'CIN', 'Fonction / poste', 'Numéro de cadenas'],
            $this->readWorkbook($document->file_path)[0],
        );
        $this->assertSame(
            ['Amrani', 'Salma', 'AB12345', 'Technicienne', 'A-12'],
            $this->readWorkbook($document->file_path)[1],
        );
        $this->assertNotSame($sourceImportPath, $document->file_path);
        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertSee($document->file_name)
            ->assertSee(route('prestataire.companies.documents.download', [$company, $document]), false);
        $this->get(route('prestataire.companies.documents.download', [$company, $document]))
            ->assertOk()
            ->assertDownload($document->file_name);

        $this->assertSame(CompanyBulkEntryBatch::STATUS_PENDING, $batch->fresh()->status);
        $this->actingAs($manager)
            ->get(route('gestionnaire.delegated.companies.show', [$prestataire, $company]))
            ->assertOk()
            ->assertSee($document->file_name)
            ->assertSee(route('gestionnaire.employees.bulk.show', $batch), false)
            ->assertSee(route('gestionnaire.companies.documents.download', [$company, $document]), false);
        $this->get(route('gestionnaire.companies.documents.download', [$company, $document]))
            ->assertOk()
            ->assertDownload($document->file_name);
        $this->get(route('gestionnaire.employees.bulk.show', $batch))
            ->assertOk()
            ->assertSee('AB12345');

        $this->post(route('gestionnaire.employees.bulk.rows.approve', [$batch, $row]))
            ->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));

        $employee = $company->employees()->sole();
        $this->assertSame('AB12345', $employee->cin);
        $this->assertSame(CompanyEmployee::STATUS_DRAFT, $employee->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $row->fresh()->status);
    }

    public function test_manual_draft_does_not_change_the_document_until_submission_generates_a_workbook(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire manuel document');
        $company = $this->makeCompany($prestataire, 'Entreprise manuel document');
        $context = [
            'company_id' => $company->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
        ];

        $this->actingAs($prestataire)
            ->post(route('prestataire.employees.bulk.store'), $context)
            ->assertRedirect();
        $batch = CompanyBulkEntryBatch::query()->sole();
        $this->assertSame(0, $company->documents()->count());

        $manualRows = [
            [
                'last_name' => 'Amrani',
                'first_name' => 'Salma',
                'cin' => 'AB12345',
                'position' => 'Technicienne',
                'locker_number' => 'A-12',
            ],
            [
                'last_name' => 'Benali',
                'first_name' => 'Nora',
                'cin' => 'CD98765',
                'position' => 'Agent',
                'locker_number' => 'B-14',
            ],
        ];

        $this->put(route('prestataire.employees.bulk.rows.save', $batch), [
            'action' => 'save',
            'rows' => $manualRows,
        ])->assertRedirect();
        $this->assertSame(0, $company->documents()->count());
        $this->assertSame(CompanyBulkEntryBatch::STATUS_DRAFT, $batch->fresh()->status);

        $rows = $batch->rows()->orderBy('id')->get();
        $submittedRows = $rows->map(fn (CompanyBulkEntryRow $row): array => [
            'id' => $row->getKey(),
            ...$row->data,
        ])->all();

        $this->put(route('prestataire.employees.bulk.rows.save', $batch), [
            'action' => 'submit',
            'rows' => $submittedRows,
        ])->assertRedirect(route('prestataire.employees.bulk.show', $batch));

        $document = $company->documents()->where('type', CompanyDocument::TYPE_LISTE_PERSONNEL)->sole();
        $worksheetRows = $this->readWorkbook($document->file_path);
        $this->assertSame(
            ['Nom', 'Prénom', 'CIN', 'Fonction / poste', 'Numéro de cadenas'],
            $worksheetRows[0],
        );
        $this->assertSame($manualRows[0], array_combine(
            ['last_name', 'first_name', 'cin', 'position', 'locker_number'],
            $worksheetRows[1],
        ));
        $this->assertSame($manualRows[1], array_combine(
            ['last_name', 'first_name', 'cin', 'position', 'locker_number'],
            $worksheetRows[2],
        ));
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->status);
        $this->assertSame(CompanyBulkEntryBatch::STATUS_PENDING, $batch->fresh()->status);
    }

    public function test_each_excel_submission_creates_a_document_version_without_overwriting_previous_files(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire versions Excel');
        $company = $this->makeCompany($prestataire, 'Entreprise versions Excel');
        $importRoute = route('prestataire.employees.bulk.import');
        $context = [
            'company_id' => $company->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
        ];
        $firstFile = $this->excelFile([
            ['Amrani', 'Salma', 'AB12345', 'Technicienne', 'A-12'],
        ], fileName: 'premiere-liste.xlsx');
        $firstContents = file_get_contents($firstFile->getPathname());

        try {
            $this->actingAs($prestataire)
                ->post($importRoute, $context + ['file' => $firstFile])
                ->assertRedirect();
        } finally {
            @unlink($firstFile->getPathname());
        }

        $firstBatch = CompanyBulkEntryBatch::query()->sole();
        $this->assertSame(0, $company->documents()->count());
        $firstRow = $firstBatch->rows()->sole();
        Storage::disk('documents_private')->assertExists($this->sourceImportPath($firstBatch));

        $secondFile = $this->excelFile([
            ['Benali', 'Nora', 'CD98765', 'Agent', 'B-14'],
        ], fileName: 'deuxieme-liste.xlsx');
        $secondContents = file_get_contents($secondFile->getPathname());

        try {
            $this->post($importRoute, $context + ['file' => $secondFile])
                ->assertRedirect();
        } finally {
            @unlink($secondFile->getPathname());
        }

        $secondBatch = CompanyBulkEntryBatch::query()->whereKeyNot($firstBatch->getKey())->sole();
        $secondRow = $secondBatch->rows()->sole();
        $this->assertSame(0, $company->documents()->count());
        Storage::disk('documents_private')->assertExists($this->sourceImportPath($secondBatch));

        $employeeWorkflow = app(CompanyBulkEntryEmployeeWorkflowService::class);
        $employeeWorkflow->submitBatch($firstBatch, $prestataire);
        $document = $company->documents()->where('type', CompanyDocument::TYPE_LISTE_PERSONNEL)->sole();
        $firstVersion = $document->currentVersionData();
        $this->assertNotNull($firstVersion);

        $employeeWorkflow->submitBatch($secondBatch, $prestataire);
        $document->refresh();
        $firstVersion->refresh();
        $secondVersion = $document->currentVersionData();

        $this->assertNotNull($secondVersion);
        $this->assertNotSame($firstVersion->getKey(), $secondVersion->getKey());
        $this->assertSame($firstVersion->getKey(), $firstBatch->fresh()->source_document_version_id);
        $this->assertSame($secondVersion->getKey(), $secondBatch->fresh()->source_document_version_id);
        $this->assertSame('premiere-liste.xlsx', $firstBatch->source_file_name);
        $this->assertSame('deuxieme-liste.xlsx', $secondBatch->source_file_name);
        $this->assertFalse($firstVersion->is_current);
        $this->assertSame($secondVersion->file_path, $document->file_path);
        $this->assertSame(2, $document->versions()->count());
        $this->assertSame(1, $company->documents()->count());
        Storage::disk('documents_private')->assertExists($firstVersion->file_path);
        Storage::disk('documents_private')->assertExists($secondVersion->file_path);
        $this->assertNotSame($this->sourceImportPath($firstBatch), $firstVersion->file_path);
        $this->assertNotSame($this->sourceImportPath($secondBatch), $secondVersion->file_path);
        $this->assertSame($firstContents, Storage::disk('documents_private')->get($this->sourceImportPath($firstBatch)));
        $this->assertSame($secondContents, Storage::disk('documents_private')->get($this->sourceImportPath($secondBatch)));
        $this->assertSame(
            ['Amrani', 'Salma', 'AB12345', 'Technicienne', 'A-12'],
            $this->readWorkbook($firstVersion->file_path)[1],
        );
        $this->assertSame(
            ['Benali', 'Nora', 'CD98765', 'Agent', 'B-14'],
            $this->readWorkbook($secondVersion->file_path)[1],
        );
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $firstRow->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $secondRow->fresh()->status);
    }

    public function test_legacy_document_is_archived_only_when_the_imported_batch_is_submitted(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire document historique');
        $company = $this->makeCompany($prestataire, 'Entreprise document historique');
        $legacyPath = 'companies/'.$company->getKey().'/liste_personnel/ancien-document.xlsx';
        $legacyContents = 'existing company document';
        Storage::disk('documents_private')->put($legacyPath, $legacyContents);
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_PENDING,
            'file_name' => 'ancien-document.xlsx',
            'file_path' => $legacyPath,
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
        $file = $this->excelFile([
            ['Amrani', 'Salma', 'AB12345', 'Technicienne', 'A-12'],
        ]);

        try {
            $this->actingAs($prestataire)
                ->post(route('prestataire.employees.bulk.import'), [
                    'company_id' => $company->getKey(),
                    'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                    'file' => $file,
                ])
                ->assertRedirect();
        } finally {
            @unlink($file->getPathname());
        }

        $batch = CompanyBulkEntryBatch::query()->sole();
        $this->assertSame($legacyPath, $document->fresh()->file_path);
        $this->assertSame(0, $document->versions()->count());
        Storage::disk('documents_private')->assertExists($this->sourceImportPath($batch));
        app(CompanyBulkEntryEmployeeWorkflowService::class)->submitBatch($batch, $prestataire);

        $document->refresh();
        $versions = $document->versions()->orderBy('version')->get();

        $this->assertSame(2, $versions->count());
        $this->assertSame($legacyPath, $versions[0]->file_path);
        $this->assertFalse($versions[0]->is_current);
        $this->assertSame($batch->fresh()->source_document_version_id, $versions[1]->getKey());
        $this->assertTrue($versions[1]->is_current);
        $this->assertSame($versions[1]->file_path, $document->file_path);
        $this->assertSame($legacyContents, Storage::disk('documents_private')->get($legacyPath));
    }

    public function test_failed_submission_preserves_the_document_and_keeps_the_batch_as_a_draft(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire fichier manquant');
        $company = $this->makeCompany($prestataire, 'Entreprise fichier manquant');
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_PENDING,
            'file_name' => 'ancien-fichier.xlsx',
            'file_path' => 'companies/'.$company->getKey().'/liste_personnel/ancien-fichier.xlsx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
        $file = $this->excelFile([
            ['Amrani', 'Salma', 'AB12345', 'Technicienne', 'A-12'],
        ]);

        try {
            $this->actingAs($prestataire)
                ->post(route('prestataire.employees.bulk.import'), [
                    'company_id' => $company->getKey(),
                    'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                    'file' => $file,
                ])
                ->assertRedirect();
        } finally {
            @unlink($file->getPathname());
        }

        $batch = CompanyBulkEntryBatch::query()->sole();
        $row = $batch->rows()->sole();
        $this->put(route('prestataire.employees.bulk.rows.save', $batch), [
            'action' => 'submit',
            'rows' => [[
                'id' => $row->getKey(),
                'last_name' => 'Amrani',
                'first_name' => 'Salma',
                'cin' => 'AB12345',
                'position' => 'Technicienne',
                'locker_number' => 'A-12',
            ]],
        ])->assertSessionHasErrors('file');

        $this->assertSame('ancien-fichier.xlsx', $document->fresh()->file_name);
        $this->assertSame('companies/'.$company->getKey().'/liste_personnel/ancien-fichier.xlsx', $document->fresh()->file_path);
        $this->assertSame(CompanyBulkEntryBatch::STATUS_DRAFT, $batch->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $row->fresh()->status);
        $this->assertDatabaseCount('company_document_versions', 0);
        Storage::disk('documents_private')->assertExists($this->sourceImportPath($batch));
        Storage::disk('documents_private')->assertMissing($document->file_path);
    }

    public function test_workbook_generation_failure_keeps_rows_unsent_and_does_not_create_a_document(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire échec génération');
        $company = $this->makeCompany($prestataire, 'Entreprise échec génération');
        $file = $this->excelFile([
            ['Amrani', 'Salma', 'AB12345', 'Technicienne', 'A-12'],
        ]);

        try {
            $this->actingAs($prestataire)
                ->post(route('prestataire.employees.bulk.import'), [
                    'company_id' => $company->getKey(),
                    'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                    'file' => $file,
                ])
                ->assertRedirect();
        } finally {
            @unlink($file->getPathname());
        }

        $batch = CompanyBulkEntryBatch::query()->sole();
        $row = $batch->rows()->sole();
        $this->mock(CompanyBulkEntryEmployeeSpreadsheetService::class)
            ->shouldReceive('submission')
            ->once()
            ->andThrow(new \RuntimeException('Échec simulé de génération.'));

        try {
            app(CompanyBulkEntryEmployeeWorkflowService::class)->submitBatch($batch, $prestataire);
            $this->fail('A failed workbook generation must not submit the batch.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Échec simulé de génération.', $exception->getMessage());
        }

        $this->assertSame(CompanyBulkEntryBatch::STATUS_DRAFT, $batch->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $row->fresh()->status);
        $this->assertSame(0, $company->documents()->count());
        $this->assertNull($batch->fresh()->source_document_version_id);
        Storage::disk('documents_private')->assertExists($this->sourceImportPath($batch));
    }

    public function test_bulk_entry_card_context_rejects_foreign_companies_and_other_document_types(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire propriétaire');
        $otherPrestataire = $this->makeUser('prestataire', 'Autre Prestataire');
        $foreignCompany = $this->makeCompany($otherPrestataire, 'Entreprise étrangère');
        $ownCompany = $this->makeCompany($prestataire, 'Entreprise propriétaire');

        $this->actingAs($prestataire)
            ->get(route('prestataire.employees.bulk.create', [
                'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            ]))
            ->assertSessionHasErrors('company_id');

        $this->get(route('prestataire.employees.bulk.create', [
            'company_id' => $ownCompany->getKey(),
        ]))->assertSessionHasErrors('document_type');

        $this->post(route('prestataire.employees.bulk.store'), [
            'company_id' => $ownCompany->getKey(),
        ])->assertSessionHasErrors('document_type');
        $this->post(route('prestataire.employees.bulk.import'), [
            'company_id' => $ownCompany->getKey(),
        ])->assertSessionHasErrors('document_type');

        $this->get(route('prestataire.employees.bulk.create', [
            'company_id' => $foreignCompany->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
        ]))->assertSessionHasErrors('company_id');

        $this->get(route('prestataire.employees.bulk.create', [
            'company_id' => $ownCompany->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_MATERIEL,
        ]))->assertSessionHasErrors('document_type');

        $this->get(route('prestataire.employees.bulk.create', [
            'company_id' => $ownCompany->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
        ]))->assertOk()
            ->assertSee($ownCompany->name);

        $this->get(route('prestataire.employees.bulk.template'))
            ->assertSessionHasErrors(['company_id', 'document_type']);

        $this->post(route('prestataire.employees.bulk.store'), [
            'company_id' => $foreignCompany->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
        ])
            ->assertSessionHasErrors('company_id');

        $this->post(route('prestataire.employees.bulk.store'), [
            'company_id' => $ownCompany->getKey(),
            'document_type' => CompanyDocument::TYPE_LISTE_MATERIEL,
        ])->assertSessionHasErrors('document_type');

        $this->assertDatabaseCount('company_bulk_entry_batches', 0);
        $this->assertSame(0, $foreignCompany->documents()->count());
        $this->assertSame(0, $ownCompany->documents()->count());
    }

    public function test_manual_rows_submit_without_business_records_and_manager_can_return_correct_and_approve_once(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire équipe');
        $company = $this->makeCompany($prestataire, 'Entreprise équipe');
        $sourceDocument = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_DRAFT,
        ]);
        $manager = $this->makePrimaryManager();
        $rowWorkflow = app(CompanyBulkEntryRowWorkflowService::class);
        $batch = $rowWorkflow->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
            sourceDocument: $sourceDocument,
        );
        $row = $rowWorkflow->saveDraftRow($batch, $prestataire, [
            'last_name' => 'Amrani',
            'first_name' => 'Salma',
            'cin' => ' ab12345 ',
            'position' => 'Technicienne',
            'locker_number' => 'A-12',
        ]);

        $this->assertSame(0, $company->employees()->count());

        $this->actingAs($prestataire)
            ->put(route('prestataire.employees.bulk.rows.save', $batch), [
                'action' => 'submit',
                'rows' => [[
                    'id' => $row->getKey(),
                    'last_name' => 'Amrani',
                    'first_name' => 'Salma',
                    'cin' => 'ab12345',
                    'position' => 'Technicienne',
                    'locker_number' => 'A-12',
                ]],
            ])
            ->assertRedirect(route('prestataire.employees.bulk.show', $batch));

        $row->refresh();
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->status);
        $this->assertSame('AB12345', $row->data['cin']);
        $this->assertSame(0, $company->employees()->count());

        $this->actingAs($prestataire)
            ->put(route('prestataire.employees.bulk.rows.save', $batch), [
                'action' => 'save',
                'rows' => [[
                    'id' => $row->getKey(),
                    'last_name' => 'Amrani',
                    'first_name' => 'Salma',
                    'cin' => 'AB12345',
                    'position' => 'Modification interdite',
                    'locker_number' => 'A-12',
                ]],
            ])
            ->assertSessionHasErrors('row');
        $this->assertSame('Technicienne', $row->fresh()->data['position']);

        $this->actingAs($manager)
            ->put(route('gestionnaire.employees.bulk.rows.update', [$batch, $row]), [
                'rows' => [
                    $row->getKey() => [
                        'last_name' => 'Amrani',
                        'first_name' => 'Salma',
                        'cin' => 'AB12345',
                        'position' => 'Cheffe de chantier',
                        'locker_number' => 'A-12',
                    ],
                ],
            ])
            ->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));
        $this->assertSame('Cheffe de chantier', $row->fresh()->data['position']);

        $this->actingAs($manager)
            ->post(route('gestionnaire.employees.bulk.rows.add', $batch), [
                'last_name' => 'Deuxième',
                'first_name' => 'Employée',
                'cin' => 'CD98765',
                'position' => 'Agent',
                'locker_number' => '',
            ])
            ->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));
        $addedRow = $batch->rows()->where('data->cin', 'CD98765')->firstOrFail();
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $addedRow->status);

        $this->delete(route('gestionnaire.employees.bulk.rows.remove', [$batch, $addedRow]))
            ->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));
        $this->assertSame(CompanyBulkEntryRow::STATUS_REMOVED, $addedRow->fresh()->status);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'action' => 'manager_corrected',
        ]);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $addedRow->getKey(),
            'action' => 'removed',
        ]);

        $this->actingAs($manager)
            ->post(route('gestionnaire.employees.bulk.rows.return', [$batch, $row]), [
                'reason' => '',
            ])
            ->assertSessionHasErrors('reason');
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);

        $this->actingAs($manager)
            ->post(route('gestionnaire.employees.bulk.rows.return', [$batch, $row]), [
                'reason' => 'Confirmer la fonction.',
            ])
            ->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));
        $this->assertSame(CompanyBulkEntryRow::STATUS_RETURNED, $row->fresh()->status);

        $this->actingAs($prestataire)
            ->put(route('prestataire.employees.bulk.rows.save', $batch), [
                'action' => 'submit',
                'rows' => [[
                    'id' => $row->getKey(),
                    'last_name' => 'Amrani',
                    'first_name' => 'Salma',
                    'cin' => 'ab12345',
                    'position' => 'Responsable sécurité',
                    'locker_number' => 'A-12',
                ]],
            ])
            ->assertRedirect(route('prestataire.employees.bulk.show', $batch));

        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame('Responsable sécurité', $row->fresh()->data['position']);

        $this->actingAs($manager)
            ->post(route('gestionnaire.employees.bulk.rows.approve', [$batch, $row]))
            ->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));
        $this->actingAs($manager)
            ->post(route('gestionnaire.employees.bulk.rows.approve', [$batch, $row]))
            ->assertRedirect(route('gestionnaire.employees.bulk.show', $batch));

        $employee = $company->employees()->sole();
        $this->assertSame('AB12345', $employee->cin);
        $this->assertSame(CompanyEmployee::STATUS_DRAFT, $employee->status);
        $this->assertSame($row->getKey(), $employee->bulkEntryRow->getKey());
        $this->assertSame(count(CompanyEmployeeDocument::allTypes()), $employee->documents()->count());
        $this->assertSame(
            0,
            $employee->documents()->where('status', '!=', CompanyEmployeeDocument::STATUS_DRAFT)->count(),
        );
        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $row->fresh()->status);
        $this->assertSame(1, $company->employees()->count());
        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertDontSee(route('prestataire.employees.bulk.export-approved', $batch), false);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'action' => 'corrected',
        ]);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'action' => 'approved',
        ]);

        $approvedExport = app(CompanyBulkEntryEmployeeSpreadsheetService::class)
            ->export($batch->fresh(), approvedOnly: true);
        $approvedRows = $approvedExport->getActiveSheet()->rangeToArray('A2:E2')[0];
        $this->assertSame(['Amrani', 'Salma', 'AB12345', 'Responsable sécurité', 'A-12'], $approvedRows);
        $approvedExport->disconnectWorksheets();
    }

    public function test_duplicate_cin_is_rejected_within_a_company_but_allowed_in_another_company(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire CIN');
        $company = $this->makeCompany($prestataire, 'Entreprise CIN');
        $otherCompany = $this->makeCompany($prestataire, 'Autre entreprise CIN');
        $company->employees()->create([
            'first_name' => 'Employée',
            'last_name' => 'Existante',
            'cin' => 'AB12345',
            'position' => 'Agent',
            'status' => CompanyEmployee::STATUS_DRAFT,
        ]);

        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $employeeWorkflow = app(CompanyBulkEntryEmployeeWorkflowService::class);
        $duplicateBatch = $workflow->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $duplicateRow = $workflow->saveDraftRow($duplicateBatch, $prestataire, [
            'last_name' => 'Deuxième',
            'first_name' => 'Employée',
            'cin' => 'ab12345',
            'position' => 'Agent',
        ]);

        try {
            $employeeWorkflow->submitBatch($duplicateBatch, $prestataire);
            $this->fail('A duplicate CIN in the same company must prevent submission.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rows.'.$duplicateRow->getKey().'.cin', $exception->errors());
        }
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $duplicateRow->fresh()->status);

        $otherBatch = $workflow->createBatch(
            $otherCompany,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $otherRow = $workflow->saveDraftRow($otherBatch, $prestataire, [
            'last_name' => 'Même',
            'first_name' => 'CIN',
            'cin' => 'AB12345',
            'position' => 'Agent',
        ]);

        $this->assertSame(1, $employeeWorkflow->submitBatch($otherBatch, $prestataire));
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $otherRow->fresh()->status);
        $this->assertSame(1, $company->employees()->count());
        $this->assertSame(0, $otherCompany->employees()->count());
    }

    public function test_a_batch_submission_validates_every_line_before_marking_any_line_pending(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire validation');
        $company = $this->makeCompany($prestataire, 'Entreprise validation');
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $employeeWorkflow = app(CompanyBulkEntryEmployeeWorkflowService::class);
        $batch = $workflow->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $validRow = $workflow->saveDraftRow($batch, $prestataire, [
            'last_name' => 'Amrani',
            'first_name' => 'Salma',
            'cin' => 'AB12345',
            'position' => 'Agent',
        ]);
        $invalidRow = $workflow->saveDraftRow($batch, $prestataire, [
            'last_name' => 'Idrissi',
            'first_name' => 'Youssef',
            'cin' => null,
            'position' => '',
        ]);

        try {
            $employeeWorkflow->submitBatch($batch, $prestataire);
            $this->fail('Invalid lines must prevent the batch submission.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rows.'.$invalidRow->getKey().'.cin', $exception->errors());
            $this->assertArrayHasKey('rows.'.$invalidRow->getKey().'.position', $exception->errors());
        }

        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $validRow->fresh()->status);
        $this->assertSame(CompanyBulkEntryRow::STATUS_DRAFT, $invalidRow->fresh()->status);
        $this->assertSame(0, $company->employees()->count());
    }

    public function test_delegated_company_lists_batches_and_provider_cannot_access_another_companys_batch(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire délégué');
        $otherPrestataire = $this->makeUser('prestataire', 'Autre Prestataire');
        $company = $this->makeCompany($prestataire, 'Entreprise déléguée');
        $otherCompany = $this->makeCompany($otherPrestataire, 'Entreprise privée');
        $manager = $this->makePrimaryManager();
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $sourceDocument = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => CompanyDocument::STATUS_DRAFT,
        ]);
        $batch = $workflow->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
            sourceDocument: $sourceDocument,
        );
        $row = $workflow->saveDraftRow($batch, $prestataire, [
            'last_name' => 'Amrani',
            'first_name' => 'Salma',
            'cin' => 'AB12345',
            'position' => 'Agent',
        ]);
        app(CompanyBulkEntryEmployeeWorkflowService::class)->submitBatch($batch, $prestataire);
        $legacyBatch = $workflow->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $legacyRow = $workflow->saveDraftRow($legacyBatch, $prestataire, [
            'last_name' => 'Benali',
            'first_name' => 'Nora',
            'cin' => 'XY98765',
            'position' => 'Agent',
        ]);
        $workflow->submitRow($legacyRow, $prestataire);
        $otherBatch = $workflow->createBatch(
            $otherCompany,
            $otherPrestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );
        $readOnlyManager = $this->makeUser('gestionnaire', 'Gestionnaire lecture seule');
        $readOnlyManager->permissions()->attach(
            Permission::query()->where('name', 'employees.view')->firstOrFail(),
        );
        $readOnlyManager->assignedPrestataires()->attach($prestataire, [
            'assigned_by' => $manager->getKey(),
        ]);

        $this->actingAs($manager)
            ->get(route('gestionnaire.delegated.companies.show', [$prestataire, $company]))
            ->assertOk()
            ->assertSee('Listes de personnel à examiner')
            ->assertSee(route('gestionnaire.employees.bulk.show', $batch))
            ->assertSee(route('gestionnaire.employees.bulk.show', $legacyBatch))
            ->assertSee('Ancienne liste non rattachée au document');

        $this->actingAs($readOnlyManager)
            ->get(route('gestionnaire.employees.bulk.show', $batch))
            ->assertOk()
            ->assertSee('Salma')
            ->assertDontSee('Approuver la ligne');
        $this->actingAs($readOnlyManager)
            ->post(route('gestionnaire.employees.bulk.rows.approve', [$batch, $row]))
            ->assertForbidden();
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame(0, $company->employees()->count());
        $this->actingAs($readOnlyManager)
            ->get(route('gestionnaire.employees.bulk.show', $otherBatch))
            ->assertNotFound();

        $this->actingAs($prestataire)
            ->get(route('prestataire.employees.bulk.show', $otherBatch))
            ->assertNotFound();
    }

    public function test_classic_employee_pages_have_no_bulk_navigation_and_document_context_remains_required(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire navigation');
        $company = $this->makeCompany($prestataire, 'Entreprise navigation');
        $manager = $this->makeUser('gestionnaire', 'Gestionnaire navigation');
        $manager->permissions()->attach(
            Permission::query()->where('name', 'employees.view')->firstOrFail(),
        );
        $manager->assignedPrestataires()->attach($prestataire, [
            'assigned_by' => $manager->getKey(),
        ]);

        $providerLegacyUrl = route('prestataire.employees.index');
        $this->actingAs($prestataire)
            ->get($providerLegacyUrl)
            ->assertOk()
            ->assertSee('Mon équipe')
            ->assertSee('href="'.$providerLegacyUrl.'"', false)
            ->assertDontSee('Saisie groupée')
            ->assertDontSee('Ajouter une liste');
        $this->get('/prestataire/mon-equipe/listes')->assertMethodNotAllowed();
        $this->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertDontSee(str_replace(
                '&',
                '&amp;',
                route('prestataire.employees.bulk.create', [
                    'company_id' => $company->getKey(),
                    'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                ]),
            ), false);

        $managerLegacyUrl = route('gestionnaire.employees.index');
        $this->actingAs($manager)
            ->get($managerLegacyUrl)
            ->assertOk()
            ->assertSee('Gestion des équipes')
            ->assertSee('href="'.$managerLegacyUrl.'"', false)
            ->assertDontSee('Listes groupées à examiner');
        $this->get('/gestionnaire/gestion-equipes/listes')->assertNotFound();

        $this->actingAs($prestataire)
            ->get(route('prestataire.employees.bulk.create'))
            ->assertSessionHasErrors(['company_id', 'document_type']);
    }

    public function test_template_export_and_approved_export_are_available(): void
    {
        $prestataire = $this->makeUser('prestataire', 'Prestataire export');
        $company = $this->makeCompany($prestataire, 'Entreprise export');
        $workflow = app(CompanyBulkEntryRowWorkflowService::class);
        $batch = $workflow->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        );

        $this->actingAs($prestataire)
            ->get(route('prestataire.employees.bulk.template', [
                'company_id' => $company->getKey(),
                'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('content-disposition', 'attachment; filename=modele-liste-personnel.xlsx');

        $this->get(route('prestataire.employees.bulk.export-approved', $batch))
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=liste-personnel-lot-'.$batch->id.'-approuvees.xlsx');

        $template = app(CompanyBulkEntryEmployeeSpreadsheetService::class)->template();
        $headers = $template->getActiveSheet()->rangeToArray('A1:E1')[0];
        $this->assertSame(['Nom', 'Prénom', 'CIN', 'Fonction / poste', 'Numéro de cadenas'], $headers);
        $this->assertSame(0, $company->employees()->count());
        $template->disconnectWorksheets();
    }

    private function makeUser(string $roleName, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function makePrimaryManager(): User
    {
        $manager = $this->makeUser('gestionnaire', 'Gestionnaire principal');
        ManagerSettings::query()->updateOrCreate(
            ['id' => ManagerSettings::SINGLETON_ID],
            ['principal_user_id' => $manager->getKey()],
        );

        return $manager;
    }

    /**
     * @param  array<int, array{last_name: string, first_name: string, cin: string, position: string, locker_number: string}>  $employees
     * @return array{CompanyBulkEntryBatch, array<int, CompanyBulkEntryRow>}
     */
    private function createSubmittedEmployeeBatch(
        User $prestataire,
        Company $company,
        CompanyDocument $document,
        array $employees,
    ): array {
        $rowWorkflow = app(CompanyBulkEntryRowWorkflowService::class);
        $batch = $rowWorkflow->createBatch(
            $company,
            $prestataire,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_EXCEL,
            sourceFileName: 'personnel.xlsx',
            sourceDocument: $document,
        );
        $rows = [];

        foreach ($employees as $index => $employee) {
            $rows[] = $rowWorkflow->saveDraftRow(
                $batch,
                $prestataire,
                $employee,
                sourceRowNumber: $index + 2,
            );
        }

        app(CompanyBulkEntryEmployeeWorkflowService::class)->submitBatch($batch, $prestataire);

        return [
            $batch->fresh(),
            array_map(fn (CompanyBulkEntryRow $row): CompanyBulkEntryRow => $row->fresh(), $rows),
        ];
    }

    private function makeCompany(User $prestataire, string $name): Company
    {
        return $prestataire->companies()->create([
            'name' => $name,
            'status' => Company::STATUS_DRAFT,
        ]);
    }

    private function sourceImportPath(CompanyBulkEntryBatch $batch): string
    {
        $extension = strtolower(pathinfo((string) $batch->source_file_name, PATHINFO_EXTENSION));

        return 'companies/'.$batch->company_id.'/bulk-entry/'.$batch->getKey().'/source-import.'.$extension;
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function readWorkbook(string $path): array
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'personnel-bulk-entry-test-');
        $this->assertIsString($temporaryPath);

        try {
            file_put_contents($temporaryPath, Storage::disk('documents_private')->get($path));
            $spreadsheet = IOFactory::load($temporaryPath);

            try {
                return $spreadsheet->getActiveSheet()->rangeToArray('A1:E10', null, true, true, false);
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        } finally {
            if (file_exists($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, string>|null  $headers
     */
    private function excelFile(
        array $rows,
        ?array $headers = null,
        string $fileName = 'personnel.xlsx',
    ): UploadedFile {
        $spreadsheet = new Spreadsheet;
        $worksheet = $spreadsheet->getActiveSheet();
        $headers ??= ['Nom', 'Prénom', 'CIN', 'Fonction / poste', 'Numéro de cadenas'];

        foreach ($headers as $index => $header) {
            $worksheet->setCellValue(Coordinate::stringFromColumnIndex($index + 1).'1', $header);
        }

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                $worksheet->setCellValue(
                    Coordinate::stringFromColumnIndex($columnIndex + 1).($rowIndex + 2),
                    $value,
                );
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'employee-bulk-entry-');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile(
            $path,
            $fileName,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }
}
