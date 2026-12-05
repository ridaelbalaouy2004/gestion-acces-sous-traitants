<?php

namespace App\Services;

use App\DocumentWorkflowStatus;
use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;

class CompanyBulkEntryEmployeeWorkflowService
{
    public function __construct(
        private CompanyBulkEntryRowWorkflowService $rowWorkflow,
        private CompanyBulkEntrySchema $schema,
        private CompanyListImportService $listImportService,
        private CompanyBulkEntryEmployeeSpreadsheetService $spreadsheetService,
    ) {}

    public function importExcel(
        Company $company,
        User $author,
        UploadedFile $file,
        ?CompanyDocument $sourceDocument = null,
    ): CompanyBulkEntryBatch {
        $type = CompanyDocument::TYPE_LISTE_PERSONNEL;
        $preview = $this->listImportService->previewUpload($company, $type, $file);

        if ($preview['fatal_error'] !== null || $preview['rows'] === []) {
            throw ValidationException::withMessages([
                'file' => $preview['fatal_error'] ?? 'Aucune ligne de personnel n’a été détectée.',
            ]);
        }

        $sourceFileName = basename(str_replace('\\', '/', $file->getClientOriginalName()));

        if ($sourceFileName === '') {
            $sourceFileName = 'import-personnel.xlsx';
        }

        if (mb_strlen($sourceFileName) > 255) {
            throw ValidationException::withMessages([
                'file' => 'Le nom du fichier Excel ne peut pas dépasser 255 caractères.',
            ]);
        }

        $extension = $file->guessExtension();

        if (! is_string($extension)) {
            throw new RuntimeException('Le type du fichier Excel n’a pas pu être déterminé.');
        }

        $disk = Storage::disk('documents_private');
        $sourcePath = null;

        try {
            return DB::transaction(function () use (
                $company,
                $author,
                $preview,
                $sourceFileName,
                $sourceDocument,
                $file,
                $extension,
                $type,
                &$sourcePath,
            ): CompanyBulkEntryBatch {
                $lockedCompany = Company::query()
                    ->whereKey($company->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $document = $lockedCompany->documents()
                    ->where('type', $type)
                    ->lockForUpdate()
                    ->first();

                if ($sourceDocument !== null
                    && ($document === null || (int) $document->getKey() !== (int) $sourceDocument->getKey())) {
                    throw ValidationException::withMessages([
                        'document_type' => 'Le document source ne correspond pas à cette entreprise.',
                    ]);
                }

                $batch = $this->rowWorkflow->createBatch(
                    $lockedCompany,
                    $author,
                    CompanyBulkEntryBatch::MODULE_EMPLOYEES,
                    CompanyBulkEntryBatch::SOURCE_EXCEL,
                    sourceFileName: $sourceFileName,
                    sourceDocument: $document,
                );
                $storedSourcePath = $file->storeAs(
                    'companies/'.$lockedCompany->getKey().'/bulk-entry/'.$batch->getKey(),
                    'source-import.'.$extension,
                    'documents_private',
                );

                if (! is_string($storedSourcePath)) {
                    throw new RuntimeException('Le fichier Excel source n’a pas pu être enregistré dans le brouillon.');
                }
                $sourcePath = $storedSourcePath;

                foreach ($preview['rows'] as $sourceRow) {
                    $this->rowWorkflow->saveDraftRow(
                        $batch,
                        $author,
                        $sourceRow['values'],
                        sourceRowNumber: (int) $sourceRow['excel_row'],
                        reason: $sourceRow['errors'] === []
                            ? null
                            : implode(' ', array_unique($sourceRow['errors'])),
                    );
                }

                return $batch;
            });
        } catch (Throwable $exception) {
            if ($sourcePath !== null && $disk->exists($sourcePath) && ! $disk->delete($sourcePath)) {
                throw new RuntimeException(
                    'Le fichier Excel source n’a pas pu être supprimé après l’échec de son enregistrement.',
                    0,
                    $exception,
                );
            }

            throw $exception;
        }
    }

    public function submitBatch(
        CompanyBulkEntryBatch $batch,
        User $author,
    ): int {
        $disk = Storage::disk('documents_private');
        $submissionPath = null;

        try {
            return DB::transaction(function () use (
                $batch,
                $author,
                $disk,
                &$submissionPath,
            ): int {
                $lockedBatch = CompanyBulkEntryBatch::query()
                    ->where('module', CompanyBulkEntryBatch::MODULE_EMPLOYEES)
                    ->lockForUpdate()
                    ->findOrFail($batch->getKey());
                $company = Company::query()
                    ->whereKey($lockedBatch->company_id)
                    ->lockForUpdate()
                    ->firstOrFail();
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
                $cinsByRow = [];

                foreach ($rows as $row) {
                    foreach ($this->schema->fieldErrors($lockedBatch->module, $row->data) as $field => $messages) {
                        $errors['rows.'.$row->getKey().'.'.$field] = $messages;
                    }

                    $cin = Str::upper(trim((string) ($row->data['cin'] ?? '')));

                    if ($cin !== '') {
                        $cinsByRow[$row->getKey()] = $cin;
                    }
                }

                $duplicateRows = [];
                foreach (array_count_values($cinsByRow) as $cin => $count) {
                    if ($count > 1) {
                        foreach ($cinsByRow as $rowId => $rowCin) {
                            if ($rowCin === $cin) {
                                $duplicateRows[$rowId] = true;
                            }
                        }
                    }
                }

                $existingCins = $cinsByRow === []
                    ? []
                    : CompanyEmployee::query()
                        ->where('company_id', $lockedBatch->company_id)
                        ->whereIn(DB::raw('UPPER(TRIM(cin))'), array_values(array_unique($cinsByRow)))
                        ->pluck('cin')
                        ->map(fn (string $cin): string => Str::upper(trim($cin)))
                        ->all();
                $existingCins = array_fill_keys($existingCins, true);

                foreach ($cinsByRow as $rowId => $cin) {
                    if (isset($duplicateRows[$rowId]) || isset($existingCins[$cin])) {
                        $errors['rows.'.$rowId.'.cin'][] = 'Cette CIN est déjà utilisée dans cette entreprise ou dans une autre ligne du lot.';
                    }
                }

                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }

                foreach ($rows as $row) {
                    $this->rowWorkflow->submitRow($row, $author);
                }

                $activeRows = $lockedBatch->rows()
                    ->whereIn('status', [
                        CompanyBulkEntryRow::STATUS_PENDING,
                        CompanyBulkEntryRow::STATUS_APPROVED,
                    ])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $spreadsheet = $this->spreadsheetService->submission($activeRows);
                $documentFileName = $this->spreadsheetService->documentFileName($company);
                $submissionPath = 'companies/'.$company->getKey().'/'.CompanyDocument::TYPE_LISTE_PERSONNEL.'/'.Str::uuid().'.xlsx';
                $temporaryPath = tempnam(sys_get_temp_dir(), 'personnel-bulk-entry-');

                if (! is_string($temporaryPath)) {
                    $spreadsheet->disconnectWorksheets();
                    throw new RuntimeException('Le fichier Excel final n’a pas pu être préparé.');
                }

                try {
                    (new Xlsx($spreadsheet))->save($temporaryPath);

                    $stream = fopen($temporaryPath, 'rb');

                    if (! is_resource($stream)) {
                        throw new RuntimeException('Le fichier Excel final n’a pas pu être lu.');
                    }

                    try {
                        $stored = $disk->put($submissionPath, $stream);
                    } finally {
                        fclose($stream);
                    }
                } finally {
                    $spreadsheet->disconnectWorksheets();

                    if (file_exists($temporaryPath) && ! unlink($temporaryPath)) {
                        throw new RuntimeException('Le fichier Excel temporaire n’a pas pu être supprimé.');
                    }
                }

                if (! $stored) {
                    throw new RuntimeException('Le fichier Excel final n’a pas pu être enregistré.');
                }

                $document = $company->documents()
                    ->where('type', CompanyDocument::TYPE_LISTE_PERSONNEL)
                    ->lockForUpdate()
                    ->first();

                if ($lockedBatch->source_document_id !== null
                    && ($document === null
                        || (int) $lockedBatch->source_document_id !== (int) $document->getKey())) {
                    throw ValidationException::withMessages([
                        'source_document_id' => 'Le document associé à cette liste n’appartient pas à la même entreprise.',
                    ]);
                }

                if ($document === null) {
                    $document = $company->documents()->create([
                        'type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                        'label' => CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
                        'status' => CompanyDocument::STATUS_DRAFT,
                    ]);
                }

                $fromStatus = $document->status;
                $currentVersion = $document->versions()
                    ->where('is_current', true)
                    ->lockForUpdate()
                    ->first();
                $versionNumber = ($document->versions()->max('version') ?? 0) + 1;
                $previousPath = $document->file_path;

                if (filled($previousPath)) {
                    if (! $disk->exists($previousPath)) {
                        throw ValidationException::withMessages([
                            'file' => 'Le fichier documentaire courant est introuvable. La soumission a été interrompue sans modifier le document.',
                        ]);
                    }

                    if ($currentVersion !== null && $currentVersion->file_path !== $previousPath) {
                        throw ValidationException::withMessages([
                            'file' => 'Le fichier courant ne correspond pas à sa version active. La soumission a été interrompue pour préserver les fichiers.',
                        ]);
                    }

                    if ($currentVersion !== null) {
                        $currentVersion->update(['is_current' => false]);
                    } elseif (! $document->versions()->where('file_path', $previousPath)->exists()) {
                        $document->versions()->create([
                            'version' => $versionNumber++,
                            'file_name' => $document->file_name ?: CompanyDocument::labelForType(CompanyDocument::TYPE_LISTE_PERSONNEL),
                            'file_path' => $previousPath,
                            'mime_type' => $document->mime_type,
                            'uploaded_by' => null,
                            'uploaded_at' => $document->updated_at ?? now(),
                            'notes' => 'Fichier historique conservé avant une soumission Bulk Entry.',
                            'is_current' => false,
                        ]);
                    }
                } elseif ($currentVersion !== null) {
                    if (filled($currentVersion->file_path)) {
                        throw ValidationException::withMessages([
                            'file' => 'Une version de document active existe sans fichier courant. La soumission a été interrompue pour préserver les fichiers.',
                        ]);
                    }

                    $currentVersion->update(['is_current' => false]);
                }

                $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
                $document->update([
                    'file_name' => $documentFileName,
                    'file_path' => $submissionPath,
                    'mime_type' => $mimeType,
                    'status' => CompanyDocument::STATUS_PENDING,
                    'rejection_reason' => null,
                    'submitted_at' => now(),
                    'validated_by' => null,
                    'validated_at' => null,
                ]);
                $version = $document->versions()->create([
                    'version' => $versionNumber,
                    'file_name' => $documentFileName,
                    'file_path' => $submissionPath,
                    'mime_type' => $mimeType,
                    'uploaded_by' => $author->getKey(),
                    'uploaded_at' => now(),
                    'notes' => 'Fichier Excel généré lors de la soumission de la liste groupée du personnel.',
                    'is_current' => true,
                ]);
                $lockedBatch->update([
                    'source_document_id' => $document->getKey(),
                    'source_document_version_id' => $version->getKey(),
                    'status' => CompanyBulkEntryBatch::STATUS_PENDING,
                    'submitted_by' => $author->getKey(),
                    'submitted_at' => now(),
                ]);
                $company->reviewHistory()->create([
                    'company_document_id' => $document->getKey(),
                    'user_id' => $author->getKey(),
                    'action' => 'document_updated',
                    'from_status' => $fromStatus,
                    'to_status' => CompanyDocument::STATUS_PENDING,
                    'reason' => 'Fichier Excel généré et associé au document lors de la soumission de la liste groupée.',
                    'metadata' => [
                        'document_type' => CompanyDocument::TYPE_LISTE_PERSONNEL,
                        'file_name' => $documentFileName,
                        'source_file_name' => $lockedBatch->source_file_name,
                        'version' => $version->version,
                        'bulk_entry_batch_id' => $lockedBatch->getKey(),
                    ],
                ]);
                DocumentWorkflowStatus::synchronize($company);

                return $rows->count();
            });
        } catch (Throwable $exception) {
            if ($submissionPath !== null && $disk->exists($submissionPath) && ! $disk->delete($submissionPath)) {
                throw new RuntimeException(
                    'Le fichier Excel généré n’a pas pu être supprimé après l’échec de la soumission.',
                    0,
                    $exception,
                );
            }

            throw $exception;
        }
    }

    /**
     * @return array<int, array<string, array<int, string>>>
     */
    public function rowErrors(CompanyBulkEntryBatch $batch): array
    {
        $rows = $batch->rows()
            ->whereNotIn('status', [CompanyBulkEntryRow::STATUS_REMOVED])
            ->orderBy('id')
            ->get();
        $errors = [];
        $activeRowsByCin = [];
        $eligibleRows = $rows->reject(
            fn (CompanyBulkEntryRow $row): bool => $row->status === CompanyBulkEntryRow::STATUS_APPROVED,
        );

        foreach ($eligibleRows as $row) {
            $errors[$row->getKey()] = $this->schema->fieldErrors($batch->module, $row->data);
            $cin = Str::upper(trim((string) ($row->data['cin'] ?? '')));

            if ($cin !== '') {
                $activeRowsByCin[$cin][] = $row->getKey();
            }
        }

        foreach ($activeRowsByCin as $cin => $rowIds) {
            if (count($rowIds) > 1) {
                foreach ($rowIds as $rowId) {
                    $errors[$rowId]['cin'][] = 'Cette CIN est présente dans plusieurs lignes du lot.';
                }
            }
        }

        $candidateCins = array_keys($activeRowsByCin);
        $existingCins = $candidateCins === []
            ? []
            : CompanyEmployee::query()
                ->where('company_id', $batch->company_id)
                ->whereIn(DB::raw('UPPER(TRIM(cin))'), $candidateCins)
                ->pluck('cin')
                ->map(fn (string $cin): string => Str::upper(trim($cin)))
                ->all();
        $existingCins = array_fill_keys($existingCins, true);

        foreach ($eligibleRows as $row) {
            $cin = Str::upper(trim((string) ($row->data['cin'] ?? '')));

            if ($cin !== '' && isset($existingCins[$cin])) {
                $errors[$row->getKey()]['cin'][] = 'Cette CIN est déjà utilisée dans cette entreprise.';
            }
        }

        return $errors;
    }
}
