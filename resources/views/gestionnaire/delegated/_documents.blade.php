@php
    $recordCompanyActive = $kind === 'company'
        ? $record->is_active
        : $record->company->is_active;
    $previewRoute = match ($kind) {
        'company' => 'gestionnaire.companies.documents.preview',
        'employee' => 'gestionnaire.employees.documents.preview',
        'machinery' => 'gestionnaire.machinery.documents.preview',
        'tooling' => 'gestionnaire.toolings.documents.preview',
    };
    $versionHistory = match ($kind) {
        'company' => [
            'previewRoute' => 'gestionnaire.companies.documents.versions.preview',
            'downloadRoute' => 'gestionnaire.companies.documents.versions.download',
            'dateUpdateRoute' => 'gestionnaire.delegated.companies.documents.versions.dates.update',
            'editPermission' => 'entreprises.edit',
            'permission' => 'entreprises.download',
        ],
        'employee' => [
            'previewRoute' => 'gestionnaire.employees.documents.versions.preview',
            'downloadRoute' => 'gestionnaire.employees.documents.versions.download',
            'dateUpdateRoute' => 'gestionnaire.delegated.employees.documents.versions.dates.update',
            'editPermission' => 'employees.edit',
            'permission' => 'employees.download',
        ],
        'machinery' => [
            'previewRoute' => 'gestionnaire.machinery.documents.versions.preview',
            'downloadRoute' => 'gestionnaire.machinery.documents.versions.download',
            'dateUpdateRoute' => 'gestionnaire.delegated.machinery.documents.versions.dates.update',
            'editPermission' => 'machinery.update',
            'permission' => 'machinery.download',
        ],
        'tooling' => [
            'previewRoute' => 'gestionnaire.toolings.documents.versions.preview',
            'downloadRoute' => 'gestionnaire.toolings.documents.versions.download',
            'dateUpdateRoute' => 'gestionnaire.delegated.toolings.documents.versions.dates.update',
            'editPermission' => 'toolings.update',
            'permission' => 'toolings.download',
        ],
    };
@endphp

@if (! $recordCompanyActive)
    <div class="mb-4 rounded-xl border border-slate-300 bg-slate-100 px-4 py-3 text-sm font-medium text-slate-700" role="status">
        Entreprise désactivée : les validations et rejets sont suspendus. Réactivez l'entreprise pour reprendre ces opérations.
    </div>
@endif

@if ($kind === 'company')
    <div class="mt-5 grid gap-4 lg:grid-cols-2">
        @foreach ($documents as $document)
            @php
                $hasFile = filled($document->file_path);
                $requiresExpirationDate = \App\DocumentExpirationPolicy::requiresExpirationDate(\App\Models\CompanyDocument::class, $document->type);
                $expiresAt = $document->effectiveExpiresAt();
                $needsRenewal = $hasFile
                    && $requiresExpirationDate
                    && $expiresAt !== null
                    && $expiresAt->lt(today());
                [$fileStatusLabel, $fileStatusClasses] = match (true) {
                    ! $hasFile => ['Manquant', 'bg-rose-100 text-rose-800'],
                    $needsRenewal => ['À renouveler', 'bg-amber-100 text-amber-900'],
                    default => ['Déposé', 'bg-emerald-100 text-emerald-900'],
                };
            @endphp
            <div class="flex min-w-0 items-stretch gap-3 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm">
                @if ($document->exists && $document->status === \App\Models\CompanyDocument::STATUS_PENDING && auth()->user()->hasPermission('entreprises.validate') && $recordCompanyActive)
                    <label class="inline-flex shrink-0 cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-3 text-center text-xs font-semibold text-slate-700">
                        <input
                            type="checkbox"
                            name="document_ids[]"
                            value="{{ $document->getKey() }}"
                            form="delegated-company-document-form-{{ $record->id }}"
                            data-delegated-company-document-checkbox
                            class="h-4 w-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-700"
                        >
                        Sélectionner
                    </label>
                @endif
            <details name="delegated-company-documents-{{ $record->id }}" class="group/document min-w-0 flex-1 overflow-hidden rounded-xl border border-slate-200 bg-white">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 p-4 transition hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700 marker:hidden">
                    <div class="min-w-0 space-y-2">
                        <span class="block break-words text-sm font-semibold text-slate-900">{{ $document->displayLabel() }}</span>
                        <span class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold {{ $fileStatusClasses }}">{{ $fileStatusLabel }}</span>
                            <span class="inline-flex rounded-full px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wide
                                @switch($document->status)
                                    @case('pending') bg-amber-100 text-amber-900 @break
                                    @case('validated') bg-emerald-100 text-emerald-900 @break
                                    @case('rejected') bg-red-100 text-red-800 @break
                                    @default bg-slate-200 text-slate-700 @break
                                @endswitch">
                                {{ $document->status }}
                            </span>
                        </span>
                        @include('shared.expiration-alerts', ['alerts' => $expirationAlerts[$document->getKey()] ?? []])
                    </div>
                    <svg viewBox="0 0 24 24" fill="none" class="h-5 w-5 shrink-0 text-slate-500 transition-transform group-open/document:rotate-180" aria-hidden="true">
                        <path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </summary>
                <div class="space-y-4 border-t border-slate-200 bg-slate-50/60 p-4 sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <p class="mt-1 text-xs text-slate-500">Obligatoire pour la validation de l’entreprise</p>
                        <p class="mt-1 truncate max-w-[200px] sm:max-w-xs block text-xs text-slate-500" title="{{ $document->file_name ?: 'Aucun fichier' }}">{{ $document->file_name ?: 'Aucun fichier' }}</p>
                    </div>
                </div>
                <div class="mt-4 flex flex-wrap gap-2">
                    @if ($document->file_path)
                        @include('shared.private-document-actions', [
                            'previewUrl' => in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true)
                                ? route($previewRoute, [$record, $document])
                                : ($kind === 'company'
                                    && in_array($document->getKey(), $excelPreviewDocumentIds ?? [], true)
                                        ? route('gestionnaire.delegated.companies.documents.import-preview', [$prestataire, $record, $document])
                                        : null),
                            'downloadUrl' => route($downloadRoute, [$record, $document]),
                            'fileName' => $document->file_name,
                            'excelDataUrl' => $kind === 'company'
                                && in_array($document->getKey(), $excelDataDocumentIds ?? [], true)
                                    ? route('gestionnaire.delegated.companies.documents.imported-data', [$prestataire, $record, $document])
                                    : null,
                            'excelDataTitle' => $document->displayLabel(),
                            'theme' => 'green',
                        ])
                    @endif
                </div>
                @include('shared.document-rejection-reason', ['document' => $document])
                @if ($document->exists && $document->status === \App\Models\CompanyDocument::STATUS_PENDING)
                    <div class="mt-5 grid gap-4 border-t border-slate-200 pt-4 lg:grid-cols-2">
                        @if (auth()->user()->hasPermission('entreprises.validate'))
                            <form method="POST" action="{{ route('gestionnaire.delegated.companies.documents.approve', [$prestataire, $record, $document]) }}" class="rounded-xl border border-slate-200 bg-white p-4">
                                @csrf
                                <button type="submit" @disabled(! $recordCompanyActive) class="inline-flex min-h-10 items-center justify-center rounded-xl bg-[#164f43] px-4 py-2 text-sm font-semibold text-white transition hover:bg-[#123e36] disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600">
                                    Valider ce document
                                </button>
                            </form>
                        @endif
                        @if (auth()->user()->hasPermission('entreprises.reject'))
                            <form method="POST" action="{{ route('gestionnaire.delegated.companies.documents.reject', [$prestataire, $record, $document]) }}" class="max-w-2xl rounded-xl border border-slate-200 bg-white p-4">
                                @csrf
                                <label for="delegated-company-document-reason-{{ $document->id }}" class="mb-1.5 block text-sm font-semibold text-slate-700">
                                    Motif du rejet <span class="text-red-600" aria-hidden="true">*</span>
                                </label>
                                <textarea
                                    id="delegated-company-document-reason-{{ $document->id }}"
                                    name="reason"
                                    rows="3"
                                    minlength="10"
                                    maxlength="2000"
                                    required
                                    @disabled(! $recordCompanyActive)
                                    class="form-control w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm text-slate-900 disabled:bg-slate-100 disabled:text-slate-500"
                                >{{ old('reason') }}</textarea>
                                @error('reason')<p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>@enderror
                                <button type="submit" @disabled(! $recordCompanyActive) class="mt-3 inline-flex min-h-10 items-center justify-center rounded-xl bg-red-700 px-4 py-2 text-sm font-semibold text-white transition hover:bg-red-800 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600">
                                    Rejeter ce document
                                </button>
                            </form>
                        @endif
                    </div>
                @endif
                <form method="POST" action="{{ route($uploadRoute, [$prestataire, $record, $document->type]) }}" enctype="multipart/form-data" data-document-upload-form data-document-id="{{ $document->getKey() }}" class="mt-4 space-y-3 rounded-xl border border-slate-200 bg-white p-4">
                    @csrf
                    <x-file-upload
                        name="document"
                        :accept="in_array($document->type, \App\Models\CompanyDocument::hseTypes(), true) ? '.pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png' : '.pdf,.jpg,.jpeg,.png,.xls,.xlsx,.doc,.docx'"
                        :max-bytes="10485760"
                    />
                    <div>
                        <label for="issued-{{ $record->id }}-{{ $document->type }}" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Date d’émission du fichier téléversé</label>
                        <input id="issued-{{ $record->id }}-{{ $document->type }}" type="date" name="issued_at" value="{{ old('issued_at', $document->effectiveIssuedAt()?->format('Y-m-d')) }}" class="form-control min-h-10 w-full rounded-xl border border-slate-300 px-3 text-sm text-slate-900">
                    </div>
                    @if ($requiresExpirationDate)
                        <div>
                            <label for="expires-{{ $record->id }}-{{ $document->type }}" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Date d’expiration du fichier téléversé</label>
                            <input id="expires-{{ $record->id }}-{{ $document->type }}" type="date" name="expires_at" value="{{ old('expires_at', $expiresAt?->format('Y-m-d')) }}" class="form-control min-h-10 w-full rounded-xl border border-slate-300 px-3 text-sm text-slate-900">
                        </div>
                    @endif
                    @if ($document->file_path)
                        <p class="text-xs text-slate-600">Ce formulaire téléverse ou remplace un fichier. Pour modifier les dates de la version actuelle sans fichier, utilisez « Modifier les dates » ci-dessous.</p>
                    @endif
                    <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-xl bg-[#164f43] px-4 py-2 text-sm font-semibold text-white transition hover:bg-[#123e36] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#164f43]">Téléverser / remplacer</button>
                </form>
                @php
                    $dateEditableVersion = $document->versions->firstWhere('is_current', true);
                @endphp
                @include('shared.current-document-version-date-editor', [
                    'resource' => $record,
                    'document' => $document,
                    'version' => $dateEditableVersion,
                    'dateUpdateRoute' => $versionHistory['dateUpdateRoute'],
                    'dateUpdateRoutePrefix' => [$prestataire],
                    'canEditDates' => auth()->user()->hasPermission($versionHistory['editPermission']),
                ])
                @if (
                    $document->type === \App\Models\CompanyDocument::TYPE_LISTE_PERSONNEL
                    && auth()->user()->hasPermission('employees.view')
                )
                    <section class="mt-5 space-y-3 border-t border-slate-200 pt-4">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">Listes de personnel à examiner</h3>
                            <p class="mt-1 text-xs text-slate-600">Cette liste de travail reste distincte du fichier documentaire déposé.</p>
                        </div>
                        @forelse ($record->bulkEntryBatches as $batch)
                            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-3">
                                <div>
                                    <p class="text-sm font-semibold text-slate-800">{{ $batch->source === 'excel' ? 'Import Excel' : 'Saisie manuelle' }}</p>
                                    <p class="mt-0.5 text-xs text-slate-600">
                                        {{ $batch->rows_count }} ligne(s)
                                        · {{ str_replace('_', ' ', ucfirst($batch->status)) }}
                                    </p>
                                    @if (filled($batch->source_file_name))
                                        <p class="mt-0.5 text-xs text-slate-500">{{ $batch->source_file_name }}</p>
                                    @endif
                                    @if ($batch->source_document_id === null)
                                        <p class="mt-1 text-xs font-semibold text-amber-800">Ancienne liste non rattachée au document</p>
                                    @endif
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <a href="{{ route('gestionnaire.employees.bulk.show', $batch) }}" class="inline-flex min-h-9 items-center rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Examiner</a>
                                    @if ($batch->approved_rows_count > 0 && auth()->user()->hasPermission('employees.download'))
                                        <a href="{{ route('gestionnaire.employees.bulk.export-approved', $batch) }}" class="inline-flex min-h-9 items-center rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">Exporter les lignes approuvées</a>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <p class="text-sm text-slate-600">Aucune liste soumise n’est liée à ce document.</p>
                        @endforelse
                    </section>
                    @include('shared.bulk-entry.personnel-document-preview', [
                        'document' => $document,
                        'rows' => $employeeBulkEntryPreviewRows,
                        'columns' => $employeeBulkEntryPreviewColumns,
                    ])
                @endif
                </div>
            </details>
            </div>
        @endforeach
    </div>
    @if (auth()->user()->hasPermission('entreprises.validate'))
        <form
            id="delegated-company-document-form-{{ $record->id }}"
            method="POST"
            action="{{ route('gestionnaire.delegated.companies.documents.approve-selected', [$prestataire, $record]) }}"
            class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm"
        >
            @csrf
            @if (! $recordCompanyActive)
                <p class="w-full rounded-lg border border-slate-300 bg-slate-100 px-3 py-2 text-sm font-medium text-slate-700" role="status">
                    Entreprise désactivée : les validations et rejets sont suspendus. Réactivez l'entreprise pour reprendre ces opérations.
                </p>
            @endif
            <p class="text-sm text-slate-600">Sélectionnez les documents en attente de ce Prestataire.</p>
            <button
                type="submit"
                data-delegated-company-document-submit
                @disabled(! $recordCompanyActive)
                class="inline-flex min-h-10 items-center justify-center rounded-xl bg-[#164f43] px-4 py-2 text-sm font-semibold text-white transition hover:bg-[#123e36] disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
            >
                Valider tout (0)
            </button>
        </form>
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const form = document.getElementById('delegated-company-document-form-{{ $record->id }}');
                const submitButton = form?.querySelector('[data-delegated-company-document-submit]');

                if (!form || !submitButton) {
                    return;
                }

                const checkboxes = Array.from(document.querySelectorAll(`[form="${form.id}"][data-delegated-company-document-checkbox]`));
                const updateSelection = () => {
                    if ('{{ $recordCompanyActive ? '1' : '0' }}' === '0') {
                        submitButton.disabled = true;
                        submitButton.textContent = 'Valider tout';
                        return;
                    }
                    const count = checkboxes.filter((checkbox) => checkbox.checked).length;
                    submitButton.disabled = count === 0;
                    submitButton.textContent = `Valider tout (${count})`;
                };

                checkboxes.forEach((checkbox) => checkbox.addEventListener('change', updateSelection));
                updateSelection();
            });
        </script>
    @endif
    @include('shared.company-document-version-history', [
        'documents' => $documents,
        'resource' => $record,
        'previewRoute' => $versionHistory['previewRoute'],
        'downloadRoute' => $versionHistory['downloadRoute'],
        'dateUpdateRoute' => $versionHistory['dateUpdateRoute'],
        'dateUpdateRoutePrefix' => [$prestataire],
        'canEditDates' => auth()->user()->hasPermission($versionHistory['editPermission']),
        'canDownload' => auth()->user()->hasPermission($versionHistory['permission']),
        'inlineCurrentVersionEditor' => true,
        'theme' => 'green',
    ])
@elseif ($kind === 'employee')
    <section class="space-y-4" data-bulk-document-approval>
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <div>
                <h3 class="text-lg font-bold text-slate-900">Documents de l’employé</h3>
                <p class="mt-1 text-sm text-slate-600">Le statut de chaque document est indépendant de celui de l’employé.</p>
            </div>
            <span class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full bg-slate-100 px-2 text-xs font-semibold text-slate-700">{{ $documents->count() }}</span>
        </div>
        @foreach ($documents as $document)
            @php
                $requiresExpirationDate = \App\DocumentExpirationPolicy::requiresExpirationDate(\App\Models\CompanyEmployeeDocument::class, $document->type);
            @endphp
            <details name="delegated-employee-documents-{{ $record->id }}" class="group/document overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 transition hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700 sm:px-6 marker:hidden">
                    <span class="min-w-0 break-words font-semibold text-slate-900">{{ $document->displayLabel() }}</span>
                    <div class="min-w-0 text-right">
                        @include('shared.company-employees.status', ['status' => $document->status])
                        @include('shared.expiration-alerts', ['alerts' => $expirationAlerts[$document->getKey()] ?? []])
                    </div>
                    <svg viewBox="0 0 24 24" fill="none" class="h-5 w-5 shrink-0 text-slate-500 transition-transform group-open/document:rotate-180" aria-hidden="true">
                        <path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </summary>
                <div class="space-y-4 border-t border-slate-100 bg-slate-50/60 p-4 sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <p class="mt-1 text-sm text-slate-500">
                            @if (in_array($document->type, \App\Models\CompanyEmployeeDocument::optionalTypes(), true))
                                <span class="inline-flex rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">Facultatif</span>
                                <span class="ml-2">Si téléversé : validation et validité requises</span>
                            @elseif (in_array($document->type, \App\Models\CompanyEmployeeDocument::requiredTypes(), true))
                                Obligatoire pour la soumission et la validation
                            @else
                                Facultatif
                            @endif
                        </p>
                    </div>
                </div>
                @if (
                    $document->status === \App\Models\CompanyEmployeeDocument::STATUS_PENDING
                    && $company->status === \App\Models\Company::STATUS_VALIDATED
                    && auth()->user()->hasPermission('employees.validate')
                    && $recordCompanyActive
                )
                    <label class="inline-flex min-h-9 items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 text-xs font-semibold text-slate-700">
                        <input
                            type="checkbox"
                            name="document_ids[]"
                            value="{{ $document->getKey() }}"
                            form="delegated-employee-document-form-{{ $record->id }}"
                            data-bulk-document-checkbox
                            class="h-4 w-4 rounded border-slate-300 text-emerald-700 focus:ring-emerald-700"
                        >
                        Sélectionner pour validation multiple
                    </label>
                @endif
                @if ($document->file_path)
                    <div class="mt-4 flex flex-wrap items-center gap-3">
                        @include('shared.private-document-actions', [
                            'previewUrl' => in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true)
                                ? route($previewRoute, [$record, $document])
                                : null,
                            'downloadUrl' => route($downloadRoute, [$record, $document]),
                            'downloadLabel' => 'Télécharger le document',
                            'fileName' => $document->file_name,
                            'theme' => 'green',
                        ])
                        @if ($requiresExpirationDate && $document->effectiveExpiresAt())
                            <span class="text-slate-600">Expire le {{ $document->effectiveExpiresAt()->format('d/m/Y') }}</span>
                        @endif
                    </div>
                @endif
                @include('shared.document-rejection-reason', ['document' => $document])
                @if (
                    $document->status === \App\Models\CompanyEmployeeDocument::STATUS_PENDING
                    && (auth()->user()->hasPermission('employees.validate') || auth()->user()->hasPermission('employees.reject'))
                )
                    <div class="grid gap-4 border-t border-slate-100 pt-5 lg:grid-cols-2">
                        @if (auth()->user()->hasPermission('employees.validate'))
                            @if ($company->status === \App\Models\Company::STATUS_VALIDATED)
                                <form
                                    method="POST"
                                    action="{{ route('gestionnaire.delegated.employees.documents.approve', [$prestataire, $record, $document]) }}"
                                    class="rounded-xl border border-slate-200 bg-white p-4"
                                >
                                    @csrf
                                    <button type="submit" @disabled(! $recordCompanyActive) class="inline-flex min-h-10 items-center justify-center rounded-lg bg-emerald-700 px-3.5 py-2 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600">
                                        Valider ce document
                                    </button>
                                </form>
                            @else
                                <div class="space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-4">
                                    <button type="button" disabled class="inline-flex min-h-10 cursor-not-allowed items-center justify-center rounded-lg bg-slate-300 px-3.5 py-2 text-sm font-semibold text-slate-600">
                                        Valider ce document
                                    </button>
                                    <p class="text-sm text-amber-900">La validation de cette ressource est impossible tant que l’entreprise associée n’est pas validée.</p>
                                </div>
                            @endif
                        @endif
                        @if (auth()->user()->hasPermission('employees.reject'))
                            <form
                                method="POST"
                                action="{{ route('gestionnaire.delegated.employees.documents.reject', [$prestataire, $record, $document]) }}"
                                class="max-w-2xl rounded-xl border border-slate-200 bg-white p-4"
                            >
                                @csrf
                                <label for="delegated-document-reason-{{ $document->id }}" class="mb-1.5 block text-sm font-semibold text-slate-700">
                                    Motif du rejet <span class="text-red-600" aria-hidden="true">*</span>
                                </label>
                                <textarea
                                    id="delegated-document-reason-{{ $document->id }}"
                                    name="reason"
                                    rows="3"
                                    minlength="10"
                                    maxlength="2000"
                                    required
                                    class="form-control w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm text-slate-900"
                                >{{ old('reason') }}</textarea>
                                @error('reason')<p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>@enderror
                                <button type="submit" @disabled(! $recordCompanyActive) class="mt-3 inline-flex min-h-10 items-center justify-center rounded-lg bg-red-700 px-3.5 py-2 text-sm font-semibold text-white hover:bg-red-800 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600">
                                    Rejeter ce document
                                </button>
                            </form>
                        @endif
                    </div>
                @endif
                <form method="POST" action="{{ route($uploadRoute, [$prestataire, $record, $document->type]) }}" enctype="multipart/form-data" data-document-upload-form data-document-id="{{ $document->getKey() }}" class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                    @csrf
                    <div class="grid gap-4 {{ $requiresExpirationDate ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }}">
                        <div>
                            <label for="document-{{ $record->id }}-{{ $document->type }}" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ $document->file_path ? 'Remplacer le fichier' : 'Téléverser le fichier' }}</label>
                            <x-file-upload
                                id="document-{{ $record->id }}-{{ $document->type }}"
                                name="document"
                                accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                                :max-bytes="10485760"
                                required
                            />
                            <p class="mt-1 text-xs text-slate-500">PDF, JPG, JPEG ou PNG · 10 Mo maximum.</p>
                            @error('document')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="issued-{{ $record->id }}-{{ $document->type }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Date d’émission du fichier téléversé</label>
                            <input id="issued-{{ $record->id }}-{{ $document->type }}" name="issued_at" type="date" value="{{ old('issued_at', $document->effectiveIssuedAt()?->format('Y-m-d')) }}" class="form-control min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm text-slate-900">
                            @error('issued_at')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                        </div>
                        @if ($requiresExpirationDate)
                            <div>
                                <label for="expires-{{ $record->id }}-{{ $document->type }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Date d’expiration du fichier téléversé</label>
                                <input id="expires-{{ $record->id }}-{{ $document->type }}" name="expires_at" type="date" value="{{ old('expires_at', $document->effectiveExpiresAt()?->format('Y-m-d')) }}" class="form-control min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm text-slate-900">
                                @error('expires_at')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                            </div>
                        @endif
                    </div>
                    @if ($document->file_path)
                        <p class="text-xs text-slate-600">Ce formulaire téléverse ou remplace un fichier. Pour modifier les dates de la version actuelle sans fichier, utilisez « Modifier les dates » ci-dessous.</p>
                    @endif
                    <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-[#164f43] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[#123e36] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#164f43]">Enregistrer le document</button>
                </form>
                @php
                    $dateEditableVersion = $document->versions->firstWhere('is_current', true);
                @endphp
                @include('shared.current-document-version-date-editor', [
                    'resource' => $record,
                    'document' => $document,
                    'version' => $dateEditableVersion,
                    'dateUpdateRoute' => $versionHistory['dateUpdateRoute'],
                    'dateUpdateRoutePrefix' => [$prestataire],
                    'canEditDates' => auth()->user()->hasPermission($versionHistory['editPermission']),
                ])
                </div>
            </details>
        @endforeach
        @if (
            $company->status === \App\Models\Company::STATUS_VALIDATED
            && auth()->user()->hasPermission('employees.validate')
        )
            @include('shared.bulk-document-approval', [
                'action' => route('gestionnaire.delegated.employees.documents.approve-selected', [$prestataire, $record]),
                'description' => 'Sélectionnez uniquement les documents en attente de cet employé.',
                'formId' => 'delegated-employee-document-form-'.$record->id,
                'companyActive' => $recordCompanyActive,
            ])
        @endif
        @include('shared.company-document-version-history', [
            'documents' => $documents,
            'resource' => $record,
            'previewRoute' => $versionHistory['previewRoute'],
            'downloadRoute' => $versionHistory['downloadRoute'],
            'dateUpdateRoute' => $versionHistory['dateUpdateRoute'],
            'dateUpdateRoutePrefix' => [$prestataire],
            'canEditDates' => auth()->user()->hasPermission($versionHistory['editPermission']),
            'canDownload' => auth()->user()->hasPermission($versionHistory['permission']),
            'inlineCurrentVersionEditor' => true,
            'theme' => 'green',
        ])
    </section>
@elseif (in_array($kind, ['machinery', 'tooling'], true))
    <section class="space-y-4">
        <div class="flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            @if ($kind === 'machinery')
                <h3 class="text-lg font-bold text-slate-900">Documents de l’engin</h3>
            @else
                <h3 class="text-lg font-bold text-slate-900">Documents de l’outillage</h3>
            @endif
            <span class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full bg-slate-100 px-2 text-xs font-semibold text-slate-700">{{ $documents->count() }}</span>
        </div>
        @if ($kind === 'machinery')
            <p class="text-sm text-slate-600">Ces pièces sont facultatives. Chaque statut évolue indépendamment de l’engin et des autres documents.</p>
        @else
            <p class="text-sm text-slate-600">Fiche technique, justificatif d’acquisition, certificats et autres pièces facultatives. Remplacer un fichier conserve ses versions antérieures.</p>
        @endif
        @if ($documents->isEmpty())
            <p class="text-sm text-slate-500">Aucun document n’est défini pour ce dossier.</p>
        @else
            @foreach ($documents as $document)
            @php
                $documentClass = $kind === 'machinery'
                    ? \App\Models\CompanyMachineryDocument::class
                    : \App\Models\CompanyToolingDocument::class;
                $requiresExpirationDate = \App\DocumentExpirationPolicy::requiresExpirationDate($documentClass, $document->type);
            @endphp
            <details name="delegated-{{ $kind }}-documents-{{ $record->id }}" class="group/document overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 transition hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700 sm:px-6 marker:hidden">
                    <span class="min-w-0 break-words font-semibold text-slate-900">{{ $document->label }}</span>
                    <div class="min-w-0 text-right">
                        @if ($kind === 'machinery')
                            @include('shared.company-machinery.status', ['status' => $document->status])
                        @else
                            @include('shared.company-toolings.status', ['status' => $document->status])
                        @endif
                        @include('shared.expiration-alerts', ['alerts' => $expirationAlerts[$document->getKey()] ?? []])
                    </div>
                    <svg viewBox="0 0 24 24" fill="none" class="h-5 w-5 shrink-0 text-slate-500 transition-transform group-open/document:rotate-180" aria-hidden="true">
                        <path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </summary>
                <div class="space-y-4 border-t border-slate-100 bg-slate-50/60 p-4 sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        @if ($document->file_path)
                            <div class="mt-2">
                                @include('shared.private-document-actions', [
                                    'previewUrl' => in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true)
                                        ? route($previewRoute, [$record, $document])
                                        : null,
                                    'downloadUrl' => route($downloadRoute, [$record, $document]),
                                    'downloadLabel' => 'Télécharger le document',
                                    'fileName' => $document->file_name,
                                    'theme' => 'green',
                                ])
                            </div>
                        @else
                            <p class="mt-1 text-sm text-slate-500">Aucun fichier enregistré.</p>
                        @endif
                    </div>
                </div>
                @if ($document->effectiveIssuedAt() || ($requiresExpirationDate && $document->effectiveExpiresAt()))
                    <p class="mt-3 text-sm text-slate-600">
                        @if ($document->effectiveIssuedAt())Émis le {{ $document->effectiveIssuedAt()->format('d/m/Y') }}@endif
                        @if ($document->effectiveIssuedAt() && $requiresExpirationDate && $document->effectiveExpiresAt()) · @endif
                        @if ($requiresExpirationDate && $document->effectiveExpiresAt())Expire le {{ $document->effectiveExpiresAt()->format('d/m/Y') }}@endif
                    </p>
                @endif
                @include('shared.document-rejection-reason', ['document' => $document])
                <form method="POST" action="{{ route($uploadRoute, [$prestataire, $record, $document->type]) }}" enctype="multipart/form-data" data-document-upload-form data-document-id="{{ $document->getKey() }}" class="mt-5 grid gap-4 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                    @csrf
                    <div class="grid gap-4 {{ $requiresExpirationDate ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }}">
                        <div>
                            <label for="document-{{ $record->id }}-{{ $document->type }}" class="mb-1.5 block text-sm font-semibold text-slate-700">{{ $document->file_path ? 'Remplacer le fichier' : 'Téléverser le fichier' }}</label>
                            <x-file-upload
                                id="document-{{ $record->id }}-{{ $document->type }}"
                                name="document"
                                accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                                :max-bytes="10485760"
                                required
                            />
                            <p class="mt-1 text-xs text-slate-500">PDF, JPG ou PNG · 10 Mo maximum.</p>
                            @error('document')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="issued-{{ $record->id }}-{{ $document->type }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Date d’émission du fichier téléversé</label>
                            <input id="issued-{{ $record->id }}-{{ $document->type }}" name="issued_at" type="date" value="{{ old('issued_at', $document->effectiveIssuedAt()?->format('Y-m-d')) }}" class="form-control min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm text-slate-900">
                            @error('issued_at')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                        </div>
                        @if ($requiresExpirationDate)
                            <div>
                                <label for="expires-{{ $record->id }}-{{ $document->type }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Date d’expiration du fichier téléversé</label>
                                <input id="expires-{{ $record->id }}-{{ $document->type }}" name="expires_at" type="date" value="{{ old('expires_at', $document->effectiveExpiresAt()?->format('Y-m-d')) }}" class="form-control min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm text-slate-900">
                                @error('expires_at')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                            </div>
                        @endif
                    </div>
                    @if ($document->file_path)
                        <p class="text-xs text-slate-600">Ce formulaire téléverse ou remplace un fichier. Pour modifier les dates de la version actuelle sans fichier, utilisez « Modifier les dates » ci-dessous.</p>
                    @endif
                    <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-[#164f43] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[#123e36] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#164f43]">Enregistrer le document</button>
                </form>
                @php
                    $dateEditableVersion = $document->versions->firstWhere('is_current', true);
                @endphp
                @include('shared.current-document-version-date-editor', [
                    'resource' => $record,
                    'document' => $document,
                    'version' => $dateEditableVersion,
                    'dateUpdateRoute' => $versionHistory['dateUpdateRoute'],
                    'dateUpdateRoutePrefix' => [$prestataire],
                    'canEditDates' => auth()->user()->hasPermission($versionHistory['editPermission']),
                ])
                </div>
            </details>
            @endforeach
        @endif
        @include('shared.company-document-version-history', [
            'documents' => $documents,
            'resource' => $record,
            'previewRoute' => $versionHistory['previewRoute'],
            'downloadRoute' => $versionHistory['downloadRoute'],
            'dateUpdateRoute' => $versionHistory['dateUpdateRoute'],
            'dateUpdateRoutePrefix' => [$prestataire],
            'canEditDates' => auth()->user()->hasPermission($versionHistory['editPermission']),
            'canDownload' => auth()->user()->hasPermission($versionHistory['permission']),
            'inlineCurrentVersionEditor' => true,
            'theme' => 'green',
        ])

        @if ($kind === 'tooling')
            <article class="rounded-2xl border border-dashed border-slate-300 bg-white p-5 shadow-sm sm:p-6">
                <h4 class="font-semibold text-slate-900">Ajouter un autre document</h4>
                <form method="POST" action="{{ route('gestionnaire.delegated.toolings.documents.custom.store', [$prestataire, $record]) }}" enctype="multipart/form-data" class="mt-4 grid gap-4 sm:grid-cols-2">
                    @csrf
                    <div>
                        <label for="custom-document-label-{{ $record->id }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Nom du document <span class="text-red-600" aria-hidden="true">*</span></label>
                        <input id="custom-document-label-{{ $record->id }}" name="label" type="text" maxlength="100" required class="form-control min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm text-slate-900">
                        @error('label')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="custom-document-file-{{ $record->id }}" class="mb-1.5 block text-sm font-semibold text-slate-700">Fichier <span class="text-red-600" aria-hidden="true">*</span></label>
                        <x-file-upload
                            id="custom-document-file-{{ $record->id }}"
                            name="document"
                            accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                            :max-bytes="10485760"
                            required
                        />
                        <p class="mt-1 text-xs text-slate-500">PDF, JPG ou PNG · 10 Mo maximum.</p>
                        @error('document')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-[#164f43] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[#123e36] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#164f43] sm:col-span-2 sm:justify-self-start">Ajouter le document</button>
                </form>
            </article>
        @endif
    </section>
@endif
