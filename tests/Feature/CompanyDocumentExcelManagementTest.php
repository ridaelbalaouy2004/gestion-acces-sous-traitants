<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyTooling;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyListImportService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompanyDocumentExcelManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    public function test_bulk_entry_rows_are_managed_from_the_company_document_without_validating_the_document(): void
    {
        Storage::fake('documents_private');
        [$provider, $manager, $company] = $this->companyContext([
            'entreprises.view',
            'entreprises.download',
            'employees.view',
            'employees.edit',
            'employees.validate',
            'employees.reject',
        ]);
        $document = $this->document($company, CompanyDocument::TYPE_LISTE_PERSONNEL);
        $batch = app(CompanyBulkEntryRowWorkflowService::class)->createBatch(
            $company,
            $provider,
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
            sourceDocument: $document,
        );
        $rowWorkflow = app(CompanyBulkEntryRowWorkflowService::class);
        $row = $rowWorkflow->saveDraftRow($batch, $provider, [
            'last_name' => 'Alaoui',
            'first_name' => 'Mina',
            'cin' => 'CIN-001',
            'position' => 'Technicienne',
            'locker_number' => 'CAD-01',
        ]);
        $rowWorkflow->submitRow($row, $provider);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee('Consulter les données et valider les lignes Excel')
            ->assertDontSee('Contenu de la liste du personnel')
            ->assertDontSee('CIN-001');

        $this->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertOk()
            ->assertSee('Ligne')
            ->assertSee('Fonction / poste')
            ->assertSee('Alaoui')
            ->assertSee('CIN-001')
            ->assertSee(route('gestionnaire.companies.documents.download', [$company, $document]), false);

        $this->put(route('gestionnaire.companies.documents.excel.rows.update', [
            $company,
            $document,
            $batch,
            $row,
        ]), [
            'data' => [
                'last_name' => 'Alaoui',
                'first_name' => 'Mina',
                'cin' => 'CIN-001',
                'position' => 'Fonction corrigée',
                'locker_number' => 'CAD-01',
            ],
        ])->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame('Fonction corrigée', $row->fresh()->data['position']);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'action' => 'manager_corrected',
        ]);

        $this->post(route('gestionnaire.companies.documents.excel.rows.return', [
            $company,
            $document,
            $batch,
            $row,
        ]), ['reason' => 'Vérifier la fonction renseignée.'])
            ->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $this->assertSame(CompanyBulkEntryRow::STATUS_RETURNED, $row->fresh()->status);
        $this->assertSame('Vérifier la fonction renseignée.', $row->fresh()->return_reason);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(0, $company->employees()->count());
    }

    public function test_legacy_imported_rows_are_updated_and_removed_from_this_list_without_deleting_the_business_record(): void
    {
        Storage::fake('documents_private');
        [$provider, $manager, $company] = $this->companyContext([
            'entreprises.view',
            'toolings.view',
            'toolings.update',
        ]);
        $document = $this->document($company, CompanyDocument::TYPE_LISTE_OUTILLAGE);
        $tooling = $company->toolings()->create([
            'designation' => 'Perceuse',
            'category' => 'Électroportatif',
            'serial_number' => 'SER-100',
            'quantity' => 2,
            'status' => CompanyTooling::STATUS_DRAFT,
        ]);
        $tooling->history()->create([
            'user_id' => $provider->getKey(),
            'action' => 'created',
            'to_status' => CompanyTooling::STATUS_DRAFT,
            'metadata' => [
                'source' => 'excel_import',
                'source_file' => $document->file_name,
                'source_document_id' => $document->getKey(),
                'source_document_path' => $document->file_path,
                'excel_row' => 4,
            ],
        ]);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertOk()
            ->assertSee('Perceuse')
            ->assertSee('État physique')
            ->assertSee('4');

        $this->put(route('gestionnaire.companies.documents.excel.legacy.update', [
            $company,
            $document,
            $tooling,
        ]), [
            'data' => [
                'designation' => 'Perceuse mise à jour',
                'category' => 'Électroportatif',
                'internal_reference' => 'REF-02',
                'brand' => '',
                'model' => '',
                'serial_number' => 'SER-100',
                'quantity' => '3',
                'physical_condition' => 'good',
                'acquired_at' => '',
                'location' => 'Atelier',
                'description' => '',
                'observations' => '',
            ],
        ])->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $this->assertSame('Perceuse mise à jour', $tooling->fresh()->designation);
        $this->assertSame(3, $tooling->fresh()->quantity);
        $this->assertSame(CompanyTooling::STATUS_DRAFT, $tooling->fresh()->status);
        $this->assertDatabaseHas('company_tooling_histories', [
            'company_tooling_id' => $tooling->getKey(),
            'action' => 'excel_import_row_corrected',
        ]);

        $this->delete(route('gestionnaire.companies.documents.excel.legacy.remove', [
            $company,
            $document,
            $tooling,
        ]))->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $this->assertModelExists($tooling->fresh());
        $this->assertSame(CompanyTooling::STATUS_DRAFT, $tooling->fresh()->status);
        $this->assertDatabaseHas('company_tooling_histories', [
            'company_tooling_id' => $tooling->getKey(),
            'action' => 'excel_import_row_removed',
        ]);
        $this->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertOk()
            ->assertDontSee('Perceuse mise à jour');
        $this->assertNull(app(CompanyListImportService::class)->importedData($company, $document));
        Storage::disk('documents_private')->assertExists($document->file_path);
    }

    public function test_document_excel_management_checks_module_permissions_and_company_isolation(): void
    {
        Storage::fake('documents_private');
        [$provider, $manager, $company] = $this->companyContext(['entreprises.view']);
        $document = $this->document($company, CompanyDocument::TYPE_LISTE_MATERIEL);
        $otherProvider = $this->userWithRole('prestataire');
        $otherCompany = $this->companyFor($otherProvider);
        $otherDocument = $this->document($otherCompany, CompanyDocument::TYPE_LISTE_MATERIEL);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertForbidden();
        $this->get(route('gestionnaire.companies.documents.excel.show', [$otherCompany, $otherDocument]))
            ->assertNotFound();
        $this->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertDontSee('Consulter les données et valider les lignes Excel');
    }

    public function test_manager_can_add_a_tooling_review_row_without_importing_or_validating_the_document(): void
    {
        Storage::fake('documents_private');
        [$provider, $manager, $company] = $this->companyContext([
            'entreprises.view',
            'toolings.view',
            'toolings.update',
            'toolings.approve',
        ]);
        $document = $this->document($company, CompanyDocument::TYPE_LISTE_OUTILLAGE);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.rows.add', [$company, $document]), [
                'designation' => 'Clé dynamométrique',
                'category' => 'Clé',
                'serial_number' => 'OUT-001',
                'quantity' => 1,
            ])
            ->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $batch = CompanyBulkEntryBatch::query()->sole();
        $row = $batch->rows()->sole();
        $this->assertSame(CompanyBulkEntryBatch::MODULE_TOOLING, $batch->module);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->status);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(0, $company->toolings()->count());

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.rows.approve', [
                $company,
                $document,
                $batch,
                $row,
            ]))
            ->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $row->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(CompanyTooling::STATUS_DRAFT, $company->toolings()->sole()->status);
    }

    public function test_manager_can_add_and_approve_a_machinery_row_from_the_material_document(): void
    {
        Storage::fake('documents_private');
        [$provider, $manager, $company] = $this->companyContext([
            'entreprises.view',
            'machinery.view',
            'machinery.update',
            'machinery.approve',
        ]);
        $document = $this->document($company, CompanyDocument::TYPE_LISTE_MATERIEL);

        $this->actingAs($manager)
            ->post(route('gestionnaire.companies.documents.excel.rows.add', [$company, $document]), [
                'designation' => 'Chariot élévateur',
                'category' => 'Engin',
                'serial_number' => 'MAT-001',
            ])
            ->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $batch = CompanyBulkEntryBatch::query()->sole();
        $row = $batch->rows()->sole();
        $this->assertSame(CompanyBulkEntryBatch::MODULE_MACHINERY, $batch->module);
        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->status);

        $this->post(route('gestionnaire.companies.documents.excel.rows.approve', [
            $company,
            $document,
            $batch,
            $row,
        ]))->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $this->assertSame(CompanyBulkEntryRow::STATUS_APPROVED, $row->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(CompanyMachinery::STATUS_DRAFT, $company->machinery()->sole()->status);
    }

    public function test_machinery_excel_page_shows_its_columns_and_supports_correction_and_return(): void
    {
        Storage::fake('documents_private');
        [$provider, $manager, $company] = $this->companyContext([
            'entreprises.view',
            'machinery.view',
            'machinery.update',
            'machinery.reject',
        ]);
        $document = $this->document($company, CompanyDocument::TYPE_LISTE_MATERIEL);
        $rowWorkflow = app(CompanyBulkEntryRowWorkflowService::class);
        $batch = $rowWorkflow->createBatch(
            $company,
            $provider,
            CompanyBulkEntryBatch::MODULE_MACHINERY,
            CompanyBulkEntryBatch::SOURCE_EXCEL,
            sourceFileName: 'liste-materiel.xlsx',
            sourceDocument: $document,
        );
        $row = $rowWorkflow->saveDraftRow($batch, $provider, [
            'designation' => 'Compresseur',
            'category' => 'Air',
            'assignment' => 'Atelier',
            'brand' => 'Marque A',
            'model' => 'Modèle 1',
            'serial_number' => 'MAT-100',
            'registration_number' => 'IMM-100',
            'commissioned_at' => '2025-02-14',
            'description' => 'Compresseur principal',
        ]);
        $rowWorkflow->submitRow($row, $provider);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.documents.excel.show', [$company, $document]))
            ->assertOk()
            ->assertSee('Désignation')
            ->assertSee('Catégorie')
            ->assertSee('Affectation')
            ->assertSee('Marque')
            ->assertSee('Modèle')
            ->assertSee('Numéro de série')
            ->assertSee('Numéro d’immatriculation')
            ->assertSee('Date de mise en service')
            ->assertSee('Description')
            ->assertSee('Compresseur')
            ->assertSee('IMM-100')
            ->assertSee('Modifier')
            ->assertSee('Retourner la ligne');

        $this->put(route('gestionnaire.companies.documents.excel.rows.update', [
            $company,
            $document,
            $batch,
            $row,
        ]), [
            'data' => [
                'designation' => 'Compresseur révisé',
                'category' => 'Air',
                'assignment' => 'Atelier',
                'brand' => 'Marque A',
                'model' => 'Modèle 1',
                'serial_number' => 'MAT-100',
                'registration_number' => 'IMM-100',
                'commissioned_at' => '2025-02-14',
                'description' => 'Compresseur principal',
            ],
        ])->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $this->assertSame(CompanyBulkEntryRow::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame('Compresseur révisé', $row->fresh()->data['designation']);
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'action' => 'manager_corrected',
        ]);

        $this->post(route('gestionnaire.companies.documents.excel.rows.return', [
            $company,
            $document,
            $batch,
            $row,
        ]), ['reason' => 'Vérifier le numéro d’immatriculation.'])
            ->assertRedirect(route('gestionnaire.companies.documents.excel.show', [$company, $document]));

        $this->assertSame(CompanyBulkEntryRow::STATUS_RETURNED, $row->fresh()->status);
        $this->assertSame('Vérifier le numéro d’immatriculation.', $row->fresh()->return_reason);
        $this->assertSame(CompanyDocument::STATUS_PENDING, $document->fresh()->status);
        $this->assertSame(0, $company->machinery()->count());
        $this->assertDatabaseHas('company_bulk_entry_row_histories', [
            'row_id' => $row->getKey(),
            'reason' => 'Vérifier le numéro d’immatriculation.',
        ]);
    }

    public function test_bulk_entry_material_version_is_not_imported_again_when_the_document_is_approved(): void
    {
        Storage::fake('documents_private');
        [$provider, $manager, $company] = $this->companyContext(['entreprises.view']);
        $document = $this->document($company, CompanyDocument::TYPE_LISTE_MATERIEL);
        $version = $document->versions()->create([
            'version' => 1,
            'file_name' => $document->file_name,
            'file_path' => $document->file_path,
            'mime_type' => $document->mime_type,
            'uploaded_by' => $provider->getKey(),
            'uploaded_at' => now(),
            'is_current' => true,
        ]);
        app(CompanyBulkEntryRowWorkflowService::class)->createBatch(
            $company,
            $provider,
            CompanyBulkEntryBatch::MODULE_MACHINERY,
            CompanyBulkEntryBatch::SOURCE_EXCEL,
            sourceVersion: $version,
            sourceDocument: $document,
        );

        $summary = app(CompanyListImportService::class)->importPrepared($company, $document, $manager);

        $this->assertNull($summary);
        $this->assertSame(0, $company->machinery()->count());
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array{User, User, Company}
     */
    private function companyContext(array $permissions): array
    {
        $provider = $this->userWithRole('prestataire');
        $manager = $this->userWithRole('gestionnaire');
        $manager->assignedPrestataires()->attach($provider, ['assigned_by' => $manager->getKey()]);
        $manager->permissions()->attach(
            Permission::query()->whereIn('name', $permissions)->pluck('id'),
        );

        return [$provider, $manager, $this->companyFor($provider)];
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function companyFor(User $provider): Company
    {
        return $provider->companies()->create([
            'name' => 'Entreprise Excel',
            'status' => Company::STATUS_PENDING,
        ]);
    }

    private function document(Company $company, string $type): CompanyDocument
    {
        $path = 'companies/'.$company->getKey().'/'.$type.'.xlsx';
        Storage::disk('documents_private')->put($path, 'fake spreadsheet');

        return $company->documents()->create([
            'type' => $type,
            'label' => CompanyDocument::labelForType($type),
            'status' => CompanyDocument::STATUS_PENDING,
            'file_name' => $type.'.xlsx',
            'file_path' => $path,
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
