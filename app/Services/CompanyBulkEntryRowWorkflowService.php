<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyBulkEntryRowHistory;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\CompanyEmployee;
use App\Models\CompanyMachinery;
use App\Models\CompanyTooling;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CompanyBulkEntryRowWorkflowService
{
    public function __construct(private CompanyBulkEntrySchema $schema) {}

    public function createBatch(
        Company $company,
        User $author,
        string $module,
        string $source,
        ?CompanyDocumentVersion $sourceVersion = null,
        ?string $sourceFileName = null,
        ?CompanyDocument $sourceDocument = null,
    ): CompanyBulkEntryBatch {
        if (! in_array($module, [
            CompanyBulkEntryBatch::MODULE_EMPLOYEES,
            CompanyBulkEntryBatch::MODULE_MACHINERY,
            CompanyBulkEntryBatch::MODULE_TOOLING,
        ], true)) {
            throw ValidationException::withMessages(['module' => 'Le module de saisie est invalide.']);
        }

        if (! in_array($source, [
            CompanyBulkEntryBatch::SOURCE_EXCEL,
            CompanyBulkEntryBatch::SOURCE_MANUAL,
        ], true)) {
            throw ValidationException::withMessages(['source' => 'La source de saisie est invalide.']);
        }

        $versionDocument = $sourceVersion?->document;

        if ($sourceDocument !== null
            && $versionDocument !== null
            && (int) $sourceDocument->getKey() !== (int) $versionDocument->getKey()) {
            throw ValidationException::withMessages([
                'source_document_version_id' => 'Le document source ne correspond pas à la version Excel.',
            ]);
        }

        $sourceDocument ??= $versionDocument;

        if ($sourceVersion === null && $sourceDocument !== null) {
            $sourceModule = $this->schema->moduleForDocumentType($sourceDocument->type);
            $validSourceDocument = (int) $sourceDocument->company_id === (int) $company->getKey()
                && $sourceModule === $module;

            if (! $validSourceDocument) {
                throw ValidationException::withMessages([
                    'source_document_id' => 'Le document source doit appartenir à la même entreprise et au même module.',
                ]);
            }
        }

        if ($source === CompanyBulkEntryBatch::SOURCE_EXCEL) {
            $document = $sourceDocument;
            $sourceModule = $document === null
                ? null
                : $this->schema->moduleForDocumentType($document->type);

            $validDocumentVersion = $document !== null
                && $sourceVersion !== null
                && (int) $document->company_id === (int) $company->getKey()
                && $sourceModule === $module
                && in_array(mb_strtolower(pathinfo($sourceVersion->file_name, PATHINFO_EXTENSION)), ['xls', 'xlsx'], true);
            $validUploadedFileName = $sourceVersion === null
                && filled($sourceFileName)
                && in_array(mb_strtolower(pathinfo($sourceFileName, PATHINFO_EXTENSION)), ['xls', 'xlsx'], true);

            if (! $validDocumentVersion && ! $validUploadedFileName) {
                throw ValidationException::withMessages([
                    'source_document_version_id' => 'Le fichier Excel doit être valide et appartenir à la même entreprise et au même module.',
                ]);
            }
        } elseif ($sourceVersion !== null || filled($sourceFileName)) {
            throw ValidationException::withMessages([
                'source_document_version_id' => 'Une saisie manuelle ne peut pas référencer une version Excel.',
            ]);
        }

        return CompanyBulkEntryBatch::query()->create([
            'company_id' => $company->getKey(),
            'module' => $module,
            'source' => $source,
            'status' => CompanyBulkEntryBatch::STATUS_DRAFT,
            'created_by' => $author->getKey(),
            'source_document_id' => $sourceDocument?->getKey(),
            'source_document_version_id' => $sourceVersion?->getKey(),
            'source_file_name' => $sourceFileName ?? $sourceVersion?->file_name,
        ]);
    }

    /**
     * Save an incomplete draft row without creating a business record.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveDraftRow(
        CompanyBulkEntryBatch $batch,
        User $author,
        array $data,
        ?CompanyBulkEntryRow $row = null,
        ?int $sourceRowNumber = null,
        ?string $reason = null,
    ): CompanyBulkEntryRow {
        return DB::transaction(function () use ($batch, $author, $data, $row, $sourceRowNumber, $reason): CompanyBulkEntryRow {
            $lockedBatch = CompanyBulkEntryBatch::query()->lockForUpdate()->findOrFail($batch->getKey());

            if ($sourceRowNumber !== null && $sourceRowNumber < 1) {
                throw ValidationException::withMessages([
                    'source_row_number' => 'Le numéro de ligne source doit être supérieur à zéro.',
                ]);
            }

            $normalized = $this->normalizedRowData($lockedBatch->module, $data);
            $lockedRow = null;

            if ($row !== null) {
                $lockedRow = $lockedBatch->rows()->lockForUpdate()->findOrFail($row->getKey());

                if (! in_array($lockedRow->status, [
                    CompanyBulkEntryRow::STATUS_DRAFT,
                    CompanyBulkEntryRow::STATUS_RETURNED,
                ], true)) {
                    throw ValidationException::withMessages([
                        'row' => 'Seules les lignes en brouillon ou retournées peuvent être modifiées.',
                    ]);
                }
            } elseif ($lockedBatch->status !== CompanyBulkEntryBatch::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'batch' => 'Un nouveau brouillon ne peut être ajouté qu’à un lot en brouillon.',
                ]);
            }

            if ($lockedRow === null && $sourceRowNumber !== null) {
                $existingSourceRow = $lockedBatch->rows()
                    ->where('source_row_number', $sourceRowNumber)
                    ->lockForUpdate()
                    ->first();

                if ($existingSourceRow !== null) {
                    if ($existingSourceRow->data === $normalized) {
                        return $existingSourceRow;
                    }

                    throw ValidationException::withMessages([
                        'source_row_number' => 'Ce numéro de ligne source existe déjà avec des données différentes.',
                    ]);
                }
            }

            if ($lockedRow === null) {
                $lockedRow = $lockedBatch->rows()->create([
                    'source_row_number' => $sourceRowNumber,
                    'data' => $normalized,
                    'status' => CompanyBulkEntryRow::STATUS_DRAFT,
                    'idempotency_key' => (string) Str::uuid(),
                    'created_by' => $author->getKey(),
                ]);

                $this->recordHistory(
                    $lockedRow,
                    $author,
                    'created',
                    null,
                    CompanyBulkEntryRow::STATUS_DRAFT,
                    null,
                    $normalized,
                    $reason,
                );

                return $lockedRow;
            }

            $oldData = $lockedRow->data;

            if ($oldData === $normalized) {
                return $lockedRow;
            }

            $lockedRow->forceFill([
                'data' => $normalized,
                'source_row_number' => $lockedRow->source_row_number ?? $sourceRowNumber,
                'updated_by' => $author->getKey(),
            ])->save();

            $this->recordHistory(
                $lockedRow,
                $author,
                'corrected',
                $lockedRow->status,
                $lockedRow->status,
                $oldData,
                $normalized,
            );

            return $lockedRow;
        });
    }

    public function addReviewRow(
        CompanyBulkEntryBatch $batch,
        User $reviewer,
        array $data,
    ): CompanyBulkEntryRow {
        return DB::transaction(function () use ($batch, $reviewer, $data): CompanyBulkEntryRow {
            $lockedBatch = CompanyBulkEntryBatch::query()->lockForUpdate()->findOrFail($batch->getKey());

            if (
                ! in_array($lockedBatch->module, [
                    CompanyBulkEntryBatch::MODULE_EMPLOYEES,
                    CompanyBulkEntryBatch::MODULE_MACHINERY,
                    CompanyBulkEntryBatch::MODULE_TOOLING,
                ], true)
                || ! in_array($lockedBatch->status, [
                    CompanyBulkEntryBatch::STATUS_PENDING,
                    CompanyBulkEntryBatch::STATUS_RETURNED,
                ], true)
            ) {
                throw ValidationException::withMessages([
                    'batch' => 'Une ligne ne peut être ajoutée qu’à un lot en cours de revue.',
                ]);
            }

            $validated = $this->schema->validate(
                $lockedBatch->module,
                $this->normalizedRowData($lockedBatch->module, $data),
            );
            $row = $lockedBatch->rows()->create([
                'data' => $validated,
                'status' => CompanyBulkEntryRow::STATUS_PENDING,
                'idempotency_key' => (string) Str::uuid(),
                'created_by' => $reviewer->getKey(),
                'submitted_at' => now(),
            ]);

            $this->recordHistory(
                $row,
                $reviewer,
                'manager_added',
                null,
                CompanyBulkEntryRow::STATUS_PENDING,
                null,
                $validated,
            );
            $this->updateBatchStatus($lockedBatch);

            return $row;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updatePendingRow(
        CompanyBulkEntryRow $row,
        User $reviewer,
        array $data,
    ): CompanyBulkEntryRow {
        return DB::transaction(function () use ($row, $reviewer, $data): CompanyBulkEntryRow {
            $lockedRow = CompanyBulkEntryRow::query()
                ->lockForUpdate()
                ->with('batch')
                ->findOrFail($row->getKey());

            if ($lockedRow->status !== CompanyBulkEntryRow::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'row' => 'Seule une ligne en attente peut être modifiée pendant la revue.',
                ]);
            }

            $oldData = $lockedRow->data;
            $validated = $this->schema->validate(
                $lockedRow->batch->module,
                $this->normalizedRowData($lockedRow->batch->module, $data),
            );

            if ($oldData === $validated) {
                return $lockedRow;
            }

            $lockedRow->forceFill([
                'data' => $validated,
                'updated_by' => $reviewer->getKey(),
            ])->save();

            $this->recordHistory(
                $lockedRow,
                $reviewer,
                'manager_corrected',
                CompanyBulkEntryRow::STATUS_PENDING,
                CompanyBulkEntryRow::STATUS_PENDING,
                $oldData,
                $validated,
            );

            return $lockedRow;
        });
    }

    public function removeDraftRow(CompanyBulkEntryRow $row, User $author): CompanyBulkEntryRow
    {
        return $this->removeRow($row, $author, [
            CompanyBulkEntryRow::STATUS_DRAFT,
            CompanyBulkEntryRow::STATUS_RETURNED,
        ]);
    }

    public function removeReviewRow(CompanyBulkEntryRow $row, User $reviewer): CompanyBulkEntryRow
    {
        return $this->removeRow($row, $reviewer, [
            CompanyBulkEntryRow::STATUS_DRAFT,
            CompanyBulkEntryRow::STATUS_PENDING,
            CompanyBulkEntryRow::STATUS_RETURNED,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createRow(
        CompanyBulkEntryBatch $batch,
        User $author,
        array $data,
        ?int $sourceRowNumber = null,
        ?string $idempotencyKey = null,
    ): CompanyBulkEntryRow {
        return DB::transaction(function () use ($batch, $author, $data, $sourceRowNumber, $idempotencyKey): CompanyBulkEntryRow {
            $lockedBatch = CompanyBulkEntryBatch::query()->lockForUpdate()->findOrFail($batch->getKey());

            if ($sourceRowNumber !== null && $sourceRowNumber < 1) {
                throw ValidationException::withMessages(['source_row_number' => 'Le numéro de ligne source doit être supérieur à zéro.']);
            }

            $validated = $this->schema->validate($lockedBatch->module, $data);
            $idempotencyKey ??= (string) Str::uuid();

            if (blank($idempotencyKey) || mb_strlen($idempotencyKey) > 64) {
                throw ValidationException::withMessages(['idempotency_key' => 'La clé d’idempotence est invalide.']);
            }

            $existingRow = CompanyBulkEntryRow::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existingRow !== null) {
                if (
                    (int) $existingRow->batch_id === (int) $lockedBatch->getKey()
                    && $existingRow->source_row_number === $sourceRowNumber
                    && $existingRow->data === $validated
                ) {
                    return $existingRow;
                }

                throw ValidationException::withMessages([
                    'idempotency_key' => 'Cette clé d’idempotence a déjà été utilisée pour une autre ligne.',
                ]);
            }

            if ($sourceRowNumber !== null) {
                $existingSourceRow = $lockedBatch->rows()
                    ->where('source_row_number', $sourceRowNumber)
                    ->lockForUpdate()
                    ->first();

                if ($existingSourceRow !== null) {
                    if ($existingSourceRow->data === $validated) {
                        return $existingSourceRow;
                    }

                    throw ValidationException::withMessages([
                        'source_row_number' => 'Ce numéro de ligne source existe déjà avec des données différentes.',
                    ]);
                }
            }

            if ($lockedBatch->status !== CompanyBulkEntryBatch::STATUS_DRAFT) {
                throw ValidationException::withMessages(['batch' => 'Seul un lot en brouillon accepte de nouvelles lignes.']);
            }

            $row = $lockedBatch->rows()->create([
                'source_row_number' => $sourceRowNumber,
                'data' => $validated,
                'status' => CompanyBulkEntryRow::STATUS_DRAFT,
                'idempotency_key' => $idempotencyKey,
                'created_by' => $author->getKey(),
            ]);

            $this->recordHistory($row, $author, 'created', null, CompanyBulkEntryRow::STATUS_DRAFT, null, $validated);

            return $row;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function correctRow(CompanyBulkEntryRow $row, User $author, array $data): CompanyBulkEntryRow
    {
        return DB::transaction(function () use ($row, $author, $data): CompanyBulkEntryRow {
            $lockedRow = CompanyBulkEntryRow::query()->lockForUpdate()->with('batch')->findOrFail($row->getKey());

            if (! in_array($lockedRow->status, [
                CompanyBulkEntryRow::STATUS_DRAFT,
                CompanyBulkEntryRow::STATUS_RETURNED,
            ], true)) {
                throw ValidationException::withMessages(['row' => 'Cette ligne ne peut plus être modifiée par son auteur.']);
            }

            $oldData = $lockedRow->data;
            $validated = $this->schema->validate($lockedRow->batch->module, $data);
            $lockedRow->forceFill([
                'data' => $validated,
                'updated_by' => $author->getKey(),
                'return_reason' => $lockedRow->status === CompanyBulkEntryRow::STATUS_RETURNED
                    ? $lockedRow->return_reason
                    : null,
            ])->save();

            $this->recordHistory(
                $lockedRow,
                $author,
                'corrected',
                $lockedRow->status,
                $lockedRow->status,
                $oldData,
                $validated,
            );

            return $lockedRow;
        });
    }

    public function submitRow(CompanyBulkEntryRow $row, User $author): CompanyBulkEntryRow
    {
        return DB::transaction(function () use ($row, $author): CompanyBulkEntryRow {
            $lockedRow = CompanyBulkEntryRow::query()->lockForUpdate()->with('batch')->findOrFail($row->getKey());

            if (! in_array($lockedRow->status, [
                CompanyBulkEntryRow::STATUS_DRAFT,
                CompanyBulkEntryRow::STATUS_RETURNED,
            ], true)) {
                throw ValidationException::withMessages(['row' => 'Cette ligne ne peut pas être soumise dans son état actuel.']);
            }

            $validated = $this->schema->validate($lockedRow->batch->module, $lockedRow->data);
            $oldStatus = $lockedRow->status;
            $lockedRow->forceFill([
                'data' => $validated,
                'status' => CompanyBulkEntryRow::STATUS_PENDING,
                'return_reason' => null,
                'updated_by' => $author->getKey(),
                'submitted_at' => now(),
                'reviewed_by' => null,
                'reviewed_at' => null,
            ])->save();

            $lockedRow->batch->forceFill([
                'submitted_by' => $author->getKey(),
                'submitted_at' => now(),
            ])->save();
            $this->updateBatchStatus($lockedRow->batch);

            $this->recordHistory(
                $lockedRow,
                $author,
                'submitted',
                $oldStatus,
                CompanyBulkEntryRow::STATUS_PENDING,
                null,
                $lockedRow->data,
            );

            return $lockedRow;
        });
    }

    public function submitBatchForReview(CompanyBulkEntryBatch $batch, User $author): int
    {
        return DB::transaction(function () use ($batch, $author): int {
            $lockedBatch = CompanyBulkEntryBatch::query()
                ->lockForUpdate()
                ->findOrFail($batch->getKey());
            $rows = $lockedBatch->rows()
                ->whereIn('status', [
                    CompanyBulkEntryRow::STATUS_DRAFT,
                    CompanyBulkEntryRow::STATUS_RETURNED,
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                throw ValidationException::withMessages([
                    'rows' => 'Aucune ligne en brouillon ou retournée ne peut être soumise.',
                ]);
            }

            $errors = [];
            $field = match ($lockedBatch->module) {
                CompanyBulkEntryBatch::MODULE_EMPLOYEES => 'cin',
                CompanyBulkEntryBatch::MODULE_MACHINERY,
                CompanyBulkEntryBatch::MODULE_TOOLING => 'serial_number',
                default => throw ValidationException::withMessages([
                    'batch' => 'Le module du lot est invalide.',
                ]),
            };
            $model = match ($lockedBatch->module) {
                CompanyBulkEntryBatch::MODULE_EMPLOYEES => CompanyEmployee::class,
                CompanyBulkEntryBatch::MODULE_MACHINERY => CompanyMachinery::class,
                CompanyBulkEntryBatch::MODULE_TOOLING => CompanyTooling::class,
            };
            $identifiersByRow = [];

            foreach ($rows as $row) {
                foreach ($this->schema->fieldErrors($lockedBatch->module, $row->data) as $key => $messages) {
                    $errors['rows.'.$row->getKey().'.'.$key] = $messages;
                }

                $identifier = mb_strtoupper(trim((string) ($row->data[$field] ?? '')));

                if ($identifier !== '') {
                    $identifiersByRow[$row->getKey()] = $identifier;
                }
            }

            $duplicateRows = [];

            foreach (array_count_values($identifiersByRow) as $identifier => $count) {
                if ($count > 1) {
                    foreach ($identifiersByRow as $rowId => $rowIdentifier) {
                        if ($rowIdentifier === $identifier) {
                            $duplicateRows[$rowId] = true;
                        }
                    }
                }
            }

            $uniqueIdentifiers = array_values(array_unique($identifiersByRow));
            $existingIdentifiers = $uniqueIdentifiers === []
                ? []
                : $model::query()
                    ->where('company_id', $lockedBatch->company_id)
                    ->whereIn(DB::raw('UPPER(TRIM('.$field.'))'), $uniqueIdentifiers)
                    ->pluck($field)
                    ->map(fn (string $identifier): string => mb_strtoupper(trim($identifier)))
                    ->all();
            $existingIdentifiers = array_fill_keys($existingIdentifiers, true);
            $duplicateMessage = $field === 'cin'
                ? 'Cette CIN est déjà utilisée dans cette entreprise ou dans une autre ligne du lot.'
                : 'Ce numéro de série est déjà utilisé dans cette entreprise ou dans une autre ligne du lot.';

            foreach ($identifiersByRow as $rowId => $identifier) {
                if (isset($duplicateRows[$rowId]) || isset($existingIdentifiers[$identifier])) {
                    $errors['rows.'.$rowId.'.'.$field][] = $duplicateMessage;
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($rows as $row) {
                $this->submitRow($row, $author);
            }

            return $rows->count();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizedRowData(string $module, array $data): array
    {
        return array_replace(
            array_fill_keys(array_keys($this->schema->rules($module)), null),
            $this->schema->normalize($module, $data),
        );
    }

    /**
     * @param  array<int, string>  $allowedStatuses
     */
    private function removeRow(
        CompanyBulkEntryRow $row,
        User $actor,
        array $allowedStatuses,
    ): CompanyBulkEntryRow {
        return DB::transaction(function () use ($row, $actor, $allowedStatuses): CompanyBulkEntryRow {
            $lockedRow = CompanyBulkEntryRow::query()
                ->lockForUpdate()
                ->with('batch')
                ->findOrFail($row->getKey());

            if (! in_array($lockedRow->status, $allowedStatuses, true)) {
                throw ValidationException::withMessages([
                    'row' => 'Cette ligne ne peut pas être supprimée dans son état actuel.',
                ]);
            }

            $oldStatus = $lockedRow->status;
            $oldData = $lockedRow->data;
            $lockedRow->forceFill([
                'status' => CompanyBulkEntryRow::STATUS_REMOVED,
                'updated_by' => $actor->getKey(),
            ])->save();

            $this->recordHistory(
                $lockedRow,
                $actor,
                'removed',
                $oldStatus,
                CompanyBulkEntryRow::STATUS_REMOVED,
                $oldData,
                null,
            );
            $this->updateBatchStatus($lockedRow->batch);

            return $lockedRow;
        });
    }

    public function returnRow(CompanyBulkEntryRow $row, User $reviewer, string $reason): CompanyBulkEntryRow
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Le motif du retour est obligatoire.']);
        }

        return DB::transaction(function () use ($row, $reviewer, $reason): CompanyBulkEntryRow {
            $lockedRow = CompanyBulkEntryRow::query()->lockForUpdate()->with('batch')->findOrFail($row->getKey());

            if ($lockedRow->status !== CompanyBulkEntryRow::STATUS_PENDING) {
                throw ValidationException::withMessages(['row' => 'Seule une ligne en attente peut être retournée.']);
            }

            $lockedRow->forceFill([
                'status' => CompanyBulkEntryRow::STATUS_RETURNED,
                'return_reason' => $reason,
                'updated_by' => $reviewer->getKey(),
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
            ])->save();

            $this->updateBatchStatus($lockedRow->batch);

            $this->recordHistory(
                $lockedRow,
                $reviewer,
                'returned',
                CompanyBulkEntryRow::STATUS_PENDING,
                CompanyBulkEntryRow::STATUS_RETURNED,
                null,
                $lockedRow->data,
                $reason,
            );

            return $lockedRow;
        });
    }

    /**
     * @param  array<string, mixed>|null  $oldData
     * @param  array<string, mixed>|null  $newData
     */
    private function recordHistory(
        CompanyBulkEntryRow $row,
        User $actor,
        string $action,
        ?string $fromStatus,
        ?string $toStatus,
        ?array $oldData,
        ?array $newData,
        ?string $reason = null,
    ): void {
        CompanyBulkEntryRowHistory::query()->create([
            'row_id' => $row->getKey(),
            'user_id' => $actor->getKey(),
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'old_data' => $oldData,
            'new_data' => $newData,
            'reason' => $reason,
        ]);
    }

    private function updateBatchStatus(CompanyBulkEntryBatch $batch): void
    {
        $statuses = $batch->rows()->pluck('status');
        $status = $statuses->contains(CompanyBulkEntryRow::STATUS_PENDING)
            ? CompanyBulkEntryBatch::STATUS_PENDING
            : ($statuses->contains(CompanyBulkEntryRow::STATUS_RETURNED)
                ? CompanyBulkEntryBatch::STATUS_RETURNED
                : ($statuses->contains(CompanyBulkEntryRow::STATUS_DRAFT)
                    ? CompanyBulkEntryBatch::STATUS_DRAFT
                    : CompanyBulkEntryBatch::STATUS_COMPLETED));

        $batch->forceFill(['status' => $status])->save();
    }
}
