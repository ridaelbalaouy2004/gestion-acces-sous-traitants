@extends('layouts.authenticated')

@section('pageTitle', 'Gestion des équipes')

@section('content')
    <section class="space-y-6">
        <div>
            <p class="text-sm font-medium text-slate-500">Employés permanents des Prestataires qui vous sont affectés</p>
            <div class="mt-1 flex flex-wrap items-center gap-3">
                <h2 class="text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">Gestion des équipes</h2>
                <span class="inline-flex items-center rounded-full border border-slate-200 bg-slate-50 px-3 py-1 text-sm font-semibold text-slate-700">
                    {{ $employeeCount }} {{ $employeeCount === 1 ? 'employé' : 'employés' }}
                </span>
            </div>
        </div>

        <form method="GET" action="{{ route('gestionnaire.employees.index') }}" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm sm:grid-cols-2 xl:grid-cols-6 xl:items-end">
            <div>
                <label for="prestataire_id" class="mb-1.5 block text-sm font-semibold text-slate-700">Prestataire</label>
                <select id="prestataire_id" name="prestataire_id" class="form-control filter-control min-h-10 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm text-slate-900">
                    <option value="">Tous les Prestataires affectés</option>
                    @foreach ($prestataires as $prestataire)
                        <option value="{{ $prestataire->id }}" @selected((string) ($filters['prestataire_id'] ?? '') === (string) $prestataire->id)>{{ $prestataire->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="company_id" class="mb-1.5 block text-sm font-semibold text-slate-700">Entreprise</label>
                <select id="company_id" name="company_id" class="form-control filter-control min-h-10 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm text-slate-900">
                    <option value="">Toutes les entreprises affectées</option>
                    @foreach ($companies as $company)
                        <option value="{{ $company->id }}" @selected((string) ($filters['company_id'] ?? '') === (string) $company->id)>{{ $company->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="status" class="mb-1.5 block text-sm font-semibold text-slate-700">Statut</label>
                <select id="status" name="status" class="form-control filter-control min-h-10 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm text-slate-900">
                    <option value="">Tous les statuts</option>
                    @foreach (['pending' => 'En attente', 'validated' => 'Validé', 'rejected' => 'Rejeté'] as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="position" class="mb-1.5 block text-sm font-semibold text-slate-700">Fonction</label>
                <select id="position" name="position" class="form-control filter-control min-h-10 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm text-slate-900">
                    <option value="">Toutes les fonctions</option>
                    @foreach ($positions as $position)
                        <option value="{{ $position }}" @selected(($filters['position'] ?? '') === $position)>{{ $position }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="search" class="mb-1.5 block text-sm font-semibold text-slate-700">Recherche</label>
                <input id="search" name="search" type="search" maxlength="100" value="{{ $filters['search'] ?? '' }}" placeholder="Nom, prénom ou CIN" class="form-control filter-control min-h-10 w-full rounded-xl border border-slate-300 px-3 text-sm text-slate-900">
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <button type="submit" class="filter-action inline-flex min-h-10 items-center justify-center rounded-xl px-3 py-2 text-sm font-semibold text-white">Filtrer</button>
                <a href="{{ route('gestionnaire.employees.index') }}" class="filter-reset inline-flex min-h-10 items-center justify-center rounded-xl border px-3 py-2 text-sm font-semibold">Effacer</a>
            </div>
        </form>

        <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            @if ($employees->isEmpty())
                <div class="px-6 py-10 text-center">
                    <h3 class="text-sm font-semibold text-slate-800">Aucun employé trouvé</h3>
                    <p class="mt-1 text-sm text-slate-500">Aucun résultat ne correspond à vos filtres.</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-[900px] divide-y divide-slate-200 text-left">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Nom</th>
                                <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Statut</th>
                                <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Prestataire</th>
                                <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Entreprise</th>
                                <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Fonction</th>
                                <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">CIN</th>
                                <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wide text-slate-500">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            @foreach ($employees as $employee)
                                <tr
                                    data-navigate-to="{{ route('gestionnaire.employees.show', $employee) }}"
                                    tabindex="0"
                                    aria-label="Examiner l’employé {{ trim(($employee->first_name ?? '').' '.($employee->last_name ?? '')) ?: 'Informations à compléter' }}"
                                    aria-keyshortcuts="Enter Space"
                                    class="cursor-pointer transition-colors hover:bg-blue-50/60 focus-visible:outline focus-visible:outline-2 focus-visible:outline-inset focus-visible:outline-blue-700"
                                >
                                <td class="px-5 py-4 text-sm">
                                    <span class="font-semibold text-slate-800">{{ trim(($employee->first_name ?? '').' '.($employee->last_name ?? '')) ?: 'Informations à compléter' }}</span>
                                    @if (auth()->user()->hasPermission('machinery.view') && $employee->drivenMachinery->isNotEmpty())
                                        <span class="mt-1 inline-flex rounded-full bg-blue-50 px-2.5 py-1 text-xs font-semibold text-blue-800">Chauffeur</span>
                                        <span class="mt-1 block max-w-64 whitespace-normal text-xs text-slate-500">{{ $employee->drivenMachinery->pluck('designation')->join(', ') }}</span>
                                    @endif
                                    </td>
                                    <td class="px-5 py-4 text-sm">
                                        @include('shared.company-employees.status', ['status' => $employee->status, 'managerCompaniesPageStyle' => true])
                                        @include('shared.expiration-alerts', ['alerts' => $expirationAlerts[$employee->getKey()] ?? []])
                                    </td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-slate-700">{{ $employee->company->prestataire->name }}</td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-slate-700">{{ $employee->company->name }}</td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-slate-700">{{ $employee->position ?: 'Fonction à compléter' }}</td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-slate-700">{{ $employee->cin ?: 'CIN à compléter' }}</td>
                                    <td class="whitespace-nowrap px-5 py-4 text-right text-sm">
                                        <a href="{{ route('gestionnaire.employees.show', $employee) }}" class="rounded font-semibold text-blue-700 hover:text-blue-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700">Examiner</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($employees->hasPages())
                    <div class="border-t border-slate-200 px-5 py-4">{{ $employees->links() }}</div>
                @endif
            @endif
        </div>
    </section>
@endsection
