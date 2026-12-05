<?php

namespace App\Http\Controllers\Prestataire;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DashboardController;
use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\User;
use App\Services\CompanyBulkEntryEmployeeSpreadsheetService;
use App\Services\CompanyBulkEntryEmployeeWorkflowService;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyBulkEntrySchema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyBulkEntryEmployeeController extends Controller
{
    public function create(Request $request): View
    {
        $prestataire = $this->currentPrestataire($request);
        $context = $this->validateDocumentContext($request, $prestataire);
        $company = $prestataire->companies()->findOrFail($context['company_id']);

        return $this->page('prestataire.bulk-entry.employees.create', [
            'company' => $company,
            'sourceDocumentType' => $context['document_type'],
            'sourceDocumentLabel' => CompanyDocument::labelForType($context['document_type']),
            'definitions' => app(CompanyBulkEntrySchema::class)
                ->definitionsForDocumentType(CompanyDocument::TYPE_LISTE_PERSONNEL),
        ]);
    }

    public function store(Request $request, CompanyBulkEntryRowWorkflowService $rowWorkflow): RedirectResponse
    {
        $prestataire = $this->currentPrestataire($request);
        $validated = $this->validateDocumentContext($request, $prestataire);
        $company = $prestataire->companies()->findOrFail($validated['company_id']);
        $batch = DB::transaction(function () use ($company, $prestataire, $validated, $rowWorkflow): CompanyBulkEntryBatch {
            $sourceDocument = $this->existingSourceDocument($company, $validated['document_type']);

            return $rowWorkflow->createBatch(
                $company,
                $prestataire,
                CompanyBulkEntryBatch::MODULE_EMPLOYEES,
                CompanyBulkEntryBatch::SOURCE_MANUAL,
                sourceDocument: $sourceDocument,
            );
        });

        return to_route('prestataire.employees.bulk.show', $batch)
            ->with('status', 'Le brouillon de la liste Mon équipe a été créé.');
    }

    public function import(
        Request $request,
        CompanyBulkEntryEmployeeWorkflowService $employeeWorkflow,
    ): RedirectResponse {
        $prestataire = $this->currentPrestataire($request);
        $validated = $this->validateDocumentContext($request, $prestataire) + $request->validate([
            'file' => ['required', 'file', 'mimes:xls,xlsx', 'extensions:xls,xlsx', 'max:10240'],
        ]);
        $company = $prestataire->companies()->findOrFail($validated['company_id']);
        $file = $validated['file'];
        $sourceDocument = $this->existingSourceDocument($company, $validated['document_type']);
        $batch = $employeeWorkflow->importExcel(
            $company,
            $prestataire,
            $file,
            sourceDocument: $sourceDocument,
        );

        return to_route('prestataire.employees.bulk.show', $batch)
            ->with(
                'status',
                'Le fichier a été importé dans le brouillon de la liste. Il sera ajouté au document de l’entreprise lors de la soumission au Gestionnaire.',
            );
    }

    public function show(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryEmployeeWorkflowService $employeeWorkflow,
    ): View {
        $batch = $this->ownedBatch($request, $batch);
        $batch->load('company:id,name');
        $rows = $batch->rows()
            ->where('status', '!=', CompanyBulkEntryRow::STATUS_REMOVED)
            ->with('history.user:id,name')
            ->orderBy('id')
            ->paginate(80)
            ->withQueryString();
        $batch->setRelation('rows', $rows->getCollection());

        return $this->page('prestataire.bulk-entry.employees.show', [
            'batch' => $batch,
            'rows' => $rows,
            'activeRowCount' => $batch->rows()->where('status', '!=', CompanyBulkEntryRow::STATUS_REMOVED)->count(),
            'editableRowCount' => $batch->rows()
                ->whereIn('status', [CompanyBulkEntryRow::STATUS_DRAFT, CompanyBulkEntryRow::STATUS_RETURNED])
                ->count(),
            'hasApprovedRows' => $batch->rows()->where('status', CompanyBulkEntryRow::STATUS_APPROVED)->exists(),
            'definitions' => app(CompanyBulkEntrySchema::class)
                ->definitionsForDocumentType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'rowErrors' => $employeeWorkflow->rowErrors($batch),
        ]);
    }

    public function saveRows(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
        CompanyBulkEntryEmployeeWorkflowService $employeeWorkflow,
    ): RedirectResponse {
        $prestataire = $this->currentPrestataire($request);
        $batch = $this->ownedBatch($request, $batch);
        $validated = $request->validate([
            'action' => ['required', Rule::in(['save', 'submit'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'rows' => ['nullable', 'array', 'max:100'],
            'rows.*' => ['array:id,delete,last_name,first_name,cin,position,locker_number'],
            'rows.*.id' => ['nullable', 'integer'],
            'rows.*.delete' => ['nullable', 'boolean'],
            'rows.*.last_name' => ['nullable', 'string', 'max:100'],
            'rows.*.first_name' => ['nullable', 'string', 'max:100'],
            'rows.*.cin' => ['nullable', 'string', 'max:50'],
            'rows.*.position' => ['nullable', 'string', 'max:255'],
            'rows.*.locker_number' => ['nullable', 'string', 'max:50'],
        ]);

        DB::transaction(function () use ($validated, $batch, $prestataire, $rowWorkflow): void {
            foreach ($validated['rows'] ?? [] as $inputRow) {
                $row = isset($inputRow['id'])
                    ? $batch->rows()->whereKey($inputRow['id'])->firstOrFail()
                    : null;

                if (filter_var($inputRow['delete'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    if ($row !== null) {
                        $rowWorkflow->removeDraftRow($row, $prestataire);
                    }

                    continue;
                }

                $data = array_intersect_key($inputRow, array_flip([
                    'last_name',
                    'first_name',
                    'cin',
                    'position',
                    'locker_number',
                ]));

                if ($row === null && collect($data)->every(fn (mixed $value): bool => blank($value))) {
                    continue;
                }

                $rowWorkflow->saveDraftRow($batch, $prestataire, $data, $row);
            }
        });

        if ($validated['action'] === 'submit') {
            $submittedCount = $employeeWorkflow->submitBatch($batch, $prestataire);

            return to_route('prestataire.employees.bulk.show', $this->showRouteParameters(
                $batch,
                (int) ($validated['page'] ?? 1),
            ))
                ->with('status', $submittedCount.' ligne(s) ont été soumises au Gestionnaire. Aucune fiche employé ne sera créée avant approbation.');
        }

        return to_route('prestataire.employees.bulk.show', $this->showRouteParameters(
            $batch,
            (int) ($validated['page'] ?? 1),
        ))
            ->with('status', 'Le brouillon a été enregistré.');
    }

    public function template(
        Request $request,
        CompanyBulkEntryEmployeeSpreadsheetService $spreadsheetService,
    ): StreamedResponse {
        $prestataire = $this->currentPrestataire($request);
        $this->validateDocumentContext($request, $prestataire);
        $spreadsheet = $spreadsheetService->template();

        return $this->downloadSpreadsheet(
            $spreadsheet,
            $spreadsheetService->templateFileName(),
        );
    }

    public function export(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryEmployeeSpreadsheetService $spreadsheetService,
    ): StreamedResponse {
        return $this->streamExport($request, $batch, $spreadsheetService, false);
    }

    public function exportApproved(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryEmployeeSpreadsheetService $spreadsheetService,
    ): StreamedResponse {
        return $this->streamExport($request, $batch, $spreadsheetService, true);
    }

    private function streamExport(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryEmployeeSpreadsheetService $spreadsheetService,
        bool $approvedOnly,
    ): StreamedResponse {
        $batch = $this->ownedBatch($request, $batch);
        $spreadsheet = $spreadsheetService->export($batch, $approvedOnly);

        return $this->downloadSpreadsheet(
            $spreadsheet,
            $spreadsheetService->exportFileName($batch, $approvedOnly),
        );
    }

    private function currentPrestataire(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->roles()->where('name', 'prestataire')->exists(), 403);

        return $user;
    }

    /**
     * @return array{company_id: int|string, document_type: string}
     */
    private function validateDocumentContext(Request $request, User $prestataire): array
    {
        return $request->validate([
            'company_id' => [
                'required',
                'integer',
                Rule::exists('companies', 'id')->where('prestataire_id', $prestataire->getKey()),
            ],
            'document_type' => ['required', Rule::in([CompanyDocument::TYPE_LISTE_PERSONNEL])],
        ]);
    }

    private function existingSourceDocument(
        Company $company,
        string $documentType,
    ): ?CompanyDocument {
        abort_unless($documentType === CompanyDocument::TYPE_LISTE_PERSONNEL, 404);

        return $company->documents()->where('type', $documentType)->first();
    }

    private function ownedBatch(Request $request, CompanyBulkEntryBatch $batch): CompanyBulkEntryBatch
    {
        $prestataire = $this->currentPrestataire($request);

        return CompanyBulkEntryBatch::query()
            ->whereKey($batch->getKey())
            ->where('module', CompanyBulkEntryBatch::MODULE_EMPLOYEES)
            ->whereHas('company', fn ($query) => $query->where('prestataire_id', $prestataire->getKey()))
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function showRouteParameters(CompanyBulkEntryBatch $batch, int $page): array
    {
        return $page > 1
            ? ['batch' => $batch, 'page' => $page]
            : ['batch' => $batch];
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
