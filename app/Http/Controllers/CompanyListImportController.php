<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\User;
use App\Services\CompanyListImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CompanyListImportController extends Controller
{
    public function providerPreview(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyListImportService $importService,
    ): View {
        $company = $this->providerCompany($request, $company);
        $document = $company->documents()->findOrFail($document->getKey());

        return $this->previewView(
            $request,
            $company,
            $document,
            $importService,
            route('prestataire.companies.documents.import-confirm', [$company, $document]),
            route('prestataire.companies.show', $company),
        );
    }

    public function providerData(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyListImportService $importService,
    ): View {
        $company = $this->providerCompany($request, $company);
        $document = $company->documents()->findOrFail($document->getKey());
        $data = $importService->importedData($company, $document);
        abort_if($data === null, 404);

        return view('company-list-import.data-modal-content', ['data' => $data]);
    }

    public function delegatedPreview(
        Request $request,
        User $prestataire,
        Company $company,
        CompanyDocument $document,
        CompanyListImportService $importService,
    ): View {
        $prestataire = $this->accessiblePrestataire($request, $prestataire);
        $company = $prestataire->companies()->whereKey($company->getKey())->firstOrFail();
        $document = $company->documents()->findOrFail($document->getKey());

        return $this->previewView(
            $request,
            $company,
            $document,
            $importService,
            route('gestionnaire.delegated.companies.documents.import-confirm', [$prestataire, $company, $document]),
            route('gestionnaire.delegated.companies.show', [$prestataire, $company]),
            $prestataire,
        );
    }

    public function providerConfirm(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyListImportService $importService,
    ): View|RedirectResponse {
        $company = $this->providerCompany($request, $company);
        $document = $company->documents()->findOrFail($document->getKey());

        return $this->confirm($request, $company, $document, $importService);
    }

    public function delegatedConfirm(
        Request $request,
        User $prestataire,
        Company $company,
        CompanyDocument $document,
        CompanyListImportService $importService,
    ): View|RedirectResponse {
        $prestataire = $this->accessiblePrestataire($request, $prestataire);
        $company = $prestataire->companies()->whereKey($company->getKey())->firstOrFail();
        $document = $company->documents()->findOrFail($document->getKey());

        return $this->confirm($request, $company, $document, $importService, $prestataire);
    }

    private function providerCompany(Request $request, Company $company): Company
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        return $user->companies()->whereKey($company->getKey())->firstOrFail();
    }

    private function accessiblePrestataire(Request $request, User $prestataire): User
    {
        $manager = $request->user();

        abort_unless($manager instanceof User && $manager->isPrimaryManager(), 403);

        return $manager->accessiblePrestataires()
            ->whereKey($prestataire->getKey())
            ->firstOrFail();
    }

    private function previewView(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyListImportService $importService,
        string $confirmUrl,
        string $cancelUrl,
        ?User $delegatedPrestataire = null,
    ): View {
        abort_if($importService->isBulkEntryDocument($document), 404);

        $preparedSelection = $importService->preparedSelection($document);
        $oldMapping = $request->session()->getOldInput('mapping');
        $mapping = is_array($oldMapping) ? $oldMapping : ($preparedSelection['mapping'] ?? null);
        $preview = $importService->preview($company, $document, $mapping);
        $oldSelectedRows = $request->session()->getOldInput('selected_rows');

        return view('company-list-import.preview', $this->authenticatedPageData($request, [
            'company' => $company,
            'document' => $document,
            'preview' => $preview,
            'confirmUrl' => $confirmUrl,
            'cancelUrl' => $cancelUrl,
            'selectedRows' => is_array($oldSelectedRows)
                ? $oldSelectedRows
                : ($preparedSelection['selected_rows'] ?? null),
            'isPrepared' => $preparedSelection !== null,
            'delegatedPrestataire' => $delegatedPrestataire,
        ]));
    }

    private function confirm(
        Request $request,
        Company $company,
        CompanyDocument $document,
        CompanyListImportService $importService,
        ?User $delegatedPrestataire = null,
    ): View|RedirectResponse {
        abort_if($importService->isBulkEntryDocument($document), 404);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['refresh', 'submit', 'import'])],
            'source_hash' => ['required', 'string', 'size:64'],
            'mapping' => ['required', 'array'],
            'mapping.*' => ['nullable', 'string', 'max:3'],
            'selected_rows' => ['sometimes', 'array', 'min:1'],
            'selected_rows.*' => ['integer', 'min:1'],
        ]);

        if ($validated['action'] === 'refresh') {
            $preview = $importService->preview($company, $document, $validated['mapping']);

            return view('company-list-import.preview', $this->authenticatedPageData($request, [
                'company' => $company,
                'document' => $document,
                'preview' => $preview,
                'confirmUrl' => $request->url(),
                'cancelUrl' => $this->cancelUrl($request, $company),
                'selectedRows' => $validated['selected_rows'] ?? [],
                'isPrepared' => $importService->preparedSelection($document) !== null,
                'delegatedPrestataire' => $delegatedPrestataire,
            ]));
        }

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $importService->prepare(
            $company,
            $document,
            $actor,
            $validated['mapping'],
            $validated['selected_rows'] ?? [],
            $validated['source_hash'],
        );

        $destination = $actor->roles()->where('name', 'prestataire')->exists()
            ? route('prestataire.companies.show', $company)
            : $this->previewUrl($company, $document, $delegatedPrestataire);

        return redirect()
            ->to($destination)
            ->with('status', 'Les lignes sélectionnées ont bien été soumises au Gestionnaire. Elles seront importées uniquement après validation du document.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function authenticatedPageData(Request $request, array $data): array
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $isProvider = $user->roles()->where('name', 'prestataire')->exists();

        return $data + [
            'roleLabel' => $isProvider ? 'Prestataire' : 'Gestionnaire',
            'routePrefix' => $isProvider ? 'prestataire' : 'gestionnaire',
            'navigation' => $isProvider
                ? DashboardController::navigationForRole('prestataire')
                : DashboardController::navigationForUser($user),
        ];
    }

    private function cancelUrl(Request $request, Company $company): string
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user->roles()->where('name', 'prestataire')->exists()
            ? route('prestataire.companies.show', $company)
            : route('gestionnaire.delegated.companies.show', [$company->prestataire, $company]);
    }

    private function previewUrl(
        Company $company,
        CompanyDocument $document,
        ?User $delegatedPrestataire,
    ): string {
        if ($delegatedPrestataire !== null) {
            return route('gestionnaire.delegated.companies.documents.import-preview', [
                $delegatedPrestataire,
                $company,
                $document,
            ]);
        }

        return route('prestataire.companies.documents.import-preview', [$company, $document]);
    }
}
