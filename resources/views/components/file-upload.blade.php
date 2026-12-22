@props(['maxBytes' => 10485760, 'actionsBelow' => false])

@php($maxSizeInMegabytes = (int) round($maxBytes / 1024 / 1024))

<div data-file-dropzone data-actions-below="{{ $actionsBelow ? 'true' : 'false' }}" data-max-bytes="{{ $maxBytes }}" class="file-dropzone space-y-2">
    <div class="relative">
        <label
            data-file-dropzone-target
            class="file-dropzone-target flex min-h-32 cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/70 px-4 py-6 text-center transition hover:border-blue-400 hover:bg-blue-50"
        >
            <input type="file" data-file-dropzone-input {{ $attributes->merge(['class' => 'sr-only']) }}>
            <svg viewBox="0 0 24 24" fill="none" class="h-8 w-8 text-blue-700" aria-hidden="true">
                <path d="M12 16V4m0 0 4 4m-4-4L8 8M5 14.5v3A2.5 2.5 0 0 0 7.5 20h9a2.5 2.5 0 0 0 2.5-2.5v-3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <span class="space-y-1">
                <span data-file-dropzone-prompt class="block text-sm font-semibold text-slate-800">Déposez votre fichier ici</span>
                <span class="block text-sm text-blue-700">ou cliquez pour le sélectionner</span>
            </span>
            <span class="text-xs text-slate-500">Taille maximale par fichier : {{ $maxSizeInMegabytes }} Mo.</span>
        </label>

        <div data-file-dropzone-selection hidden class="absolute inset-0 z-10 flex min-h-32 flex-col gap-3 overflow-y-auto rounded-xl border border-blue-100 bg-blue-50/95 p-3 {{ $actionsBelow ? '' : 'sm:flex-row sm:items-start sm:justify-between' }}">
            <ul data-file-dropzone-files class="w-full min-w-0 flex-1 space-y-2 sm:w-auto"></ul>
            @unless ($actionsBelow)
                <div class="flex w-full shrink-0 flex-col gap-2 sm:w-auto">
                    <button type="button" data-file-dropzone-replace class="inline-flex min-h-10 items-center justify-center rounded-lg border border-blue-200 bg-white px-3 py-2 text-xs font-semibold text-blue-800 transition hover:bg-blue-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700 sm:w-auto">
                        Choisir un autre fichier
                    </button>
                    <button type="button" data-file-dropzone-remove class="inline-flex min-h-10 items-center justify-center rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 transition hover:border-rose-300 hover:bg-rose-50 hover:text-rose-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-slate-600 sm:w-auto">
                        Retirer le fichier
                    </button>
                </div>
            @endunless
        </div>

        <div data-file-upload-progress-state hidden role="status" aria-live="polite" class="absolute inset-0 z-20 flex flex-col justify-center space-y-2 rounded-xl border border-blue-100 bg-blue-50/95 p-3">
            <div class="flex items-center gap-2 text-sm font-semibold text-blue-900">
                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" class="opacity-25"/>
                    <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round" class="opacity-90"/>
                </svg>
                <span data-file-upload-progress-message></span>
            </div>
            <progress data-file-upload-progress max="100" aria-label="Progression indéterminée de l’envoi" class="h-2 w-full accent-blue-700"></progress>
        </div>
    </div>

    @if ($actionsBelow)
        <div data-file-dropzone-actions hidden class="flex flex-col gap-2 sm:flex-row sm:justify-end">
            <button type="button" data-file-dropzone-replace class="inline-flex min-h-10 w-full items-center justify-center rounded-lg border border-blue-200 bg-white px-3 py-2 text-xs font-semibold text-blue-800 transition hover:bg-blue-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700 sm:w-auto">
                Choisir un autre fichier
            </button>
            <button type="button" data-file-dropzone-remove class="inline-flex min-h-10 w-full items-center justify-center rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 transition hover:border-rose-300 hover:bg-rose-50 hover:text-rose-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-slate-600 sm:w-auto">
                Retirer le fichier
            </button>
        </div>
    @endif

    <p data-file-dropzone-error role="alert" class="min-h-5 text-sm font-medium text-red-700"></p>
</div>
