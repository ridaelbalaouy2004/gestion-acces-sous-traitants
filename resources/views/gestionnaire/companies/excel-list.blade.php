@extends('layouts.authenticated')

@section('pageTitle', 'Revue Gestionnaire de la liste Excel')

@section('content')
    @php
        $statusLabels = [
            'draft' => 'Brouillon',
            'pending' => 'En attente',
            'in_review' => 'En revue',
            'returned' => 'À corriger',
            'approved' => 'Approuvée',
            'validated' => 'Validée',
            'rejected' => 'Rejetée',
            'removed' => 'Retirée',
        ];
        $statusClasses = [
            'draft' => 'border-slate-200 bg-slate-100 text-slate-700',
            'pending' => 'border-amber-200 bg-amber-50 text-amber-800',
            'in_review' => 'border-amber-200 bg-amber-50 text-amber-800',
            'returned' => 'border-orange-200 bg-orange-50 text-orange-800',
            'approved' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
            'validated' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
            'rejected' => 'border-red-200 bg-red-50 text-red-800',
            'removed' => 'border-slate-200 bg-slate-100 text-slate-700',
        ];
    @endphp

    <section class="space-y-6">
        @if (! $company->is_active)
            <div class="rounded-xl border border-slate-300 bg-slate-100 px-4 py-3 text-sm font-medium text-slate-700" role="status">
                Entreprise désactivée : les validations et rejets sont suspendus. Réactivez l'entreprise pour reprendre ces opérations.
            </div>
        @endif
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <a href="{{ route('gestionnaire.companies.show', $company) }}" class="text-sm font-semibold text-blue-700 hover:text-blue-900">← Retour au dossier de l’entreprise</a>
                <h2 class="mt-3 text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">{{ $company->name }}</h2>
                <p class="mt-2 text-sm text-slate-600">{{ $document->displayLabel() }}</p>
            </div>
            @if ($canDownload)
                <a href="{{ route('gestionnaire.companies.documents.download', [$company, $document]) }}" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-slate-300 bg-white px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Télécharger le fichier Excel original
                </a>
            @endif
        </div>

        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
                <p class="font-semibold">La ligne n’a pas pu être enregistrée :</p>
                <ul class="mt-2 list-inside list-disc">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:grid-cols-3">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Fichier Excel</p>
                <p class="mt-1 break-all text-sm text-slate-800">{{ $document->file_name ?: 'Aucun fichier' }}</p>
                @if ($document->currentVersion)
                    <p class="mt-1 text-xs text-slate-500">Version {{ $document->currentVersion->version }}</p>
                @endif
            </div>
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Statut du document</p>
                <p class="mt-1 text-sm font-semibold text-slate-800">{{ $document->status === 'pending' ? 'En attente' : ($document->status === 'validated' ? 'Validé' : ($document->status === 'rejected' ? 'Rejeté' : 'Brouillon')) }}</p>
            </div>
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Lignes affichées</p>
                <p class="mt-1 text-sm font-semibold text-slate-800">{{ $activeRowCount }}</p>
            </div>
        </div>

        <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-200 px-4 py-4 sm:px-5">
                <h3 class="font-semibold text-slate-900">Contenu de la liste</h3>
                <p class="mt-1 text-sm text-slate-600">Les corrections et retraits de lignes ne valident pas le document ni les lignes.</p>
                @if ($canSelectRows && $rows->getCollection()->contains(fn (array $entry): bool => ! empty($entry['selectable'])))
                    <form id="bulk-row-actions" method="POST" action="{{ route($canApprove ? 'gestionnaire.companies.documents.excel.review.rows.approve-selected' : 'gestionnaire.companies.documents.excel.review.rows.return-selected', [$company, $document]) }}" class="mt-4 flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
                        @csrf
                        <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                        <label class="inline-flex min-h-10 items-center gap-2 text-sm font-semibold text-slate-700">
                            <input type="checkbox" data-select-all class="size-4 rounded border-slate-300 text-blue-700 focus:ring-blue-600">
                            Tout sélectionner
                        </label>
                        @if ($canReturn)
                            <label class="flex min-w-56 flex-1 flex-col gap-1 text-xs font-semibold text-slate-600">
                                Motif du retour groupé
                                <textarea name="reason" data-bulk-return-reason rows="2" maxlength="5000" placeholder="Motif obligatoire pour retourner les lignes" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm font-normal text-slate-900"></textarea>
                            </label>
                        @endif
                        <div class="flex flex-wrap gap-2">
                            @if ($canApprove)
                                <button type="submit" data-bulk-action="approve" formaction="{{ route('gestionnaire.companies.documents.excel.review.rows.approve-selected', [$company, $document]) }}" class="inline-flex min-h-10 items-center justify-center rounded-lg bg-emerald-700 px-3 text-sm font-semibold text-white hover:bg-emerald-800">Valider la sélection</button>
                            @endif
                            @if ($canReturn)
                                <button type="submit" data-bulk-action="return" formaction="{{ route('gestionnaire.companies.documents.excel.review.rows.return-selected', [$company, $document]) }}" class="inline-flex min-h-10 items-center justify-center rounded-lg bg-amber-700 px-3 text-sm font-semibold text-white hover:bg-amber-800">Retourner la sélection</button>
                            @endif
                        </div>
                    </form>
                @endif
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50">
                        <tr>
                            <th scope="col" class="whitespace-nowrap px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-600">Ligne</th>
                            @foreach ($definitions as $definition)
                                <th scope="col" class="whitespace-nowrap px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-600">{{ $definition['label'] }}</th>
                            @endforeach
                            <th scope="col" class="whitespace-nowrap px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-600">Statut</th>
                            <th scope="col" class="min-w-52 px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-600">Motif de retour</th>
                            <th scope="col" class="min-w-52 px-3 py-3 text-left text-xs font-semibold uppercase tracking-wide text-slate-600">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($rows as $entry)
                            @php
                                $status = $entry['status'];
                                $legacy = $entry['source'] === 'legacy';
                            @endphp
                            <tr class="align-top">
                                <td class="whitespace-nowrap px-3 py-3 font-semibold text-slate-700">
                                    @if ($canSelectRows && ! $legacy && $entry['selectable'])
                                        <input type="checkbox" form="bulk-row-actions" name="row_ids[]" value="{{ $entry['id'] }}" data-row-select aria-label="Sélectionner la ligne {{ $entry['line_number'] }}" class="mr-2 size-4 rounded border-slate-300 text-blue-700 focus:ring-blue-600">
                                    @endif
                                    {{ $entry['line_number'] }}
                                    @if (filled($entry['source_file_name']))
                                        <p class="mt-1 max-w-48 whitespace-normal text-xs font-normal text-slate-500">
                                            {{ $entry['source_file_name'] }}
                                            @if ($entry['source_version'])
                                                · version {{ $entry['source_version'] }}
                                            @endif
                                        </p>
                                        @if ($canDownload && $entry['source_version_id'])
                                            <a href="{{ route('gestionnaire.companies.documents.versions.download', [$company, $document, $entry['source_version_id']]) }}" class="mt-1 inline-block text-xs font-semibold text-blue-700 hover:text-blue-900">Télécharger cette version</a>
                                        @endif
                                    @endif
                                </td>
                                @foreach ($definitions as $field => $definition)
                                    <td class="max-w-64 px-3 py-3 text-slate-700">
                                        <span class="break-words">{{ filled($entry['data'][$field] ?? null) ? $entry['data'][$field] : '—' }}</span>
                                    </td>
                                @endforeach
                                <td class="whitespace-nowrap px-3 py-3">
                                    <span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold {{ $statusClasses[$status] ?? 'border-slate-200 bg-slate-100 text-slate-700' }}">
                                        {{ $statusLabels[$status] ?? ucfirst($status) }}
                                    </span>
                                </td>
                                <td class="max-w-64 whitespace-pre-wrap px-3 py-3 text-sm text-amber-900">{{ $entry['return_reason'] ?: '—' }}</td>
                                <td class="px-3 py-3">
                                    <div class="flex min-w-48 flex-col items-start gap-2">
                                        @if ($canEdit && ($legacy || ($entry['current_batch'] && in_array($status, ['draft', 'pending', 'returned'], true))))
                                            <details class="w-full">
                                                <summary class="cursor-pointer text-sm font-semibold text-blue-700 hover:text-blue-900">Modifier</summary>
                                                <form method="POST" action="{{ $legacy
                                                    ? route('gestionnaire.companies.documents.excel.review.legacy.update', [$company, $document, $entry['id']])
                                                    : route('gestionnaire.companies.documents.excel.review.rows.update', [$company, $document, $entry['batch_id'], $entry['id']]) }}" class="mt-2 space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3">
                                                    @csrf
                                                    @method('PUT')
                                                    <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                                                    @foreach ($definitions as $field => $definition)
                                                        <label class="block text-xs font-semibold text-slate-600">
                                                            {{ $definition['label'] }}
                                                            <input
                                                                name="data[{{ $field }}]"
                                                                value="{{ $entry['data'][$field] ?? '' }}"
                                                                @required($definition['required'])
                                                                type="{{ in_array($field, ['commissioned_at', 'acquired_at'], true) ? 'date' : ($field === 'quantity' ? 'number' : 'text') }}"
                                                                class="mt-1 min-h-9 w-full rounded-lg border border-slate-300 bg-white px-2.5 text-sm font-normal text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100"
                                                            >
                                                        </label>
                                                    @endforeach
                                                    <button type="submit" class="inline-flex min-h-9 items-center rounded-lg bg-blue-700 px-3 text-xs font-semibold text-white hover:bg-blue-800">Enregistrer sans valider</button>
                                                </form>
                                            </details>
                                        @endif

                                        @if ($canApprove && ! $legacy && $entry['selectable'])
                                            <form method="POST" action="{{ route('gestionnaire.companies.documents.excel.review.rows.approve', [$company, $document, $entry['batch_id'], $entry['id']]) }}">
                                                @csrf
                                                <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                                                <button type="submit" @disabled(! $company->is_active) class="text-sm font-semibold text-emerald-700 hover:text-emerald-900 disabled:cursor-not-allowed disabled:text-slate-400">Approuver la ligne</button>
                                            </form>
                                        @endif
                                        @if ($canReturn && ! $legacy && $entry['selectable'])
                                            <form method="POST" action="{{ route('gestionnaire.companies.documents.excel.review.rows.return', [$company, $document, $entry['batch_id'], $entry['id']]) }}" class="flex flex-col gap-2">
                                                @csrf
                                                <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                                                <label for="reason-{{ $entry['source'] }}-{{ $entry['id'] }}" class="sr-only">Motif obligatoire du retour</label>
                                                <textarea id="reason-{{ $entry['source'] }}-{{ $entry['id'] }}" name="reason" required maxlength="5000" rows="2" @disabled(! $company->is_active) placeholder="Motif obligatoire du retour" class="w-full rounded-lg border border-slate-300 px-2.5 py-2 text-xs text-slate-900 disabled:bg-slate-100"></textarea>
                                                <button type="submit" @disabled(! $company->is_active) class="self-start text-sm font-semibold text-amber-800 hover:text-amber-950 disabled:cursor-not-allowed disabled:text-slate-400">Retourner la ligne</button>
                                            </form>
                                        @endif

                                        @if ($canEdit && $legacy)
                                            <form method="POST" action="{{ route('gestionnaire.companies.documents.excel.review.legacy.remove', [$company, $document, $entry['id']]) }}" data-confirm="Retirer cette ligne uniquement de la liste Excel ? La fiche métier et son historique seront conservés.">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">Retirer de cette liste</button>
                                            </form>
                                        @elseif ($canEdit && ! $legacy && $entry['current_batch'] && in_array($status, ['draft', 'pending', 'returned'], true))
                                            <form method="POST" action="{{ route('gestionnaire.companies.documents.excel.review.rows.remove', [$company, $document, $entry['batch_id'], $entry['id']]) }}" data-confirm="Retirer cette ligne de la revue ? Son historique sera conservé.">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">Retirer de la revue</button>
                                            </form>
                                        @endif
                                        @if (! $legacy && ! $entry['current_batch'] && $status === 'pending')
                                            <span class="text-xs font-medium text-slate-500">Version remplacée — aucune action disponible</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                            @if ($entry['history']->isNotEmpty())
                                <tr>
                                    <td colspan="{{ count($definitions) + 4 }}" class="px-3 pb-3 pt-0">
                                        <details class="text-xs text-slate-600">
                                            <summary class="cursor-pointer font-semibold text-blue-700">Historique ({{ $entry['history']->count() }})</summary>
                                            <ol class="mt-2 space-y-2">
                                                @foreach ($entry['history'] as $history)
                                                    <li class="rounded-lg bg-slate-50 px-3 py-2">
                                                        <p><span class="font-semibold">{{ $history->user?->name ?? 'Utilisateur' }}</span> · {{ str_replace('_', ' ', $history->action) }} · {{ $history->created_at?->format('d/m/Y H:i') }}</p>
                                                        @if (filled($history->reason))
                                                            <p class="mt-1 whitespace-pre-wrap">{{ $history->reason }}</p>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ol>
                                        </details>
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="{{ count($definitions) + 4 }}" class="px-4 py-10 text-center text-sm text-slate-500">Aucune ligne importée ou soumise n’est disponible pour ce document.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($rows->hasPages())
                <div class="border-t border-slate-200 px-4 py-3">{{ $rows->links() }}</div>
            @endif
        </div>

        @if ($canAddRows)
            <details class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                <summary class="cursor-pointer font-semibold text-slate-900">Ajouter une ligne à la revue</summary>
                <p class="mt-2 text-sm text-slate-600">La nouvelle ligne sera créée en attente de revue. Le statut du document ne change pas.</p>
                <form method="POST" action="{{ route('gestionnaire.companies.documents.excel.review.rows.add', [$company, $document]) }}" class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @csrf
                    <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                    @foreach ($definitions as $field => $definition)
                        <label class="block text-xs font-semibold text-slate-600">
                            {{ $definition['label'] }}
                            <input
                                name="{{ $field }}"
                                value="{{ old($field) }}"
                                @required($definition['required'])
                                type="{{ in_array($field, ['commissioned_at', 'acquired_at'], true) ? 'date' : ($field === 'quantity' ? 'number' : 'text') }}"
                                class="mt-1 min-h-10 w-full rounded-lg border border-slate-300 px-2.5 text-sm font-normal text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100"
                            >
                        </label>
                    @endforeach
                    <div class="flex items-end">
                        <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-xl bg-blue-700 px-4 text-sm font-semibold text-white hover:bg-blue-800">Ajouter à la revue</button>
                    </div>
                </form>
            </details>
        @endif
        @if ($canSelectRows)
            <script>
                document.addEventListener('DOMContentLoaded', () => {
                    const form = document.getElementById('bulk-row-actions');
                    const selectAll = form?.querySelector('[data-select-all]');
                    const rowSelections = Array.from(document.querySelectorAll('[data-row-select]'));
                    const returnReason = form?.querySelector('[data-bulk-return-reason]');

                    if (!form || !selectAll || rowSelections.length === 0) {
                        return;
                    }

                    const syncSelection = () => {
                        const selectedCount = rowSelections.filter((checkbox) => checkbox.checked).length;
                        selectAll.checked = selectedCount === rowSelections.length;
                        selectAll.indeterminate = selectedCount > 0 && selectedCount < rowSelections.length;
                    };

                    selectAll.addEventListener('change', () => {
                        rowSelections.forEach((checkbox) => {
                            checkbox.checked = selectAll.checked;
                        });
                        syncSelection();
                    });
                    rowSelections.forEach((checkbox) => checkbox.addEventListener('change', syncSelection));
                    form.addEventListener('click', (event) => {
                        const actionButton = event.target.closest('[data-bulk-action]');

                        if (returnReason) {
                            returnReason.required = actionButton?.dataset.bulkAction === 'return';
                        }
                    });
                });
            </script>
        @endif
    </section>
@endsection
