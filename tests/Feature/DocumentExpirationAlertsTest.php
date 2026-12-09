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
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentExpirationAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    public function test_manager_indexes_show_expiration_alerts_below_the_unchanged_status(): void
    {
        $this->travelTo('2026-12-08 10:00:00');
        [$manager, $provider, $company] = $this->managerContext();

        $this->addCompanyDocument($company, CompanyDocument::TYPE_ASSURANCE_AT, CompanyDocument::STATUS_VALIDATED, today()->addDays(7)->toDateString());
        $this->addCompanyDocument($company, CompanyDocument::TYPE_ASSURANCE_RC, CompanyDocument::STATUS_VALIDATED, today()->addDay()->toDateString());
        $this->addCompanyDocument($company, CompanyDocument::TYPE_PREVENTION_PLAN, CompanyDocument::STATUS_VALIDATED, today()->toDateString());

        $employee = $company->employees()->create([
            'first_name' => 'Nadia',
            'last_name' => 'Amrani',
            'cin' => 'AB12345',
            'position' => 'Technicienne',
            'status' => CompanyEmployee::STATUS_VALIDATED,
        ]);
        $this->addEmployeeDocument($employee, CompanyEmployeeDocument::TYPE_CIN, CompanyEmployeeDocument::STATUS_VALIDATED, today()->addDay()->toDateString());
        $this->addEmployeeDocument($employee, CompanyEmployeeDocument::TYPE_PHYSICAL_FITNESS, CompanyEmployeeDocument::STATUS_VALIDATED, today()->toDateString());
        $this->addEmployeeDocument($employee, CompanyEmployeeDocument::TYPE_ANTHROPOMETRIC_SHEET, CompanyEmployeeDocument::STATUS_VALIDATED, today()->subDay()->toDateString());
        $this->addEmployeeDocument($employee, CompanyEmployeeDocument::TYPE_PERMIT, CompanyEmployeeDocument::STATUS_REJECTED, today()->addDay()->toDateString());
        $this->addEmployeeDocument($employee, CompanyEmployeeDocument::TYPE_HABILITATIONS, CompanyEmployeeDocument::STATUS_VALIDATED, null);

        $machinery = $company->machinery()->create([
            'designation' => 'Pelle hydraulique',
            'category' => 'Terrassement',
            'status' => CompanyMachinery::STATUS_VALIDATED,
        ]);
        $this->addMachineryDocument($machinery, CompanyMachineryDocument::TYPE_INSURANCE, CompanyMachineryDocument::STATUS_VALIDATED, today()->addDays(7)->toDateString());
        $this->addMachineryDocument($machinery, CompanyMachineryDocument::TYPE_TECHNICAL_INSPECTION, CompanyMachineryDocument::STATUS_VALIDATED, today()->toDateString());
        $this->addMachineryDocument($machinery, CompanyMachineryDocument::TYPE_REGULATORY_CERTIFICATE, CompanyMachineryDocument::STATUS_VALIDATED, today()->subDay()->toDateString());

        $tooling = $company->toolings()->create([
            'designation' => 'Niveau laser',
            'category' => 'Mesure',
            'quantity' => 1,
            'status' => CompanyTooling::STATUS_VALIDATED,
        ]);
        $this->addToolingDocument($tooling, CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE, CompanyToolingDocument::STATUS_VALIDATED, today()->subDay()->toDateString());
        $training = $employee->trainings()->create([
            'title' => 'Sécurité incendie',
            'provider' => 'Institut de sécurité',
            'expires_at' => today()->addDays(7)->toDateString(),
        ]);

        $this->actingAs($provider)
            ->get(route('prestataire.companies.index'))
            ->assertOk()
            ->assertSee('Validée')
            ->assertSee('7 jours avant expiration')
            ->assertSee('Assurance AT')
            ->assertDontSee('Exp. :');

        $this->get(route('prestataire.employees.index'))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('1 jour avant expiration')
            ->assertSee('CIN');

        $this->get(route('prestataire.machinery.index'))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('7 jours avant expiration')
            ->assertSee('Assurance');

        $this->get(route('prestataire.toolings.index'))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('Expiré')
            ->assertSee('Certificat de contrôle');

        $this->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertSee('Assurance AT')
            ->assertDontSee('Exp. :')
            ->assertSee(today()->addDays(7)->format('d/m/Y'));

        $this->get(route('prestataire.employees.show', $employee))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('CIN')
            ->assertSee('Formation : Sécurité incendie')
            ->assertSee('7 jours avant expiration')
            ->assertDontSee('<span class="block text-slate-600">Permis</span>', false)
            ->assertDontSee('<span class="block text-slate-600">Habilitations</span>', false);

        $this->get(route('prestataire.machinery.show', $machinery))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('Visite technique');

        $this->get(route('prestataire.toolings.show', $tooling))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('Certificat de contrôle');

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.index'))
            ->assertOk()
            ->assertSee('Validée')
            ->assertSee('7 jours avant expiration')
            ->assertSee('Assurance AT')
            ->assertSee('1 jour avant expiration')
            ->assertSee('Assurance RC')
            ->assertSee("Expiration aujourd'hui")
            ->assertSee('Plan de prévention')
            ->assertDontSee('Exp. :');

        $this->get(route('gestionnaire.employees.index'))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('1 jour avant expiration')
            ->assertSee('CIN')
            ->assertSee("Expiration aujourd'hui")
            ->assertSee('Aptitude physique')
            ->assertSee('Expiré')
            ->assertSee('Fiche anthropométrique')
            ->assertDontSee('<span class="block text-slate-600">Permis</span>', false)
            ->assertDontSee('<span class="block text-slate-600">Habilitations</span>', false);

        $this->get(route('gestionnaire.machinery.index'))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('7 jours avant expiration')
            ->assertSee('Assurance')
            ->assertSee("Expiration aujourd'hui")
            ->assertSee('Visite technique')
            ->assertSee('Expiré')
            ->assertSee('Certificat réglementaire');

        $this->get(route('gestionnaire.toolings.index'))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('Expiré')
            ->assertSee('Certificat de contrôle');

        $this->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('Assurance AT');

        $this->get(route('gestionnaire.employees.show', $employee))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('CIN')
            ->assertSee('Formation : Sécurité incendie')
            ->assertSee('7 jours avant expiration')
            ->assertDontSee('<span class="block text-slate-600">Permis</span>', false)
            ->assertDontSee('<span class="block text-slate-600">Habilitations</span>', false);

        $this->get(route('gestionnaire.machinery.show', $machinery))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('Visite technique');

        $this->get(route('gestionnaire.toolings.show', $tooling))
            ->assertOk()
            ->assertSee('Validé')
            ->assertSee('Certificat de contrôle');

        $this->assertSame(Company::STATUS_VALIDATED, $company->fresh()->status);
        $this->assertSame(CompanyEmployee::STATUS_VALIDATED, $employee->fresh()->status);
        $this->assertSame(CompanyMachinery::STATUS_VALIDATED, $machinery->fresh()->status);
        $this->assertSame(CompanyTooling::STATUS_VALIDATED, $tooling->fresh()->status);
    }

    public function test_company_index_uses_the_current_version_after_date_edits_and_replacements(): void
    {
        $this->travelTo('2026-12-08 10:00:00');
        [$manager, $provider, $company] = $this->managerContext();
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_ASSURANCE_AT,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_ASSURANCE_AT),
            'status' => CompanyDocument::STATUS_VALIDATED,
            'file_name' => 'assurance-at.pdf',
            'file_path' => 'companies/'.$company->getKey().'/assurance-at.pdf',
            'expires_at' => today()->toDateString(),
        ]);
        $previousVersion = $document->versions()->create([
            'version' => 1,
            'file_name' => 'assurance-at-v1.pdf',
            'file_path' => 'companies/'.$company->getKey().'/assurance-at-v1.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'expires_at' => today()->toDateString(),
            'is_current' => false,
        ]);
        $currentVersion = $document->versions()->create([
            'version' => 2,
            'file_name' => 'assurance-at-v2.pdf',
            'file_path' => 'companies/'.$company->getKey().'/assurance-at-v2.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'expires_at' => today()->addDays(30)->toDateString(),
            'is_current' => true,
        ]);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.index'))
            ->assertOk()
            ->assertDontSee('<span class="block text-slate-600">Assurance AT</span>', false);

        $this->patch(route('gestionnaire.companies.documents.versions.dates.update', [
            $company,
            $document,
            $currentVersion,
        ]), [
            'expires_at' => today()->addDays(7)->toDateString(),
        ])->assertRedirect();

        $this->get(route('gestionnaire.companies.index'))
            ->assertOk()
            ->assertSee('7 jours avant expiration')
            ->assertSee('Assurance AT');

        $this->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee('7 jours avant expiration')
            ->assertSee('Assurance AT');

        Storage::fake('documents_private');
        $this->actingAs($provider)
            ->post(route('prestataire.companies.documents.store', [
                $company,
                CompanyDocument::TYPE_ASSURANCE_AT,
            ]), [
                'document' => UploadedFile::fake()->create('assurance-at-remplacement.pdf', 100, 'application/pdf'),
                'expires_at' => today()->addDays(30)->toDateString(),
            ])
            ->assertRedirect(route('prestataire.companies.show', $company));

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.index'))
            ->assertOk()
            ->assertDontSee('<span class="block text-slate-600">Assurance AT</span>', false);

        $this->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertDontSee('<span class="block text-slate-600">Assurance AT</span>', false);

        $this->actingAs($provider)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertDontSee('<span class="block text-slate-600">Assurance AT</span>', false);

        $this->assertFalse($previousVersion->fresh()->is_current);
        $this->assertSame(
            today()->addDays(30)->toDateString(),
            $document->fresh()->currentVersion()->firstOrFail()->expires_at->toDateString(),
        );
    }

    /**
     * @return array{User, User, Company}
     */
    private function managerContext(): array
    {
        $provider = User::factory()->create(['name' => 'Prestataire alertes']);
        $provider->roles()->attach(Role::query()->where('name', 'prestataire')->firstOrFail());

        $manager = User::factory()->create(['name' => 'Gestionnaire alertes']);
        $manager->roles()->attach(Role::query()->where('name', 'gestionnaire')->firstOrFail());
        $manager->assignedPrestataires()->attach($provider, ['assigned_by' => $manager->getKey()]);
        $manager->permissions()->sync(
            Permission::query()
                ->whereIn('name', [
                    'entreprises.view',
                    'entreprises.edit',
                    'employees.view',
                    'machinery.view',
                    'toolings.view',
                ])
                ->pluck('id'),
        );

        $company = $provider->companies()->create([
            'name' => 'Entreprise alertes',
            'activity' => 'Construction',
            'assignment' => 'Site A',
            'status' => Company::STATUS_VALIDATED,
        ]);

        return [$manager, $provider, $company];
    }

    private function addCompanyDocument(Company $company, string $type, string $status, ?string $expiresAt): CompanyDocument
    {
        $document = $company->documents()->create([
            'type' => $type,
            'label' => CompanyDocument::labelForType($type),
            'status' => $status,
            'file_name' => $type.'.pdf',
            'file_path' => 'companies/'.$company->getKey().'/'.$type.'.pdf',
        ]);
        $document->versions()->create([
            'version' => 1,
            'file_name' => $type.'.pdf',
            'file_path' => 'companies/'.$company->getKey().'/'.$type.'.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'expires_at' => $expiresAt,
            'is_current' => true,
        ]);

        return $document;
    }

    private function addEmployeeDocument(CompanyEmployee $employee, string $type, string $status, ?string $expiresAt): CompanyEmployeeDocument
    {
        $document = $employee->documents()->create([
            'type' => $type,
            'label' => CompanyEmployeeDocument::labelForType($type),
            'status' => $status,
            'file_name' => $type.'.pdf',
            'file_path' => 'employees/'.$employee->getKey().'/'.$type.'.pdf',
        ]);
        $document->versions()->create([
            'version' => 1,
            'file_name' => $type.'.pdf',
            'file_path' => 'employees/'.$employee->getKey().'/'.$type.'.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'expires_at' => $expiresAt,
            'is_current' => true,
        ]);

        return $document;
    }

    private function addMachineryDocument(CompanyMachinery $machinery, string $type, string $status, ?string $expiresAt): CompanyMachineryDocument
    {
        $document = $machinery->documents()->create([
            'type' => $type,
            'label' => CompanyMachineryDocument::labelForType($type),
            'status' => $status,
            'file_name' => $type.'.pdf',
            'file_path' => 'machinery/'.$machinery->getKey().'/'.$type.'.pdf',
        ]);
        $document->versions()->create([
            'version' => 1,
            'file_name' => $type.'.pdf',
            'file_path' => 'machinery/'.$machinery->getKey().'/'.$type.'.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'expires_at' => $expiresAt,
            'is_current' => true,
        ]);

        return $document;
    }

    private function addToolingDocument(CompanyTooling $tooling, string $type, string $status, ?string $expiresAt): CompanyToolingDocument
    {
        $document = $tooling->documents()->create([
            'type' => $type,
            'label' => CompanyToolingDocument::labelForType($type),
            'status' => $status,
            'file_name' => $type.'.pdf',
            'file_path' => 'toolings/'.$tooling->getKey().'/'.$type.'.pdf',
        ]);
        $document->versions()->create([
            'version' => 1,
            'file_name' => $type.'.pdf',
            'file_path' => 'toolings/'.$tooling->getKey().'/'.$type.'.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'expires_at' => $expiresAt,
            'is_current' => true,
        ]);

        return $document;
    }
}
