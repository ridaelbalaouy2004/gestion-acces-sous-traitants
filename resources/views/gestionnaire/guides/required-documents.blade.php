@extends('layouts.authenticated')

@section('pageTitle', 'Guide des documents requis')

@section('content')
    <div class="mb-7">
        <p class="text-sm font-medium text-slate-500">Document partagé</p>
        <h2 class="mt-1 text-2xl font-bold tracking-tight text-slate-900 sm:text-3xl">Guide des documents requis</h2>
        <p class="mt-2 max-w-3xl text-sm text-slate-600">Téléversez une seule version du Guide Word. Le même fichier sera proposé à tous les Prestataires.</p>
    </div>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="shared-guide-status-title">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
                <h3 id="shared-guide-status-title" class="text-base font-semibold text-slate-900">Guide partagé</h3>
                @if ($guide === null)
                    <p class="mt-2 text-sm text-slate-600">Aucun guide n’a encore été téléversé.</p>
                @elseif ($guideAvailable)
                    <span class="mt-2 inline-flex rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-800">Disponible</span>
                    <p class="mt-2 break-all text-sm font-medium text-slate-800">{{ $guide->file_name }}</p>
                    <p class="mt-1 text-sm text-slate-600">Dernière mise à jour : {{ $guide->updated_at?->format('d/m/Y à H:i') ?? '—' }}</p>
                @else
                    <p class="mt-2 text-sm font-medium text-red-700" role="alert">Le Guide enregistré est indisponible dans le stockage privé. Téléversez une nouvelle version.</p>
                @endif
            </div>
            @if ($guideAvailable || ($guide !== null && $canDeleteGuide))
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    @if ($guideAvailable)
                        <a href="{{ route('gestionnaire.guides.required-documents.download') }}" class="inline-flex min-h-11 shrink-0 items-center justify-center rounded-xl border border-blue-200 bg-white px-4 py-2.5 text-sm font-semibold text-blue-800 hover:bg-blue-50">
                            Télécharger
                        </a>
                    @endif
                    @if ($guide !== null && $canDeleteGuide)
                        <form method="POST" action="{{ route('gestionnaire.guides.required-documents.destroy') }}" data-confirm="Voulez-vous vraiment supprimer le Guide des documents requis ? Cette action est irréversible.">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="inline-flex min-h-11 shrink-0 items-center justify-center rounded-xl border border-red-200 bg-white px-4 py-2.5 text-sm font-semibold text-red-700 hover:bg-red-50">
                                Supprimer le Guide
                            </button>
                        </form>
                    @endif
                </div>
            @endif
        </div>

        @if ($canUploadGuide)
            <form method="POST" action="{{ route('gestionnaire.guides.required-documents.store') }}" enctype="multipart/form-data" class="mt-6 border-t border-slate-100 pt-5">
                @csrf
                <label for="required-documents-guide-file" class="mb-1.5 block text-sm font-medium text-slate-700">
                    {{ $guide === null ? 'Téléverser le Guide Word' : 'Remplacer le Guide Word' }}
                </label>
                <div class="grid min-w-0 gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                    <x-file-upload
                        id="required-documents-guide-file"
                        name="guide"
                        accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                        :max-bytes="10485760"
                        required
                    />
                    <button type="submit" class="inline-flex min-h-11 shrink-0 items-center justify-center rounded-xl bg-blue-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-800">
                        {{ $guide === null ? 'Téléverser le Guide Word' : 'Remplacer le Guide' }}
                    </button>
                </div>
                <p class="mt-2 text-xs text-slate-500">Fichier .docx uniquement, taille maximale : 10 Mo. L’ancien Guide est conservé si le remplacement échoue.</p>
                @error('guide')
                    <p class="mt-2 text-sm font-medium text-red-700" role="alert">{{ $message }}</p>
                @enderror
            </form>
        @else
            <p class="mt-5 border-t border-slate-100 pt-4 text-sm text-slate-600">Seul le Gestionnaire principal peut téléverser ou remplacer le Guide partagé.</p>
        @endif
    </section>

    @if ($guideAvailable)
        <section class="mt-6 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="send-shared-guide-title">
            <h3 id="send-shared-guide-title" class="text-base font-semibold text-slate-900">Envoyer le Guide par e-mail</h3>
            <p class="mt-1 text-sm text-slate-600">Sélectionnez un Prestataire auquel vous avez accès. Son adresse e-mail est récupérée depuis son compte.</p>

            @if ($prestataires->isEmpty())
                <p class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Aucun Prestataire accessible n’est disponible pour l’envoi.</p>
            @else
                <form method="POST" action="{{ route('gestionnaire.guides.required-documents.send') }}" class="mt-5 grid gap-4" data-guide-email-form data-confirmation-dialog="shared-guide-send-confirmation">
                    @csrf
                    <input type="hidden" name="send_token" value="{{ $sendToken }}">
                    <input type="hidden" name="confirmed" value="0" data-guide-email-confirmed>
                    <div>
                        <label for="guide-prestataire-id" class="mb-1.5 block text-sm font-medium text-slate-700">Prestataire destinataire</label>
                        <select id="guide-prestataire-id" name="prestataire_id" required class="form-control min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm">
                            <option value="">Sélectionnez un Prestataire</option>
                            @foreach ($prestataires as $prestataire)
                                <option value="{{ $prestataire->id }}" @selected((string) old('prestataire_id') === (string) $prestataire->id)>{{ $prestataire->name }} — {{ $prestataire->email }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="guide-email-subject" class="mb-1.5 block text-sm font-medium text-slate-700">Objet</label>
                        <input id="guide-email-subject" name="subject" type="text" maxlength="255" required value="{{ old('subject', $defaultSubject) }}" class="form-control min-h-11 w-full rounded-xl border border-slate-300 px-3 text-sm">
                    </div>
                    <div>
                        <label for="guide-email-message" class="mb-1.5 block text-sm font-medium text-slate-700">Message</label>
                        <textarea id="guide-email-message" name="message" rows="7" maxlength="10000" required class="form-control w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">{{ old('message', $defaultMessage) }}</textarea>
                    </div>
                    <p class="text-sm text-slate-600">Pièce jointe : <span class="font-semibold text-slate-800">{{ $guide->file_name }}</span></p>
                    <div>
                        <button type="submit" data-guide-email-submit class="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-800">
                            Envoyer par e-mail
                        </button>
                    </div>
                </form>
                @include('shared.guide-email-confirmation', ['dialogId' => 'shared-guide-send-confirmation'])
            @endif
        </section>
    @endif

    @php($oldPrestataireIds = array_map('strval', (array) old('prestataire_ids', [])))
    @php($bulkGuideSummary = session('bulkGuideSummary'))

    @if (is_array($bulkGuideSummary))
        <section class="mt-6 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" role="status" aria-label="Résumé de l’envoi du Guide">
            <h3 class="text-base font-semibold text-slate-900">Résultat de l’envoi du Guide</h3>
            <p class="mt-1 text-sm text-slate-700">
                {{ $bulkGuideSummary['sentCount'] }} e-mail(s) envoyé(s),
                {{ count($bulkGuideSummary['failures']) }} échec(s),
                {{ count($bulkGuideSummary['invalidEmails']) }} adresse(s) invalide(s),
                {{ count($bulkGuideSummary['duplicateEmails']) }} doublon(s) ignoré(s).
            </p>
            @foreach ([
                'Échecs' => $bulkGuideSummary['failures'],
                'Prestataires sans adresse e-mail valide' => $bulkGuideSummary['invalidEmails'],
                'Adresses en doublon ignorées' => $bulkGuideSummary['duplicateEmails'],
            ] as $groupLabel => $results)
                @if ($results !== [])
                    <div class="mt-3">
                        <h4 class="text-sm font-semibold text-slate-800">{{ $groupLabel }}</h4>
                        <ul class="mt-1 list-inside list-disc space-y-1 text-sm text-slate-600">
                            @foreach ($results as $result)
                                <li>{{ $result['name'] }} — {{ $result['reason'] }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endforeach
        </section>
    @endif

    <section class="mt-6 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" aria-labelledby="send-shared-guide-bulk-title">
        <h3 id="send-shared-guide-bulk-title" class="text-base font-semibold text-slate-900">Envoyer le Guide à plusieurs Prestataires</h3>
        <p class="mt-1 text-sm text-slate-600">La liste contient uniquement les Prestataires accessibles. Sélectionnez jusqu’à 15 destinataires par envoi.</p>

        @unless ($guideAvailable)
            <p class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">
                Le Guide Word est absent ou indisponible dans le stockage privé. Aucun e-mail ne peut être envoyé.
            </p>
        @endunless

        @if ($bulkPrestataires->isEmpty())
            <p class="mt-4 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">Aucun Prestataire accessible n’est disponible pour l’envoi.</p>
        @else
            <form
                id="bulk-guide-email-form"
                method="POST"
                action="{{ route('gestionnaire.prestataires.guide.send-bulk') }}"
                class="mt-5"
                data-guide-email-form
                data-bulk-guide-form
                data-guide-available="{{ $guideAvailable ? 'true' : 'false' }}"
                data-confirmation-dialog="bulk-guide-send-confirmation"
            >
                @csrf
                <input type="hidden" name="send_token" value="{{ $bulkSendToken }}">
                <input type="hidden" name="confirmed" value="0" data-guide-email-confirmed>

                <div class="mb-4 flex flex-col gap-3 rounded-xl bg-slate-50 p-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-5">
                        <label class="inline-flex items-center gap-2 text-sm font-medium text-slate-700">
                            <input
                                type="checkbox"
                                data-guide-select-all
                                aria-label="Sélectionner tout sur cette page"
                                @disabled(! $guideAvailable)
                                class="rounded border-slate-300 text-blue-700 focus:ring-blue-700"
                            >
                            <span>Sélectionner tout</span>
                        </label>
                        <p class="text-sm font-semibold text-slate-800">
                            <span data-guide-selected-count>0</span> Prestataire(s) sélectionné(s)
                        </p>
                    </div>
                    <button
                        type="submit"
                        data-guide-email-submit
                        disabled
                        class="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-700 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-blue-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-800 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
                    >
                        Envoyer le Guide aux Prestataires sélectionnés
                    </button>
                </div>

                <ul class="divide-y divide-slate-100 rounded-xl border border-slate-200">
                    @foreach ($bulkPrestataires as $prestataire)
                        <li class="px-4 py-3">
                            <label class="flex items-start gap-3">
                                <input
                                    type="checkbox"
                                    name="prestataire_ids[]"
                                    value="{{ $prestataire->getKey() }}"
                                    data-guide-recipient-checkbox
                                    aria-label="Sélectionner {{ $prestataire->name }}"
                                    @checked(in_array((string) $prestataire->getKey(), $oldPrestataireIds, true))
                                    @disabled(! $guideAvailable)
                                    class="mt-0.5 rounded border-slate-300 text-blue-700 focus:ring-blue-700"
                                >
                                <span class="min-w-0">
                                    <span class="block text-sm font-semibold text-slate-800">{{ $prestataire->name }}</span>
                                    <span class="block break-all text-sm text-slate-600">{{ $prestataire->email ?: 'Adresse e-mail non renseignée' }}</span>
                                </span>
                            </label>
                        </li>
                    @endforeach
                </ul>
            </form>

            @include('shared.guide-email-confirmation', [
                'dialogId' => 'bulk-guide-send-confirmation',
                'confirmationMessage' => 'Le Guide sera envoyé individuellement à chaque Prestataire sélectionné. Confirmer l’opération ?',
            ])

            <div class="mt-4">
                {{ $bulkPrestataires->links() }}
            </div>
        @endif
    </section>
@endsection
