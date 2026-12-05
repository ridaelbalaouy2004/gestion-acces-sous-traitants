@extends('layouts.authenticated')

@section('pageTitle', 'Nouvelle liste groupée - Mon équipe')

@section('content')
    <section class="mx-auto max-w-4xl space-y-6">
        <div>
            <a href="{{ route('prestataire.companies.show', $company) }}" class="text-sm font-semibold text-blue-700 hover:text-blue-900">← Retour au dossier de l’entreprise</a>
            <h2 class="mt-3 text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">Gérer la liste du personnel</h2>
            <p class="mt-2 max-w-2xl text-sm text-slate-600">Les lignes restent en brouillon pendant la saisie et ne créent aucune fiche employé avant leur approbation par le Gestionnaire.</p>
            <p class="mt-2 text-sm text-slate-700">
                Entreprise : <span class="font-semibold">{{ $company->name }}</span>
                · Document lié : <span class="font-semibold">{{ $sourceDocumentLabel }}</span>
            </p>
        </div>

        @if ($errors->any())
            <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
                <p class="font-semibold">Le fichier ou le formulaire comporte une erreur :</p>
                <ul class="mt-2 list-inside list-disc">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid gap-5 md:grid-cols-2">
            <article class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div>
                    <h3 class="text-lg font-semibold text-slate-900">Saisie manuelle</h3>
                    <p class="mt-1 text-sm text-slate-600">Créez un brouillon puis ajoutez ou modifiez les lignes dans le tableau.</p>
                </div>
                <form method="POST" action="{{ route('prestataire.employees.bulk.store') }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="company_id" value="{{ $company->getKey() }}">
                    <input type="hidden" name="document_type" value="{{ $sourceDocumentType }}">
                    <p class="text-sm font-medium text-slate-700">{{ $company->name }}</p>
                    <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-700 px-4 text-sm font-semibold text-white transition hover:bg-blue-800">Créer le brouillon</button>
                </form>
            </article>

            <article class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div>
                    <h3 class="text-lg font-semibold text-slate-900">Importer un fichier Excel</h3>
                    <p class="mt-1 text-sm text-slate-600">Le fichier est vérifié puis ses lignes sont enregistrées en brouillon. L’import ne crée aucune fiche métier.</p>
                </div>
                <form method="POST" action="{{ route('prestataire.employees.bulk.import') }}" enctype="multipart/form-data" class="space-y-4">
                    @csrf
                    <input type="hidden" name="company_id" value="{{ $company->getKey() }}">
                    <input type="hidden" name="document_type" value="{{ $sourceDocumentType }}">
                    <p class="text-sm font-medium text-slate-700">{{ $company->name }}</p>
                    <div>
                        <label for="employee-excel" class="mb-1.5 block text-sm font-semibold text-slate-700">Fichier Excel (.xls ou .xlsx)</label>
                        <input id="employee-excel" name="file" type="file" accept=".xls,.xlsx" required class="block min-h-11 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-blue-50 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-blue-800">
                        <p class="mt-1 text-xs text-slate-500">Le tableau reprend les colonnes : {{ collect($definitions)->pluck('label')->join(', ') }}.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-700 px-4 text-sm font-semibold text-white transition hover:bg-blue-800">Analyser le fichier</button>
                        <a href="{{ route('prestataire.employees.bulk.template', ['company_id' => $company->getKey(), 'document_type' => $sourceDocumentType]) }}" class="text-sm font-semibold text-blue-700 hover:text-blue-900">Télécharger le modèle vierge</a>
                    </div>
                </form>
            </article>
        </div>
    </section>
@endsection
