<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateDocumentVersionDatesRequest;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyEmployeeDocumentVersion;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyMachineryDocumentVersion;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\CompanyToolingDocumentVersion;
use App\Models\User;
use App\Services\UpdateDocumentVersionDates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DocumentVersionDatesController extends Controller
{
    public function updateCompany(
        UpdateDocumentVersionDatesRequest $request,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $company = $this->companyForRequest($request, $company);
        $document = $this->findDocumentForRequest($request, $company, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->saveDates($request, $document, $version, $dateUpdater);
    }

    public function updateEmployee(
        UpdateDocumentVersionDatesRequest $request,
        CompanyEmployee $employee,
        CompanyEmployeeDocument $document,
        CompanyEmployeeDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $employee = $this->employeeForRequest($request, $employee);
        $document = $this->findDocumentForRequest($request, $employee, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->saveDates($request, $document, $version, $dateUpdater);
    }

    public function updateMachinery(
        UpdateDocumentVersionDatesRequest $request,
        CompanyMachinery $machinery,
        CompanyMachineryDocument $document,
        CompanyMachineryDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $machinery = $this->machineryForRequest($request, $machinery);
        $document = $this->findDocumentForRequest($request, $machinery, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->saveDates($request, $document, $version, $dateUpdater);
    }

    public function updateTooling(
        UpdateDocumentVersionDatesRequest $request,
        CompanyTooling $tooling,
        CompanyToolingDocument $document,
        CompanyToolingDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $tooling = $this->toolingForRequest($request, $tooling);
        $document = $this->findDocumentForRequest($request, $tooling, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->saveDates($request, $document, $version, $dateUpdater);
    }

    public function updateDelegatedCompany(
        UpdateDocumentVersionDatesRequest $request,
        string $prestataire,
        Company $company,
        CompanyDocument $document,
        CompanyDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $company = $this->companyForRequest($request, $company);
        $document = $this->findDocumentForRequest($request, $company, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->saveDates($request, $document, $version, $dateUpdater);
    }

    public function updateDelegatedEmployee(
        UpdateDocumentVersionDatesRequest $request,
        string $prestataire,
        CompanyEmployee $employee,
        CompanyEmployeeDocument $document,
        CompanyEmployeeDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $employee = $this->employeeForRequest($request, $employee);
        $document = $this->findDocumentForRequest($request, $employee, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->saveDates($request, $document, $version, $dateUpdater);
    }

    public function updateDelegatedMachinery(
        UpdateDocumentVersionDatesRequest $request,
        string $prestataire,
        CompanyMachinery $machinery,
        CompanyMachineryDocument $document,
        CompanyMachineryDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $machinery = $this->machineryForRequest($request, $machinery);
        $document = $this->findDocumentForRequest($request, $machinery, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->saveDates($request, $document, $version, $dateUpdater);
    }

    public function updateDelegatedTooling(
        UpdateDocumentVersionDatesRequest $request,
        string $prestataire,
        CompanyTooling $tooling,
        CompanyToolingDocument $document,
        CompanyToolingDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $tooling = $this->toolingForRequest($request, $tooling);
        $document = $this->findDocumentForRequest($request, $tooling, $document);
        $version = $document->versions()->findOrFail($version->getKey());

        return $this->saveDates($request, $document, $version, $dateUpdater);
    }

    private function companyForRequest(Request $request, Company $company): Company
    {
        $actor = $this->user($request);
        $prestataire = $this->routePrestataire($request);

        if ($prestataire instanceof User) {
            $prestataire = $this->accessiblePrestataire($actor, $prestataire);

            return $prestataire->companies()->whereKey($company->getKey())->firstOrFail();
        }

        if ($actor->roles()->where('name', 'prestataire')->exists()) {
            return $actor->companies()->whereKey($company->getKey())->firstOrFail();
        }

        return Company::query()
            ->whereKey($company->getKey())
            ->where('status', '!=', Company::STATUS_DRAFT)
            ->whereIn('prestataire_id', $actor->accessiblePrestataires()->select('users.id'))
            ->firstOrFail();
    }

    private function employeeForRequest(Request $request, CompanyEmployee $employee): CompanyEmployee
    {
        $actor = $this->user($request);
        $prestataire = $this->routePrestataire($request);

        if ($prestataire instanceof User) {
            $prestataire = $this->accessiblePrestataire($actor, $prestataire);

            return CompanyEmployee::query()
                ->whereKey($employee->getKey())
                ->whereHas('company', fn (Builder $query) => $query->where('prestataire_id', $prestataire->getKey()))
                ->firstOrFail();
        }

        if ($actor->roles()->where('name', 'prestataire')->exists()) {
            return CompanyEmployee::query()
                ->whereKey($employee->getKey())
                ->whereHas('company', fn (Builder $query) => $query->where('prestataire_id', $actor->getKey()))
                ->firstOrFail();
        }

        return CompanyEmployee::query()
            ->visibleToManager()
            ->whereKey($employee->getKey())
            ->whereHas('company', fn (Builder $query) => $query
                ->whereIn('prestataire_id', $actor->accessiblePrestataires()->select('users.id')))
            ->firstOrFail();
    }

    private function machineryForRequest(Request $request, CompanyMachinery $machinery): CompanyMachinery
    {
        $actor = $this->user($request);
        $prestataire = $this->routePrestataire($request);

        if ($prestataire instanceof User) {
            $prestataire = $this->accessiblePrestataire($actor, $prestataire);

            return CompanyMachinery::query()
                ->whereKey($machinery->getKey())
                ->whereHas('company', fn (Builder $query) => $query->where('prestataire_id', $prestataire->getKey()))
                ->firstOrFail();
        }

        if ($actor->roles()->where('name', 'prestataire')->exists()) {
            return CompanyMachinery::query()
                ->whereKey($machinery->getKey())
                ->whereHas('company', fn (Builder $query) => $query->where('prestataire_id', $actor->getKey()))
                ->firstOrFail();
        }

        return CompanyMachinery::query()
            ->visibleToManager()
            ->whereKey($machinery->getKey())
            ->whereHas('company', fn (Builder $query) => $query
                ->whereIn('prestataire_id', $actor->accessiblePrestataires()->select('users.id')))
            ->firstOrFail();
    }

    private function toolingForRequest(Request $request, CompanyTooling $tooling): CompanyTooling
    {
        $actor = $this->user($request);
        $prestataire = $this->routePrestataire($request);

        if ($prestataire instanceof User) {
            $prestataire = $this->accessiblePrestataire($actor, $prestataire);

            return CompanyTooling::query()
                ->whereKey($tooling->getKey())
                ->whereHas('company', fn (Builder $query) => $query->where('prestataire_id', $prestataire->getKey()))
                ->firstOrFail();
        }

        if ($actor->roles()->where('name', 'prestataire')->exists()) {
            return CompanyTooling::query()
                ->whereKey($tooling->getKey())
                ->whereHas('company', fn (Builder $query) => $query->where('prestataire_id', $actor->getKey()))
                ->firstOrFail();
        }

        return CompanyTooling::query()
            ->visibleToManager()
            ->whereKey($tooling->getKey())
            ->whereHas('company', fn (Builder $query) => $query
                ->whereIn('prestataire_id', $actor->accessiblePrestataires()->select('users.id')))
            ->firstOrFail();
    }

    private function accessiblePrestataire(User $manager, User $prestataire): User
    {
        abort_unless($manager->isPrimaryManager(), 403);

        return $manager->accessiblePrestataires()->whereKey($prestataire->getKey())->firstOrFail();
    }

    private function routePrestataire(Request $request): ?User
    {
        $prestataire = $request->route('prestataire');

        if ($prestataire instanceof User) {
            return $prestataire;
        }

        return is_numeric($prestataire)
            ? User::query()->findOrFail((int) $prestataire)
            : null;
    }

    private function findDocumentForRequest(Request $request, Model $resource, Model $document): Model
    {
        $documents = $resource->documents();

        if (
            $request->route('prestataire') === null
            && ! $this->user($request)->roles()->where('name', 'prestataire')->exists()
        ) {
            $documents->visibleToManager();
        }

        return $documents->whereKey($document->getKey())->firstOrFail();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function saveDates(
        UpdateDocumentVersionDatesRequest $request,
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
        CompanyDocumentVersion|CompanyEmployeeDocumentVersion|CompanyMachineryDocumentVersion|CompanyToolingDocumentVersion $version,
        UpdateDocumentVersionDates $dateUpdater,
    ): RedirectResponse {
        $dateUpdater->updateDates($document, $version, $this->user($request), $request->validated());

        return back()->with('status', 'Les dates de la version documentaire ont été enregistrées.');
    }
}
