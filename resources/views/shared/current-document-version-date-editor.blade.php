@if ($canEditDates && $version && filled($version->file_path))
    <section class="mt-4 rounded-xl border border-blue-200 bg-blue-50/60 p-4" data-current-version-date-editor data-document-id="{{ $document->getKey() }}">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="text-sm font-semibold text-blue-950">Modifier les dates</h4>
            <span class="rounded-full bg-white px-2.5 py-1 text-xs font-semibold text-blue-900">Version {{ $version->version }} · actuelle</span>
        </div>
        <p class="mt-2 text-sm text-slate-700">
            Date d’émission : {{ $version->issued_at?->format('d/m/Y') ?? '—' }}
            @if (\App\DocumentExpirationPolicy::requiresExpirationDate($document::class, $document->type))
                · Date d’expiration : {{ $version->expires_at?->format('d/m/Y') ?? '—' }}
            @endif
        </p>
        @include('shared.document-version-dates-form', [
            'resource' => $resource,
            'document' => $document,
            'version' => $version,
            'dateUpdateRoute' => $dateUpdateRoute,
            'dateUpdateRoutePrefix' => $dateUpdateRoutePrefix ?? [],
        ])
    </section>
@endif
