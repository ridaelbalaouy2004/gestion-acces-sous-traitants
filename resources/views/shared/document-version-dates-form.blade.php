<form
    method="POST"
    action="{{ route($dateUpdateRoute, array_merge($dateUpdateRoutePrefix ?? [], [$resource, $document, $version])) }}"
    data-version-date-form
    data-document-id="{{ $document->getKey() }}"
    data-version-id="{{ $version->getKey() }}"
    class="mt-3 grid gap-3 rounded-lg border border-blue-200 bg-white p-3 sm:grid-cols-2"
>
    @csrf
    @method('PATCH')
    <div>
        <label for="issued-at-{{ $document->id }}-{{ $version->id }}" class="mb-1 block text-xs font-semibold text-slate-700">Date d’émission</label>
        <input id="issued-at-{{ $document->id }}-{{ $version->id }}" name="issued_at" type="date" value="{{ old('issued_at', $version->issued_at?->format('Y-m-d')) }}" class="form-control min-h-10 w-full rounded-lg border border-slate-300 px-3 text-sm text-slate-900">
        @error('issued_at')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
    </div>
    @if (\App\DocumentExpirationPolicy::requiresExpirationDate($document::class, $document->type))
        <div>
            <label for="expires-at-{{ $document->id }}-{{ $version->id }}" class="mb-1 block text-xs font-semibold text-slate-700">Date d’expiration</label>
            <input id="expires-at-{{ $document->id }}-{{ $version->id }}" name="expires_at" type="date" value="{{ old('expires_at', $version->expires_at?->format('Y-m-d')) }}" class="form-control min-h-10 w-full rounded-lg border border-slate-300 px-3 text-sm text-slate-900">
            @error('expires_at')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
        </div>
    @endif
    <div class="flex items-center gap-2 sm:col-span-2">
        <button type="submit" class="rounded-lg bg-blue-700 px-3 py-2 text-xs font-semibold text-white hover:bg-blue-800">Enregistrer les dates</button>
    </div>
</form>
