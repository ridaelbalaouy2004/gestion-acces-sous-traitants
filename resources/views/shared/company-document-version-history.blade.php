@php($documentsWithHistory = $documents->filter(fn ($document) => $document->versions->isNotEmpty() || filled($document->file_path)))
@if ($documentsWithHistory->isNotEmpty())
    @php($theme = $theme ?? 'blue')
    @php($canEditDates = $canEditDates ?? false)
    @php($dateUpdateRoutePrefix = $dateUpdateRoutePrefix ?? [])
    @php($inlineCurrentVersionEditor = $inlineCurrentVersionEditor ?? false)
    <section @class([
        'rounded-2xl border bg-white p-5 shadow-sm sm:p-6',
        'border-[#d9eee2]' => $theme === 'green',
        'border-slate-200' => $theme !== 'green',
    ]) id="document-version-history">
        <details class="group">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-3 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700 marker:hidden">
                <h3 class="text-base font-semibold text-slate-900">Historique des versions et dates documentaires</h3>
                <svg viewBox="0 0 24 24" fill="none" class="h-5 w-5 shrink-0 text-slate-500 transition-transform group-open:rotate-180" aria-hidden="true">
                    <path d="m6 9 6 6 6-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </summary>
            <p class="mt-1 text-sm text-slate-600">Les dates sont enregistrées par version. Modifiez-les ici sans remplacer le fichier.</p>
            <div tabindex="0" aria-label="Historique des versions de documents" class="mt-4 max-h-72 space-y-3 overflow-y-auto overscroll-contain pr-2">
                @foreach ($documentsWithHistory as $document)
                    <article class="rounded-xl border border-slate-200 p-4" data-document-version-entry>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h4 class="text-sm font-semibold text-slate-800">{{ method_exists($document, 'displayLabel') ? $document->displayLabel() : $document->label }}</h4>
                            @if ($document->versions->isNotEmpty())
                                <span class="text-xs text-slate-500">{{ $document->versions->count() }} version(s)</span>
                            @endif
                        </div>
                        @if ($document->versions->isEmpty())
                            <p class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                                Aucune version de fichier n’est enregistrée. Les dates héritées restent consultables, mais aucune date par version ne peut être modifiée sans créer une version.
                            </p>
                        @else
                            <ol class="mt-3 space-y-2">
                                @foreach ($document->versions->sortByDesc('version') as $version)
                                    <li class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-slate-50 px-3 py-2 text-sm">
                                        <div class="min-w-0 flex-1">
                                            <span class="block truncate max-w-[200px] sm:max-w-xs font-medium text-slate-800" title="{{ $version->file_name }}">
                                                Version {{ $version->version }} @if ($version->is_current) · Version actuelle @endif · {{ $version->file_name }}
                                            </span>
                                            <span class="mt-1 block text-xs text-slate-500">
                                                {{ $version->uploaded_at?->format('d/m/Y à H:i') ?? '—' }}
                                                @if ($version->uploadedBy) · par {{ $version->uploadedBy->name }} @endif
                                            </span>
                                            <span class="mt-1 block text-xs text-slate-600">
                                                Émission : {{ $version->issued_at?->format('d/m/Y') ?? '—' }}
                                                @if (\App\DocumentExpirationPolicy::requiresExpirationDate($document::class, $document->type))
                                                    · Expiration : {{ $version->expires_at?->format('d/m/Y') ?? '—' }}
                                                @endif
                                            </span>
                                            @if ($version->notes)
                                                <span class="mt-1 block whitespace-pre-line text-xs text-slate-600">{{ $version->notes }}</span>
                                            @endif
                                            @if (
                                                $canEditDates
                                                && isset($dateUpdateRoute)
                                                && ! ($inlineCurrentVersionEditor && $version->is_current && filled($version->file_path))
                                            )
                                                <h5 class="mt-3 text-xs font-semibold uppercase tracking-wide text-blue-800">Modifier les dates de cette version</h5>
                                                @include('shared.document-version-dates-form', [
                                                    'resource' => $resource,
                                                    'document' => $document,
                                                    'version' => $version,
                                                    'dateUpdateRoute' => $dateUpdateRoute,
                                                    'dateUpdateRoutePrefix' => $dateUpdateRoutePrefix,
                                                ])
                                            @endif
                                        </div>
                                        @if ($canDownload && filled($version->file_path))
                                            @include('shared.private-document-actions', [
                                                'previewUrl' => in_array($version->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true)
                                                    ? route($previewRoute, [$resource, $document, $version])
                                                    : null,
                                                'downloadUrl' => route($downloadRoute, [$resource, $document, $version]),
                                                'fileName' => $version->file_name,
                                                'showUploadedStatus' => false,
                                                'theme' => $theme,
                                            ])
                                        @elseif (blank($version->file_path))
                                            <span class="shrink-0 text-xs font-medium text-slate-500">Fichier retiré du stockage</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </article>
                @endforeach
            </div>
        </details>
    </section>
@endif
