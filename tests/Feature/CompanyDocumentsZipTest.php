<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\ManagerSettings;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

class CompanyDocumentsZipTest extends TestCase
{
    use RefreshDatabase;

    private array $temporaryArchives = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        Storage::fake('documents_private');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryArchives as $archivePath) {
            if (is_file($archivePath)) {
                $this->assertTrue(unlink($archivePath));
            }
        }

        parent::tearDown();
    }

    public function test_provider_downloads_only_current_private_files_in_the_four_zip_folders(): void
    {
        config([
            'filesystems.disks.documents_private.driver' => 's3',
            'filesystems.disks.documents_private.root' => '',
        ]);

        $prestataire = $this->userWithRole('prestataire');
        $company = $this->company($prestataire, 'Entreprise Démo');
        $this->companyDocument(
            $company,
            CompanyDocument::TYPE_ASSURANCE_AT,
            'Brouillon assurance.pdf',
            'company/current.pdf',
            'current-company',
            true,
            true,
            'company/assurance-v1.pdf',
            'old-company',
        );
        $this->companyDocument(
            $company,
            CompanyDocument::TYPE_ASSURANCE_RC,
            'Attestation RC.pdf',
            'company/legacy.pdf',
            'legacy-company',
            createCurrentVersion: false,
        );
        $this->companyDocument($company, CompanyDocument::TYPE_LISTE_PERSONNEL, 'Personnel.xlsx', 'company/personnel-v2.xlsx', 'current-excel', true, false, 'company/personnel-v1.xlsx', 'old-excel');
        CompanyDocument::query()->create([
            'company_id' => $company->getKey(),
            'type' => CompanyDocument::TYPE_LISTE_MATERIEL,
            'label' => 'Fichier manquant',
            'status' => CompanyDocument::STATUS_PENDING,
            'file_name' => 'missing.pdf',
            'file_path' => 'missing/not-present.pdf',
        ]);
        CompanyDocument::query()->create([
            'company_id' => $company->getKey(),
            'type' => CompanyDocument::TYPE_LISTE_OUTILLAGE,
            'label' => 'Chemin invalide',
            'status' => CompanyDocument::STATUS_PENDING,
            'file_name' => 'outside.pdf',
            'file_path' => '../outside.pdf',
        ]);

        $employee = $company->employees()->create([
            'first_name' => 'Élodie',
            'last_name' => 'Tremblay',
            'cin' => 'AB12345',
            'position' => 'Technicienne',
            'status' => CompanyEmployee::STATUS_PENDING,
        ]);
        $this->employeeDocument($employee, CompanyEmployeeDocument::TYPE_CIN, 'Certificat.pdf', 'employee/cin.pdf', 'cin-content');
        $secondEmployeeDocument = $this->employeeDocument(
            $employee,
            CompanyEmployeeDocument::TYPE_CNSS,
            'Certificat.pdf',
            'employee/cnss.pdf',
            'cnss-content',
        );

        $machinery = $company->machinery()->create([
            'designation' => 'Camion principal',
            'category' => 'Transport',
            'status' => CompanyMachinery::STATUS_PENDING,
        ]);
        $this->machineryDocument($machinery, 'Assurance engin.pdf', 'machinery/assurance.pdf', 'machinery-content');

        $tooling = $company->toolings()->create([
            'designation' => 'Perceuse',
            'category' => 'Outillage',
            'quantity' => 1,
            'status' => CompanyTooling::STATUS_PENDING,
        ]);
        $this->toolingDocument($tooling, 'Certificat.pdf', 'tooling/certificat.pdf', 'tooling-content');

        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertSee(route('prestataire.companies.documents.complete-zip', $company), false)
            ->assertSee('Télécharger le dossier complet (.ZIP)');

        $response = $this->actingAs($prestataire)
            ->get(route('prestataire.companies.documents.complete-zip', $company))
            ->assertDownload('Dossier_Complet_entreprise_demo.zip');
        $entries = $this->archiveEntries($response);

        foreach ([
            "Documents de l'entreprise/",
            'Personnel/',
            'Engins/',
            'Outillage/',
            "Documents de l'entreprise/Brouillon_assurance.pdf",
            "Documents de l'entreprise/Attestation_RC.pdf",
            "Documents de l'entreprise/Personnel.xlsx",
            'Personnel/elodie_tremblay_'.$employee->getKey().'/Certificat.pdf',
            'Engins/camion_principal_'.$machinery->getKey().'/Assurance_engin.pdf',
            'Outillage/perceuse_'.$tooling->getKey().'/Certificat.pdf',
        ] as $entry) {
            $this->assertArrayHasKey($entry, $entries);
        }

        $this->assertSame('current-company', $entries["Documents de l'entreprise/Brouillon_assurance.pdf"]);
        $this->assertSame('current-excel', $entries["Documents de l'entreprise/Personnel.xlsx"]);
        $this->assertSame('legacy-company', $entries["Documents de l'entreprise/Attestation_RC.pdf"]);
        $this->assertArrayNotHasKey("Documents de l'entreprise/assurance-v1.pdf", $entries);
        $this->assertArrayNotHasKey("Documents de l'entreprise/personnel-v1.xlsx", $entries);
        $this->assertArrayNotHasKey("Documents de l'entreprise/missing.pdf", $entries);
        $this->assertArrayNotHasKey("Documents de l'entreprise/outside.pdf", $entries);
        $this->assertSame('machinery-content', $entries['Engins/camion_principal_'.$machinery->getKey().'/Assurance_engin.pdf']);
        $this->assertSame('tooling-content', $entries['Outillage/perceuse_'.$tooling->getKey().'/Certificat.pdf']);

        $employeeEntries = array_filter(
            array_keys($entries),
            fn (string $entry): bool => str_starts_with($entry, 'Personnel/elodie_tremblay_'.$employee->getKey().'/')
                && ! str_ends_with($entry, '/'),
        );
        $this->assertCount(2, $employeeEntries);
        $this->assertArrayHasKey(
            'Personnel/elodie_tremblay_'.$employee->getKey().'/Certificat-'.$secondEmployeeDocument->getKey().'.pdf',
            $entries,
        );
        $this->assertSame('cnss-content', $entries['Personnel/elodie_tremblay_'.$employee->getKey().'/Certificat-'.$secondEmployeeDocument->getKey().'.pdf']);

        foreach (array_keys($entries) as $entry) {
            $this->assertStringNotContainsString('storage/app/private', mb_strtolower($entry));
            $this->assertStringNotContainsString('..', $entry);
        }

        $binaryResponse = $response->baseResponse;
        $archivePath = $binaryResponse->getFile()->getPathname();
        $this->assertInstanceOf(BinaryFileResponse::class, $binaryResponse);
        $this->assertStringNotContainsString(sys_get_temp_dir(), $response->headers->get('Content-Disposition'));

        ob_start();
        $binaryResponse->sendContent();
        $downloadedBytes = ob_get_clean();

        $this->assertNotSame('', $downloadedBytes);
        $this->assertFileDoesNotExist($archivePath);
    }

    public function test_provider_cannot_download_another_providers_company_archive(): void
    {
        $prestataire = $this->userWithRole('prestataire');
        $otherPrestataire = $this->userWithRole('prestataire');
        $otherCompany = $this->company($otherPrestataire, 'Entreprise étrangère');

        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.documents.complete-zip', $otherCompany))
            ->assertNotFound();
    }

    public function test_manager_needs_every_download_permission_and_an_accessible_company(): void
    {
        $prestataire = $this->userWithRole('prestataire');
        $company = $this->company($prestataire, 'Entreprise gestionnaire');
        $this->companyDocument($company, CompanyDocument::TYPE_ASSURANCE_AT, 'Assurance.pdf', 'manager/assurance.pdf', 'manager-content');
        $this->companyDocument(
            $company,
            CompanyDocument::TYPE_ASSURANCE_RC,
            'Brouillon.pdf',
            'manager/brouillon.pdf',
            'draft-content',
            draft: true,
        );

        $manager = $this->userWithRole('gestionnaire');
        $manager->assignedPrestataires()->attach($prestataire, ['assigned_by' => $manager->getKey()]);
        $this->syncPermissions($manager, [
            'entreprises.view',
            'entreprises.download',
            'employees.download',
            'machinery.download',
            'toolings.download',
        ]);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee(route('gestionnaire.companies.documents.complete-zip', $company), false);

        $response = $this->actingAs($manager)
            ->get(route('gestionnaire.companies.documents.complete-zip', $company))
            ->assertDownload('Dossier_Complet_entreprise_gestionnaire.zip');
        $entries = $this->archiveEntries($response);
        $this->assertSame(
            'manager-content',
            $entries["Documents de l'entreprise/Assurance.pdf"],
        );
        $this->assertArrayNotHasKey(
            "Documents de l'entreprise/Brouillon.pdf",
            $entries,
        );
        $this->assertNull($entries['Personnel/']);
        $this->assertNull($entries['Engins/']);
        $this->assertNull($entries['Outillage/']);

        $otherCompany = $this->company($this->userWithRole('prestataire'), 'Entreprise non affectée');
        $this->get(route('gestionnaire.companies.documents.complete-zip', $otherCompany))
            ->assertNotFound();

        $this->syncPermissions($manager, [
            'entreprises.view',
            'entreprises.download',
            'employees.download',
            'machinery.download',
        ]);

        $this->get(route('gestionnaire.companies.documents.complete-zip', $company))
            ->assertForbidden();
        $this->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertDontSee(route('gestionnaire.companies.documents.complete-zip', $company), false);
    }

    public function test_delegated_zip_is_limited_to_the_primary_manager_and_matching_company(): void
    {
        $principal = $this->userWithRole('gestionnaire');
        ManagerSettings::query()->updateOrCreate(
            ['id' => ManagerSettings::SINGLETON_ID],
            ['principal_user_id' => $principal->getKey()],
        );
        $prestataire = $this->userWithRole('prestataire');
        $company = $this->company($prestataire, 'Entreprise déléguée');
        $this->companyDocument($company, CompanyDocument::TYPE_ASSURANCE_AT, 'Assurance.pdf', 'delegated/assurance.pdf', 'delegated-content');

        $route = route('gestionnaire.delegated.companies.documents.complete-zip', [$prestataire, $company]);

        $this->actingAs($principal)
            ->get(route('gestionnaire.delegated.companies.show', [$prestataire, $company]))
            ->assertOk()
            ->assertSee($route, false);

        $response = $this->actingAs($principal)->get($route)
            ->assertDownload('Dossier_Complet_entreprise_deleguee.zip');
        $this->assertSame('delegated-content', $this->archiveEntries($response)["Documents de l'entreprise/Assurance.pdf"]);

        $otherPrestataire = $this->userWithRole('prestataire');
        $otherCompany = $this->company($otherPrestataire, 'Autre entreprise');
        $this->get(route('gestionnaire.delegated.companies.documents.complete-zip', [$prestataire, $otherCompany]))
            ->assertNotFound();

        $assignedManager = $this->userWithRole('gestionnaire');
        $assignedManager->assignedPrestataires()->attach($prestataire, ['assigned_by' => $assignedManager->getKey()]);
        $this->syncPermissions($assignedManager, [
            'entreprises.download',
            'employees.download',
            'machinery.download',
            'toolings.download',
        ]);
        $this->actingAs($assignedManager)
            ->get(route('gestionnaire.delegated.companies.documents.complete-zip', [$prestataire, $company]))
            ->assertForbidden();

        $responsableSecurite = $this->userWithRole('responsable_securite');
        $this->actingAs($responsableSecurite)
            ->get(route('prestataire.companies.documents.complete-zip', $company))
            ->assertForbidden();

    }

    public function test_no_available_files_redirects_with_a_clear_message(): void
    {
        $prestataire = $this->userWithRole('prestataire');
        $company = $this->company($prestataire, 'Entreprise sans fichiers');

        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.documents.complete-zip', $company))
            ->assertRedirect(route('prestataire.companies.show', $company))
            ->assertSessionHas('status', 'Aucun fichier disponible pour créer le dossier complet.');
    }

    /**
     * @return array<string, string|null>
     */
    private function archiveEntries(TestResponse $response): array
    {
        $binaryResponse = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $binaryResponse);

        $archivePath = $binaryResponse->getFile()->getPathname();
        $this->temporaryArchives[] = $archivePath;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archivePath) === true);

        $entries = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $this->assertIsString($name);
            $entries[$name] = str_ends_with($name, '/') ? null : $zip->getFromIndex($index);
        }

        $this->assertTrue($zip->close());

        return $entries;
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function company(User $prestataire, string $name): Company
    {
        return $prestataire->companies()->create([
            'name' => $name,
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => Company::STATUS_VALIDATED,
        ]);
    }

    private function syncPermissions(User $manager, array $permissionNames): void
    {
        $manager->permissions()->sync(
            Permission::query()->whereIn('name', $permissionNames)->pluck('id'),
        );
    }

    private function companyDocument(
        Company $company,
        string $type,
        string $fileName,
        string $currentPath,
        string $currentContents,
        bool $createPreviousVersion = false,
        bool $draft = false,
        ?string $previousPath = null,
        ?string $previousContents = null,
        bool $createCurrentVersion = true,
    ): CompanyDocument {
        Storage::disk('documents_private')->put($currentPath, $currentContents);

        if ($previousPath !== null && $previousContents !== null) {
            Storage::disk('documents_private')->put($previousPath, $previousContents);
        }

        $document = $company->documents()->create([
            'type' => $type,
            'label' => CompanyDocument::labelForType($type),
            'status' => $draft ? CompanyDocument::STATUS_DRAFT : CompanyDocument::STATUS_PENDING,
            'file_name' => $fileName,
            'file_path' => $currentPath,
            'mime_type' => 'application/octet-stream',
        ]);

        if ($createPreviousVersion && $previousPath !== null) {
            $document->versions()->create([
                'version' => 1,
                'file_name' => basename($previousPath),
                'file_path' => $previousPath,
                'mime_type' => 'application/octet-stream',
                'uploaded_at' => now(),
                'is_current' => false,
            ]);
        }

        if ($createCurrentVersion) {
            $document->versions()->create([
                'version' => $createPreviousVersion && $previousPath !== null ? 2 : 1,
                'file_name' => $fileName,
                'file_path' => $currentPath,
                'mime_type' => 'application/octet-stream',
                'uploaded_at' => now(),
                'is_current' => true,
            ]);
        }

        return $document;
    }

    private function employeeDocument(
        CompanyEmployee $employee,
        string $type,
        string $fileName,
        string $path,
        string $contents,
    ): CompanyEmployeeDocument {
        Storage::disk('documents_private')->put($path, $contents);
        $document = $employee->documents()->create([
            'type' => $type,
            'label' => CompanyEmployeeDocument::labelForType($type),
            'status' => CompanyEmployeeDocument::STATUS_PENDING,
            'file_name' => $fileName,
            'file_path' => $path,
            'mime_type' => 'application/octet-stream',
        ]);
        $document->versions()->create([
            'version' => 1,
            'file_name' => $fileName,
            'file_path' => $path,
            'mime_type' => 'application/octet-stream',
            'uploaded_at' => now(),
            'is_current' => true,
        ]);

        return $document;
    }

    private function machineryDocument(
        CompanyMachinery $machinery,
        string $fileName,
        string $path,
        string $contents,
    ): CompanyMachineryDocument {
        Storage::disk('documents_private')->put($path, $contents);
        $document = $machinery->documents()->create([
            'type' => CompanyMachineryDocument::TYPE_INSURANCE,
            'label' => CompanyMachineryDocument::labelForType(CompanyMachineryDocument::TYPE_INSURANCE),
            'status' => CompanyMachineryDocument::STATUS_PENDING,
            'file_name' => $fileName,
            'file_path' => $path,
            'mime_type' => 'application/octet-stream',
        ]);
        $document->versions()->create([
            'version' => 1,
            'file_name' => $fileName,
            'file_path' => $path,
            'mime_type' => 'application/octet-stream',
            'uploaded_at' => now(),
            'is_current' => true,
        ]);

        return $document;
    }

    private function toolingDocument(
        CompanyTooling $tooling,
        string $fileName,
        string $path,
        string $contents,
    ): CompanyToolingDocument {
        Storage::disk('documents_private')->put($path, $contents);
        $document = $tooling->documents()->create([
            'type' => CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE,
            'label' => CompanyToolingDocument::labelForType(CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE),
            'status' => CompanyToolingDocument::STATUS_PENDING,
            'file_name' => $fileName,
            'file_path' => $path,
            'mime_type' => 'application/octet-stream',
        ]);
        $document->versions()->create([
            'version' => 1,
            'file_name' => $fileName,
            'file_path' => $path,
            'mime_type' => 'application/octet-stream',
            'uploaded_at' => now(),
            'is_current' => true,
        ]);

        return $document;
    }
}
