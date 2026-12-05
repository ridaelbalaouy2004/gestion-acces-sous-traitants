@extends('layouts.authenticated')

@section('pageTitle', 'Liste Mon équipe')

@section('content')
    @php
        $canAddRows = $batch->status === 'draft';
    @endphp
    <section class="space-y-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <a href="{{ route('prestataire.companies.show', $batch->company) }}" class="text-sm font-semibold text-blue-700 hover:text-blue-900">← Retour au dossier de l’entreprise</a>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <h2 class="text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">{{ $batch->company->name }}</h2>
                    @include('shared.bulk-entry.status', ['status' => $batch->status])
                </div>
                <p class="mt-2 text-sm text-slate-600">
                    {{ $batch->source === 'excel' ? 'Import Excel' : 'Saisie manuelle' }}
                    @if (filled($batch->source_file_name))
                        · {{ $batch->source_file_name }}
                    @endif
                    · {{ $activeRowCount }} ligne(s)
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('prestataire.employees.bulk.export', $batch) }}" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-slate-300 bg-white px-3 text-sm font-semibold text-slate-700 hover:bg-slate-50">Exporter la liste</a>
                @if ($hasApprovedRows)
                    <a href="{{ route('prestataire.employees.bulk.export-approved', $batch) }}" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-emerald-300 bg-emerald-50 px-3 text-sm font-semibold text-emerald-800 hover:bg-emerald-100">Exporter les lignes approuvées</a>
                @endif
            </div>
        </div>

        <div class="rounded-2xl border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-900">
            Les lignes soumises restent en attente de revue. Seule l’approbation individuelle du Gestionnaire crée une fiche employé définitive.
        </div>

        @if ($errors->any())
            <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
                <p class="font-semibold">Certaines lignes doivent être corrigées :</p>
                <ul class="mt-2 list-inside list-disc">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('prestataire.employees.bulk.rows.save', $batch) }}" class="space-y-4">
            @csrf
            @method('PUT')
            <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
            <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-col gap-3 border-b border-slate-100 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                    <div>
                        <h3 class="font-semibold text-slate-900">Aperçu et lignes de saisie</h3>
                        <p class="mt-1 text-sm text-slate-500">Les erreurs sont affichées sous le champ concerné. Les lignes en attente ou approuvées sont verrouillées.</p>
                    </div>
                    @if ($canAddRows)
                        <button type="button" data-add-row class="inline-flex min-h-10 items-center justify-center rounded-xl border border-blue-200 bg-blue-50 px-3 text-sm font-semibold text-blue-800 hover:bg-blue-100">Ajouter une ligne</button>
                    @endif
                </div>
                @if ($canAddRows)
                    <p data-row-limit-message hidden class="border-b border-amber-100 bg-amber-50 px-4 py-2 text-xs text-amber-900">Enregistrez les lignes affichées avant d’en ajouter d’autres sur cette page.</p>
                @endif
                <div class="overflow-x-auto">
                    <table class="min-w-[900px] divide-y divide-slate-200 text-left">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">#</th>
                                @foreach ($definitions as $definition)
                                    <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $definition['label'] }}</th>
                                @endforeach
                                <th class="px-4 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Statut / historique</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-slate-500">Action</th>
                            </tr>
                        </thead>
                        <tbody data-row-list class="divide-y divide-slate-100">
                            @foreach ($rows as $index => $row)
                                @php($isEditable = in_array($row->status, ['draft', 'returned'], true))
                                <tr data-bulk-entry-row @if ($isEditable && old('rows.'.$index.'.delete')) hidden @endif>
                                    <td class="px-4 py-4 align-top text-sm text-slate-500">
                                        {{ $row->source_row_number ?: $rows->firstItem() + $index }}
                                        @if ($isEditable)
                                            <input type="hidden" name="rows[{{ $index }}][id]" value="{{ $row->id }}">
                                            <input type="hidden" name="rows[{{ $index }}][delete]" value="0" data-delete-flag>
                                        @endif
                                    </td>
                                    @if ($isEditable)
                                        @foreach (array_keys($definitions) as $field)
                                            <td class="px-4 py-3 align-top">
                                                <input
                                                    name="rows[{{ $index }}][{{ $field }}]"
                                                    value="{{ old('rows.'.$index.'.'.$field, $row->data[$field] ?? '') }}"
                                                    maxlength="{{ $field === 'position' ? 255 : ($field === 'last_name' || $field === 'first_name' ? 100 : 50) }}"
                                                    class="min-h-10 w-44 rounded-lg border border-slate-300 px-2.5 text-sm text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100"
                                                    aria-label="{{ $definitions[$field]['label'] }} pour la ligne {{ $index + 1 }}"
                                                >
                                                @foreach ($rowErrors[$row->id][$field] ?? [] as $message)
                                                    <p class="mt-1 max-w-48 text-xs text-red-700">{{ $message }}</p>
                                                @endforeach
                                            </td>
                                        @endforeach
                                    @else
                                        @foreach (array_keys($definitions) as $field)
                                            <td class="px-4 py-4 align-top text-sm text-slate-700">{{ $row->data[$field] ?? '—' }}</td>
                                        @endforeach
                                    @endif
                                    <td class="min-w-52 px-4 py-4 align-top">
                                        @include('shared.bulk-entry.status', ['status' => $row->status])
                                        @if (filled($row->return_reason))
                                            <p class="mt-2 max-w-64 whitespace-pre-wrap rounded-lg bg-amber-50 px-2.5 py-2 text-xs text-amber-900"><span class="font-semibold">Motif de retour :</span> {{ $row->return_reason }}</p>
                                        @endif
                                        @if ($row->history->isNotEmpty())
                                            <details class="mt-2">
                                                <summary class="cursor-pointer text-xs font-semibold text-blue-700">Historique ({{ $row->history->count() }})</summary>
                                                <ol class="mt-2 space-y-2 text-xs text-slate-600">
                                                    @foreach ($row->history as $entry)
                                                        <li class="border-l-2 border-slate-200 pl-2">
                                                            <span class="font-semibold">{{ $entry->user?->name ?? 'Utilisateur' }}</span>
                                                            · {{ str_replace('_', ' ', $entry->action) }}
                                                            · {{ $entry->created_at?->format('d/m/Y H:i') }}
                                                            @if (filled($entry->reason))
                                                                <span class="block whitespace-pre-wrap">{{ $entry->reason }}</span>
                                                            @endif
                                                        </li>
                                                    @endforeach
                                                </ol>
                                            </details>
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 text-right align-top">
                                        @if ($isEditable)
                                            <button type="button" data-remove-row class="text-sm font-semibold text-red-700 hover:text-red-900">Supprimer</button>
                                        @elseif ($row->status === 'approved')
                                            <span class="text-xs font-medium text-emerald-700">Définitive</span>
                                        @else
                                            <span class="text-xs text-slate-500">Verrouillée</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <template data-row-template>
                    <tr data-bulk-entry-row>
                        <td class="px-4 py-4 align-top text-sm text-slate-500">
                            Nouvelle
                            <input type="hidden" name="rows[__INDEX__][delete]" value="0" data-delete-flag>
                        </td>
                        @foreach (array_keys($definitions) as $field)
                            <td class="px-4 py-3 align-top">
                                <input name="rows[__INDEX__][{{ $field }}]" maxlength="{{ $field === 'position' ? 255 : ($field === 'last_name' || $field === 'first_name' ? 100 : 50) }}" class="min-h-10 w-44 rounded-lg border border-slate-300 px-2.5 text-sm text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100" aria-label="{{ $definitions[$field]['label'] }} nouvelle ligne">
                            </td>
                        @endforeach
                        <td class="px-4 py-4 text-sm text-slate-500">Brouillon</td>
                        <td class="px-4 py-4 text-right"><button type="button" data-remove-row class="text-sm font-semibold text-red-700 hover:text-red-900">Supprimer</button></td>
                    </tr>
                </template>
                @if ($activeRowCount === 0)
                    <p class="px-5 py-8 text-center text-sm text-slate-500">Aucune ligne. Utilisez « Ajouter une ligne » ou importez un fichier Excel.</p>
                @endif
            </div>

            @if ($rows->hasPages())
                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">{{ $rows->links() }}</div>
            @endif

            @if ($editableRowCount > 0 || $canAddRows)
                <div class="flex flex-wrap justify-end gap-3">
                    <button type="submit" name="action" value="save" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-300 bg-white px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50">Enregistrer le brouillon</button>
                    @if ($editableRowCount > 0)
                        <button type="submit" name="action" value="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-700 px-4 text-sm font-semibold text-white hover:bg-blue-800">Soumettre les lignes au Gestionnaire</button>
                    @endif
                </div>
            @endif
        </form>
    </section>

    @if ($editableRowCount > 0 || $canAddRows)
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const list = document.querySelector('[data-row-list]');
                const template = document.querySelector('[data-row-template]');
                const addButton = document.querySelector('[data-add-row]');
                const limitMessage = document.querySelector('[data-row-limit-message]');
                let nextIndex = {{ $batch->rows->count() }};

                addButton?.addEventListener('click', () => {
                    if (list.querySelectorAll('tr[data-bulk-entry-row]').length >= 100) {
                        addButton.disabled = true;
                        limitMessage.hidden = false;

                        return;
                    }

                    const row = template.content.firstElementChild.cloneNode(true);
                    row.innerHTML = row.innerHTML.replace(/__INDEX__/g, String(nextIndex++));
                    list.appendChild(row);
                });

                list?.addEventListener('click', (event) => {
                    const button = event.target.closest('[data-remove-row]');

                    if (!button) {
                        return;
                    }

                    const row = button.closest('[data-bulk-entry-row]');
                    const deleteFlag = row.querySelector('[data-delete-flag]');
                    deleteFlag.value = '1';
                    row.hidden = true;
                });
            });
        </script>
    @endif
@endsection
