<?php

namespace App\Http\Controllers\Prestataire;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DashboardController;
use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\User;
use App\Services\CompanyBulkEntryEmployeeSpreadsheetService;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyBulkEntrySchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyDocumentExcelController extends Controller
{
    public function show(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntrySchema $schema,
    ): View {
        [$company, $document, $version, $batch, $provider] = $this->accessibleBatch(
            $request,
            $company,
            $document,
            $version,
            $batch,
            $schema,
        );
        $isCurrentVersion = $version->is_current
            && $version->file_path === $document->file_path
            && $document->status === CompanyDocument::STATUS_PENDING;
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $query = $batch->rows()
            ->where('status', '!=', CompanyBulkEntryRow::STATUS_REMOVED);
        $search = trim((string) ($validated['q'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $rowQuery) use ($search, $schema, $document): void {
                foreach (array_keys($schema->definitionsForDocumentType($document->type)) as $field) {
                    $rowQuery->orWhere('data->'.$field, 'like', '%'.$search.'%');
                }
            });
        }

        $rows = $query
            ->with('history.user:id,name')
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();
        $editableRows = $isCurrentVersion
            ? $batch->rows()
                ->whereIn('status', [
                    CompanyBulkEntryRow::STATUS_DRAFT,
                    CompanyBulkEntryRow::STATUS_RETURNED,
                ])
                ->count()
            : 0;
        $rowErrors = $rows->getCollection()->mapWithKeys(
            fn (CompanyBulkEntryRow $row): array => [
                $row->getKey() => $schema->fieldErrors($batch->module, $row->data),
            ],
        );

        return $this->page('prestataire.companies.excel-list', [
            'company' => $company,
            'document' => $document,
            'version' => $version,
            'batch' => $batch,
            'rows' => $rows,
            'definitions' => $schema->definitionsForDocumentType($document->type),
            'activeRowCount' => $batch->rows()
                ->where('status', '!=', CompanyBulkEntryRow::STATUS_REMOVED)
                ->count(),
            'editableRowCount' => $editableRows,
            'canAddRows' => $isCurrentVersion && $batch->status === CompanyBulkEntryBatch::STATUS_DRAFT,
            'canEditRows' => $isCurrentVersion,
            'rowErrors' => $rowErrors,
            'search' => $search,
            'provider' => $provider,
        ]);
    }

    public function saveRows(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        [$company, $document, $version, $batch, $provider] = $this->accessibleBatch(
            $request,
            $company,
            $document,
            $version,
            $batch,
            $schema,
        );
        abort_unless(
            $version->is_current
                && $version->file_path === $document->file_path
                && $document->status === CompanyDocument::STATUS_PENDING,
            409,
            'Seules les lignes de la version courante d’un document en attente peuvent être modifiées ou soumises.',
        );
        $moduleRules = $schema->rules($batch->module);
        $fields = array_keys($moduleRules);
        $rowFields = implode(',', ['id', 'delete', ...$fields]);
        $inputRules = [
            'action' => ['required', Rule::in(['save', 'submit'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'rows' => ['nullable', 'array', 'max:100'],
            'rows.*' => ['array:'.$rowFields],
            'rows.*.id' => ['required', 'integer'],
            'rows.*.delete' => ['nullable', 'boolean'],
            'new_rows' => ['nullable', 'array', 'max:100'],
            'new_rows.*' => ['array:'.implode(',', $fields)],
        ];

        foreach ($moduleRules as $field => $rules) {
            $inputRules['rows.*.'.$field] = $this->draftInputRules($rules);
            $inputRules['new_rows.*.'.$field] = $this->draftInputRules($rules);
        }

        $validated = $request->validate($inputRules);

        DB::transaction(function () use ($validated, $batch, $provider, $rowWorkflow, $fields): void {
            foreach ($validated['rows'] ?? [] as $inputRow) {
                $row = isset($inputRow['id'])
                    ? $batch->rows()->whereKey($inputRow['id'])->firstOrFail()
                    : null;
                $data = array_intersect_key($inputRow, array_flip($fields));

                if (filter_var($inputRow['delete'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    if ($row !== null) {
                        $rowWorkflow->removeDraftRow($row, $provider);
                    }

                    continue;
                }

                if ($row === null && collect($data)->every(fn (mixed $value): bool => blank($value))) {
                    continue;
                }

                $rowWorkflow->saveDraftRow($batch, $provider, $data, $row);
            }

            foreach ($validated['new_rows'] ?? [] as $data) {
                if (collect($data)->every(fn (mixed $value): bool => blank($value))) {
                    continue;
                }

                $rowWorkflow->saveDraftRow($batch, $provider, $data);
            }
        });

        if ($validated['action'] === 'submit') {
            $submittedCount = $rowWorkflow->submitBatchForReview($batch, $provider);

            return to_route('prestataire.companies.documents.excel.show', $this->showRouteParameters(
                $company,
                $document,
                $version,
                $batch,
                (int) ($validated['page'] ?? 1),
                $validated['q'] ?? null,
            ))->with('status', $submittedCount.' ligne(s) ont été soumises au Gestionnaire.');
        }

        return to_route('prestataire.companies.documents.excel.show', $this->showRouteParameters(
            $company,
            $document,
            $version,
            $batch,
            (int) ($validated['page'] ?? 1),
            $validated['q'] ?? null,
        ))->with('status', 'Les modifications ont été enregistrées.');
    }

    public function export(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntrySchema $schema,
        CompanyBulkEntryEmployeeSpreadsheetService $spreadsheetService,
    ): StreamedResponse {
        [, , , $batch] = $this->accessibleBatch(
            $request,
            $company,
            $document,
            $version,
            $batch,
            $schema,
        );
        $spreadsheet = $spreadsheetService->export($batch);

        return $this->downloadSpreadsheet(
            $spreadsheet,
            $spreadsheetService->exportFileName($batch),
        );
    }

    /**
     * @return array<int, string>
     */
    private function draftInputRules(array $rules): array
    {
        $maximum = 5000;

        foreach ($rules as $rule) {
            if (is_string($rule) && str_starts_with($rule, 'max:')) {
                $maximum = min((int) substr($rule, 4), 5000);
                break;
            }
        }

        return ['nullable', 'string', 'max:'.$maximum];
    }

    /**
     * @return array{Company, CompanyDocument, CompanyDocumentVersion, CompanyBulkEntryBatch, User}
     */
    private function accessibleBatch(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntrySchema $schema,
    ): array {
        $provider = $this->currentPrestataire($request);
        $company = $provider->companies()->whereKey($company->getKey())->firstOrFail();
        $document = $company->documents()->whereKey($document->getKey())->firstOrFail();
        $module = $schema->moduleForDocumentType($document->type);
        abort_unless($module !== null, 404);
        $version = $document->versions()->whereKey($version->getKey())->firstOrFail();
        $batch = CompanyBulkEntryBatch::query()
            ->whereKey($batch->getKey())
            ->where('company_id', $company->getKey())
            ->where('module', $module)
            ->where('source_document_id', $document->getKey())
            ->where('source_document_version_id', $version->getKey())
            ->firstOrFail();

        return [$company, $document, $version, $batch, $provider];
    }

    private function currentPrestataire(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->roles()->where('name', 'prestataire')->exists(), 403);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function showRouteParameters(
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        CompanyBulkEntryBatch $batch,
        int $page,
        ?string $search,
    ): array {
        $parameters = [
            'company' => $company,
            'document' => $document,
            'version' => $version,
            'batch' => $batch,
        ];

        if ($page > 1) {
            $parameters['page'] = $page;
        }

        if (filled($search)) {
            $parameters['q'] = $search;
        }

        return $parameters;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function page(string $view, array $data = []): View
    {
        return view($view, $data + [
            'roleLabel' => 'Prestataire',
            'routePrefix' => 'prestataire',
            'navigation' => DashboardController::navigationForRole('prestataire'),
        ]);
    }

    private function downloadSpreadsheet(Spreadsheet $spreadsheet, string $fileName): StreamedResponse
    {
        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
