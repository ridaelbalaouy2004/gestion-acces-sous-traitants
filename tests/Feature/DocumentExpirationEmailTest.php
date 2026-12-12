<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyEmployeeTraining;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\ManagerSettings;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Notifications\DocumentExpirationAlertNotification;
use App\Services\DocumentExpirationEmailService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

class DocumentExpirationEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        config(['mail.default' => 'array']);
    }

    public function test_sends_due_alerts_to_provider_and_only_authorized_managers_for_each_document_type(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['provider' => $provider, 'manager' => $primaryManager, 'company' => $company] = $this->companyWithPrimaryManager();
        $delegatedManager = $this->userWithRole('gestionnaire', 'delegate@example.test', ['entreprises.view']);
        $delegatedManager->assignedPrestataires()->attach($provider, ['assigned_by' => $primaryManager->getKey()]);
        $managerWithoutPermission = $this->userWithRole('gestionnaire', 'no-permission@example.test');
        $managerWithoutPermission->assignedPrestataires()->attach($provider, ['assigned_by' => $primaryManager->getKey()]);
        $unassignedManager = $this->userWithRole('gestionnaire', 'unassigned@example.test', ['entreprises.view']);
        $inactiveManager = $this->userWithRole('gestionnaire', 'inactive@example.test', ['entreprises.view']);
        $inactiveManager->assignedPrestataires()->attach($provider, ['assigned_by' => $primaryManager->getKey()]);
        $inactiveManager->update(['is_active' => false]);

        $companyDocument = $company->documents()->create([
            'type' => CompanyDocument::TYPE_ASSURANCE_AT,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_ASSURANCE_AT),
            'status' => CompanyDocument::STATUS_VALIDATED,
        ]);
        $this->addDocumentVersion(
            $companyDocument,
            today()->addDays(7)->toDateString(),
        );
        $companyDocument->update(['expires_at' => today()->addDays(30)->toDateString()]);

        $employee = $company->employees()->create([
            'first_name' => 'Amal',
            'last_name' => 'Employée',
            'status' => CompanyEmployee::STATUS_VALIDATED,
        ]);
        $this->addDocumentVersion(
            $employee->documents()->create([
                'type' => CompanyEmployeeDocument::TYPE_CIN,
                'label' => CompanyEmployeeDocument::labelForType(CompanyEmployeeDocument::TYPE_CIN),
                'status' => CompanyEmployeeDocument::STATUS_VALIDATED,
            ]),
            today()->addDays(7)->toDateString(),
        );

        $machinery = $company->machinery()->create([
            'designation' => 'Engin',
            'category' => 'Travaux',
            'status' => CompanyMachinery::STATUS_VALIDATED,
        ]);
        $this->addDocumentVersion(
            $machinery->documents()->create([
                'type' => CompanyMachineryDocument::TYPE_INSURANCE,
                'label' => CompanyMachineryDocument::labelForType(CompanyMachineryDocument::TYPE_INSURANCE),
                'status' => CompanyMachineryDocument::STATUS_VALIDATED,
            ]),
            today()->addDays(7)->toDateString(),
        );

        $tooling = $company->toolings()->create([
            'designation' => 'Outillage',
            'category' => 'Mesure',
            'quantity' => 1,
            'status' => CompanyTooling::STATUS_VALIDATED,
        ]);
        $this->addDocumentVersion(
            $tooling->documents()->create([
                'type' => CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE,
                'label' => CompanyToolingDocument::labelForType(CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE),
                'status' => CompanyToolingDocument::STATUS_VALIDATED,
            ]),
            today()->addDays(7)->toDateString(),
        );

        $sent = app(DocumentExpirationEmailService::class)->sendDueAlerts();

        $this->assertSame(12, $sent);
        $this->assertSame(12, $this->sentMessages()->count());
        $this->assertSame(4, $provider->notifications()->where('type', DocumentExpirationAlertNotification::class)->count());
        $this->assertSame(4, $primaryManager->notifications()->where('type', DocumentExpirationAlertNotification::class)->count());
        $this->assertSame(4, $delegatedManager->notifications()->where('type', DocumentExpirationAlertNotification::class)->count());
        $this->assertSame(0, $managerWithoutPermission->notifications()->count());
        $this->assertSame(0, $unassignedManager->notifications()->count());
        $this->assertSame(0, $inactiveManager->notifications()->count());

        $emails = array_count_values($this->sentRecipientEmails());
        $this->assertSame(4, $emails[$provider->email]);
        $this->assertSame(4, $emails[$primaryManager->email]);
        $this->assertSame(4, $emails[$delegatedManager->email]);
        $this->assertArrayNotHasKey($managerWithoutPermission->email, $emails);
        $this->assertArrayNotHasKey($unassignedManager->email, $emails);
        $this->assertArrayNotHasKey($inactiveManager->email, $emails);

        $email = $this->sentMessages()->first()->getOriginalMessage();
        $this->assertSame('Expiration prochaine d’un document', $email->getSubject());
        $this->assertStringContainsString('Assurance AT', (string) $email->getTextBody());
        $this->assertStringContainsString(today()->addDays(7)->toDateString(), (string) $email->getTextBody());
    }

    public function test_sends_only_when_the_effective_expiration_date_is_exactly_seven_days_away(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['company' => $company] = $this->companyWithPrimaryManager();

        foreach ([
            [CompanyDocument::TYPE_ASSURANCE_AT, 8],
            [CompanyDocument::TYPE_ASSURANCE_RC, 6],
            [CompanyDocument::TYPE_PREVENTION_PLAN, 0],
        ] as [$type, $daysRemaining]) {
            $this->addDocumentVersion(
                $company->documents()->create([
                    'type' => $type,
                    'label' => CompanyDocument::labelForType($type),
                    'status' => CompanyDocument::STATUS_VALIDATED,
                ]),
                today()->addDays($daysRemaining)->toDateString(),
            );
        }

        $this->assertSame(0, app(DocumentExpirationEmailService::class)->sendDueAlerts());
        $this->assertSame(0, $this->sentMessages()->count());
    }

    public function test_does_not_repeat_an_alert_for_a_version_but_sends_for_a_new_current_version(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['company' => $company] = $this->companyWithPrimaryManager();
        $document = $company->documents()->create([
            'type' => CompanyDocument::TYPE_ASSURANCE_AT,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_ASSURANCE_AT),
            'status' => CompanyDocument::STATUS_VALIDATED,
        ]);
        $firstVersion = $this->addDocumentVersion($document, today()->addDays(7)->toDateString());
        $service = app(DocumentExpirationEmailService::class);

        $this->assertSame(2, $service->sendDueAlerts());
        $this->assertSame(0, $service->sendDueAlerts());

        $firstVersion->update(['is_current' => false]);
        $secondVersion = $this->addDocumentVersion($document, today()->addDays(7)->toDateString(), 2);

        $this->assertSame(2, $service->sendDueAlerts());
        $this->assertSame(4, $this->sentMessages()->count());
        $this->assertSame(2, $document->company->prestataire->notifications()
            ->where('type', DocumentExpirationAlertNotification::class)
            ->count());
        $this->assertTrue($document->company->prestataire->notifications()
            ->where('type', DocumentExpirationAlertNotification::class)
            ->where('data->version_id', (string) $firstVersion->getKey())
            ->exists());
        $this->assertTrue($document->company->prestataire->notifications()
            ->where('type', DocumentExpirationAlertNotification::class)
            ->where('data->version_id', (string) $secondVersion->getKey())
            ->exists());
        $this->assertNotSame((string) $firstVersion->getKey(), (string) $secondVersion->getKey());
    }

    public function test_excludes_rejected_documents_and_documents_without_an_expiration_date(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['company' => $company] = $this->companyWithPrimaryManager();

        $rejectedDocument = $company->documents()->create([
            'type' => CompanyDocument::TYPE_ASSURANCE_AT,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_ASSURANCE_AT),
            'status' => CompanyDocument::STATUS_REJECTED,
        ]);
        $this->addDocumentVersion($rejectedDocument, today()->addDays(7)->toDateString());

        $undatedDocument = $company->documents()->create([
            'type' => CompanyDocument::TYPE_ASSURANCE_RC,
            'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_ASSURANCE_RC),
            'status' => CompanyDocument::STATUS_VALIDATED,
        ]);
        $this->addDocumentVersion($undatedDocument, null);
        $employee = $company->employees()->create([
            'first_name' => 'Nadia',
            'last_name' => 'Employée',
            'status' => CompanyEmployee::STATUS_VALIDATED,
        ]);
        $employee->trainings()->create([
            'title' => 'Formation sans date',
            'provider' => 'Centre agréé',
        ]);

        $this->assertSame(0, app(DocumentExpirationEmailService::class)->sendDueAlerts());
        $this->assertSame(0, $this->sentMessages()->count());
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_sends_a_training_alert_using_the_training_expiration_date(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['provider' => $provider, 'company' => $company] = $this->companyWithPrimaryManager();
        $employee = $company->employees()->create([
            'first_name' => 'Nadia',
            'last_name' => 'Employée',
            'status' => CompanyEmployee::STATUS_VALIDATED,
        ]);
        $training = $employee->trainings()->create([
            'title' => 'Sécurité incendie',
            'provider' => 'Centre agréé',
            'expires_at' => today()->addDays(7)->toDateString(),
            'file_name' => 'formation.pdf',
            'file_path' => 'training/formation.pdf',
            'mime_type' => 'application/pdf',
        ]);
        $training->versions()->create([
            'version' => 1,
            'file_name' => 'formation.pdf',
            'file_path' => 'training/formation.pdf',
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'is_current' => true,
        ]);

        $this->assertSame(2, app(DocumentExpirationEmailService::class)->sendDueAlerts());
        $this->assertSame(2, $this->sentMessages()->count());
        $this->assertSame(1, $provider->notifications()
            ->where('type', DocumentExpirationAlertNotification::class)
            ->where('data->document_class', CompanyEmployeeTraining::class)
            ->count());
    }

    public function test_scheduled_command_sends_due_alerts(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        ['company' => $company] = $this->companyWithPrimaryManager();
        $this->addDocumentVersion(
            $company->documents()->create([
                'type' => CompanyDocument::TYPE_ASSURANCE_AT,
                'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_ASSURANCE_AT),
                'status' => CompanyDocument::STATUS_VALIDATED,
            ]),
            today()->addDays(7)->toDateString(),
        );

        $this->artisan('app:send-document-expiration-alerts')
            ->expectsOutput("2 alerte(s) d'expiration envoyée(s).")
            ->assertSuccessful();

        $this->assertSame(2, $this->sentMessages()->count());
    }

    /**
     * @return array{provider: User, manager: User, company: Company}
     */
    private function companyWithPrimaryManager(): array
    {
        $provider = $this->userWithRole('prestataire', 'provider@example.test');
        $manager = $this->userWithRole('gestionnaire', 'primary@example.test');
        ManagerSettings::query()
            ->whereKey(ManagerSettings::SINGLETON_ID)
            ->update(['principal_user_id' => $manager->getKey()]);

        $company = $provider->companies()->create([
            'name' => 'Entreprise de test',
            'activity' => 'Construction',
            'assignment' => 'Chantier A',
            'status' => Company::STATUS_VALIDATED,
        ]);

        return compact('provider', 'manager', 'company');
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function userWithRole(string $roleName, string $email, array $permissions = []): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        if ($permissions !== []) {
            $user->permissions()->attach(Permission::query()->whereIn('name', $permissions)->pluck('id'));
        }

        return $user;
    }

    private function addDocumentVersion(
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
        ?string $expiresAt,
        int $version = 1,
    ): Model {
        $fileName = 'document-'.$document->getKey().'-'.$version.'.pdf';
        $filePath = 'expiration-alerts/'.$fileName;
        $document->update([
            'file_name' => $fileName,
            'file_path' => $filePath,
            'mime_type' => 'application/pdf',
            'expires_at' => $expiresAt,
        ]);

        return $document->versions()->create([
            'version' => $version,
            'file_name' => $fileName,
            'file_path' => $filePath,
            'mime_type' => 'application/pdf',
            'uploaded_at' => now(),
            'expires_at' => $expiresAt,
            'is_current' => true,
        ]);
    }

    /**
     * @return Collection<int, SentMessage>
     */
    private function sentMessages(): Collection
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();

        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages();
    }

    /**
     * @return array<int, string>
     */
    private function sentRecipientEmails(): array
    {
        return $this->sentMessages()
            ->flatMap(fn (SentMessage $message): array => array_map(
                fn ($recipient): string => $recipient->getAddress(),
                $message->getEnvelope()->getRecipients(),
            ))
            ->all();
    }
}
