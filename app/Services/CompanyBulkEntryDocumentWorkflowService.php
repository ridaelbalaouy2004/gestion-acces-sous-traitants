<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class CompanyBulkEntryDocumentWorkflowService
{
    public function __construct(
        private CompanyBulkEntryRowWorkflowService $rowWorkflow,
        private CompanyBulkEntrySchema $schema,
        private CompanyListImportService $listImportService,
    ) {}

    /**
     * @return array{batch: CompanyBulkEntryBatch, warning: ?string}
     */
    public function createOrRetrieveDraft(
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        User $author,
    ): array {
        $module = $this->schema->moduleForDocumentType($document->type);

        if ($module === null || (int) $document->company_id !== (int) $company->getKey()) {
            throw ValidationException::withMessages([
                'document' => 'Le document Excel ne correspond pas à cette entreprise ou à un module pris en charge.',
            ]);
        }

        $version = $document->versions()->whereKey($version->getKey())->firstOrFail();
        $existingBatch = CompanyBulkEntryBatch::query()
            ->where('source_document_version_id', $version->getKey())
            ->first();

        if ($existingBatch !== null) {
            $this->assertBatchMatchesVersion($existingBatch, $company, $document, $version, $module);

            return ['batch' => $existingBatch, 'warning' => null];
        }

        $previewDocument = $document->replicate();
        $previewDocument->file_path = $version->file_path;
        $previewDocument->file_name = $version->file_name;
        $preview = $this->listImportService->preview($company, $previewDocument);

        return DB::transaction(function () use (
            $company,
            $document,
            $version,
            $author,
            $module,
            $preview,
        ): array {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedDocument = $lockedCompany->documents()
                ->whereKey($document->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedVersion = $lockedDocument->versions()
                ->whereKey($version->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $existingBatch = CompanyBulkEntryBatch::query()
                ->where('source_document_version_id', $lockedVersion->getKey())
                ->lockForUpdate()
                ->first();

            if ($existingBatch !== null) {
                $this->assertBatchMatchesVersion(
                    $existingBatch,
                    $lockedCompany,
                    $lockedDocument,
                    $lockedVersion,
                    $module,
                );

                return ['batch' => $existingBatch, 'warning' => null];
            }

            if ($lockedVersion->file_path !== $version->file_path) {
                throw ValidationException::withMessages([
                    'source_document_version_id' => 'Le fichier de cette version a changé pendant sa préparation.',
                ]);
            }

            $batch = $this->rowWorkflow->createBatch(
                $lockedCompany,
                $author,
                $module,
                CompanyBulkEntryBatch::SOURCE_EXCEL,
                sourceVersion: $lockedVersion,
                sourceFileName: $lockedVersion->file_name,
                sourceDocument: $lockedDocument,
            );

            if ($preview['fatal_error'] === null) {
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
            }

            $warning = $preview['fatal_error'];

            if ($warning === null && $preview['invalid_rows'] > 0) {
                $warning = $preview['invalid_rows'].' ligne(s) nécessitent une correction avant leur soumission.';
            }

            return ['batch' => $batch, 'warning' => $warning];
        });
    }

    private function assertBatchMatchesVersion(
        CompanyBulkEntryBatch $batch,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        string $module,
    ): void {
        if (
            (int) $batch->company_id !== (int) $company->getKey()
            || (int) $batch->source_document_id !== (int) $document->getKey()
            || (int) $batch->source_document_version_id !== (int) $version->getKey()
            || $batch->module !== $module
        ) {
            throw new LogicException('A bulk-entry batch does not match its source document version.');
        }
    }
}
