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
use App\Models\User;
use App\Services\DocumentExpirationRejectionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DocumentExpirationRejectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejects_expired_company_documents_and_ignores_ineligible_cases(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $company = $this->makeCompany();

        $expiredYesterday = $this->makeCompanyDocument(
            $company,
            CompanyDocument::STATUS_PENDING,
            CompanyDocument::TYPE_ASSURANCE_AT,
        );
        $expiredYesterdayVersion = $this->addVersion($expiredYesterday, today()->subDay()->toDateString());

        $expiresToday = $this->makeCompanyDocument(
            $company,
            CompanyDocument::STATUS_VALIDATED,
            CompanyDocument::TYPE_ASSURANCE_RC,
        );
        $this->addVersion($expiresToday, today()->toDateString());

        $expiresTomorrow = $this->makeCompanyDocument(
            $company,
            CompanyDocument::STATUS_VALIDATED,
            CompanyDocument::TYPE_PREVENTION_PLAN,
        );
        $this->addVersion($expiresTomorrow, today()->addDay()->toDateString());

        $withoutExpiration = $this->makeCompanyDocument(
            $company,
            CompanyDocument::STATUS_VALIDATED,
            'test_expiration_without_date',
        );
        $this->addVersion($withoutExpiration, null);

        $currentVersionWithoutExpiration = $this->makeCompanyDocument(
            $company,
            CompanyDocument::STATUS_VALIDATED,
            'test_current_version_without_expiration',
        );
        $this->addVersion($currentVersionWithoutExpiration, null);
        $currentVersionWithoutExpiration->update(['expires_at' => today()->subDay()->toDateString()]);

        $alreadyRejected = $this->makeCompanyDocument(
            $company,
            CompanyDocument::STATUS_REJECTED,
            'test_already_rejected',
        );
        $this->addVersion($alreadyRejected, today()->subDay()->toDateString());

        $draft = $this->makeCompanyDocument($company, CompanyDocument::STATUS_DRAFT, 'test_draft');
        $this->addVersion($draft, today()->subDay()->toDateString());

        $disabledCompany = $this->makeCompany(isActive: false);
        $disabledCompanyDocument = $this->makeCompanyDocument($disabledCompany, CompanyDocument::STATUS_VALIDATED);
        $this->addVersion($disabledCompanyDocument, today()->subDay()->toDateString());

        $this->assertSame(2, app(DocumentExpirationRejectionService::class)->rejectExpiredDocuments());

        $this->assertSame(CompanyDocument::STATUS_REJECTED, $expiredYesterday->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_REJECTED, $expiresToday->fresh()->status);
        $this->assertSame(Company::STATUS_REJECTED, $company->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $expiresTomorrow->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $withoutExpiration->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $currentVersionWithoutExpiration->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_REJECTED, $alreadyRejected->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_DRAFT, $draft->fresh()->status);
        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $disabledCompanyDocument->fresh()->status);

        $this->assertSame(
            'Document expiré — renouvellement obligatoire',
            $expiredYesterday->fresh()->rejection_reason,
        );
        $this->assertDatabaseHas('company_review_histories', [
            'company_id' => $company->getKey(),
            'company_document_id' => $expiredYesterday->getKey(),
            'action' => 'document_rejected',
            'reason' => 'Document expiré — renouvellement obligatoire',
        ]);
        $history = $company->reviewHistory()
            ->where('company_document_id', $expiredYesterday->getKey())
            ->where('action', 'document_rejected')
            ->sole();
        $this->assertSame('automatic_expiration', $history->metadata['rejection_source']);
        $this->assertSame($expiredYesterdayVersion->getKey(), $history->metadata['document_version_id']);
    }

    public function test_uses_current_version_dates_and_rejects_expired_documents_in_all_domains(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $company = $this->makeCompany();

        $replacedDocument = $this->makeCompanyDocument($company, CompanyDocument::STATUS_VALIDATED);
        $replacedVersion = $this->addVersion($replacedDocument, today()->subDay()->toDateString());
        $replacedVersion->update(['is_current' => false]);
        $currentVersion = $this->addVersion($replacedDocument, today()->addDay()->toDateString(), 2);
        $replacedDocument->update(['expires_at' => today()->subDay()->toDateString()]);

        $employee = $company->employees()->create([
            'first_name' => 'Amal',
            'last_name' => 'Test',
            'status' => CompanyEmployee::STATUS_VALIDATED,
        ]);
        $employeeDocument = $employee->documents()->create([
            'type' => CompanyEmployeeDocument::TYPE_CIN,
            'label' => CompanyEmployeeDocument::labelForType(CompanyEmployeeDocument::TYPE_CIN),
            'status' => CompanyEmployeeDocument::STATUS_VALIDATED,
        ]);
        $this->addVersion($employeeDocument, today()->subDay()->toDateString());

        $machinery = $company->machinery()->create([
            'designation' => 'Engin test',
            'category' => 'Travaux',
            'status' => CompanyMachinery::STATUS_VALIDATED,
        ]);
        $machineryDocument = $machinery->documents()->create([
            'type' => CompanyMachineryDocument::TYPE_INSURANCE,
            'label' => CompanyMachineryDocument::labelForType(CompanyMachineryDocument::TYPE_INSURANCE),
            'status' => CompanyMachineryDocument::STATUS_PENDING,
        ]);
        $this->addVersion($machineryDocument, today()->toDateString());

        $tooling = $company->toolings()->create([
            'designation' => 'Outillage test',
            'category' => 'Mesure',
            'quantity' => 1,
            'status' => CompanyTooling::STATUS_VALIDATED,
        ]);
        $toolingDocument = $tooling->documents()->create([
            'type' => CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE,
            'label' => CompanyToolingDocument::labelForType(CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE),
            'status' => CompanyToolingDocument::STATUS_VALIDATED,
        ]);
        $this->addVersion($toolingDocument, today()->subDay()->toDateString());

        $this->assertSame(3, app(DocumentExpirationRejectionService::class)->rejectExpiredDocuments());

        $this->assertSame(CompanyDocument::STATUS_VALIDATED, $replacedDocument->fresh()->status);
        $this->assertTrue($currentVersion->fresh()->is_current);
        $this->assertSame(CompanyEmployeeDocument::STATUS_REJECTED, $employeeDocument->fresh()->status);
        $this->assertSame(CompanyEmployee::STATUS_REJECTED, $employee->fresh()->status);
        $this->assertSame(CompanyMachineryDocument::STATUS_REJECTED, $machineryDocument->fresh()->status);
        $this->assertSame(CompanyMachinery::STATUS_REJECTED, $machinery->fresh()->status);
        $this->assertSame(CompanyToolingDocument::STATUS_REJECTED, $toolingDocument->fresh()->status);
        $this->assertSame(CompanyTooling::STATUS_REJECTED, $tooling->fresh()->status);
    }

    public function test_uses_legacy_expiration_without_a_current_version_and_is_idempotent(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $company = $this->makeCompany();
        $document = $this->makeCompanyDocument($company, CompanyDocument::STATUS_VALIDATED);
        $document->update(['expires_at' => today()->subDay()->toDateString()]);

        $this->artisan('app:reject-expired-documents')
            ->expectsOutput('1 document(s) expiré(s) rejeté(s).')
            ->assertExitCode(0);

        $this->assertSame(CompanyDocument::STATUS_REJECTED, $document->fresh()->status);
        $this->assertSame(
            'Document expiré — renouvellement obligatoire',
            $document->fresh()->rejection_reason,
        );
        $this->assertSame(1, $company->reviewHistory()
            ->where('company_document_id', $document->getKey())
            ->where('action', 'document_rejected')
            ->count());
        $this->assertSame(0, app(DocumentExpirationRejectionService::class)->rejectExpiredDocuments());
        $this->assertSame(1, $company->reviewHistory()
            ->where('company_document_id', $document->getKey())
            ->where('action', 'document_rejected')
            ->count());
    }

    public function test_expired_document_rejection_is_scheduled_daily_in_moroccan_time(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains(
                $event->command ?? '',
                'app:reject-expired-documents',
            ));

        $this->assertNotNull($event);
        $this->assertSame('0 8 * * *', $event->expression);
        $this->assertSame('Africa/Casablanca', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function makeCompany(bool $isActive = true): Company
    {
        $provider = User::factory()->create();
        $company = $provider->companies()->create([
            'name' => 'Entreprise de test',
            'activity' => 'Construction',
            'assignment' => 'Chantier test',
            'status' => Company::STATUS_VALIDATED,
        ]);
        $company->update(['is_active' => $isActive]);

        return $company;
    }

    private function makeCompanyDocument(
        Company $company,
        string $status,
        string $type = CompanyDocument::TYPE_ASSURANCE_AT,
    ): CompanyDocument {
        return $company->documents()->create([
            'type' => $type,
            'label' => CompanyDocument::labelForType($type),
            'status' => $status,
        ]);
    }

    private function addVersion(
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
        ?string $expiresAt,
        int $version = 1,
    ): Model {
        $fileName = 'document-'.$document->getKey().'-'.$version.'.pdf';
        $filePath = 'expiration-rejections/'.$fileName;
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
            'uploaded_at' => Carbon::now(),
            'expires_at' => $expiresAt,
            'is_current' => true,
        ]);
    }
}
