<?php

namespace App\Http\Controllers\Gestionnaire;

use App\DocumentWorkflowStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\DashboardController;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\User;
use App\Services\CompanyBulkEntryRowApprovalService;
use App\Services\CompanyListImportService;
use App\Services\DocumentApprovalAuthorization;
use App\Services\DocumentExpirationAlertService;
use App\Services\DocumentRejectionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyController extends Controller
{
    public function index(Request $request, DocumentExpirationAlertService $expirationAlertService): View
    {
        $manager = $this->currentManager($request);
        $accessiblePrestataireIds = $manager->accessiblePrestataires()->pluck('users.id')->all();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in([Company::STATUS_PENDING, Company::STATUS_VALIDATED, Company::STATUS_REJECTED])],
            'prestataire_id' => ['nullable', 'integer', Rule::exists('users', 'id')->whereIn('id', $accessiblePrestataireIds)],
            'contract_start_date' => ['nullable', 'date'],
            'contract_end_date' => [
                'nullable',
                'date',
                Rule::when($request->filled('contract_start_date'), ['after_or_equal:contract_start_date']),
            ],
        ], [
            'search.max' => 'La recherche ne peut pas dépasser 100 caractères.',
            'status.in' => 'Le statut sélectionné est invalide.',
            'prestataire_id.exists' => 'Le prestataire sélectionné est invalide.',
            'contract_start_date.date' => 'La date de début du filtre doit être une date valide.',
            'contract_end_date.date' => 'La date de fin du filtre doit être une date valide.',
            'contract_end_date.after_or_equal' => 'La date de fin du filtre doit être postérieure ou égale à la date de début.',
        ]);

        $companies = Company::query()
            ->visibleToManager()
            ->whereHas('prestataire', fn (Builder $query) => $query->whereIn('users.id', $manager->accessiblePrestataires()->select('users.id')))
            ->with('prestataire:id,name')
            ->with('documents.currentVersion')
            ->withCount([
                'documents as required_documents_uploaded_count' => fn (Builder $query) => $query
                    ->whereIn('type', CompanyDocument::requiredTypes())
                    ->whereNotNull('file_path')
                    ->where('file_path', '!=', ''),
            ])
            ->when(isset($filters['search']) && $filters['search'] !== '', function (Builder $query) use ($filters): void {
                $term = '%'.$filters['search'].'%';
                $query->where(function (Builder $searchQuery) use ($term): void {
                    $searchQuery->where('name', 'like', $term)
                        ->orWhereHas('prestataire', fn (Builder $prestataireQuery) => $prestataireQuery->where('name', 'like', $term));
                });
            })
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(isset($filters['prestataire_id']), fn (Builder $query) => $query->where('prestataire_id', $filters['prestataire_id']))
            ->when(isset($filters['contract_start_date']), function (Builder $query) use ($filters): void {
                $query->where(function (Builder $overlapQuery) use ($filters): void {
                    $overlapQuery->whereNull('contract_end_date')
                        ->orWhereDate('contract_end_date', '>=', $filters['contract_start_date']);
                });
            })
            ->when(isset($filters['contract_end_date']), function (Builder $query) use ($filters): void {
                $query->where(function (Builder $overlapQuery) use ($filters): void {
                    $overlapQuery->whereNull('contract_start_date')
                        ->orWhereDate('contract_start_date', '<=', $filters['contract_end_date']);
                });
            })
            ->orderByDesc('updated_at')
            ->paginate(15)
            ->withQueryString();

        $expirationAlerts = $expirationAlertService->forEntities($companies);

        return view('gestionnaire.companies.index', $this->managerViewData([
            'companies' => $companies,
            'expirationAlerts' => $expirationAlerts,
            'filters' => $filters,
            'prestataires' => $manager->accessiblePrestataires()->orderBy('name')->get(['id', 'name']),
            'requiredDocumentsTotal' => count(CompanyDocument::requiredTypes()),
        ]));
    }

    public function show(
        Request $request,
        Company $company,
        DocumentExpirationAlertService $expirationAlertService,
    ): View {
        $company = $this->accessibleSubmittedCompany($request, $company);
        $company->load([
            'documents' => fn (Relation $query) => $query->visibleToManager(),
            'documents.versions.uploadedBy:id,name',
            'documents.reviewHistory.user:id,name',
            'documents.validatedBy:id,name',
            'reviewHistory' => fn (Relation $query) => $query->where(function (Builder $historyQuery): void {
                $historyQuery->whereNull('company_document_id')
                    ->orWhereHas('document', fn (Builder $documentQuery) => $documentQuery->visibleToManager());
            }),
            'reviewHistory.document' => fn (Relation $query) => $query->visibleToManager()->select(['id', 'label']),
            'reviewHistory.user:id,name',
            'validatedBy:id,name',
            'prestataire:id,name',
        ]);

        return view('gestionnaire.companies.show', $this->managerViewData([
            'company' => $company,
            'documentsForDisplay' => $company->documents,
            'expirationAlertsByDocument' => $expirationAlertService->forDocumentsById($company->documents),
            'approvalBlockers' => $company->approvalBlockers(),
        ]));
    }

    public function updateActivation(Request $request, Company $company): RedirectResponse
    {
        $manager = $this->currentManager($request);
        abort_unless(
            $manager->hasPermission('entreprises.view')
                && $manager->hasPermission('entreprises.toggle_status'),
            403,
        );

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);
        $isActive = (bool) $validated['is_active'];

        $company = DB::transaction(function () use ($manager, $company, $isActive): Company {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->whereHas('prestataire', fn (Builder $query) => $query
                    ->whereIn('users.id', $manager->accessiblePrestataires()->select('users.id')))
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedCompany->is_active === $isActive) {
                return $lockedCompany;
            }

            $lockedCompany->is_active = $isActive;
            $lockedCompany->save();
            $lockedCompany->reviewHistory()->create([
                'user_id' => $manager->getKey(),
                'action' => $isActive ? 'company_activated' : 'company_deactivated',
                'from_status' => $lockedCompany->status,
                'to_status' => $lockedCompany->status,
                'reason' => $isActive
                    ? 'Entreprise réactivée. Les statuts des ressources liées sont conservés.'
                    : 'Entreprise désactivée. Les ressources liées sont suspendues sans modifier leurs statuts.',
                'metadata' => ['is_active' => $isActive],
            ]);

            return $lockedCompany;
        });

        $statusMessage = $isActive
            ? 'L’entreprise a été réactivée. Les statuts des ressources liées n’ont pas été modifiés.'
            : 'L’entreprise a été désactivée. Les opérations métier sur ses ressources sont suspendues.';

        return to_route('gestionnaire.companies.index')
            ->with('status', $statusMessage);
    }

    public function update(Request $request, Company $company): RedirectResponse
    {
        $company = $this->accessibleSubmittedCompany($request, $company);
        $manager = $this->currentManager($request);
        abort_unless($manager->hasPermission('entreprises.edit'), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'activity' => ['nullable', 'string', 'max:255'],
            'assignment' => ['nullable', 'string', 'max:255'],
            'contract_start_date' => ['nullable', 'date'],
            'contract_end_date' => [
                'nullable',
                'date',
                Rule::when($request->filled('contract_start_date'), ['after_or_equal:contract_start_date']),
            ],
            'additional_info' => ['nullable', 'string', 'max:2000'],
        ], [
            'name.required' => 'Le nom de l’entreprise est obligatoire.',
            'name.max' => 'Le nom ne peut pas dépasser 255 caractères.',
            'contract_start_date.date' => 'La date de début du contrat doit être une date valide.',
            'contract_end_date.date' => 'La date de fin du contrat doit être une date valide.',
            'contract_end_date.after_or_equal' => 'La date de fin du contrat doit être supérieure ou égale à la date de début.',
        ]);

        DB::transaction(function () use ($company, $manager, $validated): void {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($lockedCompany->status === Company::STATUS_PENDING, 409, 'Seule une entreprise en attente peut être complétée par le Gestionnaire.');

            $lockedCompany->update($validated);
            $lockedCompany->reviewHistory()->create([
                'user_id' => $manager->getKey(),
                'action' => 'information_updated',
                'from_status' => Company::STATUS_PENDING,
                'to_status' => Company::STATUS_PENDING,
                'reason' => 'Informations de l’entreprise complétées ou corrigées par le Gestionnaire.',
            ]);
        });

        return to_route('gestionnaire.companies.show', $company)
            ->with('status', 'Les informations de l’entreprise ont été mises à jour.');
    }

    public function approve(Request $request, Company $company): RedirectResponse
    {
        $company = $this->accessibleSubmittedCompany($request, $company);
        $manager = $this->currentManager($request);
        abort_unless($manager->hasPermission('entreprises.validate'), 403);

        $this->approveCompanyWithValidatedDocuments($company, $manager);

        return to_route('gestionnaire.companies.show', $company)
            ->with('status', 'Les informations de l’entreprise ont été validées. Le statut de ses documents reste inchangé.');
    }

    public function approveDelegated(Request $request, User $prestataire, Company $company): RedirectResponse
    {
        $manager = $this->currentManager($request);
        abort_unless($manager->isPrimaryManager(), 403);
        abort_unless($manager->hasPermission('entreprises.validate'), 403);

        $prestataire = $manager->accessiblePrestataires()
            ->whereKey($prestataire->getKey())
            ->firstOrFail();
        abort_unless((int) $company->prestataire_id === (int) $prestataire->getKey(), 404);

        $this->approveCompanyWithValidatedDocuments($company, $manager, $prestataire->getKey());

        return to_route('gestionnaire.delegated.companies.show', [$prestataire, $company])
            ->with('status', 'Les informations de l’entreprise ont été validées. Le statut de ses documents reste inchangé.');
    }

    private function approveCompanyWithValidatedDocuments(
        Company $company,
        User $manager,
        ?int $delegatedPrestataireId = null,
    ): void {
        DB::transaction(function () use ($company, $manager, $delegatedPrestataireId): void {
            $lockedCompany = Company::query()->whereKey($company->getKey())->lockForUpdate()->firstOrFail();
            if ($delegatedPrestataireId !== null) {
                abort_unless(
                    $manager->isPrimaryManager()
                        && (int) $lockedCompany->prestataire_id === $delegatedPrestataireId,
                    404,
                );
            }
            abort_unless($lockedCompany->status === Company::STATUS_PENDING, 409);
            $lockedCompany->setRelation(
                'documents',
                $lockedCompany->documents()->lockForUpdate()->get(),
            );
            $approvalBlockers = $lockedCompany->approvalBlockers();
            abort_if(
                $approvalBlockers !== [],
                409,
                'Approbation impossible. Documents à régulariser : '.collect($approvalBlockers)
                    ->map(fn (array $blocker): string => $blocker['label'].' ('.$blocker['reason'].')')
                    ->implode('; ').'.',
            );

            $fromStatus = $lockedCompany->status;
            $lockedCompany->update([
                'status' => Company::STATUS_VALIDATED,
                'rejection_reason' => null,
                'validated_by' => $manager->getKey(),
                'validated_at' => now(),
            ]);
            $lockedCompany->reviewHistory()->create([
                'user_id' => $manager->getKey(),
                'action' => 'validated',
                'from_status' => $fromStatus,
                'to_status' => Company::STATUS_VALIDATED,
                'reason' => 'Validation des informations de l’entreprise par le Gestionnaire.',
            ]);
        });
    }

    public function reject(Request $request, Company $company): RedirectResponse
    {
        $company = $this->accessibleSubmittedCompany($request, $company);
        $manager = $this->currentManager($request);
        abort_unless($manager->hasPermission('entreprises.reject'), 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'reason.required' => 'Le motif de rejet est obligatoire.',
            'reason.min' => 'Le motif doit contenir au moins 10 caractères.',
        ]);

        DB::transaction(function () use ($company, $manager, $validated): void {
            $lockedCompany = Company::query()->whereKey($company->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($lockedCompany->status === Company::STATUS_PENDING, 409);

            $fromStatus = $lockedCompany->status;
            $lockedCompany->update([
                'status' => Company::STATUS_REJECTED,
                'rejection_reason' => $validated['reason'],
                'validated_by' => $manager->getKey(),
                'validated_at' => now(),
            ]);
            $lockedCompany->reviewHistory()->create([
                'user_id' => $manager->getKey(),
                'action' => 'rejected',
                'from_status' => $fromStatus,
                'to_status' => Company::STATUS_REJECTED,
                'reason' => $validated['reason'],
            ]);
        });

        return to_route('gestionnaire.companies.show', $company)
            ->with('status', 'Les informations de l’entreprise ont été rejetées. Le statut de ses documents reste inchangé.');
    }

    public function approveDocument(
        Request $request,
        Company $company,
        CompanyDocument $document,
        DocumentApprovalAuthorization $approvalAuthorization,
        CompanyListImportService $importService,
        CompanyBulkEntryRowApprovalService $bulkEntryApprovalService,
        ?int $delegatedPrestataireId = null,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        abort_unless($manager->hasPermission('entreprises.validate'), 403);

        $importSummary = DB::transaction(function () use (
            $company,
            $document,
            $manager,
            $approvalAuthorization,
            $importService,
            $bulkEntryApprovalService,
            $delegatedPrestataireId,
        ): array {
            $lockedCompany = Company::query()->whereKey($company->getKey())->lockForUpdate()->firstOrFail();
            if ($delegatedPrestataireId !== null) {
                abort_unless(
                    $manager->isPrimaryManager()
                        && (int) $lockedCompany->prestataire_id === $delegatedPrestataireId,
                    404,
                );
            }
            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($lockedDocument->status === CompanyDocument::STATUS_PENDING, 409);
            $approvalAuthorization->assertCanApprove($manager, $lockedDocument->versions());

            if ($importService->supportsDocument($lockedDocument)) {
                abort_unless($lockedCompany->is_active, 409, 'Les opérations sont suspendues pour cette entreprise désactivée.');
            }

            $approvedBulkRows = $bulkEntryApprovalService->approveCurrentDocumentRows(
                $lockedCompany,
                $lockedDocument,
                $manager,
            );
            $importSummary = $approvedBulkRows === null
                ? $importService->importPrepared($lockedCompany, $lockedDocument, $manager)
                : null;
            $fromStatus = $lockedDocument->status;
            $lockedDocument->update([
                'status' => CompanyDocument::STATUS_VALIDATED,
                'rejection_reason' => null,
                'validated_by' => $manager->getKey(),
                'validated_at' => now(),
            ]);
            $lockedCompany->reviewHistory()->create([
                'company_document_id' => $lockedDocument->getKey(),
                'user_id' => $manager->getKey(),
                'action' => 'document_validated',
                'from_status' => $fromStatus,
                'to_status' => CompanyDocument::STATUS_VALIDATED,
                'reason' => 'Validation indépendante du document '.$lockedDocument->label.'.',
            ]);
            DocumentWorkflowStatus::synchronize($lockedCompany);

            return [
                'import_summary' => $importSummary,
                'approved_bulk_rows' => $approvedBulkRows,
            ];
        });

        return $this->companyDocumentActionRedirect(
            $company,
            $delegatedPrestataireId,
            $this->documentApprovalStatus($importSummary['import_summary'], $importSummary['approved_bulk_rows']),
        );
    }

    public function approveDelegatedDocument(
        Request $request,
        User $prestataire,
        Company $company,
        CompanyDocument $document,
        DocumentApprovalAuthorization $approvalAuthorization,
        CompanyListImportService $importService,
        CompanyBulkEntryRowApprovalService $bulkEntryApprovalService,
    ): RedirectResponse {
        [$prestataire, $company] = $this->accessibleDelegatedCompanyContext($request, $prestataire, $company);

        return $this->approveDocument(
            $request,
            $company,
            $document,
            $approvalAuthorization,
            $importService,
            $bulkEntryApprovalService,
            (int) $prestataire->getKey(),
        );
    }

    public function approveSelectedDocuments(
        Request $request,
        Company $company,
        DocumentApprovalAuthorization $approvalAuthorization,
        CompanyListImportService $importService,
        CompanyBulkEntryRowApprovalService $bulkEntryApprovalService,
    ): RedirectResponse {
        $company = $this->accessibleCompany($request, $company);
        $manager = $this->currentManager($request);
        abort_unless($manager->hasPermission('entreprises.validate'), 403);

        $result = $this->validateSelectedDocuments(
            $request,
            $company,
            $manager,
            $approvalAuthorization,
            $importService,
            $bulkEntryApprovalService,
        );

        return to_route('gestionnaire.companies.show', $company)
            ->with('status', $this->selectedDocumentsApprovalStatus($result));
    }

    public function approveSelectedDelegatedDocuments(
        Request $request,
        User $prestataire,
        Company $company,
        DocumentApprovalAuthorization $approvalAuthorization,
        CompanyListImportService $importService,
        CompanyBulkEntryRowApprovalService $bulkEntryApprovalService,
    ): RedirectResponse {
        [$prestataire, $company] = $this->accessibleDelegatedCompanyContext($request, $prestataire, $company);
        $manager = $this->currentManager($request);
        abort_unless($manager->hasPermission('entreprises.validate'), 403);

        $result = $this->validateSelectedDocuments(
            $request,
            $company,
            $manager,
            $approvalAuthorization,
            $importService,
            $bulkEntryApprovalService,
            (int) $prestataire->getKey(),
            true,
        );

        return to_route('gestionnaire.delegated.companies.show', [$prestataire, $company])
            ->with('status', $this->selectedDocumentsApprovalStatus($result));
    }

    /**
     * @return array{validated: int, ignored: int, created: int, duplicates: int, rejected: int, bulk_approved: int, errors: array<int, string>}
     */
    private function validateSelectedDocuments(
        Request $request,
        Company $company,
        User $manager,
        DocumentApprovalAuthorization $approvalAuthorization,
        CompanyListImportService $importService,
        CompanyBulkEntryRowApprovalService $bulkEntryApprovalService,
        ?int $delegatedPrestataireId = null,
        bool $ignoreStaleStatuses = false,
    ): array {
        $validated = $request->validate([
            'document_ids' => ['required', 'array', 'min:1'],
            'document_ids.*' => ['required', 'integer', 'distinct'],
        ], [
            'document_ids.required' => 'Sélectionnez au moins un document en attente.',
            'document_ids.min' => 'Sélectionnez au moins un document en attente.',
        ]);

        $documentIds = array_values(array_unique(array_map('intval', $validated['document_ids'])));

        return DB::transaction(function () use (
            $company,
            $manager,
            $approvalAuthorization,
            $importService,
            $bulkEntryApprovalService,
            $documentIds,
            $delegatedPrestataireId,
            $ignoreStaleStatuses,
        ): array {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($delegatedPrestataireId !== null) {
                abort_unless($manager->isPrimaryManager(), 403);
                abort_unless((int) $lockedCompany->prestataire_id === $delegatedPrestataireId, 404);
            }

            $documents = CompanyDocument::query()
                ->where('company_id', $lockedCompany->getKey())
                ->whereIn('id', $documentIds)
                ->lockForUpdate()
                ->get();

            abort_unless(
                $documents->count() === count($documentIds),
                422,
                'Tous les documents sélectionnés doivent appartenir à cette entreprise.',
            );

            $pendingDocuments = $documents->filter(
                fn (CompanyDocument $document): bool => $document->status === CompanyDocument::STATUS_PENDING,
            )->values();
            $ignoredCount = $documents->count() - $pendingDocuments->count();

            if (! $ignoreStaleStatuses) {
                abort_unless(
                    $ignoredCount === 0,
                    409,
                    'La sélection contient un document qui n’est plus en attente.',
                );
            }

            foreach ($pendingDocuments as $document) {
                $approvalAuthorization->assertCanApprove($manager, $document->versions());
                abort_unless(
                    $manager->hasPermission('entreprises.validate'),
                    403,
                    'Vous ne pouvez pas valider tous les documents sélectionnés.',
                );
            }

            $importTotals = [
                'created' => 0,
                'duplicates' => 0,
                'rejected' => 0,
                'bulk_approved' => 0,
                'errors' => [],
            ];

            foreach ($pendingDocuments as $document) {
                if ($importService->supportsDocument($document)) {
                    abort_unless($lockedCompany->is_active, 409, 'Les opérations sont suspendues pour cette entreprise désactivée.');
                }

                $approvedBulkRows = $bulkEntryApprovalService->approveCurrentDocumentRows(
                    $lockedCompany,
                    $document,
                    $manager,
                );
                $importSummary = $approvedBulkRows === null
                    ? $importService->importPrepared($lockedCompany, $document, $manager)
                    : null;

                if ($approvedBulkRows !== null) {
                    $importTotals['bulk_approved'] += $approvedBulkRows;
                }

                if ($importSummary !== null) {
                    $importTotals['created'] += $importSummary['created_count'];
                    $importTotals['duplicates'] += $importSummary['duplicate_count'];
                    $importTotals['rejected'] += $importSummary['rejected_count'];

                    foreach ($importSummary['rejected_rows'] as $rejectedRow) {
                        $importTotals['errors'][] = $document->displayLabel().' — ligne Excel '
                            .$rejectedRow['excel_row'].' : '.implode(', ', $rejectedRow['errors']);
                    }
                }

                $fromStatus = $document->status;
                $document->update([
                    'status' => CompanyDocument::STATUS_VALIDATED,
                    'rejection_reason' => null,
                    'validated_by' => $manager->getKey(),
                    'validated_at' => now(),
                ]);

                $lockedCompany->reviewHistory()->create([
                    'company_document_id' => $document->getKey(),
                    'user_id' => $manager->getKey(),
                    'action' => 'document_validated',
                    'from_status' => $fromStatus,
                    'to_status' => CompanyDocument::STATUS_VALIDATED,
                    'reason' => 'Validation groupée du document '.$document->displayLabel().'.',
                ]);
            }

            if ($pendingDocuments->isNotEmpty()) {
                DocumentWorkflowStatus::synchronize($lockedCompany);
            }

            return [
                'validated' => $pendingDocuments->count(),
                'ignored' => $ignoredCount,
                'created' => $importTotals['created'],
                'duplicates' => $importTotals['duplicates'],
                'rejected' => $importTotals['rejected'],
                'bulk_approved' => $importTotals['bulk_approved'],
                'errors' => $importTotals['errors'],
            ];
        });
    }

    public function rejectDocument(
        Request $request,
        DocumentRejectionService $rejectionService,
        Company $company,
        CompanyDocument $document,
        ?int $delegatedPrestataireId = null,
    ): RedirectResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $manager = $this->currentManager($request);
        abort_unless($manager->hasPermission('entreprises.reject'), 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'reason.required' => 'Le motif de rejet est obligatoire.',
            'reason.min' => 'Le motif doit contenir au moins 10 caractères.',
        ]);

        DB::transaction(function () use ($company, $document, $manager, $validated, $delegatedPrestataireId, $rejectionService): void {
            $lockedCompany = Company::query()->whereKey($company->getKey())->lockForUpdate()->firstOrFail();
            if ($delegatedPrestataireId !== null) {
                abort_unless(
                    $manager->isPrimaryManager()
                        && (int) $lockedCompany->prestataire_id === $delegatedPrestataireId,
                    404,
                );
            }
            $lockedDocument = CompanyDocument::query()
                ->whereKey($document->getKey())
                ->where('company_id', $lockedCompany->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($lockedDocument->status === CompanyDocument::STATUS_PENDING, 409);

            $rejectionService->rejectDocument(
                $lockedCompany,
                $lockedDocument,
                $validated['reason'],
                $manager,
            );
        });

        return $this->companyDocumentActionRedirect($company, $delegatedPrestataireId, 'Le document a été rejeté.');
    }

    public function rejectDelegatedDocument(
        Request $request,
        DocumentRejectionService $rejectionService,
        User $prestataire,
        Company $company,
        CompanyDocument $document,
    ): RedirectResponse {
        [$prestataire, $company] = $this->accessibleDelegatedCompanyContext($request, $prestataire, $company);

        return $this->rejectDocument(
            $request,
            $rejectionService,
            $company,
            $document,
            (int) $prestataire->getKey(),
        );
    }

    public function downloadDocument(Request $request, Company $company, CompanyDocument $document): StreamedResponse
    {
        [, $document] = $this->accessibleDocument($request, $company, $document);

        return $this->privateDownload($document->file_path, $document->file_name ?: 'document.pdf');
    }

    public function previewDocument(Request $request, Company $company, CompanyDocument $document): StreamedResponse
    {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);

        return $this->streamPrivateDocumentInline($document->file_path, $document->file_name, $document->mime_type);
    }

    public function downloadVersion(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
    ): StreamedResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->privateDownload($version->file_path, $version->file_name);
    }

    public function previewVersion(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
    ): StreamedResponse {
        [$company, $document] = $this->accessibleDocument($request, $company, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->streamPrivateDocumentInline($version->file_path, $version->file_name, $version->mime_type);
    }

    private function currentManager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->roles()->where('name', 'gestionnaire')->exists(), 403);

        return $user;
    }

    /**
     * @return array{User, Company}
     */
    private function accessibleDelegatedCompanyContext(
        Request $request,
        User $prestataire,
        Company $company,
    ): array {
        $manager = $this->currentManager($request);
        abort_unless($manager->isPrimaryManager(), 403);

        $prestataire = $manager->accessiblePrestataires()
            ->whereKey($prestataire->getKey())
            ->firstOrFail();
        $company = $this->accessibleCompany($request, $company);
        abort_unless((int) $company->prestataire_id === (int) $prestataire->getKey(), 404);

        return [$prestataire, $company];
    }

    private function companyDocumentActionRedirect(
        Company $company,
        ?int $prestataireId,
        string $message,
    ): RedirectResponse {
        if ($prestataireId !== null) {
            return to_route('gestionnaire.delegated.companies.show', [$prestataireId, $company])
                ->with('status', $message);
        }

        return to_route('gestionnaire.companies.show', $company)
            ->with('status', $message);
    }

    /**
     * @param  array<string, mixed>|null  $summary
     */
    private function documentApprovalStatus(?array $summary, ?int $approvedBulkRows = null): string
    {
        $status = 'Le document a été validé indépendamment des autres documents et des informations de l’entreprise.';

        if ($approvedBulkRows !== null) {
            $status .= ' '.$approvedBulkRows.' ligne(s) de la version Excel courante approuvée(s).';
        }

        if ($summary === null) {
            return $status;
        }

        $status .= ' Import Excel : '.$summary['created_label'].', 0 mise à jour, '
            .$summary['duplicate_count'].' doublon(s) ignoré(s), '.$summary['rejected_count'].' ligne(s) rejetée(s).';
        $rejectedDetails = collect($summary['rejected_rows'])
            ->map(fn (array $row): string => 'Ligne Excel '.$row['excel_row'].' : '.implode(', ', $row['errors']))
            ->implode(' ; ');

        if ($rejectedDetails !== '') {
            $status .= ' Détails : '.$rejectedDetails;
        }

        return $status;
    }

    /**
     * @param  array{validated: int, ignored: int, created: int, duplicates: int, rejected: int, bulk_approved: int, errors: array<int, string>}  $result
     */
    private function selectedDocumentsApprovalStatus(array $result): string
    {
        if ($result['validated'] === 0) {
            return 'Aucun document validé : les documents sélectionnés ont déjà été traités ou ne sont plus en attente.';
        }

        $status = $result['validated'].' document'.($result['validated'] === 1 ? ' validé' : 's validés');

        if ($result['ignored'] > 0) {
            $status .= '. '.$result['ignored'].' document'.($result['ignored'] === 1 ? ' ignoré' : 's ignorés')
                .' car '.($result['ignored'] === 1 ? 'il n’était' : 'ils n’étaient').' plus en attente';
        }

        if ($result['bulk_approved'] > 0) {
            $status .= '. '.$result['bulk_approved'].' ligne(s) Excel approuvée(s)';
        }

        $status .= '.';

        if ($result['created'] > 0 || $result['duplicates'] > 0 || $result['rejected'] > 0) {
            $status .= ' Import Excel : '.$result['created'].' enregistrement(s) importé(s), '
                .'0 mise à jour, '.$result['duplicates'].' doublon(s) ignoré(s), '
                .$result['rejected'].' ligne(s) rejetée(s).';

            if ($result['errors'] !== []) {
                $status .= ' Détails : '.implode(' ; ', $result['errors']).'.';
            }
        }

        return $status;
    }

    private function accessibleCompany(Request $request, Company $company): Company
    {
        $manager = $this->currentManager($request);

        return Company::query()
            ->whereKey($company->getKey())
            ->whereHas('prestataire', fn (Builder $query) => $query->whereIn('users.id', $manager->accessiblePrestataires()->select('users.id')))
            ->firstOrFail();
    }

    private function accessibleSubmittedCompany(Request $request, Company $company): Company
    {
        $company = $this->accessibleCompany($request, $company);
        abort_if($company->status === Company::STATUS_DRAFT, 404);

        return $company;
    }

    /**
     * @return array{Company, CompanyDocument}
     */
    private function accessibleDocument(Request $request, Company $company, CompanyDocument $document): array
    {
        $company = $this->accessibleCompany($request, $company);
        $document = $company->documents()->visibleToManager()->findOrFail($document->getKey());

        return [$company, $document];
    }

    private function privateDownload(?string $path, string $fileName): StreamedResponse
    {
        abort_unless(is_string($path) && Storage::disk('documents_private')->exists($path), 404);

        return Storage::disk('documents_private')->download($path, $fileName);
    }

    private function managerViewData(array $data = []): array
    {
        return array_merge([
            'role' => 'gestionnaire',
            'routePrefix' => 'gestionnaire',
            'roleLabel' => 'Gestionnaire',
            'navigation' => DashboardController::navigationForUser(auth()->user()),
        ], $data);
    }
}
