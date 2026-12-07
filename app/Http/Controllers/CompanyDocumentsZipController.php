<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\User;
use App\Services\CompanyDocumentsZipService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CompanyDocumentsZipController extends Controller
{
    private const DOWNLOAD_PERMISSIONS = [
        'entreprises.download',
        'employees.download',
        'machinery.download',
        'toolings.download',
    ];

    public function downloadForPrestataire(
        Request $request,
        Company $company,
        CompanyDocumentsZipService $zipService,
    ): BinaryFileResponse|RedirectResponse {
        $prestataire = $request->user();
        abort_unless(
            $prestataire instanceof User && $prestataire->roles()->where('name', 'prestataire')->exists(),
            403,
        );

        $company = $prestataire->companies()->whereKey($company->getKey())->firstOrFail();

        return $this->downloadArchive(
            $company,
            false,
            $zipService,
            'prestataire.companies.show',
            [$company],
        );
    }

    public function downloadForManager(
        Request $request,
        Company $company,
        CompanyDocumentsZipService $zipService,
    ): BinaryFileResponse|RedirectResponse {
        $manager = $this->managerWithArchivePermissions($request);
        $company = Company::query()
            ->whereKey($company->getKey())
            ->where('status', '!=', Company::STATUS_DRAFT)
            ->whereHas('prestataire', fn (Builder $query) => $query
                ->whereIn('users.id', $manager->accessiblePrestataires()->select('users.id')))
            ->firstOrFail();

        return $this->downloadArchive(
            $company,
            true,
            $zipService,
            'gestionnaire.companies.show',
            [$company],
        );
    }

    public function downloadForDelegatedManager(
        Request $request,
        User $prestataire,
        Company $company,
        CompanyDocumentsZipService $zipService,
    ): BinaryFileResponse|RedirectResponse {
        $manager = $this->managerWithArchivePermissions($request);
        abort_unless($manager->isPrimaryManager(), 403);

        $prestataire = $manager->accessiblePrestataires()
            ->whereKey($prestataire->getKey())
            ->firstOrFail();
        $company = $prestataire->companies()->whereKey($company->getKey())->firstOrFail();

        return $this->downloadArchive(
            $company,
            true,
            $zipService,
            'gestionnaire.delegated.companies.show',
            [$prestataire, $company],
        );
    }

    private function managerWithArchivePermissions(Request $request): User
    {
        $manager = $request->user();
        abort_unless($manager instanceof User && $manager->roles()->where('name', 'gestionnaire')->exists(), 403);

        foreach (self::DOWNLOAD_PERMISSIONS as $permission) {
            abort_unless($manager->hasPermission($permission), 403);
        }

        return $manager;
    }

    /**
     * @param  array<int, Company|User>  $routeParameters
     */
    private function downloadArchive(
        Company $company,
        bool $forManager,
        CompanyDocumentsZipService $zipService,
        string $redirectRoute,
        array $routeParameters,
    ): BinaryFileResponse|RedirectResponse {
        try {
            $archivePath = $zipService->createArchive($company, $forManager);
        } catch (RuntimeException $exception) {
            report($exception);

            return to_route($redirectRoute, $routeParameters)
                ->with('error', 'Le dossier complet n’a pas pu être préparé. Veuillez réessayer.');
        }

        if ($archivePath === null) {
            return to_route($redirectRoute, $routeParameters)
                ->with('status', 'Aucun fichier disponible pour créer le dossier complet.');
        }

        return response()
            ->download($archivePath, $zipService->downloadFileName($company))
            ->deleteFileAfterSend(true);
    }
}
