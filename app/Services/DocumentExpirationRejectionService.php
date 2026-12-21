<?php

namespace App\Services;

use App\DocumentExpirationPolicy;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DocumentExpirationRejectionService
{
    private const BATCH_SIZE = 100;

    private const ELIGIBLE_STATUSES = ['pending', 'validated'];

    private const REJECTION_REASON = 'Document expiré — renouvellement obligatoire';

    public function __construct(private DocumentRejectionService $rejectionService) {}

    public function rejectExpiredDocuments(): int
    {
        return $this->rejectExpiredCompanyDocuments()
            + $this->rejectExpiredEmployeeDocuments()
            + $this->rejectExpiredMachineryDocuments()
            + $this->rejectExpiredToolingDocuments();
    }

    private function rejectExpiredCompanyDocuments(): int
    {
        $rejectedCount = 0;

        CompanyDocument::query()
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->whereHas('company', fn (Builder $query) => $query->where('is_active', true))
            ->chunkById(self::BATCH_SIZE, function (Collection $documents) use (&$rejectedCount): void {
                foreach ($documents as $candidate) {
                    $rejectedCount += (int) $this->rejectExpiredCompanyDocument(
                        (int) $candidate->company_id,
                        (int) $candidate->getKey(),
                    );
                }
            });

        return $rejectedCount;
    }

    private function rejectExpiredEmployeeDocuments(): int
    {
        $rejectedCount = 0;

        CompanyEmployeeDocument::query()
            ->with('employee:id,company_id')
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->whereHas('employee.company', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('status', Company::STATUS_VALIDATED))
            ->chunkById(self::BATCH_SIZE, function (Collection $documents) use (&$rejectedCount): void {
                foreach ($documents as $candidate) {
                    $employee = $candidate->employee;

                    if ($employee === null) {
                        continue;
                    }

                    $rejectedCount += (int) $this->rejectExpiredEmployeeDocument(
                        (int) $employee->company_id,
                        (int) $employee->getKey(),
                        (int) $candidate->getKey(),
                    );
                }
            });

        return $rejectedCount;
    }

    private function rejectExpiredMachineryDocuments(): int
    {
        $rejectedCount = 0;

        CompanyMachineryDocument::query()
            ->with('machinery:id,company_id')
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->whereHas('machinery.company', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('status', Company::STATUS_VALIDATED))
            ->chunkById(self::BATCH_SIZE, function (Collection $documents) use (&$rejectedCount): void {
                foreach ($documents as $candidate) {
                    $machinery = $candidate->machinery;

                    if ($machinery === null) {
                        continue;
                    }

                    $rejectedCount += (int) $this->rejectExpiredMachineryDocument(
                        (int) $machinery->company_id,
                        (int) $machinery->getKey(),
                        (int) $candidate->getKey(),
                    );
                }
            });

        return $rejectedCount;
    }

    private function rejectExpiredToolingDocuments(): int
    {
        $rejectedCount = 0;

        CompanyToolingDocument::query()
            ->with('tooling:id,company_id')
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->whereHas('tooling.company', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('status', Company::STATUS_VALIDATED))
            ->chunkById(self::BATCH_SIZE, function (Collection $documents) use (&$rejectedCount): void {
                foreach ($documents as $candidate) {
                    $tooling = $candidate->tooling;

                    if ($tooling === null) {
                        continue;
                    }

                    $rejectedCount += (int) $this->rejectExpiredToolingDocument(
                        (int) $tooling->company_id,
                        (int) $tooling->getKey(),
                        (int) $candidate->getKey(),
                    );
                }
            });

        return $rejectedCount;
    }

    private function rejectExpiredCompanyDocument(int $companyId, int $documentId): bool
    {
        return DB::transaction(function () use ($companyId, $documentId): bool {
            $company = Company::query()
                ->whereKey($companyId)
                ->lockForUpdate()
                ->first();

            if ($company === null || ! $company->is_active) {
                return false;
            }

            $document = CompanyDocument::query()
                ->whereKey($documentId)
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            return $document !== null && $this->rejectIfExpired($company, $document);
        });
    }

    private function rejectExpiredEmployeeDocument(int $companyId, int $employeeId, int $documentId): bool
    {
        return DB::transaction(function () use ($companyId, $employeeId, $documentId): bool {
            $company = $this->lockActiveValidatedCompany($companyId);

            if ($company === null) {
                return false;
            }

            $employee = CompanyEmployee::query()
                ->whereKey($employeeId)
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if ($employee === null) {
                return false;
            }

            $document = CompanyEmployeeDocument::query()
                ->whereKey($documentId)
                ->where('company_employee_id', $employeeId)
                ->lockForUpdate()
                ->first();

            return $document !== null && $this->rejectIfExpired($employee, $document);
        });
    }

    private function rejectExpiredMachineryDocument(int $companyId, int $machineryId, int $documentId): bool
    {
        return DB::transaction(function () use ($companyId, $machineryId, $documentId): bool {
            $company = $this->lockActiveValidatedCompany($companyId);

            if ($company === null) {
                return false;
            }

            $machinery = CompanyMachinery::query()
                ->whereKey($machineryId)
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if ($machinery === null) {
                return false;
            }

            $document = CompanyMachineryDocument::query()
                ->whereKey($documentId)
                ->where('company_machinery_id', $machineryId)
                ->lockForUpdate()
                ->first();

            return $document !== null && $this->rejectIfExpired($machinery, $document);
        });
    }

    private function rejectExpiredToolingDocument(int $companyId, int $toolingId, int $documentId): bool
    {
        return DB::transaction(function () use ($companyId, $toolingId, $documentId): bool {
            $company = $this->lockActiveValidatedCompany($companyId);

            if ($company === null) {
                return false;
            }

            $tooling = CompanyTooling::query()
                ->whereKey($toolingId)
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if ($tooling === null) {
                return false;
            }

            $document = CompanyToolingDocument::query()
                ->whereKey($documentId)
                ->where('company_tooling_id', $toolingId)
                ->lockForUpdate()
                ->first();

            return $document !== null && $this->rejectIfExpired($tooling, $document);
        });
    }

    private function lockActiveValidatedCompany(int $companyId): ?Company
    {
        $company = Company::query()
            ->whereKey($companyId)
            ->lockForUpdate()
            ->first();

        if (
            $company === null
            || ! $company->is_active
            || $company->status !== Company::STATUS_VALIDATED
        ) {
            return null;
        }

        return $company;
    }

    private function rejectIfExpired(
        Company|CompanyEmployee|CompanyMachinery|CompanyTooling $dossier,
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
    ): bool {
        if (! in_array($document->status, self::ELIGIBLE_STATUSES, true)) {
            return false;
        }

        if (! DocumentExpirationPolicy::requiresExpirationDate($document::class, $document->type)) {
            return false;
        }

        $currentVersion = $document->currentVersion()->lockForUpdate()->first();
        $expiresAt = $currentVersion === null
            ? $document->effectiveExpiresAt()
            : ($currentVersion->expires_at instanceof Carbon ? $currentVersion->expires_at : null);

        if ($expiresAt === null || $expiresAt->gt(today())) {
            return false;
        }

        return $this->rejectionService->rejectDocument(
            $dossier,
            $document,
            self::REJECTION_REASON,
            null,
            [
                'rejection_source' => 'automatic_expiration',
                'document_version_id' => $currentVersion?->getKey(),
            ],
        );
    }
}
