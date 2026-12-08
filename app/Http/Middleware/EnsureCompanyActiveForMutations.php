<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\CompanyBulkEntryBatch;
use App\Models\CompanyBulkEntryRow;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyEmployeeDocumentVersion;
use App\Models\CompanyEmployeeTraining;
use App\Models\CompanyEmployeeTrainingVersion;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyMachineryDocumentVersion;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\CompanyToolingDocumentVersion;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureCompanyActiveForMutations
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $route = $request->route();
        $routeName = $route?->getName();
        $companyRoutePrefixes = [
            'prestataire.companies.',
            'prestataire.employees.',
            'prestataire.machinery.',
            'prestataire.toolings.',
            'gestionnaire.companies.',
            'gestionnaire.delegated.',
            'gestionnaire.employees.',
            'gestionnaire.machinery.',
            'gestionnaire.toolings.',
        ];

        if (
            ! is_string($routeName)
            || ! collect($companyRoutePrefixes)->contains(fn (string $prefix): bool => str_starts_with($routeName, $prefix))
        ) {
            return $next($request);
        }

        if ($route?->named('gestionnaire.companies.activation.update')) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User || ! $user->is_active) {
            return $next($request);
        }

        $isPrestataire = $user->roles()->where('name', 'prestataire')->exists();
        $isManager = ! $isPrestataire && $user->roles()->where('name', 'gestionnaire')->exists();

        if ($isManager) {
            if ($route?->named('gestionnaire.delegated.*') && ! $user->isPrimaryManager()) {
                return $next($request);
            }

            foreach ($route?->middleware() ?? [] as $middleware) {
                if (! str_starts_with($middleware, 'manager.permission:')) {
                    continue;
                }

                $permission = substr($middleware, strlen('manager.permission:'));

                if (! $user->hasPermission($permission)) {
                    return $next($request);
                }
            }
        } elseif (! $isPrestataire) {
            return $next($request);
        }

        $routeCompanyId = $this->companyIdFromRoute($request);
        $companyId = $routeCompanyId ?? $this->companyIdFromInput($request);

        if ($companyId === null) {
            return $next($request);
        }

        return DB::transaction(function () use (
            $request,
            $next,
            $user,
            $companyId,
            $routeCompanyId,
            $isPrestataire,
        ): Response {
            $company = Company::query()
                ->whereKey($companyId)
                ->lockForUpdate()
                ->first();

            if ($company === null) {
                if ($routeCompanyId === null) {
                    return $next($request);
                }

                abort(404);
            }

            if ($isPrestataire) {
                if ((int) $company->prestataire_id !== (int) $user->getKey()) {
                    if ($routeCompanyId === null) {
                        return $next($request);
                    }

                    abort(404);
                }
            } else {
                if (! $user->accessiblePrestataires()->whereKey($company->prestataire_id)->exists()) {
                    if ($routeCompanyId === null) {
                        return $next($request);
                    }

                    abort(404);
                }

                $delegatedPrestataire = $request->route('prestataire');

                if ($delegatedPrestataire instanceof User) {
                    if (
                        ! $user->isPrimaryManager()
                        || (int) $delegatedPrestataire->getKey() !== (int) $company->prestataire_id
                    ) {
                        if ($routeCompanyId === null) {
                            return $next($request);
                        }

                        abort(404);
                    }
                }
            }

            abort_unless($company->is_active, 409, 'Cette entreprise est désactivée; ses opérations métier sont suspendues.');

            return $next($request);
        });
    }

    private function companyIdFromRoute(Request $request): ?int
    {
        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if (! $parameter instanceof Model) {
                continue;
            }

            $company = $this->companyForModel($parameter);

            if ($company !== null) {
                return (int) $company->getKey();
            }
        }

        return null;
    }

    private function companyForModel(Model $model): ?Company
    {
        return match (true) {
            $model instanceof Company => $model,
            $model instanceof CompanyEmployee => $model->company,
            $model instanceof CompanyMachinery => $model->company,
            $model instanceof CompanyTooling => $model->company,
            $model instanceof CompanyDocument => $model->company,
            $model instanceof CompanyEmployeeDocument => $model->employee?->company,
            $model instanceof CompanyMachineryDocument => $model->machinery?->company,
            $model instanceof CompanyToolingDocument => $model->tooling?->company,
            $model instanceof CompanyEmployeeTraining => $model->employee?->company,
            $model instanceof CompanyDocumentVersion => $model->document?->company,
            $model instanceof CompanyEmployeeDocumentVersion => $model->document?->employee?->company,
            $model instanceof CompanyMachineryDocumentVersion => $model->document?->machinery?->company,
            $model instanceof CompanyToolingDocumentVersion => $model->document?->tooling?->company,
            $model instanceof CompanyEmployeeTrainingVersion => $model->training?->employee?->company,
            $model instanceof CompanyBulkEntryBatch => $model->company,
            $model instanceof CompanyBulkEntryRow => $model->batch?->company,
            default => null,
        };
    }

    private function companyIdFromInput(Request $request): ?int
    {
        $companyId = $request->input('company_id');

        if (! is_scalar($companyId) || filter_var($companyId, FILTER_VALIDATE_INT) === false) {
            return null;
        }

        return (int) $companyId;
    }
}
