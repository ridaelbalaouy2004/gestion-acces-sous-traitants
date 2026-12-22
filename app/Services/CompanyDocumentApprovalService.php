<?php

namespace App\Services;

use App\DocumentWorkflowStatus;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CompanyDocumentApprovalService
{
    public function __construct(
        private DocumentApprovalAuthorization $approvalAuthorization,
        private CompanyListImportService $importService,
        private CompanyBulkEntryRowApprovalService $bulkEntryApprovalService,
    ) {}

    /**
     * @return array{import_summary: array<string, mixed>|null, approved_bulk_rows: int|null}
     */
    public function approvePendingDocument(
        Company $company,
        CompanyDocument $document,
        User $manager,
        ?int $delegatedPrestataireId = null,
    ): array {
        abort_unless($manager->hasPermission('entreprises.validate'), 403);

        return DB::transaction(function () use ($company, $document, $manager, $delegatedPrestataireId): array {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($delegatedPrestataireId !== null) {
                abort_unless(
                    $manager->isPrimaryManager()
                        && (int) $lockedCompany->prestataire_id === $delegatedPrestataireId,
                    404,
                );
            }

            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            return $this->approveLockedDocument($lockedCompany, $lockedDocument, $manager);
        });
    }

    public function approveWhenCurrentExcelRowsAreComplete(
        Company $company,
        CompanyDocument $document,
        User $manager,
    ): bool {
        return DB::transaction(function () use ($company, $document, $manager): bool {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedDocument->status !== CompanyDocument::STATUS_PENDING
                || ! $lockedCompany->is_active
                || ! $manager->hasPermission('entreprises.validate')
                || ! $this->importService->supportsDocument($lockedDocument)
                || ! $this->approvalAuthorization->canApprove($manager, $lockedDocument->versions())
                || ! $this->bulkEntryApprovalService->currentDocumentRowsAreComplete($lockedCompany, $lockedDocument)
            ) {
                return false;
            }

            $this->approveLockedDocument(
                $lockedCompany,
                $lockedDocument,
                $manager,
                currentExcelRowsAreComplete: true,
            );

            return true;
        });
    }

    /**
     * @return array{import_summary: array<string, mixed>|null, approved_bulk_rows: int|null}
     */
    private function approveLockedDocument(
        Company $company,
        CompanyDocument $document,
        User $manager,
        bool $currentExcelRowsAreComplete = false,
    ): array {
        abort_unless($document->status === CompanyDocument::STATUS_PENDING, 409);
        $this->approvalAuthorization->assertCanApprove($manager, $document->versions());

        if ($this->importService->supportsDocument($document)) {
            abort_unless($company->is_active, 409, 'Les opérations sont suspendues pour cette entreprise désactivée.');
        }

        if ($currentExcelRowsAreComplete) {
            $approvedBulkRows = 0;
            $importSummary = null;
        } else {
            $approvedBulkRows = $this->bulkEntryApprovalService->approveCurrentDocumentRows(
                $company,
                $document,
                $manager,
            );
            $importSummary = $approvedBulkRows === null
                ? $this->importService->importPrepared($company, $document, $manager)
                : null;
        }

        $fromStatus = $document->status;
        $document->update([
            'status' => CompanyDocument::STATUS_VALIDATED,
            'rejection_reason' => null,
            'validated_by' => $manager->getKey(),
            'validated_at' => now(),
        ]);
        $company->reviewHistory()->create([
            'company_document_id' => $document->getKey(),
            'user_id' => $manager->getKey(),
            'action' => 'document_validated',
            'from_status' => $fromStatus,
            'to_status' => CompanyDocument::STATUS_VALIDATED,
            'reason' => 'Validation indépendante du document '.$document->label.'.',
        ]);
        DocumentWorkflowStatus::synchronize($company);

        return [
            'import_summary' => $importSummary,
            'approved_bulk_rows' => $approvedBulkRows,
        ];
    }
}
