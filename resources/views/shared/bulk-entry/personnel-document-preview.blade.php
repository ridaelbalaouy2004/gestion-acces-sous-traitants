<section class="mt-5 space-y-3 border-t border-slate-200 pt-4" aria-labelledby="personnel-preview-title-{{ $document->getKey() ?: 'new' }}">
    <div>
        <h3 id="personnel-preview-title-{{ $document->getKey() ?: 'new' }}" class="text-sm font-semibold text-slate-900">Contenu de la liste du personnel</h3>
        <p class="mt-1 text-xs text-slate-600">La validation du document Excel et la décision sur chaque ligne sont deux opérations distinctes.</p>
    </div>

    @if ($rows === null || $rows->total() === 0)
        <p class="rounded-lg border border-dashed border-slate-300 bg-white px-3 py-4 text-sm text-slate-600">Aucune ligne soumise n’est associée à ce document.</p>
    @else
        <p class="text-sm font-medium text-slate-700">{{ $rows->total() }} ligne(s) soumise(s)</p>
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
            <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
                <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-600">
                    <tr>
                        <th scope="col" class="whitespace-nowrap px-3 py-2.5">Ligne</th>
                        @foreach ($columns as $definition)
                            <th scope="col" class="whitespace-nowrap px-3 py-2.5">{{ $definition['label'] }}</th>
                        @endforeach
                        <th scope="col" class="whitespace-nowrap px-3 py-2.5">Statut</th>
                        <th scope="col" class="min-w-48 px-3 py-2.5">Motif de retour</th>
                        <th scope="col" class="whitespace-nowrap px-3 py-2.5">Revue</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-slate-800">
                    @foreach ($rows as $row)
                        <tr>
                            <td class="whitespace-nowrap px-3 py-2.5">{{ $row->source_row_number ?? $rows->firstItem() + $loop->index }}</td>
                            @foreach ($columns as $field => $definition)
                                <td class="whitespace-nowrap px-3 py-2.5">{{ filled($row->data[$field] ?? null) ? $row->data[$field] : '—' }}</td>
                            @endforeach
                            <td class="whitespace-nowrap px-3 py-2.5">
                                @include('shared.bulk-entry.status', ['status' => $row->status])
                            </td>
                            <td class="max-w-72 whitespace-pre-wrap px-3 py-2.5">{{ $row->return_reason ?: '—' }}</td>
                            <td class="whitespace-nowrap px-3 py-2.5">
                                <a href="{{ route('gestionnaire.employees.bulk.show', $row->batch) }}" class="font-semibold text-blue-700 hover:text-blue-900">
                                    Ouvrir la revue
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($rows->hasPages())
            <div class="rounded-xl border border-slate-200 bg-white px-3 py-2">{{ $rows->links() }}</div>
        @endif
    @endif
</section>
