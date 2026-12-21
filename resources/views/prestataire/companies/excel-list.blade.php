@extends('layouts.authenticated')

@section('pageTitle', 'Gestion des données Excel')

@section('content')
    @php
        $statusLabels = [
            'draft' => 'Brouillon',
            'pending' => 'En attente',
            'returned' => 'À corriger',
            'approved' => 'Approuvée',
            'removed' => 'Retirée',
        ];
    @endphp

    <section class="space-y-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <a href="{{ route('prestataire.companies.show', $company) }}" class="text-sm font-semibold text-blue-700 hover:text-blue-900">← Retour au dossier de l’entreprise</a>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <h2 class="text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">{{ $company->name }}</h2>
                    @include('shared.bulk-entry.status', ['status' => $batch->status])
                </div>
                <p class="mt-2 text-sm text-slate-600">{{ $document->displayLabel() }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('prestataire.companies.documents.versions.download', [$company, $document, $version]) }}" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-slate-300 bg-white px-3 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                    Télécharger le fichier original
                </a>
                <a href="{{ route('prestataire.companies.documents.excel.export', [$company, $document, $version, $batch]) }}" class="inline-flex min-h-10 items-center justify-center rounded-xl bg-blue-700 px-3 text-sm font-semibold text-white hover:bg-blue-800">
                    Télécharger Excel actualisé
                </a>
            </div>
        </div>

        @if (session('status'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status">{{ session('status') }}</div>
        @endif
        @if (session('excel-import-warning'))
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">{{ session('excel-import-warning') }}</div>
        @endif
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

        <div class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:grid-cols-2 xl:grid-cols-4">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Fichier Excel original</p>
                <p class="mt-1 break-all text-sm text-slate-800">{{ $version->file_name }}</p>
            </div>
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Version</p>
                <p class="mt-1 text-sm font-semibold text-slate-800">Version {{ $version->version }} · Lot #{{ $batch->getKey() }}</p>
            </div>
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Statut du document</p>
                <p class="mt-1 text-sm font-semibold text-slate-800">{{ $document->status === 'pending' ? 'En attente' : ($document->status === 'validated' ? 'Validé' : ($document->status === 'rejected' ? 'Rejeté' : 'Brouillon')) }}</p>
            </div>
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Lignes actives</p>
                <p class="mt-1 text-sm font-semibold text-slate-800">{{ $activeRowCount }}</p>
            </div>
        </div>

        <div class="rounded-2xl border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-900">
            Les changements sont enregistrés dans le lot et historisés. Le fichier original et la validation documentaire restent inchangés. Les lignes en attente ou approuvées sont verrouillées.
        </div>
        @if (! $canEditRows)
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
                Cette version n’est plus la version courante ou le document a déjà été traité. Les lignes sont consultables mais ne peuvent plus être modifiées ni soumises.
            </div>
        @endif

        <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-col gap-3 border-b border-slate-200 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                <div>
                    <h3 class="font-semibold text-slate-900">Données de la liste</h3>
                    <p class="mt-1 text-sm text-slate-600">{{ $definitions ? count($definitions) : 0 }} colonnes · {{ $activeRowCount }} ligne(s)</p>
                </div>
                @if ($canAddRows)
                    <button type="button" data-add-row class="inline-flex min-h-10 items-center justify-center rounded-xl border border-blue-200 bg-blue-50 px-3 text-sm font-semibold text-blue-800 hover:bg-blue-100">Ajouter une ligne</button>
                @endif
            </div>
            <form method="GET" action="{{ route('prestataire.companies.documents.excel.show', [$company, $document, $version, $batch]) }}" class="flex flex-wrap items-end gap-3 border-b border-slate-100 px-4 py-3 sm:px-5">
                <label class="min-w-60 flex-1 text-xs font-semibold text-slate-600">
                    Rechercher dans les lignes
                    <input type="search" name="q" value="{{ $search }}" maxlength="100" class="mt-1 min-h-10 w-full rounded-lg border border-slate-300 px-3 text-sm font-normal text-slate-900" placeholder="Nom, numéro, désignation…">
                </label>
                <button type="submit" class="inline-flex min-h-10 items-center rounded-xl border border-slate-300 px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50">Rechercher</button>
                @if ($search !== '')
                    <a href="{{ route('prestataire.companies.documents.excel.show', [$company, $document, $version, $batch]) }}" class="inline-flex min-h-10 items-center text-sm font-semibold text-blue-700 hover:text-blue-900">Effacer</a>
                @endif
            </form>

            @if ($canAddRows)
                <p data-row-limit-message hidden class="border-b border-amber-100 bg-amber-50 px-4 py-2 text-xs text-amber-900">Enregistrez les lignes affichées avant d’en ajouter d’autres sur cette page.</p>
            @endif

            <form method="POST" action="{{ route('prestataire.companies.documents.excel.rows.save', [$company, $document, $version, $batch]) }}" class="space-y-4 p-4 sm:p-5">
                @csrf
                @method('PUT')
                <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                <input type="hidden" name="q" value="{{ $search }}">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                        <thead class="bg-slate-50">
                            <tr>
                                <th scope="col" class="whitespace-nowrap px-3 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Ligne</th>
                                @foreach ($definitions as $definition)
                                    <th scope="col" class="whitespace-nowrap px-3 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $definition['label'] }}</th>
                                @endforeach
                                <th scope="col" class="whitespace-nowrap px-3 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Statut / motif</th>
                                <th scope="col" class="whitespace-nowrap px-3 py-3 text-right text-xs font-semibold uppercase tracking-wide text-slate-500">Actions</th>
                            </tr>
                        </thead>
                        <tbody data-row-list class="divide-y divide-slate-100">
                            @forelse ($rows as $row)
                                @php($isEditable = $canEditRows && in_array($row->status, ['draft', 'returned'], true))
                                <tr data-bulk-entry-row @if ($isEditable && old('rows.'.$row->id.'.delete')) hidden @endif>
                                    <td class="whitespace-nowrap px-3 py-3 align-top font-semibold text-slate-700">
                                        {{ $row->source_row_number ?: $row->getKey() }}
                                        @if ($isEditable)
                                            <input type="hidden" name="rows[{{ $row->getKey() }}][id]" value="{{ $row->getKey() }}">
                                            <input type="hidden" name="rows[{{ $row->getKey() }}][delete]" value="{{ old('rows.'.$row->id.'.delete', '0') }}" data-delete-flag>
                                        @endif
                                    </td>
                                    @foreach ($definitions as $field => $definition)
                                        <td class="min-w-44 px-3 py-3 align-top">
                                            @if ($isEditable)
                                                <label class="sr-only" for="row-{{ $row->getKey() }}-{{ $field }}">{{ $definition['label'] }} pour la ligne {{ $row->source_row_number ?: $row->getKey() }}</label>
                                                <input
                                                    id="row-{{ $row->getKey() }}-{{ $field }}"
                                                    name="rows[{{ $row->getKey() }}][{{ $field }}]"
                                                    value="{{ old('rows.'.$row->id.'.'.$field, $row->data[$field] ?? '') }}"
                                                    type="{{ in_array($field, ['commissioned_at', 'acquired_at'], true) ? 'date' : ($field === 'quantity' ? 'number' : 'text') }}"
                                                    @if ($field === 'quantity') min="1" max="1000000" @endif
                                                    class="min-h-10 w-full rounded-lg border border-slate-300 px-2.5 text-sm text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100"
                                                >
                                                @foreach ($rowErrors[$row->getKey()][$field] ?? [] as $message)
                                                    <p class="mt-1 max-w-56 text-xs text-red-700">{{ $message }}</p>
                                                @endforeach
                                            @else
                                                <span class="break-words text-slate-700">{{ filled($row->data[$field] ?? null) ? $row->data[$field] : '—' }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="min-w-52 px-3 py-3 align-top">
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
                                    <td class="whitespace-nowrap px-3 py-3 text-right align-top">
                                        @if ($isEditable)
                                            <button type="button" data-edit-row class="text-sm font-semibold text-blue-700 hover:text-blue-900">Modifier</button>
                                            <span class="px-1 text-slate-300">·</span>
                                            <button type="button" data-remove-row class="text-sm font-semibold text-red-700 hover:text-red-900">Supprimer</button>
                                        @elseif ($row->status === 'approved')
                                            <span class="text-xs font-medium text-emerald-700">Définitive</span>
                                        @else
                                            <span class="text-xs text-slate-500">Verrouillée</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ count($definitions) + 3 }}" class="px-4 py-10 text-center text-sm text-slate-500">Aucune ligne trouvée pour cette recherche.</td>
                                </tr>
                            @endforelse
                            @if ($canAddRows)
                                @foreach (old('new_rows', []) as $index => $oldNewRow)
                                <tr data-bulk-entry-row data-new-row>
                                    <td class="px-3 py-3 align-top text-sm text-slate-500">Nouvelle</td>
                                    @foreach ($definitions as $field => $definition)
                                        <td class="min-w-44 px-3 py-3 align-top">
                                            <label class="sr-only" for="new-row-{{ $index }}-{{ $field }}">{{ $definition['label'] }} nouvelle ligne</label>
                                            <input id="new-row-{{ $index }}-{{ $field }}" name="new_rows[{{ $index }}][{{ $field }}]" value="{{ $oldNewRow[$field] ?? '' }}" type="{{ in_array($field, ['commissioned_at', 'acquired_at'], true) ? 'date' : ($field === 'quantity' ? 'number' : 'text') }}" @if ($field === 'quantity') min="1" max="1000000" @endif class="min-h-10 w-full rounded-lg border border-slate-300 px-2.5 text-sm text-slate-900">
                                        </td>
                                    @endforeach
                                    <td class="px-3 py-3 text-sm text-slate-500">Brouillon</td>
                                    <td class="px-3 py-3 text-right"><button type="button" data-remove-row class="text-sm font-semibold text-red-700 hover:text-red-900">Retirer</button></td>
                                </tr>
                                @endforeach
                            @endif
                        </tbody>
                        @if ($canAddRows)
                            <template data-row-template>
                                <tr data-bulk-entry-row data-new-row>
                                    <td class="px-3 py-3 align-top text-sm text-slate-500">Nouvelle</td>
                                    @foreach ($definitions as $field => $definition)
                                        <td class="min-w-44 px-3 py-3 align-top">
                                            <label for="new-row-__INDEX__-{{ $field }}" class="sr-only">{{ $definition['label'] }} nouvelle ligne</label>
                                            <input id="new-row-__INDEX__-{{ $field }}" name="new_rows[__INDEX__][{{ $field }}]" type="{{ in_array($field, ['commissioned_at', 'acquired_at'], true) ? 'date' : ($field === 'quantity' ? 'number' : 'text') }}" @if ($field === 'quantity') min="1" max="1000000" @endif class="min-h-10 w-full rounded-lg border border-slate-300 px-2.5 text-sm text-slate-900">
                                        </td>
                                    @endforeach
                                    <td class="px-3 py-3 text-sm text-slate-500">Brouillon</td>
                                    <td class="px-3 py-3 text-right"><button type="button" data-remove-row class="text-sm font-semibold text-red-700 hover:text-red-900">Retirer</button></td>
                                </tr>
                            </template>
                        @endif
                    </table>
                </div>

                @if ($rows->hasPages())
                    <div class="rounded-xl border border-slate-200 px-4 py-3">{{ $rows->links() }}</div>
                @endif

                @if ($editableRowCount > 0 || $canAddRows)
                    <div class="flex flex-wrap justify-end gap-3">
                        <button type="submit" name="action" value="save" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-300 bg-white px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50">Enregistrer</button>
                        @if ($editableRowCount > 0)
                            <button type="submit" name="action" value="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-700 px-4 text-sm font-semibold text-white hover:bg-blue-800">Soumettre les lignes au Gestionnaire</button>
                        @endif
                    </div>
                @endif
            </form>
        </div>
    </section>

    @if ($canAddRows)
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const list = document.querySelector('[data-row-list]');
                const template = document.querySelector('[data-row-template]');
                const addButton = document.querySelector('[data-add-row]');
                const limitMessage = document.querySelector('[data-row-limit-message]');
                let nextIndex = {{ count(old('new_rows', [])) }};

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
                    const editButton = event.target.closest('[data-edit-row]');

                    if (editButton) {
                        editButton.closest('[data-bulk-entry-row]')
                            .querySelector('input:not([type="hidden"])')
                            ?.focus();

                        return;
                    }

                    const button = event.target.closest('[data-remove-row]');

                    if (!button) {
                        return;
                    }

                    if (!window.confirm('Supprimer cette ligne ? Son historique sera conservé.')) {
                        return;
                    }

                    const row = button.closest('[data-bulk-entry-row]');

                    if (row.matches('[data-new-row]')) {
                        row.remove();

                        return;
                    }

                    row.querySelector('[data-delete-flag]').value = '1';
                    row.hidden = true;
                });
            });
        </script>
    @endif
@endsection
