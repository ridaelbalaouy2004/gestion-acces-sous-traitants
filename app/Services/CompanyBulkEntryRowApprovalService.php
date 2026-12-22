<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyBulkEntryRowHistory;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class CompanyBulkEntryRowApprovalService
{
    public function __construct(private CompanyBulkEntrySchema $schema) {}

    public function approveCurrentDocumentRows(
        Company $company,
        CompanyDocument $document,
        User $reviewer,
    ): ?int {
        return DB::transaction(function () use ($company, $document, $reviewer): ?int {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $module = $this->schema->moduleForDocumentType($lockedDocument->type);

            if ($module === null) {
                return null;
            }

            abort_unless($lockedCompany->is_active, 409, 'Les opérations sont suspendues pour cette entreprise désactivée.');
            abort_unless(
                $lockedDocument->status === CompanyDocument::STATUS_PENDING,
                409,
                'Seul un document en attente peut être validé.',
            );

            $version = $lockedDocument->versions()
                ->where('is_current', true)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            if ($version !== null) {
                abort_unless(
                    $version->file_path === $lockedDocument->file_path,
                    409,
                    'La version Excel courante du document est incohérente.',
                );
            }

            $batches = $this->currentDocumentBatchesQuery(
                $lockedCompany,
                $lockedDocument,
                $module,
                $version,
            )
                ->with(['rows' => fn ($query) => $query->orderBy('id')->lockForUpdate()])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($batches->isEmpty()) {
                return null;
            }

            $permission = match ($module) {
                CompanyBulkEntryBatch::MODULE_EMPLOYEES => 'employees.validate',
                CompanyBulkEntryBatch::MODULE_MACHINERY => 'machinery.approve',
                CompanyBulkEntryBatch::MODULE_TOOLING => 'toolings.approve',
                default => null,
            };
            abort_unless($permission !== null && $reviewer->hasPermission($permission), 403);

            $rows = $batches->flatMap(function (CompanyBulkEntryBatch $batch) {
                if ($batch->status === CompanyBulkEntryBatch::STATUS_DRAFT) {
                    if ($batch->source_document_version_id !== null) {
                        throw ValidationException::withMessages([
                            'excel_rows' => 'Soumettez toutes les lignes Excel de la version courante avant de valider le document.',
                        ]);
                    }

                    return collect();
                }

                if ($batch->rows->contains(
                    fn (CompanyBulkEntryRow $row): bool => $row->status === CompanyBulkEntryRow::STATUS_RETURNED,
                )) {
                    throw ValidationException::withMessages([
                        'excel_rows' => 'Corrigez et soumettez les lignes retournées avant de valider le document Excel.',
                    ]);
                }

                return $batch->rows->where('status', CompanyBulkEntryRow::STATUS_PENDING);
            });

            $pendingRows = $rows->values();

            foreach ($pendingRows as $row) {
                $this->approve($row, $reviewer);
            }

            return $pendingRows->count();
        });
    }

    public function currentDocumentRowsAreComplete(
        Company $company,
        CompanyDocument $document,
    ): bool {
        return DB::transaction(function () use ($company, $document): bool {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $module = $this->schema->moduleForDocumentType($lockedDocument->type);
            $version = $lockedDocument->versions()
                ->where('is_current', true)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            if ($module === null || $version === null || $version->file_path !== $lockedDocument->file_path) {
                return false;
            }

            $batches = $this->currentDocumentBatchesQuery(
                $lockedCompany,
                $lockedDocument,
                $module,
                $version,
            )
                ->with(['rows' => fn ($query) => $query->orderBy('id')->lockForUpdate()])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($batches->isEmpty()) {
                return false;
            }

            $hasApprovedRows = false;

            foreach ($batches->flatMap->rows as $row) {
                if ($row->status === CompanyBulkEntryRow::STATUS_APPROVED) {
                    $hasApprovedRows = true;
                } elseif (! in_array($row->status, [
                    CompanyBulkEntryRow::STATUS_DRAFT,
                    CompanyBulkEntryRow::STATUS_REMOVED,
                ], true)) {
                    return false;
                }
            }

            return $hasApprovedRows;
        });
    }

    /**
     * @return Builder<CompanyBulkEntryBatch>
     */
    private function currentDocumentBatchesQuery(
        Company $company,
        CompanyDocument $document,
        string $module,
        ?CompanyDocumentVersion $version,
    ): Builder {
        $batchesQuery = CompanyBulkEntryBatch::query()
            ->where('company_id', $company->getKey())
            ->where('module', $module);

        if ($version === null) {
            return $batchesQuery
                ->where('source_document_id', $document->getKey())
                ->whereNull('source_document_version_id')
                ->whereIn('source', [
                    CompanyBulkEntryBatch::SOURCE_MANUAL,
                    CompanyBulkEntryBatch::SOURCE_EXCEL,
                ]);
        }

        return $batchesQuery->where(function (Builder $query) use ($document, $version): void {
            $query->where('source_document_version_id', $version->getKey())
                ->orWhere(function (Builder $manualQuery) use ($document, $version): void {
                    $manualQuery
                        ->whereNull('source_document_version_id')
                        ->where('source', CompanyBulkEntryBatch::SOURCE_MANUAL)
                        ->where('source_document_id', $document->getKey())
                        ->where('created_at', '>=', $version->uploaded_at ?? $version->created_at);
                });
        });
    }

    public function approve(CompanyBulkEntryRow $row, User $reviewer): CompanyBulkEntryRow
    {
        return DB::transaction(function () use ($row, $reviewer): CompanyBulkEntryRow {
            $lockedRow = CompanyBulkEntryRow::query()
                ->lockForUpdate()
                ->with('batch')
                ->findOrFail($row->getKey());

            if ($lockedRow->status === CompanyBulkEntryRow::STATUS_APPROVED) {
                $hasExpectedTarget = match ($lockedRow->batch->module) {
                    CompanyBulkEntryBatch::MODULE_EMPLOYEES => $lockedRow->company_employee_id !== null
                        && $lockedRow->company_machinery_id === null
                        && $lockedRow->company_tooling_id === null,
                    CompanyBulkEntryBatch::MODULE_MACHINERY => $lockedRow->company_employee_id === null
                        && $lockedRow->company_machinery_id !== null
                        && $lockedRow->company_tooling_id === null,
                    CompanyBulkEntryBatch::MODULE_TOOLING => $lockedRow->company_employee_id === null
                        && $lockedRow->company_machinery_id === null
                        && $lockedRow->company_tooling_id !== null,
                    default => false,
                };

                $targetCompanyId = match ($lockedRow->batch->module) {
                    CompanyBulkEntryBatch::MODULE_EMPLOYEES => $lockedRow->employee?->company_id,
                    CompanyBulkEntryBatch::MODULE_MACHINERY => $lockedRow->machinery?->company_id,
                    CompanyBulkEntryBatch::MODULE_TOOLING => $lockedRow->tooling?->company_id,
                    default => null,
                };

                if (! $hasExpectedTarget || (int) $targetCompanyId !== (int) $lockedRow->batch->company_id) {
                    throw new LogicException('An approved bulk-entry row has an inconsistent business-record link.');
                }

                return $lockedRow;
            }

            if ($lockedRow->status !== CompanyBulkEntryRow::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'row' => 'Seule une ligne en attente peut être approuvée.',
                ]);
            }

            $batch = $lockedRow->batch;
            $companyId = (int) $batch->company_id;
            $data = $this->schema->validate($batch->module, $lockedRow->data);
            $target = match ($batch->module) {
                CompanyBulkEntryBatch::MODULE_EMPLOYEES => $this->createEmployee($lockedRow, $reviewer, $companyId, $data),
                CompanyBulkEntryBatch::MODULE_MACHINERY => $this->createMachinery($lockedRow, $reviewer, $companyId, $data),
                CompanyBulkEntryBatch::MODULE_TOOLING => $this->createTooling($lockedRow, $reviewer, $companyId, $data),
                default => throw new LogicException("Unsupported bulk entry module [{$batch->module}]."),
            };

            $lockedRow->forceFill([
                'data' => $data,
                'status' => CompanyBulkEntryRow::STATUS_APPROVED,
                'updated_by' => $reviewer->getKey(),
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
                'approved_at' => now(),
                'company_employee_id' => $target instanceof CompanyEmployee ? $target->getKey() : null,
                'company_machinery_id' => $target instanceof CompanyMachinery ? $target->getKey() : null,
                'company_tooling_id' => $target instanceof CompanyTooling ? $target->getKey() : null,
            ])->save();

            CompanyBulkEntryRowHistory::query()->create([
                'row_id' => $lockedRow->getKey(),
                'user_id' => $reviewer->getKey(),
                'action' => 'approved',
                'from_status' => CompanyBulkEntryRow::STATUS_PENDING,
                'to_status' => CompanyBulkEntryRow::STATUS_APPROVED,
                'old_data' => $data,
                'new_data' => $data,
            ]);

            $this->updateBatchStatus($batch);

            return $lockedRow->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createEmployee(
        CompanyBulkEntryRow $row,
        User $reviewer,
        int $companyId,
        array $data,
    ): CompanyEmployee {
        if (CompanyEmployee::query()
            ->where('company_id', $companyId)
            ->whereRaw('UPPER(TRIM(cin)) = ?', [$data['cin']])
            ->exists()) {
            throw ValidationException::withMessages(['data.cin' => 'Cette CIN est déjà utilisée dans cette entreprise.']);
        }

        $employee = $row->batch->company->employees()->create([
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'cin' => $data['cin'],
            'position' => $data['position'],
            'locker_number' => $data['locker_number'] ?? null,
            'status' => CompanyEmployee::STATUS_DRAFT,
        ]);

        foreach (CompanyEmployeeDocument::allTypes() as $type) {
            $employee->documents()->create([
                'type' => $type,
                'label' => CompanyEmployeeDocument::labelForType($type),
                'status' => CompanyEmployeeDocument::STATUS_DRAFT,
            ]);
        }

        $employee->history()->create([
            'user_id' => $reviewer->getKey(),
            'action' => 'created',
            'to_status' => CompanyEmployee::STATUS_DRAFT,
            'reason' => 'Création après approbation d’une ligne de saisie en masse.',
            'metadata' => ['bulk_entry_row_id' => $row->getKey()],
        ]);

        return $employee;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createMachinery(
        CompanyBulkEntryRow $row,
        User $reviewer,
        int $companyId,
        array $data,
    ): CompanyMachinery {
        if (CompanyMachinery::query()
            ->where('company_id', $companyId)
            ->whereRaw('UPPER(TRIM(serial_number)) = ?', [$data['serial_number']])
            ->exists()) {
            throw ValidationException::withMessages([
                'data.serial_number' => 'Ce numéro de série est déjà utilisé dans cette entreprise.',
            ]);
        }

        $machinery = $row->batch->company->machinery()->create([
            'designation' => $data['designation'],
            'category' => $data['category'],
            'assignment' => $data['assignment'] ?? null,
            'brand' => $data['brand'] ?? null,
            'model' => $data['model'] ?? null,
            'serial_number' => $data['serial_number'],
            'registration_number' => $data['registration_number'] ?? null,
            'commissioned_at' => $data['commissioned_at'] ?? null,
            'description' => $data['description'] ?? null,
            'status' => CompanyMachinery::STATUS_DRAFT,
        ]);

        foreach (CompanyMachineryDocument::allTypes() as $type) {
            $machinery->documents()->create([
                'type' => $type,
                'label' => CompanyMachineryDocument::labelForType($type),
                'status' => CompanyMachineryDocument::STATUS_DRAFT,
            ]);
        }

        $machinery->history()->create([
            'user_id' => $reviewer->getKey(),
            'action' => 'created',
            'to_status' => CompanyMachinery::STATUS_DRAFT,
            'reason' => 'Création après approbation d’une ligne de saisie en masse.',
            'metadata' => ['bulk_entry_row_id' => $row->getKey()],
        ]);

        return $machinery;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createTooling(
        CompanyBulkEntryRow $row,
        User $reviewer,
        int $companyId,
        array $data,
    ): CompanyTooling {
        if (CompanyTooling::query()
            ->where('company_id', $companyId)
            ->whereRaw('UPPER(TRIM(serial_number)) = ?', [$data['serial_number']])
            ->exists()) {
            throw ValidationException::withMessages([
                'data.serial_number' => 'Ce numéro de série est déjà utilisé dans cette entreprise.',
            ]);
        }

        $tooling = $row->batch->company->toolings()->create([
            'designation' => $data['designation'],
            'category' => $data['category'],
            'internal_reference' => $data['internal_reference'] ?? null,
            'brand' => $data['brand'] ?? null,
            'model' => $data['model'] ?? null,
            'serial_number' => $data['serial_number'],
            'quantity' => $data['quantity'],
            'physical_condition' => $data['physical_condition'] ?? null,
            'acquired_at' => $data['acquired_at'] ?? null,
            'location' => $data['location'] ?? null,
            'description' => $data['description'] ?? null,
            'observations' => $data['observations'] ?? null,
            'status' => CompanyTooling::STATUS_DRAFT,
        ]);

        foreach (CompanyToolingDocument::standardTypes() as $type) {
            $tooling->documents()->create([
                'type' => $type,
                'label' => CompanyToolingDocument::labelForType($type),
                'status' => CompanyToolingDocument::STATUS_DRAFT,
            ]);
        }

        $tooling->history()->create([
            'user_id' => $reviewer->getKey(),
            'action' => 'created',
            'to_status' => CompanyTooling::STATUS_DRAFT,
            'reason' => 'Création après approbation d’une ligne de saisie en masse.',
            'metadata' => ['bulk_entry_row_id' => $row->getKey()],
        ]);

        return $tooling;
    }

    private function updateBatchStatus(CompanyBulkEntryBatch $batch): void
    {
        $statuses = $batch->rows()->pluck('status');
        $batchStatus = $statuses->contains(CompanyBulkEntryRow::STATUS_PENDING)
            ? CompanyBulkEntryBatch::STATUS_IN_REVIEW
            : ($statuses->contains(CompanyBulkEntryRow::STATUS_RETURNED)
                ? CompanyBulkEntryBatch::STATUS_RETURNED
                : ($statuses->contains(CompanyBulkEntryRow::STATUS_DRAFT)
                    ? CompanyBulkEntryBatch::STATUS_DRAFT
                    : CompanyBulkEntryBatch::STATUS_COMPLETED));

        $batch->forceFill(['status' => $batchStatus])->save();
    }
}
