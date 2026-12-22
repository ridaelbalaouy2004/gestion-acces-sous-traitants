<?php

namespace App\Http\Controllers\Gestionnaire;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DashboardController;
use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\CompanyEmployee;
use App\Models\CompanyMachinery;
use App\Models\CompanyTooling;
use App\Models\User;
use App\Services\CompanyBulkEntryRowApprovalService;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyBulkEntrySchema;
use App\Services\CompanyDocumentApprovalService;
use App\Services\CompanyListImportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CompanyDocumentExcelController extends Controller
{
    public function show(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyBulkEntrySchema $schema,
        CompanyListImportService $importService,
    ): View {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'view');
        abort_unless($importService->supportsDocument($document), 404);

        $definitions = $schema->definitionsForDocumentType($document->type);
        $legacyEntries = $this->legacyEntries(
            $importService->importedRecordsForManagement($company, $document),
            $document,
            $definitions,
        );
        $currentVersion = $document->currentVersionData();
        $bulkEntries = $this->bulkEntries($company, $document, $module, $currentVersion);
        $entries = $legacyEntries
            ->concat($bulkEntries)
            ->sortBy(fn (array $entry): int => (int) $entry['line_number'])
            ->values();
        $page = max(1, $request->integer('page', 1));
        $rows = new Paginator(
            $entries->forPage($page, 25)->values(),
            $entries->count(),
            25,
            $page,
            ['path' => Paginator::resolveCurrentPath(), 'query' => $request->query()],
        );
        $rows->withQueryString();
        $permissions = $this->permissionsForModule($module);

        $document->setRelation('currentVersion', $currentVersion);

        return $this->page('gestionnaire.companies.excel-list', [
            'company' => $company,
            'document' => $document,
            'module' => $module,
            'definitions' => $definitions,
            'rows' => $rows,
            'activeRowCount' => $entries->count(),
            'canEdit' => $manager->hasPermission($permissions['edit']),
            'canApprove' => $manager->hasPermission($permissions['approve']),
            'canReturn' => $manager->hasPermission($permissions['reject']),
            'canDownload' => $manager->hasPermission('entreprises.download'),
            'canAddRows' => $manager->hasPermission($permissions['edit'])
                && $company->is_active
                && $document->status === CompanyDocument::STATUS_PENDING,
            'canSelectRows' => ($manager->hasPermission($permissions['approve'])
                    || $manager->hasPermission($permissions['reject']))
                && $company->is_active
                && $document->status === CompanyDocument::STATUS_PENDING,
        ], $manager);
    }

    public function addRow(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'edit');
        $this->assertDocumentWritable($company, $document);
        $data = $request->validate($schema->rules($module));
        $batch = $this->activeBatch($company, $document, $module, $document->currentVersionData());

        if ($batch !== null) {
            $rowWorkflow->addReviewRow($batch, $manager, $data);
        } else {
            $batch = $rowWorkflow->createBatch(
                $company,
                $manager,
                $module,
                CompanyBulkEntryBatch::SOURCE_MANUAL,
                sourceDocument: $document,
            );
            $row = $rowWorkflow->saveDraftRow($batch, $manager, $data);
            $rowWorkflow->submitRow($row, $manager);
        }

        return $this->showRedirect($request, $company, $document)
            ->with('status', 'La ligne a été ajoutée à la revue sans valider le document ni la ligne.');
    }

    public function updateBulkRow(
        Request $request,
        Company $company,
        CompanyDocument $document,
        int $batchId,
        int $rowId,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'edit');
        $this->assertDocumentWritable($company, $document);
        $batch = $this->documentBatch($company, $document, $module, $batchId);
        $this->assertCurrentBatch($batch, $document);
        $row = $batch->rows()->whereKey($rowId)->firstOrFail();
        $rules = ['data' => ['required', 'array']];

        foreach ($schema->rules($module) as $field => $fieldRules) {
            $rules['data.'.$field] = $fieldRules;
        }

        $data = $request->validate($rules)['data'];
        $rowWorkflow->updatePendingRow($row, $manager, $data);

        return $this->showRedirect($request, $company, $document)
            ->with('status', 'La ligne a été modifiée; son statut et son historique de validation sont conservés.');
    }

    public function removeBulkRow(
        Request $request,
        Company $company,
        CompanyDocument $document,
        int $batchId,
        int $rowId,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'edit');
        $this->assertDocumentWritable($company, $document);
        $batch = $this->documentBatch($company, $document, $module, $batchId);
        $this->assertCurrentBatch($batch, $document);
        $row = $batch->rows()->whereKey($rowId)->firstOrFail();
        $rowWorkflow->removeReviewRow($row, $manager);

        return $this->showRedirect($request, $company, $document)
            ->with('status', 'La ligne a été retirée avec conservation de son historique.');
    }

    public function approveBulkRow(
        Request $request,
        Company $company,
        CompanyDocument $document,
        int $batchId,
        int $rowId,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryRowApprovalService $approvalService,
        CompanyDocumentApprovalService $documentApprovalService,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'approve');
        $this->assertDocumentWritable($company, $document);
        $batch = $this->documentBatch($company, $document, $module, $batchId);
        $this->assertCurrentBatch($batch, $document);
        $row = $batch->rows()->whereKey($rowId)->firstOrFail();

        return $this->processSelectedRows(
            $request,
            $company,
            $document,
            $schema,
            $manager,
            [$row->getKey()],
            'approve',
            fn (CompanyBulkEntryRow $selectedRow, User $reviewer) => $approvalService->approve($selectedRow, $reviewer),
            $documentApprovalService,
        );
    }

    public function returnBulkRow(
        Request $request,
        Company $company,
        CompanyDocument $document,
        int $batchId,
        int $rowId,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'reject');
        $this->assertDocumentWritable($company, $document);
        $batch = $this->documentBatch($company, $document, $module, $batchId);
        $this->assertCurrentBatch($batch, $document);
        $row = $batch->rows()->whereKey($rowId)->firstOrFail();
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);
        $rowWorkflow->returnRow($row, $manager, $validated['reason']);

        return $this->showRedirect($request, $company, $document)
            ->with('status', 'La ligne a été retournée avec son motif, sans modifier le statut du document.');
    }

    public function approveSelectedRows(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryRowApprovalService $approvalService,
        CompanyDocumentApprovalService $documentApprovalService,
    ): RedirectResponse {
        $validated = $request->validate([
            'row_ids' => ['required', 'array', 'min:1', 'max:100'],
            'row_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $manager = $this->currentManager($request);

        return $this->processSelectedRows(
            $request,
            $company,
            $document,
            $schema,
            $manager,
            $validated['row_ids'],
            'approve',
            fn (CompanyBulkEntryRow $row, User $reviewer) => $approvalService->approve($row, $reviewer),
            $documentApprovalService,
        );
    }

    public function returnSelectedRows(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
        CompanyDocumentApprovalService $documentApprovalService,
    ): RedirectResponse {
        $validated = $request->validate([
            'row_ids' => ['required', 'array', 'min:1', 'max:100'],
            'row_ids.*' => ['required', 'integer', 'distinct'],
            'reason' => ['required', 'string', 'max:5000'],
        ]);
        $manager = $this->currentManager($request);

        return $this->processSelectedRows(
            $request,
            $company,
            $document,
            $schema,
            $manager,
            $validated['row_ids'],
            'reject',
            fn (CompanyBulkEntryRow $row, User $reviewer) => $rowWorkflow->returnRow(
                $row,
                $reviewer,
                $validated['reason'],
            ),
            $documentApprovalService,
        );
    }

    public function updateLegacyRow(
        Request $request,
        Company $company,
        CompanyDocument $document,
        int $recordId,
        CompanyBulkEntrySchema $schema,
        CompanyListImportService $importService,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'edit');
        $data = $request->validate(['data' => ['required', 'array']])['data'];
        $importService->updateImportedRecord($company, $document, $recordId, $manager, $data);

        return $this->showRedirect($request, $company, $document)
            ->with('status', 'Les informations ont été modifiées et leur historique est conservé.');
    }

    public function removeLegacyRow(
        Request $request,
        Company $company,
        CompanyDocument $document,
        int $recordId,
        CompanyBulkEntrySchema $schema,
        CompanyListImportService $importService,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'edit');
        $importService->removeImportedRecord($company, $document, $recordId, $manager);

        return $this->showRedirect($request, $company, $document)
            ->with('status', 'La ligne a été retirée de cette liste Excel; la fiche métier et son historique sont conservés.');
    }

    /**
     * @param  Collection<int, CompanyEmployee|CompanyMachinery|CompanyTooling>  $records
     * @param  array<string, array{label: string, required: bool, aliases: array<int, string>}>  $definitions
     * @return Collection<int, array<string, mixed>>
     */
    private function legacyEntries(Collection $records, CompanyDocument $document, array $definitions): Collection
    {
        return $records->map(function ($record) use ($document, $definitions): array {
            $importHistory = $record->history->first(
                fn ($history): bool => (int) ($history->metadata['source_document_id'] ?? 0) === (int) $document->getKey()
                    && isset($history->metadata['excel_row']),
            );
            $data = [];

            foreach (array_keys($definitions) as $field) {
                $value = $record->getAttribute($field);
                $data[$field] = $value instanceof \DateTimeInterface
                    ? $value->format('Y-m-d')
                    : ($value === null ? '' : (string) $value);
            }

            return [
                'source' => 'legacy',
                'id' => (int) $record->getKey(),
                'batch_id' => null,
                'line_number' => (int) ($importHistory?->metadata['excel_row'] ?? $record->getKey()),
                'source_file_name' => null,
                'source_version' => null,
                'source_version_id' => null,
                'data' => $data,
                'status' => $record->status,
                'return_reason' => $record->rejection_reason,
                'history' => $record->history,
            ];
        });
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function bulkEntries(
        Company $company,
        CompanyDocument $document,
        string $module,
        ?CompanyDocumentVersion $currentVersion,
    ): Collection {
        $batches = CompanyBulkEntryBatch::query()
            ->where('company_id', $company->getKey())
            ->where('module', $module)
            ->where('status', '!=', CompanyBulkEntryBatch::STATUS_DRAFT)
            ->where(function (Builder $query) use ($document): void {
                $query->where('source_document_id', $document->getKey())
                    ->orWhereHas('sourceDocumentVersion', fn (Builder $versionQuery) => $versionQuery
                        ->where('company_document_id', $document->getKey()));
            })
            ->with([
                'sourceDocumentVersion:id,company_document_id,version,file_name,uploaded_at,created_at',
                'rows' => fn ($query) => $query
                    ->where('status', '!=', CompanyBulkEntryRow::STATUS_REMOVED)
                    ->with('history.user:id,name')
                    ->orderBy('id'),
            ])
            ->orderBy('id')
            ->get();

        return $batches->flatMap(fn (CompanyBulkEntryBatch $batch) => $batch->rows->map(
            fn (CompanyBulkEntryRow $row): array => [
                'source' => 'bulk',
                'id' => (int) $row->getKey(),
                'batch_id' => (int) $batch->getKey(),
                'line_number' => $row->source_row_number ?: $row->getKey(),
                'source_file_name' => $batch->source_file_name,
                'source_version' => $batch->sourceDocumentVersion?->version,
                'source_version_id' => $batch->sourceDocumentVersion?->getKey(),
                'data' => $row->data,
                'status' => $row->status,
                'return_reason' => $row->return_reason,
                'history' => $row->history,
                'current_batch' => $this->isCurrentBatch($batch, $document, $currentVersion),
                'selectable' => $this->isCurrentBatch($batch, $document, $currentVersion)
                    && $company->is_active
                    && $document->status === CompanyDocument::STATUS_PENDING
                    && $row->status === CompanyBulkEntryRow::STATUS_PENDING,
            ],
        ));
    }

    private function activeBatch(
        Company $company,
        CompanyDocument $document,
        string $module,
        ?CompanyDocumentVersion $currentVersion,
    ): ?CompanyBulkEntryBatch {
        $batch = $company->bulkEntryBatches()
            ->where('module', $module)
            ->where('source_document_id', $document->getKey())
            ->whereIn('status', [
                CompanyBulkEntryBatch::STATUS_PENDING,
                CompanyBulkEntryBatch::STATUS_RETURNED,
            ])
            ->orderByDesc('id')
            ->first();

        return $batch !== null && $this->isCurrentBatch($batch, $document, $currentVersion)
            ? $batch
            : null;
    }

    private function documentBatch(
        Company $company,
        CompanyDocument $document,
        string $module,
        int $batchId,
    ): CompanyBulkEntryBatch {
        return $company->bulkEntryBatches()
            ->whereKey($batchId)
            ->where('module', $module)
            ->where('source_document_id', $document->getKey())
            ->where('status', '!=', CompanyBulkEntryBatch::STATUS_DRAFT)
            ->firstOrFail();
    }

    private function assertDocumentWritable(Company $company, CompanyDocument $document): void
    {
        abort_unless($company->is_active, 409, 'Les opérations sont suspendues pour cette entreprise désactivée.');
        abort_unless(
            $document->status === CompanyDocument::STATUS_PENDING,
            409,
            'Seul un document en attente peut être modifié ou traité.',
        );
    }

    private function assertCurrentBatch(CompanyBulkEntryBatch $batch, CompanyDocument $document): void
    {
        abort_unless(
            $this->isCurrentBatch($batch, $document, $document->currentVersionData()),
            409,
            'Cette liste appartient à une ancienne version du document et ne peut plus être modifiée.',
        );
    }

    private function isCurrentBatch(
        CompanyBulkEntryBatch $batch,
        CompanyDocument $document,
        ?CompanyDocumentVersion $currentVersion,
    ): bool {
        if ($batch->source_document_version_id !== null) {
            return $currentVersion !== null
                && (int) $batch->source_document_version_id === (int) $currentVersion->getKey();
        }

        if ((int) $batch->source_document_id !== (int) $document->getKey()) {
            return false;
        }

        if ($currentVersion === null) {
            return in_array($batch->source, [
                CompanyBulkEntryBatch::SOURCE_MANUAL,
                CompanyBulkEntryBatch::SOURCE_EXCEL,
            ], true);
        }

        if ($batch->source !== CompanyBulkEntryBatch::SOURCE_MANUAL) {
            return false;
        }

        $currentVersionUploadedAt = $currentVersion->uploaded_at ?? $currentVersion->created_at;

        return $batch->created_at !== null
            && $currentVersionUploadedAt !== null
            && $batch->created_at->greaterThanOrEqualTo($currentVersionUploadedAt);
    }

    /**
     * @param  array<int, int|string>  $rowIds
     */
    private function processSelectedRows(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyBulkEntrySchema $schema,
        User $manager,
        array $rowIds,
        string $ability,
        callable $process,
        CompanyDocumentApprovalService $documentApprovalService,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, $ability);

        $result = DB::transaction(function () use (
            $company,
            $document,
            $module,
            $manager,
            $ability,
            $rowIds,
            $process,
            $documentApprovalService,
        ): array {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertDocumentWritable($lockedCompany, $lockedDocument);
            $currentVersion = $lockedDocument->currentVersionData();
            $rows = CompanyBulkEntryRow::query()
                ->whereIn('id', $rowIds)
                ->whereHas('batch', function (Builder $query) use ($lockedCompany, $lockedDocument, $module): void {
                    $query->where('company_id', $lockedCompany->getKey())
                        ->where('module', $module)
                        ->where(function (Builder $batchQuery) use ($lockedDocument): void {
                            $batchQuery->where('source_document_id', $lockedDocument->getKey())
                                ->orWhereHas('sourceDocumentVersion', fn (Builder $versionQuery) => $versionQuery
                                    ->where('company_document_id', $lockedDocument->getKey()));
                        });
                })
                ->with('batch.sourceDocumentVersion:id,company_document_id,version,file_name,uploaded_at,created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            abort_unless(
                $rows->count() === count($rowIds),
                422,
                'Une ou plusieurs lignes sélectionnées ne sont pas associées à ce document.',
            );

            $eligiblePendingRows = $rows
                ->filter(fn (CompanyBulkEntryRow $row): bool => $row->status === CompanyBulkEntryRow::STATUS_PENDING
                    && $this->isCurrentBatch($row->batch, $lockedDocument, $currentVersion))
                ->values();
            $ignored = count($rowIds) - $eligiblePendingRows->count();
            $processed = 0;
            $errors = [];

            foreach ($eligiblePendingRows as $row) {
                try {
                    $process($row, $manager);
                    $processed++;
                } catch (ValidationException $exception) {
                    $errors[] = collect($exception->errors())->flatten()->first()
                        ?? 'La ligne ne peut pas être traitée dans son état actuel.';
                    $ignored++;
                }
            }
            $documentValidated = $ability === 'approve'
                && $processed > 0
                && $documentApprovalService->approveWhenCurrentExcelRowsAreComplete(
                    $lockedCompany,
                    $lockedDocument,
                    $manager,
                );

            return [
                'processed' => $processed,
                'ignored' => $ignored,
                'errors' => $errors,
                'document_validated' => $documentValidated,
            ];
        });

        $actionLabel = $ability === 'approve' ? 'approuvée(s)' : 'retournée(s)';
        $status = $result['processed'].' ligne(s) '.$actionLabel.'. '.$result['ignored'].' ligne(s) ignorée(s).';

        if ($result['document_validated']) {
            $status .= ' Le document Excel a également été validé.';
        }

        if ($result['errors'] !== []) {
            $status .= ' '.implode(' ', array_unique($result['errors']));
        }

        return $this->showRedirect($request, $company, $document)->with('status', $status);
    }

    /**
     * @return array{Company, CompanyDocument}
     */
    private function accessibleDocument(Request $request, Company $company, CompanyDocument $document): array
    {
        $manager = $this->currentManager($request);
        $company = Company::query()
            ->visibleToManager()
            ->whereKey($company->getKey())
            ->whereIn('prestataire_id', $manager->accessiblePrestataires()->select('users.id'))
            ->firstOrFail();
        $document = $company->documents()
            ->visibleToManager()
            ->whereKey($document->getKey())
            ->firstOrFail();

        return [$company, $document];
    }

    private function currentManager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->roles()->where('name', 'gestionnaire')->exists(), 403);

        return $user;
    }

    private function module(CompanyDocument $document, CompanyBulkEntrySchema $schema): string
    {
        $module = $schema->moduleForDocumentType($document->type);
        abort_unless($module !== null, 404);

        return $module;
    }

    private function authorizeModule(User $manager, string $module, string $ability): void
    {
        $permission = $this->permissionsForModule($module)[$ability] ?? null;
        abort_unless($permission !== null && $manager->hasPermission($permission), 403);
    }

    /**
     * @return array{view: string, edit: string, approve: string, reject: string}
     */
    private function permissionsForModule(string $module): array
    {
        return match ($module) {
            CompanyBulkEntryBatch::MODULE_EMPLOYEES => [
                'view' => 'employees.view',
                'edit' => 'employees.edit',
                'approve' => 'employees.validate',
                'reject' => 'employees.reject',
            ],
            CompanyBulkEntryBatch::MODULE_MACHINERY => [
                'view' => 'machinery.view',
                'edit' => 'machinery.update',
                'approve' => 'machinery.approve',
                'reject' => 'machinery.reject',
            ],
            CompanyBulkEntryBatch::MODULE_TOOLING => [
                'view' => 'toolings.view',
                'edit' => 'toolings.update',
                'approve' => 'toolings.approve',
                'reject' => 'toolings.reject',
            ],
            default => [],
        };
    }

    private function showRedirect(Request $request, Company $company, CompanyDocument $document): RedirectResponse
    {
        $route = $request->routeIs('gestionnaire.companies.documents.excel.review.*')
            ? 'gestionnaire.companies.documents.excel.review.show'
            : 'gestionnaire.companies.documents.excel.show';
        $page = $request->integer('page', 1);
        $parameters = [$company, $document];

        if ($page > 1) {
            $parameters['page'] = $page;
        }

        return to_route($route, $parameters);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function page(string $view, array $data, User $manager): View
    {
        return view($view, $data + [
            'roleLabel' => 'Gestionnaire',
            'routePrefix' => 'gestionnaire',
            'navigation' => DashboardController::navigationForUser($manager),
        ]);
    }
}
