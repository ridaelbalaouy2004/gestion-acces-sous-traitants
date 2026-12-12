<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyToolingDocument;
use App\Models\ManagerSettings;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentVersionDateWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    public function test_provider_updates_dates_for_each_current_version_without_reuploading_or_changing_status(): void
    {
        Storage::fake('documents_private');
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise des versions',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $documents = $this->createVersionedDocuments($company);

        foreach ($documents as $kind => $fixture) {
            $path = $fixture['current']->file_path;
            Storage::disk('documents_private')->put($path, 'original file bytes');

            $response = $this->actingAs($provider)->patch(
                route($this->dateUpdateRoute($kind), [$fixture['resource'], $fixture['document'], $fixture['current']]),
                ['issued_at' => '2024-12-01', 'expires_at' => '2025-12-31'],
            );

            $response->assertRedirect();
            $this->assertSame('2024-12-01', $fixture['current']->fresh()->issued_at->format('Y-m-d'));
            $this->assertSame('2025-12-31', $fixture['current']->fresh()->expires_at->format('Y-m-d'));
            $this->assertSame('2021-02-01', $fixture['document']->fresh()->expires_at->format('Y-m-d'));
            $this->assertSame('validated', $fixture['document']->fresh()->status);
            $this->assertSame(2, $fixture['document']->versions()->count());
            $this->assertSame('2019-02-01', $fixture['previous']->fresh()->expires_at->format('Y-m-d'));
            $this->assertSame('original file bytes', Storage::disk('documents_private')->get($path));

            if ($kind === 'machinery' || $kind === 'tooling') {
                $this->assertSame('2021-01-01', $fixture['document']->fresh()->issued_at->format('Y-m-d'));
            }

            $history = $this->historyFor($kind, $fixture['resource'], $fixture['document']);
            $this->assertSame('document_version_dates_updated', $history->action);
            $this->assertSame($provider->getKey(), $history->user_id);
            $this->assertSame($fixture['current']->getKey(), $history->metadata['document_version_id']);
            $this->assertSame('2021-01-01', $history->metadata['issued_at_before']);
            $this->assertSame('2024-12-01', $history->metadata['issued_at_after']);
            $this->assertSame('2021-02-01', $history->metadata['expires_at_before']);
            $this->assertSame('2025-12-31', $history->metadata['expires_at_after']);
            $this->assertArrayHasKey('modified_at', $history->metadata);
        }
    }

    public function test_provider_can_update_only_expiration_date_and_see_it_after_refresh_for_each_module(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise expiration seule',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $fixtures = $this->createVersionedDocuments($company);
        $showRouteByKind = [
            'company' => 'prestataire.companies.show',
            'employee' => 'prestataire.employees.show',
            'machinery' => 'prestataire.machinery.show',
            'tooling' => 'prestataire.toolings.show',
        ];

        foreach ($fixtures as $kind => $fixture) {
            $path = $fixture['current']->file_path;
            Storage::fake('documents_private');
            Storage::disk('documents_private')->put($path, 'unchanged document bytes');
            $statusBefore = $fixture['document']->status;

            $this->actingAs($provider)
                ->patch(
                    route($this->dateUpdateRoute($kind), [
                        $fixture['resource'],
                        $fixture['document'],
                        $fixture['current'],
                    ]),
                    ['expires_at' => '2025-12-30'],
                )
                ->assertRedirect();

            $this->assertSame('2025-12-30', $fixture['current']->fresh()->expires_at->format('Y-m-d'));
            $this->assertSame('2021-01-01', $fixture['current']->fresh()->issued_at->format('Y-m-d'));
            $this->assertSame(2, $fixture['document']->versions()->count());
            $this->assertSame($statusBefore, $fixture['document']->fresh()->status);
            $this->assertSame('unchanged document bytes', Storage::disk('documents_private')->get($path));

            $this->actingAs($provider)
                ->get(route($showRouteByKind[$kind], $fixture['resource']))
                ->assertOk()
                ->assertSee('value="2025-12-30"', false);
        }
    }

    public function test_provider_uploads_store_dates_on_new_versions_and_preserve_the_previous_version(): void
    {
        Storage::fake('documents_private');
        Notification::fake();
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise téléversement versionné',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'draft',
        ]);
        $documents = $this->createVersionedDocuments($company);

        foreach ($documents as $kind => $fixture) {
            $oldPath = $fixture['current']->file_path;
            Storage::disk('documents_private')->put($oldPath, 'old document bytes');
            $response = $this->actingAs($provider)->post(
                route($this->uploadRoute($kind), [$fixture['resource'], $this->documentType($kind)]),
                [
                    'document' => UploadedFile::fake()->create('remplacement.pdf', 100, 'application/pdf'),
                    'issued_at' => '2026-01-10',
                    'expires_at' => '2027-01-10',
                ],
            );

            $response->assertRedirect();
            $currentVersion = $fixture['document']->fresh()->currentVersion()->firstOrFail();
            $this->assertSame(3, $fixture['document']->versions()->count());
            $this->assertSame('2026-01-10', $currentVersion->issued_at->format('Y-m-d'));
            $this->assertSame('2027-01-10', $currentVersion->expires_at->format('Y-m-d'));
            $this->assertSame('2021-02-01', $fixture['current']->fresh()->expires_at->format('Y-m-d'));
            $this->assertSame('old document bytes', Storage::disk('documents_private')->get($oldPath));
        }
    }

    public function test_editing_a_noncurrent_version_does_not_change_the_current_document_dates(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise versions historiques',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $fixture = $this->createVersionedDocuments($company)['company'];

        $response = $this->actingAs($provider)->patch(
            route($this->dateUpdateRoute('company'), [$company, $fixture['document'], $fixture['previous']]),
            ['issued_at' => '2018-01-01', 'expires_at' => '2018-02-01'],
        );

        $response->assertRedirect();
        $this->assertSame('2018-02-01', $fixture['previous']->fresh()->expires_at->format('Y-m-d'));
        $this->assertSame('2021-02-01', $fixture['current']->fresh()->expires_at->format('Y-m-d'));
        $this->assertSame('2021-02-01', $fixture['document']->fresh()->expires_at->format('Y-m-d'));
        $this->assertSame(2, $fixture['document']->versions()->count());
    }

    public function test_date_update_rejects_invalid_dates_and_non_date_fields_without_changing_the_document(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise validation dates',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $fixture = $this->createVersionedDocuments($company)['company'];

        $this->actingAs($provider)
            ->patch(
                route($this->dateUpdateRoute('company'), [$company, $fixture['document'], $fixture['current']]),
                ['issued_at' => 'not-a-date', 'status' => 'rejected'],
            )
            ->assertSessionHasErrors(['issued_at', 'status']);

        $this->assertSame('2021-01-01', $fixture['current']->fresh()->issued_at->format('Y-m-d'));
        $this->assertSame('validated', $fixture['document']->fresh()->status);
        $this->assertDatabaseMissing('company_review_histories', [
            'company_document_id' => $fixture['document']->getKey(),
            'action' => 'document_version_dates_updated',
        ]);

        $this->actingAs($provider)
            ->patch(
                route($this->dateUpdateRoute('company'), [$company, $fixture['document'], $fixture['current']]),
                [],
            )
            ->assertSessionHasErrors('issued_at');

        $listDocument = $company->documents()->create([
            'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'status' => 'validated',
        ]);
        $listVersion = $listDocument->versions()->create([
            'version' => 1,
            'file_name' => 'personnel.pdf',
            'file_path' => 'companies/personnel.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'is_current' => true,
        ]);

        $this->actingAs($provider)
            ->patch(
                route($this->dateUpdateRoute('company'), [$company, $fixture['document'], $listVersion]),
                ['issued_at' => '2024-12-01'],
            )
            ->assertNotFound();

        $this->actingAs($provider)
            ->patch(
                route($this->dateUpdateRoute('company'), [$company, $listDocument, $listVersion]),
                ['issued_at' => '2024-12-01', 'expires_at' => '2025-12-31'],
            )
            ->assertSessionHasErrors('expires_at');

        $this->assertNull($listVersion->fresh()->expires_at);
    }

    public function test_manager_edit_permissions_are_required_for_each_document_module(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise permissions par module',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $fixtures = $this->createVersionedDocuments($company);
        $manager = $this->userWithRole('gestionnaire');
        $manager->assignedPrestataires()->attach($provider, ['assigned_by' => $manager->getKey()]);

        $permissionsByKind = [
            'company' => ['entreprises.view', 'entreprises.edit'],
            'employee' => ['employees.view', 'employees.edit'],
            'machinery' => ['machinery.view', 'machinery.update'],
            'tooling' => ['toolings.view', 'toolings.update'],
        ];
        $routeByKind = [
            'company' => 'gestionnaire.companies.documents.versions.dates.update',
            'employee' => 'gestionnaire.employees.documents.versions.dates.update',
            'machinery' => 'gestionnaire.machinery.documents.versions.dates.update',
            'tooling' => 'gestionnaire.toolings.documents.versions.dates.update',
        ];
        $showRouteByKind = [
            'company' => 'gestionnaire.companies.show',
            'employee' => 'gestionnaire.employees.show',
            'machinery' => 'gestionnaire.machinery.show',
            'tooling' => 'gestionnaire.toolings.show',
        ];
        $viewPermissions = ['entreprises.view', 'employees.view', 'machinery.view', 'toolings.view'];
        $editPermissions = ['entreprises.edit', 'employees.edit', 'machinery.update', 'toolings.update'];
        $dayByKind = ['company' => 10, 'employee' => 11, 'machinery' => 12, 'tooling' => 13];

        $manager->permissions()->sync(Permission::query()->whereIn('name', $viewPermissions)->pluck('id'));

        foreach ($fixtures as $kind => $fixture) {
            $this->actingAs($manager)
                ->patch(
                    route($routeByKind[$kind], [$fixture['resource'], $fixture['document'], $fixture['current']]),
                    ['issued_at' => '2024-12-01'],
                )
                ->assertForbidden();
        }

        $manager->permissions()->sync(
            Permission::query()->whereIn('name', array_merge($viewPermissions, $editPermissions))->pluck('id'),
        );

        foreach ($fixtures as $kind => $fixture) {
            $newIssuedAt = '2024-12-'.str_pad((string) $dayByKind[$kind], 2, '0', STR_PAD_LEFT);
            $newExpiresAt = '2025-12-'.str_pad((string) $dayByKind[$kind], 2, '0', STR_PAD_LEFT);
            $this->actingAs($manager)
                ->get(route($showRouteByKind[$kind], $fixture['resource']))
                ->assertOk()
                ->assertSee('Modifier les dates');

            $response = $this->actingAs($manager)
                ->patch(
                    route($routeByKind[$kind], [$fixture['resource'], $fixture['document'], $fixture['current']]),
                    ['issued_at' => $newIssuedAt, 'expires_at' => $newExpiresAt],
                );

            $this->assertTrue(
                $response->isRedirect(),
                "Authorized date edit was denied for the {$kind} module.",
            );

            $this->assertSame($newIssuedAt, $fixture['current']->fresh()->issued_at->format('Y-m-d'));
            $this->assertSame($newExpiresAt, $fixture['current']->fresh()->expires_at->format('Y-m-d'));
        }
    }

    public function test_provider_and_manager_access_are_scoped_and_respect_edit_permissions(): void
    {
        $provider = $this->userWithRole('prestataire');
        $otherProvider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise protégée',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $fixture = $this->createVersionedDocuments($company)['company'];

        $this->actingAs($otherProvider)
            ->patch(
                route($this->dateUpdateRoute('company'), [$company, $fixture['document'], $fixture['current']]),
                ['issued_at' => '2024-12-01'],
            )
            ->assertNotFound();

        $manager = $this->userWithRole('gestionnaire');
        $manager->assignedPrestataires()->attach($provider, ['assigned_by' => $manager->getKey()]);
        $manager->permissions()->sync(Permission::query()->where('name', 'entreprises.view')->pluck('id'));

        $this->actingAs($manager)
            ->patch(
                route('gestionnaire.companies.documents.versions.dates.update', [$company, $fixture['document'], $fixture['current']]),
                ['issued_at' => '2024-12-01'],
            )
            ->assertForbidden();

        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertDontSee('Modifier les dates');

        $securityUser = $this->userWithRole('responsable_securite');
        $this->actingAs($securityUser)
            ->patch(
                route($this->dateUpdateRoute('company'), [$company, $fixture['document'], $fixture['current']]),
                ['issued_at' => '2024-12-01'],
            )
            ->assertForbidden();

        $this->assertSame('2021-01-01', $fixture['current']->fresh()->issued_at->format('Y-m-d'));

        $manager->permissions()->sync(
            Permission::query()->whereIn('name', ['entreprises.view', 'entreprises.edit'])->pluck('id'),
        );
        $this->actingAs($manager)
            ->get(route('gestionnaire.companies.show', $company))
            ->assertOk()
            ->assertSee('Modifier les dates');
        $this->actingAs($manager)
            ->patch(
                route('gestionnaire.companies.documents.versions.dates.update', [$company, $fixture['document'], $fixture['current']]),
                ['issued_at' => '2024-12-01', 'expires_at' => '2025-12-31'],
            )
            ->assertRedirect();

        $this->assertSame('2024-12-01', $fixture['current']->fresh()->issued_at->format('Y-m-d'));
    }

    public function test_delegated_date_edit_is_restricted_to_primary_manager_and_updates_the_version(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise gestion déléguée',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $fixture = $this->createVersionedDocuments($company)['company'];

        $manager = $this->userWithRole('gestionnaire');
        $manager->assignedPrestataires()->attach($provider, ['assigned_by' => $manager->getKey()]);

        $this->actingAs($manager)
            ->patch(
                route('gestionnaire.delegated.companies.documents.versions.dates.update', [
                    $provider,
                    $company,
                    $fixture['document'],
                    $fixture['current'],
                ]),
                ['issued_at' => '2024-12-01', 'expires_at' => '2025-12-31'],
            )
            ->assertForbidden();

        ManagerSettings::query()->updateOrCreate(
            ['id' => ManagerSettings::SINGLETON_ID],
            ['principal_user_id' => $manager->getKey()],
        );
        $this->actingAs($manager)
            ->get(route('gestionnaire.delegated.companies.show', [$provider, $company]))
            ->assertOk()
            ->assertSee('Modifier les dates');

        $this->actingAs($manager)
            ->patch(
                route('gestionnaire.delegated.companies.documents.versions.dates.update', [
                    $provider,
                    $company,
                    $fixture['document'],
                    $fixture['current'],
                ]),
                ['issued_at' => '2024-12-01', 'expires_at' => '2025-12-31'],
            )
            ->assertRedirect();

        $this->assertSame('2024-12-01', $fixture['current']->fresh()->issued_at->format('Y-m-d'));
    }

    public function test_delegated_manager_can_see_and_update_dates_for_each_document_module(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise dates déléguées par module',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $fixtures = $this->createVersionedDocuments($company);
        $manager = $this->userWithRole('gestionnaire');
        ManagerSettings::query()->updateOrCreate(
            ['id' => ManagerSettings::SINGLETON_ID],
            ['principal_user_id' => $manager->getKey()],
        );
        $manager->permissions()->sync(
            Permission::query()
                ->whereIn('name', ['entreprises.edit', 'employees.edit', 'machinery.update', 'toolings.update'])
                ->pluck('id'),
        );
        $routeByKind = [
            'company' => 'gestionnaire.delegated.companies.documents.versions.dates.update',
            'employee' => 'gestionnaire.delegated.employees.documents.versions.dates.update',
            'machinery' => 'gestionnaire.delegated.machinery.documents.versions.dates.update',
            'tooling' => 'gestionnaire.delegated.toolings.documents.versions.dates.update',
        ];

        $response = $this->actingAs($manager)
            ->get(route('gestionnaire.delegated.companies.show', [$provider, $company]))
            ->assertOk()
            ->assertSee('data-version-date-form', false);
        $this->assertHtmlDetailsAreCollapsed(
            $response->getContent(),
            'Historique des versions et dates documentaires',
        );

        foreach ($fixtures as $kind => $fixture) {
            $dateUpdateUrl = route($routeByKind[$kind], [
                $provider,
                $fixture['resource'],
                $fixture['document'],
                $fixture['current'],
            ]);
            $response->assertSee('action="'.$dateUpdateUrl.'"', false);
            $uploadForm = $this->formMarkup($response->getContent(), 'data-document-upload-form', $fixture['document']->getKey());
            $dateForm = $this->formMarkup(
                $response->getContent(),
                'data-version-date-form',
                $fixture['document']->getKey(),
                $dateUpdateUrl,
            );

            $this->assertStringContainsString('type="file"', $uploadForm);
            $this->assertStringNotContainsString($dateUpdateUrl, $uploadForm);
            $this->assertStringContainsString($dateUpdateUrl, $dateForm);
            $this->assertStringContainsString('name="_method" value="PATCH"', $dateForm);
            $this->assertStringContainsString('name="expires_at"', $dateForm);
            $this->assertStringNotContainsString('type="file"', $dateForm);
            $this->assertStringContainsString('Modifier les dates', $response->getContent());
            $this->assertStringContainsString('Enregistrer les dates', $dateForm);

            $this->actingAs($manager)
                ->patch($dateUpdateUrl, ['issued_at' => '2024-12-15', 'expires_at' => '2025-12-15'])
                ->assertRedirect();

            $this->assertSame('2024-12-15', $fixture['current']->fresh()->issued_at->format('Y-m-d'));
            $this->assertSame('2025-12-15', $fixture['current']->fresh()->expires_at->format('Y-m-d'));
        }
    }

    public function test_provider_version_history_shows_dates_and_the_inline_edit_action_for_all_modules(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise affichage versions',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $documents = $this->createVersionedDocuments($company);
        $showRoutes = [
            'company' => 'prestataire.companies.show',
            'employee' => 'prestataire.employees.show',
            'machinery' => 'prestataire.machinery.show',
            'tooling' => 'prestataire.toolings.show',
        ];

        foreach ($documents as $kind => $fixture) {
            $response = $this->actingAs($provider)
                ->get(route($showRoutes[$kind], $fixture['resource']))
                ->assertOk()
                ->assertSee('Version 2')
                ->assertSee('Émission :')
                ->assertSee('01/01/2021')
                ->assertSee('data-version-date-form', false);
            $this->assertHtmlDetailsAreCollapsed(
                $response->getContent(),
                'Historique des versions et dates documentaires',
            );

            $dateUpdateUrl = route($this->dateUpdateRoute($kind), [
                $fixture['resource'],
                $fixture['document'],
                $fixture['current'],
            ]);
            $response->assertSee('action="'.$dateUpdateUrl.'"', false);
            $uploadForm = $this->formMarkup($response->getContent(), 'data-document-upload-form', $fixture['document']->getKey());
            $dateForm = $this->formMarkup($response->getContent(), 'data-version-date-form', $fixture['document']->getKey());

            $this->assertStringContainsString('type="file"', $uploadForm);
            $this->assertStringNotContainsString($dateUpdateUrl, $uploadForm);
            $this->assertStringContainsString($dateUpdateUrl, $dateForm);
            $this->assertStringContainsString('name="_method" value="PATCH"', $dateForm);
            $this->assertStringContainsString('name="expires_at"', $dateForm);
            $this->assertStringNotContainsString('type="file"', $dateForm);
            $this->assertStringContainsString('Modifier les dates', $response->getContent());
            $this->assertStringContainsString('Enregistrer les dates', $dateForm);
        }
    }

    public function test_company_upload_route_still_requires_a_file(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise dépôt toujours requis',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);

        $this->actingAs($provider)
            ->post(
                route($this->uploadRoute('company'), [$company, CompanyDocument::TYPE_ASSURANCE_AT]),
                ['issued_at' => '2024-12-01', 'expires_at' => '2025-12-31'],
            )
            ->assertSessionHasErrors('document');

        $this->assertDatabaseMissing('company_documents', [
            'company_id' => $company->getKey(),
            'type' => CompanyDocument::TYPE_ASSURANCE_AT,
        ]);
    }

    public function test_existing_file_without_a_version_explains_why_dates_cannot_be_edited_by_version(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise document historique sans version',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $company->documents()->create([
            'type' => CompanyDocument::TYPE_ASSURANCE_AT,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_ASSURANCE_AT),
            'status' => 'validated',
            'file_name' => 'assurance-at.pdf',
            'file_path' => 'companies/assurance-at.pdf',
            'mime_type' => 'application/pdf',
            'expires_at' => '2027-12-31',
        ]);

        $this->actingAs($provider)
            ->get(route('prestataire.companies.show', $company))
            ->assertOk()
            ->assertSee('Historique des versions et dates documentaires')
            ->assertSee('Aucune version de fichier n’est enregistrée.')
            ->assertSee('value="2027-12-31"', false)
            ->assertDontSee('data-version-date-form', false);
    }

    public function test_nonexpiring_document_types_hide_expiration_and_accept_date_edits_without_changing_existing_expiration(): void
    {
        $provider = $this->userWithRole('prestataire');
        $company = $provider->companies()->create([
            'name' => 'Entreprise dates sans expiration',
            'activity' => 'Construction',
            'assignment' => 'Chantier de test',
            'status' => 'pending',
        ]);
        $fixtures = $this->createVersionedDocuments($company);
        $nonExpiringTypes = [
            'company' => CompanyDocument::TYPE_EMERGENCY_PLAN,
            'employee' => CompanyEmployeeDocument::TYPE_CNSS,
            'machinery' => CompanyMachineryDocument::TYPE_REGISTRATION_CARD,
            'tooling' => CompanyToolingDocument::TYPE_TECHNICAL_SHEET,
        ];
        $showRouteByKind = [
            'company' => 'prestataire.companies.show',
            'employee' => 'prestataire.employees.show',
            'machinery' => 'prestataire.machinery.show',
            'tooling' => 'prestataire.toolings.show',
        ];

        foreach ($fixtures as $kind => $fixture) {
            $fixture['document']->forceFill(['type' => $nonExpiringTypes[$kind]])->save();
            $expirationInputId = 'expires-at-'.$fixture['document']->getKey().'-'.$fixture['current']->getKey();

            $this->actingAs($provider)
                ->get(route($showRouteByKind[$kind], $fixture['resource']))
                ->assertOk()
                ->assertDontSee('id="'.$expirationInputId.'"', false);

            $this->actingAs($provider)
                ->patch(
                    route($this->dateUpdateRoute($kind), [
                        $fixture['resource'],
                        $fixture['document'],
                        $fixture['current'],
                    ]),
                    ['issued_at' => '2024-12-20'],
                )
                ->assertRedirect();

            $this->assertSame('2024-12-20', $fixture['current']->fresh()->issued_at->format('Y-m-d'));
            $this->assertSame('2021-02-01', $fixture['current']->fresh()->expires_at->format('Y-m-d'));
            $this->assertSame('validated', $fixture['document']->fresh()->status);
            $this->assertSame(2, $fixture['document']->versions()->count());
        }
    }

    /**
     * @return array<string, array{resource: Model, document: Model, previous: Model, current: Model}>
     */
    private function createVersionedDocuments(Company $company): array
    {
        $employee = $company->employees()->create([
            'first_name' => 'Aya',
            'last_name' => 'Version',
            'cin' => 'AB12345',
            'position' => 'Technicienne',
            'status' => 'pending',
        ]);
        $machinery = $company->machinery()->create([
            'designation' => 'Engin versionné',
            'category' => 'Transport',
            'status' => 'pending',
        ]);
        $tooling = $company->toolings()->create([
            'designation' => 'Outillage versionné',
            'category' => 'Protection',
            'quantity' => 1,
            'status' => 'pending',
        ]);

        return [
            'company' => $this->createVersionedDocument('company', $company),
            'employee' => $this->createVersionedDocument('employee', $employee),
            'machinery' => $this->createVersionedDocument('machinery', $machinery),
            'tooling' => $this->createVersionedDocument('tooling', $tooling),
        ];
    }

    /**
     * @return array{resource: Model, document: Model, previous: Model, current: Model}
     */
    private function createVersionedDocument(string $kind, Model $resource): array
    {
        [$documentClass, $type] = match ($kind) {
            'company' => [CompanyDocument::class, CompanyDocument::TYPE_ASSURANCE_AT],
            'employee' => [CompanyEmployeeDocument::class, CompanyEmployeeDocument::TYPE_CIN],
            'machinery' => [CompanyMachineryDocument::class, CompanyMachineryDocument::TYPE_INSURANCE],
            'tooling' => [CompanyToolingDocument::class, CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE],
        };
        $path = $kind.'/'.$resource->getKey().'/'.$type.'/version-2.pdf';
        $attributes = [
            'type' => $type,
            'label' => $documentClass::labelForType($type),
            'status' => 'validated',
            'file_name' => 'version-2.pdf',
            'file_path' => $path,
            'mime_type' => 'application/pdf',
            'expires_at' => '2021-02-01',
        ];

        if ($kind === 'machinery' || $kind === 'tooling') {
            $attributes['issued_at'] = '2021-01-01';
        }

        $document = $resource->documents()->create($attributes);
        $previous = $document->versions()->create([
            'version' => 1,
            'file_name' => 'version-1.pdf',
            'file_path' => $kind.'/'.$resource->getKey().'/'.$type.'/version-1.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'issued_at' => '2019-01-01',
            'expires_at' => '2019-02-01',
            'is_current' => false,
        ]);
        $current = $document->versions()->create([
            'version' => 2,
            'file_name' => 'version-2.pdf',
            'file_path' => $path,
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'issued_at' => '2021-01-01',
            'expires_at' => '2021-02-01',
            'is_current' => true,
        ]);

        return compact('resource', 'document', 'previous', 'current');
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }

    private function dateUpdateRoute(string $kind): string
    {
        return match ($kind) {
            'company' => 'prestataire.companies.documents.versions.dates.update',
            'employee' => 'prestataire.employees.documents.versions.dates.update',
            'machinery' => 'prestataire.machinery.documents.versions.dates.update',
            'tooling' => 'prestataire.toolings.documents.versions.dates.update',
        };
    }

    private function uploadRoute(string $kind): string
    {
        return match ($kind) {
            'company' => 'prestataire.companies.documents.store',
            'employee' => 'prestataire.employees.documents.store',
            'machinery' => 'prestataire.machinery.documents.store',
            'tooling' => 'prestataire.toolings.documents.store',
        };
    }

    private function documentType(string $kind): string
    {
        return match ($kind) {
            'company' => CompanyDocument::TYPE_ASSURANCE_AT,
            'employee' => CompanyEmployeeDocument::TYPE_CIN,
            'machinery' => CompanyMachineryDocument::TYPE_INSURANCE,
            'tooling' => CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE,
        };
    }

    private function historyFor(string $kind, Model $resource, Model $document): Model
    {
        $history = match ($kind) {
            'company' => $resource->reviewHistory(),
            'employee' => $resource->history(),
            'machinery' => $resource->history(),
            'tooling' => $resource->history(),
        };

        return $history
            ->where('action', 'document_version_dates_updated')
            ->where('created_at', '>=', now()->subMinutes(1))
            ->firstOrFail();
    }

    private function formMarkup(string $html, string $formMarker, int $documentId, ?string $actionUrl = null): string
    {
        $actionConstraint = $actionUrl === null
            ? ''
            : '(?=[^>]*action="'.preg_quote($actionUrl, '/').'")';
        $pattern = '/<form\b(?=[^>]*'.preg_quote($formMarker, '/').')(?=[^>]*data-document-id="'.$documentId.'")'.$actionConstraint.'[^>]*>.*?<\/form>/si';
        $matched = preg_match($pattern, $html, $matches);

        $this->assertSame(1, $matched, "Expected to find one {$formMarker} form for document {$documentId}.");

        return $matches[0];
    }
}
