<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyEmployee;
use App\Models\CompanyMachinery;
use App\Models\CompanyTooling;
use App\Models\ManagerSettings;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompanyActivationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    public function test_manager_can_toggle_only_accessible_company_without_changing_resource_states_or_accounts(): void
    {
        $prestataire = $this->makeUserWithRole('prestataire', 'Prestataire activation');
        $company = $this->makeCompany($prestataire);
        $employee = $company->employees()->create([
            'first_name' => 'Employé',
            'last_name' => 'Rejeté',
            'status' => CompanyEmployee::STATUS_REJECTED,
        ]);
        $employeeDocument = $employee->documents()->create([
            'type' => 'cin',
            'label' => 'CIN',
            'status' => 'rejected',
            'file_name' => 'cin.pdf',
            'file_path' => 'companies/'.$company->getKey().'/employees/cin.pdf',
        ]);
        $machinery = $company->machinery()->create([
            'designation' => 'Engin validé',
            'category' => 'Chantier',
            'status' => CompanyMachinery::STATUS_VALIDATED,
        ]);
        $tooling = $company->toolings()->create([
            'designation' => 'Outillage brouillon',
            'category' => 'Manuel',
            'status' => CompanyTooling::STATUS_DRAFT,
        ]);
        $manager = $this->makeManager(['entreprises.view', 'entreprises.toggle_status']);
        $manager->assignedPrestataires()->attach($prestataire->getKey(), ['assigned_by' => $manager->getKey()]);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.index'))
            ->assertOk()
            ->assertSee('Désactiver')
            ->assertSee('data-confirm="Désactiver cette entreprise', false);

        $this->actingAs($manager)
            ->patch(route('gestionnaire.companies.activation.update', $company), ['is_active' => 'invalid'])
            ->assertSessionHasErrors('is_active');

        $this->actingAs($manager)
            ->patch(route('gestionnaire.companies.activation.update', $company), ['is_active' => '0'])
            ->assertRedirect(route('gestionnaire.companies.index'));

        $company->refresh();
        $this->assertFalse($company->is_active);
        $this->assertSame(Company::STATUS_PENDING, $company->status);
        $this->assertSame(CompanyEmployee::STATUS_REJECTED, $employee->fresh()->status);
        $this->assertSame(CompanyMachinery::STATUS_VALIDATED, $machinery->fresh()->status);
        $this->assertSame(CompanyTooling::STATUS_DRAFT, $tooling->fresh()->status);
        $this->assertSame('companies/'.$company->getKey().'/employees/cin.pdf', $employeeDocument->fresh()->file_path);
        $this->assertTrue((bool) $prestataire->fresh()->is_active);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.index'))
            ->assertOk()
            ->assertSee('Réactiver')
            ->assertSee('data-confirm="Réactiver cette entreprise', false);

        $this->actingAs($manager)
            ->patch(route('gestionnaire.companies.activation.update', $company), ['is_active' => '1'])
            ->assertRedirect(route('gestionnaire.companies.index'));

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.index'))
            ->assertOk()
            ->assertSee('Désactiver')
            ->assertSee('data-confirm="Désactiver cette entreprise', false);

        $this->assertTrue($company->fresh()->is_active);
        $this->assertSame(CompanyEmployee::STATUS_REJECTED, $employee->fresh()->status);
        $this->assertSame(CompanyMachinery::STATUS_VALIDATED, $machinery->fresh()->status);
        $this->assertSame(CompanyTooling::STATUS_DRAFT, $tooling->fresh()->status);
        $this->assertSame('companies/'.$company->getKey().'/employees/cin.pdf', $employeeDocument->fresh()->file_path);
        $this->assertDatabaseHas('company_review_histories', [
            'company_id' => $company->getKey(),
            'action' => 'company_deactivated',
        ]);
        $this->assertDatabaseHas('company_review_histories', [
            'company_id' => $company->getKey(),
            'action' => 'company_activated',
        ]);
    }

    public function test_company_toggle_requires_permission_and_manager_access_to_the_prestataire(): void
    {
        $prestataire = $this->makeUserWithRole('prestataire', 'Prestataire non autorisé');
        $company = $this->makeCompany($prestataire);
        $manager = $this->makeManager(['entreprises.view']);
        $manager->assignedPrestataires()->attach($prestataire->getKey(), ['assigned_by' => $manager->getKey()]);

        $this->actingAs($manager)
            ->patch(route('gestionnaire.companies.activation.update', $company), ['is_active' => '0'])
            ->assertForbidden();
        $this->assertTrue($company->fresh()->is_active);

        $authorizedManager = $this->makeManager(['entreprises.view', 'entreprises.toggle_status']);
        $this->actingAs($authorizedManager)
            ->patch(route('gestionnaire.companies.activation.update', $company), ['is_active' => '0'])
            ->assertNotFound();
        $this->actingAs($authorizedManager)
            ->patch(route('gestionnaire.companies.activation.update', 999999), ['is_active' => '0'])
            ->assertNotFound();
        $this->assertTrue($company->fresh()->is_active);
    }

    public function test_inactive_company_allows_reads_but_rejects_provider_mutations(): void
    {
        $prestataire = $this->makeUserWithRole('prestataire', 'Prestataire entreprise suspendue');
        $company = $this->makeCompany($prestataire, isActive: false);
        $company->employees()->create([
            'first_name' => 'Déjà existant',
            'last_name' => 'Employé',
            'status' => CompanyEmployee::STATUS_VALIDATED,
        ]);

        $this->actingAs($prestataire)
            ->get(route('prestataire.employees.index'))
            ->assertOk();
        $this->actingAs($prestataire)
            ->put(route('prestataire.companies.update', $company), [
                'name' => 'Nom modifié interdit',
                'activity' => 'Bâtiment',
                'assignment' => 'Chantier',
            ])
            ->assertStatus(409);
        $this->actingAs($prestataire)
            ->post(route('prestataire.employees.store'), [
                'company_id' => $company->getKey(),
                'first_name' => 'Nouvel',
                'last_name' => 'Employé',
            ])
            ->assertStatus(409);

        $this->assertSame('Entreprise activation', $company->fresh()->name);
        $this->assertDatabaseCount('company_employees', 1);
    }

    public function test_primary_manager_cannot_mutate_an_inactive_company_through_delegated_dossier(): void
    {
        $prestataire = $this->makeUserWithRole('prestataire', 'Prestataire délégué');
        $company = $this->makeCompany($prestataire, isActive: false);
        $manager = $this->makeManager([]);
        ManagerSettings::query()->updateOrCreate(
            ['id' => ManagerSettings::SINGLETON_ID],
            ['principal_user_id' => $manager->getKey()],
        );

        $this->actingAs($manager)
            ->put(route('gestionnaire.delegated.companies.update', [$prestataire, $company]), [
                'name' => 'Modification interdite',
                'activity' => 'Bâtiment',
                'assignment' => 'Chantier',
            ])
            ->assertStatus(409);

        $this->assertSame('Entreprise activation', $company->fresh()->name);
    }

    public function test_inactive_company_blocks_create_update_submit_and_validation_mutations_for_all_resources(): void
    {
        $prestataire = $this->makeUserWithRole('prestataire', 'Prestataire ressources suspendues');
        $company = $this->makeCompany($prestataire, isActive: false);
        $employee = $company->employees()->create([
            'first_name' => 'Employé',
            'last_name' => 'Existant',
            'status' => CompanyEmployee::STATUS_PENDING,
        ]);
        $machinery = $company->machinery()->create([
            'designation' => 'Engin existant',
            'category' => 'Levage',
            'status' => CompanyMachinery::STATUS_PENDING,
        ]);
        $tooling = $company->toolings()->create([
            'designation' => 'Outillage existant',
            'category' => 'Manuel',
            'status' => CompanyTooling::STATUS_PENDING,
        ]);

        $this->actingAs($prestataire)
            ->post(route('prestataire.employees.store'), [
                'company_id' => $company->getKey(),
                'first_name' => 'Nouvel',
                'last_name' => 'Employé',
            ])
            ->assertStatus(409);
        $this->actingAs($prestataire)
            ->post(route('prestataire.machinery.store'), [
                'company_id' => $company->getKey(),
                'designation' => 'Nouvel engin',
                'category' => 'Levage',
            ])
            ->assertStatus(409);
        $this->actingAs($prestataire)
            ->post(route('prestataire.toolings.store'), [
                'company_id' => $company->getKey(),
                'designation' => 'Nouvel outillage',
                'category' => 'Manuel',
            ])
            ->assertStatus(409);

        $this->actingAs($prestataire)
            ->put(route('prestataire.employees.update', $employee), [
                'company_id' => $company->getKey(),
                'first_name' => 'Employé modifié',
                'last_name' => 'Existant',
            ])
            ->assertStatus(409);
        $this->actingAs($prestataire)
            ->put(route('prestataire.machinery.update', $machinery), [
                'company_id' => $company->getKey(),
                'designation' => 'Engin modifié',
                'category' => 'Levage',
            ])
            ->assertStatus(409);
        $this->actingAs($prestataire)
            ->put(route('prestataire.toolings.update', $tooling), [
                'company_id' => $company->getKey(),
                'designation' => 'Outillage modifié',
                'category' => 'Manuel',
            ])
            ->assertStatus(409);

        $this->actingAs($prestataire)
            ->post(route('prestataire.employees.submit', $employee))
            ->assertStatus(409);
        $this->actingAs($prestataire)
            ->post(route('prestataire.machinery.submit', $machinery))
            ->assertStatus(409);
        $this->actingAs($prestataire)
            ->post(route('prestataire.toolings.submit', $tooling))
            ->assertStatus(409);

        $manager = $this->makeManager([
            'employees.view',
            'employees.validate',
            'machinery.view',
            'machinery.approve',
            'toolings.view',
            'toolings.approve',
        ]);
        $manager->assignedPrestataires()->attach($prestataire->getKey(), ['assigned_by' => $manager->getKey()]);

        $this->actingAs($manager)
            ->post(route('gestionnaire.employees.approve', $employee))
            ->assertStatus(409);
        $this->actingAs($manager)
            ->post(route('gestionnaire.machinery.approve', $machinery))
            ->assertStatus(409);
        $this->actingAs($manager)
            ->post(route('gestionnaire.toolings.approve', $tooling))
            ->assertStatus(409);
    }

    public function test_inactive_company_disables_validation_interface_and_active_company_restores_it(): void
    {
        $prestataire = $this->makeUserWithRole('prestataire', 'Prestataire interface validation');
        $company = $this->makeCompany($prestataire, isActive: false);
        $companyDocument = $company->documents()->create([
            'type' => 'assurance_at',
            'label' => 'Assurance',
            'status' => 'pending',
            'file_name' => 'assurance.pdf',
            'file_path' => 'companies/'.$company->getKey().'/assurance.pdf',
        ]);
        $employee = $company->employees()->create([
            'first_name' => 'Employé',
            'last_name' => 'Validation',
            'status' => CompanyEmployee::STATUS_PENDING,
        ]);
        $employeeDocument = $employee->documents()->create([
            'type' => 'cin',
            'label' => 'CIN',
            'status' => 'pending',
            'file_name' => 'cin.pdf',
            'file_path' => 'employees/'.$employee->getKey().'/cin.pdf',
        ]);
        $machinery = $company->machinery()->create([
            'designation' => 'Engin validation',
            'category' => 'Levage',
            'status' => CompanyMachinery::STATUS_PENDING,
        ]);
        $machineryDocument = $machinery->documents()->create([
            'type' => 'insurance',
            'label' => 'Assurance',
            'status' => 'pending',
            'file_name' => 'engin.pdf',
            'file_path' => 'machinery/'.$machinery->getKey().'/insurance.pdf',
        ]);
        $tooling = $company->toolings()->create([
            'designation' => 'Outillage validation',
            'category' => 'Manuel',
            'status' => CompanyTooling::STATUS_PENDING,
        ]);
        $toolingDocument = $tooling->documents()->create([
            'type' => 'technical_sheet',
            'label' => 'Fiche technique',
            'status' => 'pending',
            'file_name' => 'outillage.pdf',
            'file_path' => 'toolings/'.$tooling->getKey().'/technical-sheet.pdf',
        ]);
        $company->update(['status' => Company::STATUS_VALIDATED]);
        $manager = $this->makeManager([
            'entreprises.view',
            'entreprises.validate',
            'entreprises.reject',
            'employees.view',
            'employees.validate',
            'employees.reject',
            'machinery.view',
            'machinery.approve',
            'machinery.reject',
            'toolings.view',
            'toolings.approve',
            'toolings.reject',
        ]);
        $manager->assignedPrestataires()->attach($prestataire->getKey(), ['assigned_by' => $manager->getKey()]);

        $inactiveMessage = 'Entreprise désactivée : les validations et rejets sont suspendus.';

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee($inactiveMessage)
            ->assertSee('disabled', false);
        $this->actingAs($manager)
            ->get(route('gestionnaire.employees.show', $employee))
            ->assertOk()
            ->assertSee($inactiveMessage)
            ->assertSee('Valider ce document')
            ->assertSee('Rejeter ce document');
        $this->actingAs($manager)
            ->get(route('gestionnaire.machinery.show', $machinery))
            ->assertOk()
            ->assertSee($inactiveMessage)
            ->assertSee('Valider ce document')
            ->assertSee('Rejeter ce document');
        $this->actingAs($manager)
            ->get(route('gestionnaire.toolings.show', $tooling))
            ->assertOk()
            ->assertSee($inactiveMessage)
            ->assertSee('Valider ce document')
            ->assertSee('Rejeter ce document');
        ManagerSettings::query()->updateOrCreate(
            ['id' => ManagerSettings::SINGLETON_ID],
            ['principal_user_id' => $manager->getKey()],
        );
        $this->actingAs($manager)
            ->get(route('gestionnaire.delegated.companies.show', [$prestataire, $company]))
            ->assertOk()
            ->assertSee($inactiveMessage)
            ->assertSee('Valider ce document')
            ->assertSee('Rejeter ce document');

        $company->update(['is_active' => true]);
        $company->refresh();
        $this->assertTrue($company->is_active);
        $this->assertTrue((bool) $employee->fresh()->company->is_active);

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertDontSee($inactiveMessage);
        $this->actingAs($manager)
            ->get(route('gestionnaire.employees.show', $employee))
            ->assertOk()
            ->assertDontSee($inactiveMessage)
            ->assertSee('Valider ce document')
            ->assertSee('Rejeter ce document');
        $this->actingAs($manager)
            ->get(route('gestionnaire.machinery.show', $machinery))
            ->assertOk()
            ->assertDontSee($inactiveMessage)
            ->assertSee('Valider ce document')
            ->assertSee('Rejeter ce document');
        $this->actingAs($manager)
            ->get(route('gestionnaire.toolings.show', $tooling))
            ->assertOk()
            ->assertDontSee($inactiveMessage)
            ->assertSee('Valider ce document')
            ->assertSee('Rejeter ce document');
        $this->actingAs($manager)
            ->get(route('gestionnaire.delegated.companies.show', [$prestataire, $company]))
            ->assertOk()
            ->assertDontSee($inactiveMessage)
            ->assertSee('Valider ce document')
            ->assertSee('Rejeter ce document');

        $this->assertSame('pending', $companyDocument->fresh()->status);
        $this->assertSame('pending', $employeeDocument->fresh()->status);
        $this->assertSame('pending', $machineryDocument->fresh()->status);
        $this->assertSame('pending', $toolingDocument->fresh()->status);
    }

    public function test_inactive_company_keeps_document_consultation_and_download_read_only(): void
    {
        Storage::fake('documents_private');
        $prestataire = $this->makeUserWithRole('prestataire', 'Prestataire documents suspendus');
        $company = $this->makeCompany($prestataire, isActive: false);
        $companyDocument = $company->documents()->create([
            'type' => 'assurance_at',
            'label' => 'Assurance',
            'status' => 'validated',
            'file_name' => 'assurance.pdf',
            'file_path' => 'companies/'.$company->getKey().'/assurance.pdf',
        ]);
        Storage::disk('documents_private')->put($companyDocument->file_path, 'pdf');

        $employee = $company->employees()->create([
            'first_name' => 'Employé',
            'last_name' => 'Lecture',
            'status' => CompanyEmployee::STATUS_VALIDATED,
        ]);
        $employeeDocument = $employee->documents()->create([
            'type' => 'cin',
            'label' => 'CIN',
            'status' => 'validated',
            'file_name' => 'cin.pdf',
            'file_path' => 'employees/'.$employee->getKey().'/cin.pdf',
        ]);
        Storage::disk('documents_private')->put($employeeDocument->file_path, 'pdf');

        $machinery = $company->machinery()->create([
            'designation' => 'Engin lecture',
            'category' => 'Levage',
            'status' => CompanyMachinery::STATUS_VALIDATED,
        ]);
        $machineryDocument = $machinery->documents()->create([
            'type' => 'insurance',
            'label' => 'Assurance',
            'status' => 'validated',
            'file_name' => 'engin.pdf',
            'file_path' => 'machinery/'.$machinery->getKey().'/insurance.pdf',
        ]);
        Storage::disk('documents_private')->put($machineryDocument->file_path, 'pdf');

        $tooling = $company->toolings()->create([
            'designation' => 'Outillage lecture',
            'category' => 'Manuel',
            'status' => CompanyTooling::STATUS_VALIDATED,
        ]);
        $toolingDocument = $tooling->documents()->create([
            'type' => 'technical_sheet',
            'label' => 'Fiche technique',
            'status' => 'validated',
            'file_name' => 'outillage.pdf',
            'file_path' => 'toolings/'.$tooling->getKey().'/technical-sheet.pdf',
        ]);
        Storage::disk('documents_private')->put($toolingDocument->file_path, 'pdf');

        $this->actingAs($prestataire)
            ->get(route('prestataire.companies.documents.download', [$company, $companyDocument]))
            ->assertOk();
        $this->actingAs($prestataire)
            ->get(route('prestataire.employees.documents.download', [$employee, $employeeDocument]))
            ->assertOk();
        $this->actingAs($prestataire)
            ->get(route('prestataire.machinery.documents.download', [$machinery, $machineryDocument]))
            ->assertOk();
        $this->actingAs($prestataire)
            ->get(route('prestataire.toolings.documents.download', [$tooling, $toolingDocument]))
            ->assertOk();

        $this->assertTrue((bool) $prestataire->fresh()->is_active);
    }

    private function makeUserWithRole(string $roleName, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => str_replace(' ', '.', strtolower($name)).'@example.test',
        ]);
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role->getKey());

        return $user;
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function makeManager(array $permissions): User
    {
        $manager = $this->makeUserWithRole('gestionnaire', 'Gestionnaire '.uniqid());
        $manager->permissions()->sync(
            Permission::query()->whereIn('name', $permissions)->pluck('id'),
        );

        return $manager;
    }

    private function makeCompany(User $prestataire, bool $isActive = true): Company
    {
        return $prestataire->companies()->create([
            'name' => 'Entreprise activation',
            'activity' => 'Construction',
            'assignment' => 'Chantier',
            'status' => Company::STATUS_PENDING,
            'is_active' => $isActive,
        ]);
    }
}
