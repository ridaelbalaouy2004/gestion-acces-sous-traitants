<?php

namespace App\Services;

use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyBulkEntryRowHistory;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class CompanyBulkEntryRowApprovalService
{
    public function __construct(private CompanyBulkEntrySchema $schema) {}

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
