<?php

namespace App\Http\Controllers\Gestionnaire;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DashboardController;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\User;
use App\Services\CompanyBulkEntryEmployeeSpreadsheetService;
use App\Services\CompanyBulkEntryEmployeeWorkflowService;
use App\Services\CompanyBulkEntryRowApprovalService;
use App\Services\CompanyBulkEntryRowWorkflowService;
use App\Services\CompanyBulkEntrySchema;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyBulkEntryEmployeeController extends Controller
{
    public function show(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryEmployeeWorkflowService $employeeWorkflow,
    ): View {
        $manager = $this->currentManager($request);
        $batch = $this->visibleBatch($manager, $batch);
        $batch->load([
            'company:id,name,prestataire_id,is_active',
            'company.prestataire:id,name',
        ]);
        $rows = $batch->rows()
            ->where('status', '!=', CompanyBulkEntryRow::STATUS_REMOVED)
            ->with(['history.user:id,name', 'employee:id,company_id,status'])
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();
        $batch->setRelation('rows', $rows->getCollection());

        return $this->page('gestionnaire.bulk-entry.employees.show', [
            'batch' => $batch,
            'rows' => $rows,
            'activeRowCount' => $batch->rows()
                ->where('status', '!=', CompanyBulkEntryRow::STATUS_REMOVED)
                ->count(),
            'definitions' => app(CompanyBulkEntrySchema::class)
                ->definitionsForDocumentType(CompanyDocument::TYPE_LISTE_PERSONNEL),
            'rowErrors' => $employeeWorkflow->rowErrors($batch),
            'canEdit' => $manager->hasPermission('employees.edit'),
            'canApprove' => $manager->hasPermission('employees.validate'),
            'canReturn' => $manager->hasPermission('employees.reject'),
            'canDownload' => $manager->hasPermission('employees.download'),
            'hasApprovedRows' => $batch->rows()->where('status', CompanyBulkEntryRow::STATUS_APPROVED)->exists(),
        ], $manager);
    }

    public function addRow(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        $manager = $this->currentManager($request);
        $batch = $this->visibleBatch($manager, $batch);
        $this->assertEmployeeDataPermission($manager);
        $data = $request->validate($this->employeeDataRules());
        $rowWorkflow->addReviewRow($batch, $manager, $data);

        return $this->showRedirect($request, $batch)
            ->with('status', 'La ligne a été ajoutée à la revue.');
    }

    public function updateRow(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryRow $row,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        $manager = $this->currentManager($request);
        $batch = $this->visibleBatch($manager, $batch);
        $this->assertRowBelongsToBatch($batch, $row);
        $this->assertEmployeeDataPermission($manager);
        $prefix = 'rows.'.$row->getKey();
        $rules = [
            'rows' => ['required', 'array'],
            $prefix => ['required', 'array'],
        ];

        foreach ($this->employeeDataRules() as $field => $fieldRules) {
            $rules[$prefix.'.'.$field] = $fieldRules;
        }

        $validated = $request->validate($rules);
        $data = $validated['rows'][$row->getKey()];
        $rowWorkflow->updatePendingRow($row, $manager, $data);

        return $this->showRedirect($request, $batch)
            ->with('status', 'Les modifications de la ligne ont été enregistrées dans son historique.');
    }

    public function removeRow(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryRow $row,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        $manager = $this->currentManager($request);
        $batch = $this->visibleBatch($manager, $batch);
        $this->assertRowBelongsToBatch($batch, $row);
        $this->assertEmployeeDataPermission($manager);
        $rowWorkflow->removeReviewRow($row, $manager);

        return $this->showRedirect($request, $batch)
            ->with('status', 'La ligne a été retirée de la revue et son historique est conservé.');
    }

    public function approveRow(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryRow $row,
        CompanyBulkEntryRowApprovalService $approvalService,
    ): RedirectResponse {
        $manager = $this->currentManager($request);
        $batch = $this->visibleBatch($manager, $batch);
        $this->assertRowBelongsToBatch($batch, $row);
        $approvalService->approve($row, $manager);

        return $this->showRedirect($request, $batch)
            ->with('status', 'La ligne a été approuvée. La fiche employé et ses documents brouillons ont été créés.');
    }

    public function returnRow(
        Request $request,
        CompanyBulkEntryBatch $batch,
        CompanyBulkEntryRow $row,
        CompanyBulkEntryRowWorkflowService $rowWorkflow,
    ): RedirectResponse {
        $manager = $this->currentManager($request);
        $batch = $this->visibleBatch($manager, $batch);
        $this->assertRowBelongsToBatch($batch, $row);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:5000'],
        ]);
        $rowWorkflow->returnRow($row, $manager, $validated['reason']);

        return $this->showRedirect($request, $batch)
            ->with('status', 'La ligne a été retournée au Prestataire avec son motif.');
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
        $manager = $this->currentManager($request);
        $batch = $this->visibleBatch($manager, $batch);
        $spreadsheet = $spreadsheetService->export($batch, $approvedOnly);

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $spreadsheetService->exportFileName($batch, $approvedOnly), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function employeeDataRules(): array
    {
        return [
            'last_name' => ['required', 'string', 'max:100'],
            'first_name' => ['required', 'string', 'max:100'],
            'cin' => ['required', 'string', 'max:50'],
            'position' => ['required', 'string', 'max:255'],
            'locker_number' => ['nullable', 'string', 'max:50'],
        ];
    }

    private function currentManager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->roles()->where('name', 'gestionnaire')->exists(), 403);

        return $user;
    }

    private function visibleBatch(User $manager, CompanyBulkEntryBatch $batch): CompanyBulkEntryBatch
    {
        return CompanyBulkEntryBatch::query()
            ->whereKey($batch->getKey())
            ->where('module', CompanyBulkEntryBatch::MODULE_EMPLOYEES)
            ->where('status', '!=', CompanyBulkEntryBatch::STATUS_DRAFT)
            ->whereHas('company', fn ($query) => $query->whereIn(
                'prestataire_id',
                $manager->accessiblePrestataires()->select('users.id'),
            ))
            ->firstOrFail();
    }

    private function assertEmployeeDataPermission(User $manager): void
    {
        abort_unless($manager->hasPermission('employees.edit'), 403);
    }

    private function showRedirect(Request $request, CompanyBulkEntryBatch $batch): RedirectResponse
    {
        $page = max(1, $request->integer('page', 1));
        $parameters = $page > 1
            ? ['batch' => $batch, 'page' => $page]
            : ['batch' => $batch];

        return to_route('gestionnaire.employees.bulk.show', $parameters);
    }

    private function assertRowBelongsToBatch(CompanyBulkEntryBatch $batch, CompanyBulkEntryRow $row): void
    {
        abort_unless((int) $row->batch_id === (int) $batch->getKey(), 404);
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
