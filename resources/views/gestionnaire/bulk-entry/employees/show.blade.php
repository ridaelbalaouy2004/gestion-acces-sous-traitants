@extends('layouts.authenticated')

@section('pageTitle', 'Revue d’une liste Mon équipe')

@section('content')
    @php
        $activeRows = $batch->rows;
        $canAddRows = $canEdit && in_array($batch->status, ['pending', 'returned'], true);
    @endphp
    <section class="space-y-6">
        @if (! $batch->company->is_active)
            <div class="rounded-xl border border-slate-300 bg-slate-100 px-4 py-3 text-sm font-medium text-slate-700" role="status">
                Entreprise désactivée : les validations et rejets sont suspendus. Réactivez l'entreprise pour reprendre ces opérations.
            </div>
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
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <a href="{{ route('gestionnaire.delegated.companies.show', [$batch->company->prestataire, $batch->company]) }}" class="text-sm font-semibold text-blue-700 hover:text-blue-900">← Retour au dossier de l’entreprise</a>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <h2 class="text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">{{ $batch->company->name }}</h2>
                    @include('shared.bulk-entry.status', ['status' => $batch->status])
                </div>
                <p class="mt-2 text-sm text-slate-600">{{ $batch->company->prestataire->name }} · {{ $batch->source === 'excel' ? 'Import Excel' : 'Saisie manuelle' }} · {{ $activeRowCount }} ligne(s)</p>
            </div>
            @if ($canDownload)
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('gestionnaire.employees.bulk.export', $batch) }}" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-slate-300 bg-white px-3 text-sm font-semibold text-slate-700 hover:bg-slate-50">Exporter la liste</a>
                    @if ($hasApprovedRows)
                        <a href="{{ route('gestionnaire.employees.bulk.export-approved', $batch) }}" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-emerald-300 bg-emerald-50 px-3 text-sm font-semibold text-emerald-800 hover:bg-emerald-100">Exporter les lignes approuvées</a>
                    @endif
                </div>
            @endif
        </div>

        <div class="rounded-2xl border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-900">
            Chaque ligne est traitée indépendamment. L’approbation crée une fiche employé en brouillon avec ses documents habituels non validés.
        </div>

        @foreach ($activeRows as $row)
            @php($fieldErrors = $rowErrors[$row->id] ?? [])
            <article class="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="font-semibold text-slate-900">Ligne {{ $row->source_row_number ?: $rows->firstItem() + $loop->index }}</h3>
                        @include('shared.bulk-entry.status', ['status' => $row->status])
                    </div>
                    @if (filled($row->return_reason))
                        <p class="w-full rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900"><span class="font-semibold">Motif de retour :</span> {{ $row->return_reason }}</p>
                    @endif
                </div>

                @if ($canEdit && $row->status === 'pending')
                    <form method="POST" action="{{ route('gestionnaire.employees.bulk.rows.update', ['batch' => $batch, 'row' => $row, 'page' => $rows->currentPage()]) }}" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                        @foreach ($definitions as $field => $definition)
                            <div>
                                <label for="row-{{ $row->id }}-{{ $field }}" class="mb-1.5 block text-xs font-semibold text-slate-600">{{ $definition['label'] }}</label>
                                <input id="row-{{ $row->id }}-{{ $field }}" name="rows[{{ $row->id }}][{{ $field }}]" value="{{ old('rows.'.$row->id.'.'.$field, $row->data[$field] ?? '') }}" @required($definition['required']) maxlength="{{ $field === 'position' ? 255 : ($field === 'last_name' || $field === 'first_name' ? 100 : 50) }}" class="min-h-10 w-full rounded-lg border border-slate-300 px-2.5 text-sm text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
                                @foreach ($fieldErrors[$field] ?? [] as $message)
                                    <p class="mt-1 text-xs text-red-700">{{ $message }}</p>
                                @endforeach
                            </div>
                        @endforeach
                        <div class="flex items-end">
                            <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-blue-200 bg-blue-50 px-3 text-sm font-semibold text-blue-800 hover:bg-blue-100">Enregistrer la correction</button>
                        </div>
                    </form>
                @else
                    <dl class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                        @foreach ($definitions as $field => $definition)
                            <div>
                                <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $definition['label'] }}</dt>
                                <dd class="mt-1 break-words text-sm text-slate-800">{{ $row->data[$field] ?? '—' }}</dd>
                                @foreach ($fieldErrors[$field] ?? [] as $message)
                                    <p class="mt-1 text-xs text-red-700">{{ $message }}</p>
                                @endforeach
                            </div>
                        @endforeach
                    </dl>
                @endif

                @if ($canApprove && $row->status === 'pending')
                    <div class="flex flex-wrap items-start gap-3 border-t border-slate-100 pt-4">
                        <form method="POST" action="{{ route('gestionnaire.employees.bulk.rows.approve', ['batch' => $batch, 'row' => $row, 'page' => $rows->currentPage()]) }}">
                            @csrf
                            <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                            <button type="submit" @disabled($fieldErrors !== [] || ! $batch->company->is_active) class="inline-flex min-h-10 items-center justify-center rounded-xl bg-emerald-700 px-4 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">Approuver la ligne</button>
                        </form>
                        @if ($canReturn)
                            <form method="POST" action="{{ route('gestionnaire.employees.bulk.rows.return', ['batch' => $batch, 'row' => $row, 'page' => $rows->currentPage()]) }}" class="flex min-w-64 flex-1 flex-wrap items-center gap-2">
                                @csrf
                                <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                                <label for="return-reason-{{ $row->id }}" class="sr-only">Motif du retour</label>
                                <input id="return-reason-{{ $row->id }}" name="reason" required maxlength="5000" @disabled(! $batch->company->is_active) placeholder="Motif obligatoire du retour" class="min-h-10 min-w-56 flex-1 rounded-xl border border-slate-300 px-3 text-sm text-slate-900 disabled:bg-slate-100">
                                <button type="submit" @disabled(! $batch->company->is_active) class="inline-flex min-h-10 items-center justify-center rounded-xl border border-amber-300 bg-amber-50 px-4 text-sm font-semibold text-amber-900 hover:bg-amber-100 disabled:cursor-not-allowed disabled:border-slate-300 disabled:bg-slate-100 disabled:text-slate-500">Retourner</button>
                            </form>
                        @endif
                    </div>
                @elseif ($canReturn && $row->status === 'pending')
                    <form method="POST" action="{{ route('gestionnaire.employees.bulk.rows.return', ['batch' => $batch, 'row' => $row, 'page' => $rows->currentPage()]) }}" class="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-4">
                        @csrf
                        <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                        <label for="return-reason-{{ $row->id }}" class="sr-only">Motif du retour</label>
                        <input id="return-reason-{{ $row->id }}" name="reason" required maxlength="5000" @disabled(! $batch->company->is_active) placeholder="Motif obligatoire du retour" class="min-h-10 min-w-56 flex-1 rounded-xl border border-slate-300 px-3 text-sm text-slate-900 disabled:bg-slate-100">
                        <button type="submit" @disabled(! $batch->company->is_active) class="inline-flex min-h-10 items-center justify-center rounded-xl border border-amber-300 bg-amber-50 px-4 text-sm font-semibold text-amber-900 hover:bg-amber-100 disabled:cursor-not-allowed disabled:border-slate-300 disabled:bg-slate-100 disabled:text-slate-500">Retourner</button>
                    </form>
                @endif

                @if ($canEdit && in_array($row->status, ['draft', 'pending', 'returned'], true))
                    <form method="POST" action="{{ route('gestionnaire.employees.bulk.rows.remove', ['batch' => $batch, 'row' => $row, 'page' => $rows->currentPage()]) }}" class="border-t border-slate-100 pt-3">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                        <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">Retirer cette ligne</button>
                    </form>
                @endif

                @if ($row->history->isNotEmpty())
                    <details class="border-t border-slate-100 pt-3">
                        <summary class="cursor-pointer text-sm font-semibold text-blue-700">Historique des modifications et décisions ({{ $row->history->count() }})</summary>
                        <ol class="mt-3 space-y-3">
                            @foreach ($row->history as $entry)
                                <li class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-700">
                                    <p><span class="font-semibold">{{ $entry->user?->name ?? 'Utilisateur' }}</span> · {{ str_replace('_', ' ', $entry->action) }} · {{ $entry->created_at?->format('d/m/Y H:i') }}</p>
                                    @if (filled($entry->reason))
                                        <p class="mt-1 whitespace-pre-wrap">{{ $entry->reason }}</p>
                                    @endif
                                    @if ($entry->old_data !== null || $entry->new_data !== null)
                                        <details class="mt-2">
                                            <summary class="cursor-pointer font-semibold">Valeurs enregistrées</summary>
                                            <div class="mt-2 grid gap-2 md:grid-cols-2">
                                                <pre class="overflow-x-auto whitespace-pre-wrap rounded bg-white p-2">Avant: {{ json_encode($entry->old_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                                                <pre class="overflow-x-auto whitespace-pre-wrap rounded bg-white p-2">Après: {{ json_encode($entry->new_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                                            </div>
                                        </details>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    </details>
                @endif
            </article>
        @endforeach

        @if ($rows->hasPages())
            <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">{{ $rows->links() }}</div>
        @endif

        @if ($canAddRows)
            <details class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                <summary class="cursor-pointer font-semibold text-slate-900">Ajouter une ligne à la revue</summary>
                <form method="POST" action="{{ route('gestionnaire.employees.bulk.rows.add', ['batch' => $batch, 'page' => $rows->currentPage()]) }}" class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    @csrf
                    <input type="hidden" name="page" value="{{ $rows->currentPage() }}">
                    @foreach ($definitions as $field => $definition)
                        <div>
                            <label for="new-row-{{ $field }}" class="mb-1.5 block text-xs font-semibold text-slate-600">{{ $definition['label'] }}</label>
                            <input id="new-row-{{ $field }}" name="{{ $field }}" @required($definition['required']) maxlength="{{ $field === 'position' ? 255 : ($field === 'last_name' || $field === 'first_name' ? 100 : 50) }}" class="min-h-10 w-full rounded-lg border border-slate-300 px-2.5 text-sm text-slate-900 focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100">
                        </div>
                    @endforeach
                    <div class="flex items-end">
                        <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-xl bg-blue-700 px-4 text-sm font-semibold text-white hover:bg-blue-800">Ajouter à la revue</button>
                    </div>
                </form>
            </details>
        @endif

        @if ($activeRowCount === 0)
            <p class="rounded-xl border border-dashed border-slate-300 px-5 py-8 text-center text-sm text-slate-500">Aucune ligne active dans ce lot.</p>
        @endif
    </section>
@endsection
