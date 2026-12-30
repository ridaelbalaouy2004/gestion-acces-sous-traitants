<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyReviewHistory;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReaderException;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as SpreadsheetDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

class CompanyListImportService
{
    private const PREPARED_IMPORT_ACTION = 'excel_import_prepared';

    private const COMPLETED_IMPORT_ACTION = 'excel_import_completed';

    private const MAX_DATA_ROWS = 5000;

    private const MAX_COLUMNS = 50;

    private const HEADER_SCAN_ROWS = 10;

    public function __construct(private CompanyBulkEntrySchema $bulkEntrySchema) {}

    /**
     * @return array<string, array{label: string, required: bool, aliases: array<int, string>}>
     */
    private function fieldDefinitions(string $type): array
    {
        return $this->bulkEntrySchema->definitionsForDocumentType($type);
    }

    public function supportsType(string $type): bool
    {
        return $this->fieldDefinitions($type) !== [];
    }

    public function isSpreadsheetUpload(string $type, UploadedFile $file): bool
    {
        return $this->supportsType($type)
            && in_array(mb_strtolower((string) $file->guessExtension()), ['xls', 'xlsx'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function previewUpload(Company $company, string $type, UploadedFile $file): array
    {
        if (! $this->isSpreadsheetUpload($type, $file)) {
            throw ValidationException::withMessages([
                'file' => 'Le fichier doit être un classeur Excel compatible avec la liste du personnel.',
            ]);
        }

        $extension = mb_strtolower((string) $file->guessExtension());
        $temporaryPath = $file->storeAs(
            'bulk-entry-previews',
            Str::uuid().'.'.$extension,
            'documents_private',
        );

        if (! is_string($temporaryPath)) {
            throw new RuntimeException('Le fichier Excel n’a pas pu être préparé pour son aperçu.');
        }

        $document = new CompanyDocument([
            'company_id' => $company->getKey(),
            'type' => $type,
            'file_path' => $temporaryPath,
            'file_name' => basename($file->getClientOriginalName()),
        ]);

        try {
            return $this->preview($company, $document);
        } finally {
            if (! Storage::disk('documents_private')->delete($temporaryPath)) {
                throw new RuntimeException('Le fichier temporaire de l’aperçu Excel n’a pas pu être supprimé.');
            }
        }
    }

    public function isSpreadsheetDocument(CompanyDocument $document): bool
    {
        return $this->supportsType($document->type)
            && in_array(mb_strtolower(pathinfo((string) $document->file_path, PATHINFO_EXTENSION)), ['xls', 'xlsx'], true);
    }

    private function isBulkEntryVersion(
        CompanyDocument $document,
        CompanyDocumentVersion $version,
    ): bool {
        $module = $this->bulkEntrySchema->moduleForDocumentType($document->type);

        if ($module === null) {
            return false;
        }

        return $version->bulkEntryBatches()
            ->where('company_id', $document->company_id)
            ->where('source_document_id', $document->getKey())
            ->where('module', $module)
            ->exists()
            || $document->reviewHistory()
                ->where('action', 'document_updated')
                ->whereNotNull('metadata->bulk_entry_batch_id')
                ->where('metadata->version', $version->version)
                ->exists();
    }

    public function isBulkEntryDocument(CompanyDocument $document): bool
    {
        $version = $document->currentVersionData();

        return $version !== null && $this->isBulkEntryVersion($document, $version);
    }

    public function isBulkEntryEmployeeDocument(CompanyDocument $document): bool
    {
        return $this->isBulkEntryDocument($document);
    }

    public function supportsDocument(CompanyDocument $document): bool
    {
        return $this->isSpreadsheetDocument($document) && filled($document->file_path);
    }

    /**
     * @return array{mapping: array<string, string|null>, selected_rows: array<int, int>}|null
     */
    public function preparedSelection(CompanyDocument $document): ?array
    {
        $version = $document->versions()
            ->where('is_current', true)
            ->orderByDesc('version')
            ->first();

        if ($version === null) {
            return null;
        }

        $prepared = $this->importHistoryForVersion(
            $document->company->reviewHistory(),
            $document,
            (int) $version->getKey(),
            self::PREPARED_IMPORT_ACTION,
        );
        $metadata = $prepared?->metadata;

        if (! is_array($metadata) || ! is_array($metadata['mapping'] ?? null) || ! is_array($metadata['selected_rows'] ?? null)) {
            return null;
        }

        return [
            'mapping' => $metadata['mapping'],
            'selected_rows' => array_map('intval', $metadata['selected_rows']),
        ];
    }

    /**
     * @param  array<string, mixed>  $mapping
     * @param  array<int, int|string>  $selectedRows
     */
    public function prepare(
        Company $company,
        CompanyDocument $document,
        User $actor,
        array $mapping,
        array $selectedRows,
        string $sourceHash,
    ): void {
        DB::transaction(function () use ($company, $document, $actor, $mapping, $selectedRows, $sourceHash): void {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedDocument->status !== CompanyDocument::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'import' => 'Le document doit être en attente de validation pour soumettre les lignes Excel.',
                ]);
            }

            if (! $this->supportsDocument($lockedDocument)) {
                throw ValidationException::withMessages([
                    'import' => 'Ce document ne prend pas en charge l’importation Excel.',
                ]);
            }

            $version = $lockedDocument->versions()
                ->where('is_current', true)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            if ($version === null || $version->file_path !== $lockedDocument->file_path) {
                throw ValidationException::withMessages([
                    'import' => 'La version Excel courante est introuvable. Actualisez l’aperçu avant de soumettre.',
                ]);
            }

            $selection = $this->validatedSelection(
                $lockedCompany,
                $lockedDocument,
                $mapping,
                $selectedRows,
                $sourceHash,
            );

            if ($this->importHistoryForVersion(
                $lockedCompany->reviewHistory(),
                $lockedDocument,
                (int) $version->getKey(),
                self::COMPLETED_IMPORT_ACTION,
            ) !== null) {
                throw ValidationException::withMessages([
                    'import' => 'Cette version Excel a déjà été importée.',
                ]);
            }

            $metadata = [
                'source_document_version_id' => (int) $version->getKey(),
                'source_hash' => $sourceHash,
                'mapping' => $mapping,
                'selected_rows' => $selection['selected_rows'],
            ];
            $prepared = $this->importHistoryForVersion(
                $lockedCompany->reviewHistory(),
                $lockedDocument,
                (int) $version->getKey(),
                self::PREPARED_IMPORT_ACTION,
            );

            if ($prepared === null) {
                $lockedCompany->reviewHistory()->create([
                    'company_document_id' => $lockedDocument->getKey(),
                    'user_id' => $actor->getKey(),
                    'action' => self::PREPARED_IMPORT_ACTION,
                    'from_status' => CompanyDocument::STATUS_PENDING,
                    'to_status' => CompanyDocument::STATUS_PENDING,
                    'reason' => 'Sélection des lignes Excel soumise à validation du Gestionnaire.',
                    'metadata' => $metadata,
                ]);

                return;
            }

            $prepared->update([
                'user_id' => $actor->getKey(),
                'reason' => 'Sélection des lignes Excel soumise à validation du Gestionnaire.',
                'metadata' => $metadata,
            ]);
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function importPrepared(
        Company $company,
        CompanyDocument $document,
        User $actor,
    ): ?array {
        return DB::transaction(function () use ($company, $document, $actor): ?array {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->supportsDocument($lockedDocument)) {
                return null;
            }

            $version = $lockedDocument->versions()
                ->where('is_current', true)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            if ($version === null || $version->file_path !== $lockedDocument->file_path) {
                throw ValidationException::withMessages([
                    'import' => 'La version Excel courante est introuvable.',
                ]);
            }

            if ($this->isBulkEntryVersion($lockedDocument, $version)) {
                return null;
            }

            if ($this->importHistoryForVersion(
                $lockedCompany->reviewHistory(),
                $lockedDocument,
                (int) $version->getKey(),
                self::COMPLETED_IMPORT_ACTION,
            ) !== null) {
                throw ValidationException::withMessages([
                    'import' => 'Cette version Excel a déjà été importée.',
                ]);
            }

            $prepared = $this->importHistoryForVersion(
                $lockedCompany->reviewHistory(),
                $lockedDocument,
                (int) $version->getKey(),
                self::PREPARED_IMPORT_ACTION,
            );

            if ($prepared === null || ! is_array($prepared->metadata)) {
                throw ValidationException::withMessages([
                    'import' => 'Soumettez d’abord l’aperçu Excel avant de valider ce document.',
                ]);
            }

            $metadata = $prepared->metadata;
            $summary = $this->import(
                $lockedCompany,
                $lockedDocument,
                $actor,
                $metadata['mapping'] ?? [],
                $metadata['selected_rows'] ?? [],
                $metadata['source_hash'] ?? '',
            );

            $lockedCompany->reviewHistory()->create([
                'company_document_id' => $lockedDocument->getKey(),
                'user_id' => $actor->getKey(),
                'action' => self::COMPLETED_IMPORT_ACTION,
                'from_status' => CompanyDocument::STATUS_PENDING,
                'to_status' => CompanyDocument::STATUS_PENDING,
                'reason' => 'Importation des lignes Excel après validation du document.',
                'metadata' => [
                    'source_document_version_id' => (int) $version->getKey(),
                    'created_count' => $summary['created_count'],
                    'duplicate_count' => $summary['duplicate_count'],
                    'rejected_count' => $summary['rejected_count'],
                ],
            ]);

            return $summary;
        });
    }

    public function hasImportedData(Company $company, CompanyDocument $document): bool
    {
        return $this->isEligibleDocument($company, $document)
            && Storage::disk('documents_private')->exists($document->file_path)
            && $this->importedRecordsQuery($company, $document)->exists();
    }

    /**
     * @return array{title: string, columns: array<string, string>, rows: array<int, array<string, mixed>>}|null
     */
    public function importedData(Company $company, CompanyDocument $document): ?array
    {
        if (! $this->isEligibleDocument($company, $document)
            || ! Storage::disk('documents_private')->exists($document->file_path)) {
            return null;
        }

        $columns = match ($document->type) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => [
                'last_name' => 'Nom',
                'first_name' => 'Prénom',
                'cin' => 'CIN',
                'position' => 'Fonction / poste',
                'locker_number' => 'Numéro de cadenas',
            ],
            CompanyDocument::TYPE_LISTE_MATERIEL => [
                'designation' => 'Désignation',
                'category' => 'Catégorie',
                'assignment' => 'Affectation',
                'brand' => 'Marque',
                'model' => 'Modèle',
                'serial_number' => 'Numéro de série',
                'registration_number' => 'Numéro d’immatriculation',
                'commissioned_at' => 'Date de mise en service',
                'description' => 'Description',
            ],
            CompanyDocument::TYPE_LISTE_OUTILLAGE => [
                'designation' => 'Désignation',
                'category' => 'Catégorie',
                'internal_reference' => 'Référence',
                'brand' => 'Marque',
                'model' => 'Modèle',
                'serial_number' => 'Numéro de série',
                'quantity' => 'Quantité',
                'physical_condition' => 'État physique',
                'acquired_at' => 'Date d’acquisition',
                'location' => 'Emplacement',
                'description' => 'Description',
                'observations' => 'Observations',
            ],
        };
        $records = $this->importedRecordsQuery($company, $document)->get(array_keys($columns));

        if ($records->isEmpty()) {
            return null;
        }

        $rows = $records->map(function (CompanyEmployee|CompanyMachinery|CompanyTooling $record) use ($columns): array {
            $row = [];

            foreach ($columns as $field => $label) {
                $value = $record->getAttribute($field);
                $row[$field] = $value instanceof \DateTimeInterface
                    ? $value->format('d/m/Y')
                    : ($value === null ? '' : (string) $value);
            }

            return $row;
        })->all();

        return [
            'title' => $document->displayLabel(),
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    /**
     * @return Collection<int, CompanyEmployee|CompanyMachinery|CompanyTooling>
     */
    public function importedRecordsForManagement(Company $company, CompanyDocument $document): Collection
    {
        if (! $this->isEligibleDocument($company, $document)
            || ! Storage::disk('documents_private')->exists($document->file_path)) {
            return collect();
        }

        return $this->importedRecordsQuery($company, $document)
            ->with('history.user:id,name')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateImportedRecord(
        Company $company,
        CompanyDocument $document,
        int $recordId,
        User $actor,
        array $data,
    ): void {
        DB::transaction(function () use ($company, $document, $recordId, $actor, $data): void {
            $record = $this->importedRecordsQuery($company, $document)
                ->whereKey($recordId)
                ->lockForUpdate()
                ->firstOrFail();
            $module = $this->bulkEntrySchema->moduleForDocumentType($document->type);
            abort_unless($module !== null, 404);
            $rules = $this->bulkEntrySchema->rules($module);
            $uniqueField = match ($module) {
                CompanyBulkEntryBatch::MODULE_EMPLOYEES => 'cin',
                CompanyBulkEntryBatch::MODULE_MACHINERY,
                CompanyBulkEntryBatch::MODULE_TOOLING => 'serial_number',
                default => null,
            };

            if ($uniqueField !== null) {
                $table = match ($module) {
                    CompanyBulkEntryBatch::MODULE_EMPLOYEES => 'company_employees',
                    CompanyBulkEntryBatch::MODULE_MACHINERY => 'company_machinery',
                    CompanyBulkEntryBatch::MODULE_TOOLING => 'company_toolings',
                };
                $rules[$uniqueField][] = Rule::unique($table, $uniqueField)
                    ->where('company_id', $company->getKey())
                    ->ignore($recordId);
            }

            $validated = Validator::make(
                $this->bulkEntrySchema->normalize($module, $data),
                $rules,
            )->validate();
            $before = $record->only(array_keys($rules));
            $record->fill($validated);
            $changed = $record->getDirty();

            if ($changed === []) {
                return;
            }

            $record->save();
            $record->history()->create([
                'user_id' => $actor->getKey(),
                'action' => 'excel_import_row_corrected',
                'from_status' => $record->status,
                'to_status' => $record->status,
                'reason' => 'Correction de la ligne depuis la gestion du document Excel.',
                'metadata' => [
                    'source_document_id' => $document->getKey(),
                    'source_document_path' => $document->file_path,
                    'before' => array_intersect_key($before, $changed),
                    'after' => $changed,
                ],
            ]);
        });
    }

    public function removeImportedRecord(
        Company $company,
        CompanyDocument $document,
        int $recordId,
        User $actor,
    ): void {
        DB::transaction(function () use ($company, $document, $recordId, $actor): void {
            $record = $this->importedRecordsQuery($company, $document)
                ->whereKey($recordId)
                ->lockForUpdate()
                ->firstOrFail();
            $module = $this->bulkEntrySchema->moduleForDocumentType($document->type);
            abort_unless($module !== null, 404);
            $fields = array_keys($this->bulkEntrySchema->rules($module));
            $record->history()->create([
                'user_id' => $actor->getKey(),
                'action' => 'excel_import_row_removed',
                'from_status' => $record->status,
                'to_status' => $record->status,
                'reason' => 'Retrait de cette liste Excel uniquement; la fiche métier est conservée.',
                'metadata' => [
                    'source_document_id' => $document->getKey(),
                    'source_document_path' => $document->file_path,
                    'old_data' => $record->only($fields),
                ],
            ]);
        });
    }

    /**
     * @param  array<string, mixed>|null  $mappingOverride
     * @return array<string, mixed>
     */
    public function preview(Company $company, CompanyDocument $document, ?array $mappingOverride = null): array
    {
        abort_unless(
            (int) $document->company_id === (int) $company->getKey()
                && $this->isSpreadsheetDocument($document)
                && filled($document->file_path),
            404,
        );

        $disk = Storage::disk('documents_private');

        if (! $disk->exists($document->file_path)) {
            return $this->emptyPreview($document, 'Le fichier Excel n’est plus disponible dans le stockage privé.');
        }

        $path = tempnam(sys_get_temp_dir(), 'company-excel-import-');

        if ($path === false) {
            throw new RuntimeException('Une copie temporaire du fichier Excel n’a pas pu être créée.');
        }

        $spreadsheet = null;

        try {
            $sourceStream = $disk->readStream($document->file_path);

            if (! is_resource($sourceStream)) {
                throw new RuntimeException('Le fichier Excel stocké n’a pas pu être lu.');
            }

            $temporaryStream = fopen($path, 'wb');

            if (! is_resource($temporaryStream)) {
                fclose($sourceStream);

                throw new RuntimeException('Une copie temporaire du fichier Excel n’a pas pu être ouverte.');
            }

            try {
                $copiedBytes = stream_copy_to_stream($sourceStream, $temporaryStream);
            } finally {
                fclose($sourceStream);
                fclose($temporaryStream);
            }

            if ($copiedBytes === false) {
                throw new RuntimeException('Le fichier Excel stocké n’a pas pu être copié pour son analyse.');
            }

            $sourceHash = hash_file('sha256', $path);

            if (! is_string($sourceHash)) {
                throw new RuntimeException('Impossible de vérifier le fichier Excel stocké.');
            }

            $readerType = IOFactory::identify($path);

            if (! in_array($readerType, ['Xls', 'Xlsx'], true)) {
                return $this->emptyPreview($document, 'Le fichier Excel est illisible ou endommagé.', $sourceHash);
            }

            $expectedReaderType = mb_strtolower(pathinfo($document->file_path, PATHINFO_EXTENSION)) === 'xls'
                ? 'Xls'
                : 'Xlsx';

            if ($readerType !== $expectedReaderType) {
                return $this->emptyPreview($document, 'Le contenu du fichier ne correspond pas à son format Excel déclaré.', $sourceHash);
            }

            $reader = IOFactory::createReader($readerType);
            $reader->setReadDataOnly(false);
            $spreadsheet = $reader->load($path);
            $worksheet = $spreadsheet->getActiveSheet();
            $highestDataRow = $worksheet->getHighestDataRow();
            $highestDataColumn = $worksheet->getHighestDataColumn();
            $highestColumnIndex = Coordinate::columnIndexFromString($highestDataColumn);

            if ($highestColumnIndex > self::MAX_COLUMNS) {
                return $this->emptyPreview(
                    $document,
                    'Le fichier contient plus de '.self::MAX_COLUMNS.' colonnes. Réduisez-le avant de recommencer.',
                    $sourceHash,
                );
            }

            if ($highestDataRow < 1) {
                return $this->emptyPreview($document, 'Aucune ligne de données n’a été détectée.', $sourceHash);
            }

            $columnKeys = [];

            for ($columnIndex = 1; $columnIndex <= $highestColumnIndex; $columnIndex++) {
                $columnKeys[] = Coordinate::stringFromColumnIndex($columnIndex);
            }

            $definitions = $this->fieldDefinitions($document->type);
            [$headerRow, $headers, $autoMapping, $ambiguousColumns] = $this->detectHeaders(
                $worksheet,
                $columnKeys,
                $definitions,
                $highestDataRow,
            );
            $mapping = $mappingOverride === null
                ? $autoMapping
                : $this->validatedMapping($mappingOverride, $definitions, $headers);
            $mappingErrors = $this->mappingErrors($mapping, $definitions);
            $mappedColumns = array_filter($mapping, fn (?string $column): bool => $column !== null);
            $unrecognizedColumns = array_diff(array_keys($headers), array_values($mappedColumns));
            $rawRows = [];
            $rowCount = 0;

            for ($rowIndex = $headerRow + 1; $rowIndex <= $highestDataRow; $rowIndex++) {
                $rawValues = [];

                foreach ($columnKeys as $column) {
                    $rawValues[$column] = $this->displayCellValue($worksheet, $column, $rowIndex);
                }

                if (collect($rawValues)->every(fn (mixed $value): bool => blank($value))) {
                    continue;
                }

                $rowCount++;

                if ($rowCount > self::MAX_DATA_ROWS) {
                    return $this->emptyPreview(
                        $document,
                        'Le fichier dépasse la limite de '.self::MAX_DATA_ROWS.' lignes de données.',
                        $sourceHash,
                    );
                }

                $values = array_fill_keys(array_keys($definitions), null);
                $formulaErrors = [];

                foreach ($mapping as $field => $column) {
                    if ($column === null) {
                        continue;
                    }

                    $cell = $worksheet->getCell($column.$rowIndex);

                    if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                        $formulaErrors[] = 'La colonne « '.$definitions[$field]['label'].' » contient une formule; remplacez-la par une valeur.';

                        continue;
                    }

                    $values[$field] = $this->mappedCellValue($cell, $field);
                }

                $errors = [...$formulaErrors, ...$this->validateRow($document->type, $values)];

                foreach ($mappingErrors as $mappingError) {
                    $errors[] = $mappingError;
                }

                $rawRows[] = [
                    'excel_row' => $rowIndex,
                    'raw' => $rawValues,
                    'values' => $values,
                    'errors' => array_values(array_unique($errors)),
                    'status' => $errors === [] ? 'valid' : 'invalid',
                    'duplicate_reason' => null,
                ];
            }

            if ($rowCount === 0) {
                return $this->emptyPreview($document, 'Aucune ligne de données n’a été détectée.', $sourceHash);
            }

            $duplicateRows = $this->markDuplicates($company, $document->type, $rawRows);
            $invalidRows = count(array_filter($rawRows, fn (array $row): bool => $row['status'] === 'invalid'));
            $validRows = count(array_filter($rawRows, fn (array $row): bool => $row['status'] === 'valid'));

            return [
                'file_name' => $document->file_name,
                'type' => $document->type,
                'destination' => $this->destinationLabel($document->type),
                'sheet_name' => $worksheet->getTitle(),
                'header_row' => $headerRow,
                'headers' => $headers,
                'definitions' => $definitions,
                'mappings' => $mapping,
                'mapping_errors' => $mappingErrors,
                'ambiguous_columns' => $ambiguousColumns,
                'unrecognized_columns' => array_values($unrecognizedColumns),
                'rows' => $rawRows,
                'total_rows' => $rowCount,
                'valid_rows' => $validRows,
                'invalid_rows' => $invalidRows,
                'duplicate_rows' => $duplicateRows,
                'source_hash' => $sourceHash,
                'fatal_error' => null,
            ];
        } catch (SpreadsheetReaderException|SpreadsheetException $exception) {
            return $this->emptyPreview($document, 'Le fichier Excel est illisible ou endommagé.', $sourceHash);
        } finally {
            $spreadsheet?->disconnectWorksheets();

            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('La copie temporaire du fichier Excel n’a pas pu être supprimée.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $mapping
     * @param  array<int, int|string>  $selectedRows
     * @return array<string, mixed>
     */
    private function import(
        Company $company,
        CompanyDocument $document,
        User $actor,
        array $mapping,
        array $selectedRows,
        string $sourceHash,
    ): array {
        $selection = $this->validatedSelection($company, $document, $mapping, $selectedRows, $sourceHash);
        $preview = $selection['preview'];
        $selectedRowNumbers = $selection['selected_rows'];
        $rowsByNumber = collect($preview['rows'])->keyBy('excel_row');

        $summary = DB::transaction(function () use (
            $company,
            $document,
            $actor,
            $preview,
            $rowsByNumber,
            $selectedRowNumbers,
        ): array {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $selectedRows = array_map(
                fn (int $rowNumber): array => $rowsByNumber->get($rowNumber),
                $selectedRowNumbers,
            );
            $existingKeys = $this->existingIdentityKeys($lockedCompany, $document->type, $preview['rows']);
            $seenKeys = [];
            $createdCount = 0;
            $duplicateCount = $preview['duplicate_rows'];
            $duplicateRows = array_values(array_filter(
                $preview['rows'],
                fn (array $row): bool => $row['status'] === 'duplicate',
            ));

            foreach ($selectedRows as $row) {
                $identityKeys = $this->identityKeys($document->type, $row['values']);
                $isDuplicate = collect($identityKeys)->contains(
                    fn (string $key): bool => isset($existingKeys[$key]) || isset($seenKeys[$key]),
                );

                if ($isDuplicate) {
                    if ($row['status'] !== 'duplicate') {
                        $duplicateCount++;
                        $duplicateRows[] = [
                            'excel_row' => $row['excel_row'],
                            'duplicate_reason' => 'Un enregistrement portant la même référence a été créé depuis l’aperçu.',
                        ];
                    }

                    continue;
                }

                if ($row['status'] === 'duplicate') {
                    continue;
                }

                foreach ($identityKeys as $identityKey) {
                    $seenKeys[$identityKey] = true;
                }

                $this->createImportedRecord($lockedCompany, $document, $actor, $row);
                $createdCount++;
            }

            return [
                'source_file' => $document->file_name,
                'destination' => $this->destinationLabel($document->type),
                'created_count' => $createdCount,
                'created_label' => $this->createdLabel($document->type, $createdCount),
                'duplicate_count' => $duplicateCount,
                'rejected_count' => $preview['invalid_rows'],
                'duplicate_rows' => $duplicateRows,
                'rejected_rows' => array_values(array_filter(
                    $preview['rows'],
                    fn (array $row): bool => $row['status'] === 'invalid',
                )),
                'selected_count' => count($selectedRowNumbers),
            ];
        });

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $mapping
     * @param  array<int, int|string>  $selectedRows
     * @return array{preview: array<string, mixed>, selected_rows: array<int, int>}
     */
    private function validatedSelection(
        Company $company,
        CompanyDocument $document,
        array $mapping,
        array $selectedRows,
        string $sourceHash,
    ): array {
        $preview = $this->preview($company, $document, $mapping);

        if ($preview['fatal_error'] !== null) {
            throw ValidationException::withMessages(['import' => $preview['fatal_error']]);
        }

        if ($preview['mapping_errors'] !== []) {
            throw ValidationException::withMessages(['mapping' => $preview['mapping_errors'][0]]);
        }

        if (! hash_equals((string) $preview['source_hash'], $sourceHash)) {
            throw ValidationException::withMessages([
                'source_hash' => 'Le fichier a changé depuis l’aperçu. Vérifiez à nouveau les lignes avant de soumettre.',
            ]);
        }

        $selectedRowNumbers = array_values(array_unique(array_map('intval', $selectedRows)));
        $rowsByNumber = collect($preview['rows'])->keyBy('excel_row');

        foreach ($selectedRowNumbers as $rowNumber) {
            $row = $rowsByNumber->get($rowNumber);

            if ($row === null || $row['errors'] !== []) {
                throw ValidationException::withMessages([
                    'selected_rows' => 'La sélection contient une ligne invalide ou absente de l’aperçu.',
                ]);
            }
        }

        if ($selectedRowNumbers === []) {
            throw ValidationException::withMessages([
                'selected_rows' => 'Sélectionnez au moins une ligne valide à soumettre.',
            ]);
        }

        return [
            'preview' => $preview,
            'selected_rows' => $selectedRowNumbers,
        ];
    }

    private function importHistoryForVersion(
        HasMany $history,
        CompanyDocument $document,
        int $versionId,
        string $action,
    ): ?CompanyReviewHistory {
        return $history
            ->where('company_document_id', $document->getKey())
            ->where('action', $action)
            ->where('metadata->source_document_version_id', $versionId)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<int, string>  $columnKeys
     * @param  array<string, array{label: string, required: bool, aliases: array<int, string>}>  $definitions
     * @return array{int, array<string, string>, array<string, string|null>, array<string, string>}
     */
    private function detectHeaders(
        Worksheet $worksheet,
        array $columnKeys,
        array $definitions,
        int $highestDataRow,
    ): array {
        $bestRow = 1;
        $bestScore = -1;
        $bestHeaders = [];
        $bestMapping = [];
        $bestAmbiguous = [];

        for ($row = 1; $row <= min(self::HEADER_SCAN_ROWS, $highestDataRow); $row++) {
            $headers = [];

            foreach ($columnKeys as $column) {
                $headers[$column] = $this->displayCellValue($worksheet, $column, $row);
            }

            if (collect($headers)->every(fn (mixed $header): bool => blank($header))) {
                continue;
            }

            [$mapping, $ambiguous] = $this->automaticMapping($headers, $definitions);
            $score = count(array_filter($mapping, fn (?string $column): bool => $column !== null));

            if ($score > $bestScore) {
                $bestRow = $row;
                $bestScore = $score;
                $bestHeaders = array_map(
                    fn (string $column, mixed $header): string => filled($header) ? (string) $header : 'Colonne '.$column,
                    array_keys($headers),
                    array_values($headers),
                );
                $bestHeaders = array_combine(array_keys($headers), $bestHeaders) ?: [];
                $bestMapping = $mapping;
                $bestAmbiguous = $ambiguous;
            }
        }

        if ($bestScore < 0) {
            $bestMapping = array_fill_keys(array_keys($definitions), null);
        }

        return [$bestRow, $bestHeaders, $bestMapping, $bestAmbiguous];
    }

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, array{label: string, required: bool, aliases: array<int, string>}>  $definitions
     * @return array{array<string, string|null>, array<string, string>}
     */
    private function automaticMapping(array $headers, array $definitions): array
    {
        $columnsByField = [];
        $ambiguous = [];

        foreach ($headers as $column => $header) {
            $normalizedHeader = $this->normalizeHeader((string) $header);
            $matches = [];

            foreach ($definitions as $field => $definition) {
                foreach ($definition['aliases'] as $alias) {
                    if ($normalizedHeader === $this->normalizeHeader($alias)) {
                        $matches[] = $field;

                        break;
                    }
                }
            }

            $matches = array_values(array_unique($matches));

            if (count($matches) === 1) {
                $columnsByField[$matches[0]][] = $column;
            } elseif (count($matches) > 1) {
                $ambiguous[$column] = 'Cet en-tête correspond à plusieurs champs.';
            }
        }

        $mapping = array_fill_keys(array_keys($definitions), null);

        foreach ($columnsByField as $field => $columns) {
            if (count($columns) === 1) {
                $mapping[$field] = $columns[0];
            } else {
                foreach ($columns as $column) {
                    $ambiguous[$column] = 'Plusieurs colonnes correspondent à ce champ.';
                }
            }
        }

        return [$mapping, $ambiguous];
    }

    /**
     * @param  array<string, mixed>  $mapping
     * @param  array<string, array{label: string, required: bool, aliases: array<int, string>}>  $definitions
     * @param  array<string, string>  $headers
     * @return array<string, string|null>
     */
    private function validatedMapping(array $mapping, array $definitions, array $headers): array
    {
        $unexpectedFields = array_diff(array_keys($mapping), array_keys($definitions));

        if ($unexpectedFields !== []) {
            throw ValidationException::withMessages([
                'mapping' => 'La correspondance contient un champ non reconnu.',
            ]);
        }

        $validated = array_fill_keys(array_keys($definitions), null);

        foreach ($definitions as $field => $definition) {
            $column = $mapping[$field] ?? null;

            if ($column === null || $column === '') {
                continue;
            }

            if (! is_string($column) || ! array_key_exists(Str::upper($column), $headers)) {
                throw ValidationException::withMessages([
                    'mapping.'.$field => 'La colonne sélectionnée n’existe pas dans le fichier.',
                ]);
            }

            $validated[$field] = Str::upper($column);
        }

        return $validated;
    }

    /**
     * @param  array<string, array{label: string, required: bool, aliases: array<int, string>}>  $definitions
     * @return array<int, string>
     */
    private function mappingErrors(array $mapping, array $definitions): array
    {
        $errors = [];
        $selectedColumns = array_filter($mapping, fn (?string $column): bool => $column !== null);
        $columnsByField = array_count_values($selectedColumns);

        foreach ($columnsByField as $column => $count) {
            if ($count > 1) {
                $errors[] = 'La colonne '.$column.' est affectée à plusieurs champs.';
            }
        }

        foreach ($definitions as $field => $definition) {
            if ($definition['required'] && ($mapping[$field] ?? null) === null) {
                $errors[] = 'Associez une colonne au champ obligatoire « '.$definition['label'].' ».';
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<int, string>
     */
    private function validateRow(string $type, array &$values): array
    {
        $module = $this->bulkEntrySchema->moduleForDocumentType($type);

        if ($module === null) {
            return ['Ce type de document ne prend pas en charge les lignes d’importation.'];
        }

        $values = $this->bulkEntrySchema->normalize($module, $values);

        return $this->bulkEntrySchema->errors($module, $values);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function markDuplicates(Company $company, string $type, array &$rows): int
    {
        $candidateRows = array_filter($rows, fn (array $row): bool => $row['errors'] === []);
        $identifiers = $this->existingIdentityKeys($company, $type, $candidateRows);
        $seen = [];
        $duplicateCount = 0;

        foreach ($rows as &$row) {
            if ($row['errors'] !== []) {
                continue;
            }

            $identityKeys = $this->identityKeys($type, $row['values']);
            $matchedKeys = array_values(array_filter(
                $identityKeys,
                fn (string $key): bool => isset($identifiers[$key]) || isset($seen[$key]),
            ));

            if ($matchedKeys !== []) {
                $row['status'] = 'duplicate';
                $row['duplicate_reason'] = 'Une référence ou un numéro de série existe déjà dans cette entreprise ou dans une ligne précédente.';
                $duplicateCount++;
            }

            foreach ($identityKeys as $identityKey) {
                $seen[$identityKey] = true;
            }
        }

        unset($row);

        return $duplicateCount;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, true>
     */
    private function existingIdentityKeys(Company $company, string $type, array $rows): array
    {
        $identifiers = [];

        if ($type === CompanyDocument::TYPE_LISTE_PERSONNEL) {
            $cins = collect($rows)
                ->pluck('values.cin')
                ->filter(fn (mixed $cin): bool => filled($cin))
                ->map(fn (string $cin): string => Str::upper(trim($cin)))
                ->unique()
                ->values()
                ->all();

            if ($cins === []) {
                return [];
            }

            $existingCins = CompanyEmployee::query()
                ->where('company_id', $company->getKey())
                ->whereIn(DB::raw('UPPER(TRIM(cin))'), $cins)
                ->pluck('cin');

            foreach ($existingCins as $cin) {
                $identifiers['cin:'.Str::upper(trim((string) $cin))] = true;
            }

            return $identifiers;
        }

        $serialNumbers = collect($rows)
            ->pluck('values.serial_number')
            ->filter(fn (mixed $value): bool => filled($value))
            ->map(fn (string $value): string => Str::upper(trim($value)))
            ->unique()
            ->values()
            ->all();
        $references = collect($rows)
            ->pluck($type === CompanyDocument::TYPE_LISTE_MATERIEL ? 'values.registration_number' : 'values.internal_reference')
            ->filter(fn (mixed $value): bool => filled($value))
            ->map(fn (string $value): string => Str::upper(trim($value)))
            ->unique()
            ->values()
            ->all();

        if ($serialNumbers === [] && $references === []) {
            return [];
        }

        if ($type === CompanyDocument::TYPE_LISTE_MATERIEL) {
            $query = CompanyMachinery::query()
                ->where('company_id', $company->getKey())
                ->where(function (Builder $query) use ($serialNumbers, $references): void {
                    if ($serialNumbers !== []) {
                        $query->whereIn(DB::raw('UPPER(TRIM(serial_number))'), $serialNumbers);
                    }

                    if ($references !== []) {
                        $method = $serialNumbers === [] ? 'whereIn' : 'orWhereIn';
                        $query->{$method}(DB::raw('UPPER(registration_number)'), $references);
                    }
                });
            $existingRecords = $query->get(['serial_number', 'registration_number']);

            foreach ($existingRecords as $record) {
                if (filled($record->serial_number)) {
                    $identifiers['serial:'.Str::upper(trim($record->serial_number))] = true;
                }

                if (filled($record->registration_number)) {
                    $identifiers['reference:'.Str::upper(trim($record->registration_number))] = true;
                }
            }

            return $identifiers;
        }

        $query = CompanyTooling::query()
            ->where('company_id', $company->getKey())
            ->where(function (Builder $query) use ($serialNumbers, $references): void {
                if ($serialNumbers !== []) {
                    $query->whereIn(DB::raw('UPPER(TRIM(serial_number))'), $serialNumbers);
                }

                if ($references !== []) {
                    $method = $serialNumbers === [] ? 'whereIn' : 'orWhereIn';
                    $query->{$method}(DB::raw('UPPER(internal_reference)'), $references);
                }
            });
        $existingRecords = $query->get(['serial_number', 'internal_reference']);

        foreach ($existingRecords as $record) {
            if (filled($record->serial_number)) {
                $identifiers['serial:'.Str::upper(trim($record->serial_number))] = true;
            }

            if (filled($record->internal_reference)) {
                $identifiers['reference:'.Str::upper(trim($record->internal_reference))] = true;
            }
        }

        return $identifiers;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<int, string>
     */
    private function identityKeys(string $type, array $values): array
    {
        if ($type === CompanyDocument::TYPE_LISTE_PERSONNEL) {
            return filled($values['cin'] ?? null)
                ? ['cin:'.Str::upper(trim((string) $values['cin']))]
                : [];
        }

        $keys = [];

        if (filled($values['serial_number'] ?? null)) {
            $keys[] = 'serial:'.Str::upper(trim((string) $values['serial_number']));
        }

        $referenceField = $type === CompanyDocument::TYPE_LISTE_MATERIEL
            ? 'registration_number'
            : 'internal_reference';

        if (filled($values[$referenceField] ?? null)) {
            $keys[] = 'reference:'.Str::upper(trim((string) $values[$referenceField]));
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function createImportedRecord(
        Company $company,
        CompanyDocument $document,
        User $actor,
        array $row,
    ): void {
        $values = $row['values'];
        $metadata = [
            'source' => 'excel_import',
            'source_file' => $document->file_name,
            'source_document_id' => $document->getKey(),
            'source_document_path' => $document->file_path,
            'excel_row' => $row['excel_row'],
        ];

        if ($document->type === CompanyDocument::TYPE_LISTE_PERSONNEL) {
            $employee = $company->employees()->create([
                'first_name' => $values['first_name'],
                'last_name' => $values['last_name'],
                'cin' => $values['cin'],
                'position' => $values['position'],
                'locker_number' => $values['locker_number'],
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
                'user_id' => $actor->getKey(),
                'action' => 'created',
                'to_status' => CompanyEmployee::STATUS_DRAFT,
                'reason' => 'Création via import Excel de la liste du personnel.',
                'metadata' => $metadata,
            ]);

            return;
        }

        if ($document->type === CompanyDocument::TYPE_LISTE_MATERIEL) {
            $machinery = $company->machinery()->create([
                'designation' => $values['designation'],
                'category' => $values['category'],
                'assignment' => $values['assignment'],
                'brand' => $values['brand'],
                'model' => $values['model'],
                'serial_number' => $values['serial_number'],
                'registration_number' => $values['registration_number'],
                'commissioned_at' => $values['commissioned_at'],
                'description' => $values['description'],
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
                'user_id' => $actor->getKey(),
                'action' => 'created',
                'to_status' => CompanyMachinery::STATUS_DRAFT,
                'reason' => 'Création via import Excel de la liste du matériel.',
                'metadata' => $metadata,
            ]);

            return;
        }

        $tooling = $company->toolings()->create([
            'designation' => $values['designation'],
            'category' => $values['category'],
            'internal_reference' => $values['internal_reference'],
            'brand' => $values['brand'],
            'model' => $values['model'],
            'serial_number' => $values['serial_number'],
            'quantity' => $values['quantity'],
            'physical_condition' => $values['physical_condition'],
            'acquired_at' => $values['acquired_at'],
            'location' => $values['location'],
            'description' => $values['description'],
            'observations' => $values['observations'],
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
            'user_id' => $actor->getKey(),
            'action' => 'created',
            'to_status' => CompanyTooling::STATUS_DRAFT,
            'reason' => 'Création via import Excel de la liste outillage.',
            'metadata' => $metadata,
        ]);
    }

    private function normalizeHeader(string $header): string
    {
        $normalized = Str::ascii(mb_strtolower(trim($header)));
        $normalized = preg_replace('/[^a-z0-9]+/', ' ', $normalized);

        return trim(is_string($normalized) ? $normalized : '');
    }

    private function isEligibleDocument(Company $company, CompanyDocument $document): bool
    {
        return $document->exists
            && (int) $document->company_id === (int) $company->getKey()
            && $this->isSpreadsheetDocument($document)
            && filled($document->file_path);
    }

    private function importedRecordsQuery(Company $company, CompanyDocument $document): Builder
    {
        $currentVersionUploadedAt = $document->versions()
            ->where('is_current', true)
            ->value('uploaded_at');
        $historyConstraint = function (Builder $query) use ($document, $currentVersionUploadedAt): void {
            $query
                ->where('metadata->source', 'excel_import')
                ->where(function (Builder $sourceQuery) use ($document, $currentVersionUploadedAt): void {
                    $sourceQuery->where(function (Builder $versionQuery) use ($document): void {
                        $versionQuery
                            ->where('metadata->source_document_id', $document->getKey())
                            ->where('metadata->source_document_path', $document->file_path);
                    });

                    if ($currentVersionUploadedAt !== null) {
                        $sourceQuery->orWhere(function (Builder $legacyQuery) use ($document, $currentVersionUploadedAt): void {
                            $legacyQuery
                                ->whereNull('metadata->source_document_path')
                                ->where('metadata->source_file', $document->file_name)
                                ->where('created_at', '>=', $currentVersionUploadedAt);
                        });
                    }
                });
        };

        $query = match ($document->type) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => CompanyEmployee::query()
                ->where('company_id', $company->getKey())
                ->whereHas('history', $historyConstraint),
            CompanyDocument::TYPE_LISTE_MATERIEL => CompanyMachinery::query()
                ->where('company_id', $company->getKey())
                ->whereHas('history', $historyConstraint),
            CompanyDocument::TYPE_LISTE_OUTILLAGE => CompanyTooling::query()
                ->where('company_id', $company->getKey())
                ->whereHas('history', $historyConstraint),
            default => throw new RuntimeException('Le type de document ne prend pas en charge les données Excel.'),
        };

        return $query->whereDoesntHave('history', fn (Builder $historyQuery) => $historyQuery
            ->where('action', 'excel_import_row_removed')
            ->where('metadata->source_document_id', $document->getKey()));
    }

    private function displayCellValue(Worksheet $worksheet, string $column, int $row): string
    {
        $cell = $worksheet->getCell($column.$row);
        $value = $cell->getValue();

        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        } elseif ($cell->getDataType() === DataType::TYPE_FORMULA) {
            $value = (string) $value;
        } elseif (is_scalar($value)) {
            $value = $cell->getFormattedValue();
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function mappedCellValue(
        Cell $cell,
        string $field,
    ): mixed {
        $value = $cell->getValue();

        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (in_array($field, ['commissioned_at', 'acquired_at'], true)) {
            if ($value instanceof \DateTimeInterface) {
                return $value->format('Y-m-d');
            }

            if (is_numeric($value) && (float) $value > 0) {
                try {
                    return SpreadsheetDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
                } catch (SpreadsheetException) {
                    return trim((string) $cell->getFormattedValue());
                }
            }
        }

        if ($field === 'physical_condition' && is_string($value)) {
            $condition = match ($this->normalizeHeader($value)) {
                'new', 'neuf' => 'new',
                'good', 'bon' => 'good',
                'average', 'moyen' => 'average',
                'damaged', 'a reparer', 'hors service' => 'damaged',
                default => null,
            };

            if ($condition !== null) {
                return $condition;
            }
        }

        if (is_scalar($value)) {
            $formattedValue = $cell->getFormattedValue();

            if (is_scalar($formattedValue)) {
                return trim((string) $formattedValue);
            }
        }

        return null;
    }

    /**
     * @param  array<string, string|null>  $mapping
     * @param  array<string, mixed>  $definitions
     */
    private function emptyPreview(
        CompanyDocument $document,
        string $fatalError,
        ?string $sourceHash = null,
    ): array {
        return [
            'file_name' => $document->file_name,
            'type' => $document->type,
            'destination' => $this->destinationLabel($document->type),
            'sheet_name' => null,
            'header_row' => null,
            'headers' => [],
            'definitions' => $this->fieldDefinitions($document->type),
            'mappings' => array_fill_keys(array_keys($this->fieldDefinitions($document->type)), null),
            'mapping_errors' => [],
            'ambiguous_columns' => [],
            'unrecognized_columns' => [],
            'rows' => [],
            'total_rows' => 0,
            'valid_rows' => 0,
            'invalid_rows' => 0,
            'duplicate_rows' => 0,
            'source_hash' => $sourceHash,
            'fatal_error' => $fatalError,
        ];
    }

    private function destinationLabel(string $type): string
    {
        return match ($type) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => 'Mon équipe',
            CompanyDocument::TYPE_LISTE_MATERIEL => 'Mon matériel',
            CompanyDocument::TYPE_LISTE_OUTILLAGE => 'Mon outillage',
            default => 'Enregistrements',
        };
    }

    private function createdLabel(string $type, int $count): string
    {
        return match ($type) {
            CompanyDocument::TYPE_LISTE_PERSONNEL => $count.' '.($count === 1 ? 'employé créé' : 'employés créés'),
            CompanyDocument::TYPE_LISTE_MATERIEL => $count.' '.($count === 1 ? 'équipement créé' : 'équipements créés'),
            CompanyDocument::TYPE_LISTE_OUTILLAGE => $count.' '.($count === 1 ? 'outillage créé' : 'outillages créés'),
            default => $count.' enregistrement(s) créé(s)',
        };
    }
}
