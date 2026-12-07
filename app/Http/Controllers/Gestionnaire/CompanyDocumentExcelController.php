<?php

namespace App\Http\Controllers\Gestionnaire;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DashboardController;
use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\CompanyMachinery;
use App\Models\CompanyTooling;
use App\Models\User;
use App\Services\CompanyBulkEntryRowApprovalService;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyBulkEntrySchema;
use App\Services\CompanyListImportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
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
        $bulkEntries = $this->bulkEntries($company, $document, $module);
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

        $document->setRelation('currentVersion', $document->currentVersionData());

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
            'canAddRows' => $manager->hasPermission($permissions['edit']),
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
        $data = $request->validate($schema->rules($module));
        $batch = $this->activeBatch($company, $document, $module);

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
        $batch = $this->documentBatch($company, $document, $module, $batchId);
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
        $batch = $this->documentBatch($company, $document, $module, $batchId);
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
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        $module = $this->module($document, $schema);
        $this->authorizeModule($manager, $module, 'approve');
        $batch = $this->documentBatch($company, $document, $module, $batchId);
        $row = $batch->rows()->whereKey($rowId)->firstOrFail();
        $approvalService->approve($row, $manager);

        return $this->showRedirect($request, $company, $document)
            ->with('status', 'La ligne a été approuvée indépendamment du document.');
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
        $batch = $this->documentBatch($company, $document, $module, $batchId);
        $row = $batch->rows()->whereKey($rowId)->firstOrFail();
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);
        $rowWorkflow->returnRow($row, $manager, $validated['reason']);

        return $this->showRedirect($request, $company, $document)
            ->with('status', 'La ligne a été retournée avec son motif, sans modifier le statut du document.');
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
    private function bulkEntries(Company $company, CompanyDocument $document, string $module): Collection
    {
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
                'sourceDocumentVersion:id,company_document_id,version,file_name',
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
            ],
        ));
    }

    private function activeBatch(Company $company, CompanyDocument $document, string $module): ?CompanyBulkEntryBatch
    {
        return $company->bulkEntryBatches()
            ->where('module', $module)
            ->where('source_document_id', $document->getKey())
            ->whereIn('status', [
                CompanyBulkEntryBatch::STATUS_PENDING,
                CompanyBulkEntryBatch::STATUS_RETURNED,
            ])
            ->orderByDesc('id')
            ->first();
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

        return to_route($route, [$company, $document]);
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
