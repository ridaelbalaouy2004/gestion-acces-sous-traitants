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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentExpirationPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    public function test_provider_and_primary_manager_forms_follow_the_document_expiration_matrix(): void
    {
        ['provider' => $provider, 'manager' => $manager, 'company' => $company, 'employee' => $employee, 'machinery' => $machinery, 'tooling' => $tooling] = $this->createFixture();

        $providerPages = [
            'company' => $this->actingAs($provider)->get(route('prestataire.companies.show', $company))->assertOk()->getContent(),
            'employee' => $this->get(route('prestataire.employees.show', $employee))->assertOk()->getContent(),
            'machinery' => $this->get(route('prestataire.machinery.show', $machinery))->assertOk()->getContent(),
            'tooling' => $this->get(route('prestataire.toolings.show', $tooling))->assertOk()->getContent(),
        ];
        $managerPage = $this->actingAs($manager)
            ->get(route('gestionnaire.delegated.companies.show', [$provider, $company]))
            ->assertOk()
            ->getContent();

        $modules = [
            'company' => [
                'types' => CompanyDocument::allTypes(),
                'expiring' => [
                    CompanyDocument::TYPE_ASSURANCE_AT,
                    CompanyDocument::TYPE_ASSURANCE_RC,
                    CompanyDocument::TYPE_PREVENTION_PLAN,
                ],
                'providerAction' => fn (string $type): string => route('prestataire.companies.documents.store', [$company, $type]),
                'managerAction' => fn (string $type): string => route('gestionnaire.delegated.companies.documents.store', [$provider, $company, $type]),
            ],
            'employee' => [
                'types' => CompanyEmployeeDocument::allTypes(),
                'expiring' => [
                    CompanyEmployeeDocument::TYPE_CIN,
                    CompanyEmployeeDocument::TYPE_PHYSICAL_FITNESS,
                    CompanyEmployeeDocument::TYPE_ANTHROPOMETRIC_SHEET,
                    CompanyEmployeeDocument::TYPE_PERMIT,
                    CompanyEmployeeDocument::TYPE_NOMINATIVE_AT,
                    CompanyEmployeeDocument::TYPE_HABILITATIONS,
                ],
                'providerAction' => fn (string $type): string => route('prestataire.employees.documents.store', [$employee, $type]),
                'managerAction' => fn (string $type): string => route('gestionnaire.delegated.employees.documents.store', [$provider, $employee, $type]),
            ],
            'machinery' => [
                'types' => CompanyMachineryDocument::allTypes(),
                'expiring' => [
                    CompanyMachineryDocument::TYPE_INSURANCE,
                    CompanyMachineryDocument::TYPE_TECHNICAL_INSPECTION,
                    CompanyMachineryDocument::TYPE_REGULATORY_CERTIFICATE,
                ],
                'providerAction' => fn (string $type): string => route('prestataire.machinery.documents.store', [$machinery, $type]),
                'managerAction' => fn (string $type): string => route('gestionnaire.delegated.machinery.documents.store', [$provider, $machinery, $type]),
            ],
            'tooling' => [
                'types' => CompanyToolingDocument::standardTypes(),
                'expiring' => [CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE],
                'providerAction' => fn (string $type): string => route('prestataire.toolings.documents.store', [$tooling, $type]),
                'managerAction' => fn (string $type): string => route('gestionnaire.delegated.toolings.documents.store', [$provider, $tooling, $type]),
            ],
        ];

        foreach ($modules as $module => $configuration) {
            foreach ($configuration['types'] as $type) {
                $expected = in_array($type, $configuration['expiring'], true);

                $this->assertFormHasExpiration(
                    $providerPages[$module],
                    $configuration['providerAction']($type),
                    $expected,
                );
                $this->assertFormHasExpiration(
                    $managerPage,
                    $configuration['managerAction']($type),
                    $expected,
                );
            }

            $this->assertStringNotContainsString('01/01/2000', $providerPages[$module]);
        }

        $this->assertStringNotContainsString('01/01/2000', $managerPage);
    }

    public function test_manager_detail_views_hide_stored_dates_for_nonrenewable_document_types(): void
    {
        $fixture = $this->createFixture();
        $manager = $fixture['manager'];
        $company = $fixture['company'];
        $employee = $fixture['employee'];
        $machinery = $fixture['machinery'];
        $tooling = $fixture['tooling'];

        $manager->permissions()->sync(
            Permission::query()
                ->whereIn('name', [
                    'entreprises.view',
                    'employees.view',
                    'machinery.view',
                    'toolings.view',
                ])
                ->pluck('id'),
        );
        $company->update(['status' => Company::STATUS_VALIDATED]);
        $employee->update(['status' => CompanyEmployee::STATUS_PENDING]);
        $machinery->update(['status' => CompanyMachinery::STATUS_PENDING]);
        $tooling->update(['status' => CompanyTooling::STATUS_PENDING]);

        foreach ([
            [$company->documents(), 'companies/'.$company->getKey().'/'],
            [$employee->documents(), 'company-employees/'.$employee->getKey().'/'],
            [$machinery->documents(), 'company-machinery/'.$machinery->getKey().'/'],
            [$tooling->documents(), 'company-toolings/'.$tooling->getKey().'/'],
        ] as [$documents, $directory]) {
            $documents->update([
                'status' => 'pending',
                'file_name' => 'document.pdf',
                'file_path' => $directory.'document.pdf',
            ]);
        }

        $this->actingAs($manager);
        $companyHtml = $this->get(route('gestionnaire.companies.show', $company))->assertOk()->getContent();
        $employeeHtml = $this->get(route('gestionnaire.employees.show', $employee))->assertOk()->getContent();
        $machineryHtml = $this->get(route('gestionnaire.machinery.show', $machinery))->assertOk()->getContent();
        $toolingHtml = $this->get(route('gestionnaire.toolings.show', $tooling))->assertOk()->getContent();

        foreach ([$companyHtml, $employeeHtml, $machineryHtml, $toolingHtml] as $html) {
            $this->assertStringNotContainsString('01/01/2000', $html);
            $this->assertStringContainsString('31/12/2099', $html);
        }

    }

    public function test_hidden_expiration_dates_are_ignored_and_preserved_for_provider_and_manager_uploads(): void
    {
        Storage::fake('documents_private');
        Notification::fake();
        $fixture = $this->createFixture();
        $provider = $fixture['provider'];
        $manager = $fixture['manager'];
        $company = $fixture['company'];
        $employee = $fixture['employee'];
        $machinery = $fixture['machinery'];
        $tooling = $fixture['tooling'];
        $managerReturnUrl = route('gestionnaire.delegated.companies.show', [$provider, $company]);

        $targets = [
            [
                'document' => $company->documents()->where('type', CompanyDocument::TYPE_LISTE_MATERIEL)->firstOrFail(),
                'providerAction' => route('prestataire.companies.documents.store', [$company, CompanyDocument::TYPE_LISTE_MATERIEL]),
                'providerReturnUrl' => route('prestataire.companies.show', $company),
                'managerAction' => route('gestionnaire.delegated.companies.documents.store', [$provider, $company, CompanyDocument::TYPE_LISTE_MATERIEL]),
            ],
            [
                'document' => $employee->documents()->where('type', CompanyEmployeeDocument::TYPE_CNSS)->firstOrFail(),
                'providerAction' => route('prestataire.employees.documents.store', [$employee, CompanyEmployeeDocument::TYPE_CNSS]),
                'providerReturnUrl' => route('prestataire.employees.show', $employee),
                'managerAction' => route('gestionnaire.delegated.employees.documents.store', [$provider, $employee, CompanyEmployeeDocument::TYPE_CNSS]),
            ],
            [
                'document' => $machinery->documents()->where('type', CompanyMachineryDocument::TYPE_REGISTRATION_CARD)->firstOrFail(),
                'providerAction' => route('prestataire.machinery.documents.store', [$machinery, CompanyMachineryDocument::TYPE_REGISTRATION_CARD]),
                'providerReturnUrl' => route('prestataire.machinery.show', $machinery),
                'managerAction' => route('gestionnaire.delegated.machinery.documents.store', [$provider, $machinery, CompanyMachineryDocument::TYPE_REGISTRATION_CARD]),
            ],
            [
                'document' => $tooling->documents()->where('type', CompanyToolingDocument::TYPE_CONFORMITY_CERTIFICATE)->firstOrFail(),
                'providerAction' => route('prestataire.toolings.documents.store', [$tooling, CompanyToolingDocument::TYPE_CONFORMITY_CERTIFICATE]),
                'providerReturnUrl' => route('prestataire.toolings.show', $tooling),
                'managerAction' => route('gestionnaire.delegated.toolings.documents.store', [$provider, $tooling, CompanyToolingDocument::TYPE_CONFORMITY_CERTIFICATE]),
            ],
        ];

        foreach ($targets as $index => $target) {
            foreach ([
                ['user' => $provider, 'action' => $target['providerAction'], 'returnUrl' => $target['providerReturnUrl']],
                ['user' => $manager, 'action' => $target['managerAction'], 'returnUrl' => $managerReturnUrl],
            ] as $uploadContext) {
                $this->actingAs($uploadContext['user'])
                    ->post($uploadContext['action'], [
                        'document' => UploadedFile::fake()->create('document-'.$index.'.pdf', 100, 'application/pdf'),
                        'expires_at' => 'not-a-date',
                    ])
                    ->assertRedirect($uploadContext['returnUrl'])
                    ->assertSessionHasNoErrors();

                $this->assertSame('2000-01-01', $target['document']->fresh()->expires_at->format('Y-m-d'));
            }
        }
    }

    public function test_expiring_document_types_still_validate_malformed_dates_for_provider_and_manager_uploads(): void
    {
        Storage::fake('documents_private');
        Notification::fake();
        $fixture = $this->createFixture();
        $provider = $fixture['provider'];
        $manager = $fixture['manager'];
        $company = $fixture['company'];
        $employee = $fixture['employee'];
        $machinery = $fixture['machinery'];
        $tooling = $fixture['tooling'];

        $targets = [
            [
                'document' => $company->documents()->where('type', CompanyDocument::TYPE_ASSURANCE_AT)->firstOrFail(),
                'providerAction' => route('prestataire.companies.documents.store', [$company, CompanyDocument::TYPE_ASSURANCE_AT]),
                'managerAction' => route('gestionnaire.delegated.companies.documents.store', [$provider, $company, CompanyDocument::TYPE_ASSURANCE_AT]),
            ],
            [
                'document' => $employee->documents()->where('type', CompanyEmployeeDocument::TYPE_CIN)->firstOrFail(),
                'providerAction' => route('prestataire.employees.documents.store', [$employee, CompanyEmployeeDocument::TYPE_CIN]),
                'managerAction' => route('gestionnaire.delegated.employees.documents.store', [$provider, $employee, CompanyEmployeeDocument::TYPE_CIN]),
            ],
            [
                'document' => $machinery->documents()->where('type', CompanyMachineryDocument::TYPE_INSURANCE)->firstOrFail(),
                'providerAction' => route('prestataire.machinery.documents.store', [$machinery, CompanyMachineryDocument::TYPE_INSURANCE]),
                'managerAction' => route('gestionnaire.delegated.machinery.documents.store', [$provider, $machinery, CompanyMachineryDocument::TYPE_INSURANCE]),
            ],
            [
                'document' => $tooling->documents()->where('type', CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE)->firstOrFail(),
                'providerAction' => route('prestataire.toolings.documents.store', [$tooling, CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE]),
                'managerAction' => route('gestionnaire.delegated.toolings.documents.store', [$provider, $tooling, CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE]),
            ],
        ];

        foreach ($targets as $index => $target) {
            foreach ([
                ['user' => $provider, 'action' => $target['providerAction']],
                ['user' => $manager, 'action' => $target['managerAction']],
            ] as $uploadContext) {
                $this->actingAs($uploadContext['user'])
                    ->post($uploadContext['action'], [
                        'document' => UploadedFile::fake()->create('document-'.$index.'.pdf', 100, 'application/pdf'),
                        'expires_at' => 'not-a-date',
                    ])
                    ->assertSessionHasErrors('expires_at');

                $this->assertNull($target['document']->fresh()->file_path);
            }
        }
    }

    private function assertFormHasExpiration(string $html, string $action, bool $expected): void
    {
        $actionPosition = strpos($html, 'action="'.$action.'"');
        $this->assertNotFalse($actionPosition, 'Expected document form action was not rendered: '.$action);

        $formStart = strrpos(substr($html, 0, $actionPosition), '<form');
        $formEnd = strpos($html, '</form>', $actionPosition);
        $this->assertNotFalse($formStart);
        $this->assertNotFalse($formEnd);

        $form = substr($html, $formStart, $formEnd - $formStart);
        $this->assertSame($expected, str_contains($form, 'name="expires_at"'), $action);
    }

    /**
     * @return array{
     *     provider: User,
     *     manager: User,
     *     company: Company,
     *     employee: CompanyEmployee,
     *     machinery: CompanyMachinery,
     *     tooling: CompanyTooling
     * }
     */
    private function createFixture(): array
    {
        $provider = User::factory()->create();
        $provider->roles()->attach(Role::query()->where('name', 'prestataire')->firstOrFail());

        $manager = User::factory()->create();
        $manager->roles()->attach(Role::query()->where('name', 'gestionnaire')->firstOrFail());
        $manager->assignedPrestataires()->attach($provider, ['assigned_by' => $manager->getKey()]);
        ManagerSettings::query()->updateOrCreate(
            ['id' => ManagerSettings::SINGLETON_ID],
            ['principal_user_id' => $manager->getKey()],
        );

        $company = $provider->companies()->create([
            'name' => 'Entreprise politique expiration',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => Company::STATUS_DRAFT,
        ]);
        foreach (CompanyDocument::allTypes() as $type) {
            $company->documents()->create([
                'type' => $type,
                'label' => CompanyDocument::labelForType($type),
                'status' => CompanyDocument::STATUS_DRAFT,
                'expires_at' => in_array($type, [
                    CompanyDocument::TYPE_ASSURANCE_AT,
                    CompanyDocument::TYPE_ASSURANCE_RC,
                    CompanyDocument::TYPE_PREVENTION_PLAN,
                ], true) ? '2099-12-31' : '2000-01-01',
            ]);
        }

        $employee = $company->employees()->create([
            'first_name' => 'Amina',
            'last_name' => 'Test',
            'cin' => 'AB12345',
            'position' => 'Technicienne',
            'status' => CompanyEmployee::STATUS_DRAFT,
        ]);
        foreach (CompanyEmployeeDocument::allTypes() as $type) {
            $employee->documents()->create([
                'type' => $type,
                'label' => CompanyEmployeeDocument::labelForType($type),
                'status' => CompanyEmployeeDocument::STATUS_DRAFT,
                'expires_at' => in_array($type, [
                    CompanyEmployeeDocument::TYPE_CIN,
                    CompanyEmployeeDocument::TYPE_PHYSICAL_FITNESS,
                    CompanyEmployeeDocument::TYPE_ANTHROPOMETRIC_SHEET,
                    CompanyEmployeeDocument::TYPE_PERMIT,
                    CompanyEmployeeDocument::TYPE_NOMINATIVE_AT,
                    CompanyEmployeeDocument::TYPE_HABILITATIONS,
                ], true) ? '2099-12-31' : '2000-01-01',
            ]);
        }

        $machinery = $company->machinery()->create([
            'designation' => 'Engin politique expiration',
            'category' => 'Transport',
            'status' => CompanyMachinery::STATUS_DRAFT,
        ]);
        foreach (CompanyMachineryDocument::allTypes() as $type) {
            $machinery->documents()->create([
                'type' => $type,
                'label' => CompanyMachineryDocument::labelForType($type),
                'status' => CompanyMachineryDocument::STATUS_DRAFT,
                'expires_at' => $type === CompanyMachineryDocument::TYPE_REGISTRATION_CARD ? '2000-01-01' : '2099-12-31',
            ]);
        }

        $tooling = $company->toolings()->create([
            'designation' => 'Outillage politique expiration',
            'category' => 'Protection',
            'quantity' => 1,
            'status' => CompanyTooling::STATUS_DRAFT,
        ]);
        foreach (CompanyToolingDocument::standardTypes() as $type) {
            $tooling->documents()->create([
                'type' => $type,
                'label' => CompanyToolingDocument::labelForType($type),
                'status' => CompanyToolingDocument::STATUS_DRAFT,
                'expires_at' => $type === CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE ? '2099-12-31' : '2000-01-01',
            ]);
        }

        return compact('provider', 'manager', 'company', 'employee', 'machinery', 'tooling');
    }
}
