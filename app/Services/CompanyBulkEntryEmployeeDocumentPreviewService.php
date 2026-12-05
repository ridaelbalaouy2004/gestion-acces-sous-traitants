<?php

namespace App\Services;

use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class CompanyBulkEntryEmployeeDocumentPreviewService
{
    private const ROWS_PER_PAGE = 25;

    public function __construct(private CompanyBulkEntrySchema $schema) {}

    public function rowsForDocument(CompanyDocument $document): LengthAwarePaginator
    {
        return CompanyBulkEntryRow::query()
            ->whereIn('status', [
                CompanyBulkEntryRow::STATUS_PENDING,
                CompanyBulkEntryRow::STATUS_RETURNED,
                CompanyBulkEntryRow::STATUS_APPROVED,
            ])
            ->whereHas('batch', fn (Builder $batchQuery) => $batchQuery
                ->where('company_id', $document->company_id)
                ->where('source_document_id', $document->getKey())
                ->where('module', CompanyBulkEntryBatch::MODULE_EMPLOYEES)
                ->where('status', '!=', CompanyBulkEntryBatch::STATUS_DRAFT))
            ->with('batch:id,company_id,module,source,status,source_document_id')
            ->orderBy('id')
            ->paginate(self::ROWS_PER_PAGE, ['*'], 'personnel_rows_page')
            ->withQueryString();
    }

    /**
     * @return array<string, array{label: string, required: bool, aliases: array<int, string>}>
     */
    public function columns(): array
    {
        return $this->schema->definitionsForDocumentType(CompanyDocument::TYPE_LISTE_PERSONNEL);
    }
}
