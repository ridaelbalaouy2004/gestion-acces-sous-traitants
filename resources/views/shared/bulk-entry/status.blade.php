@php
    $statusPresentation = match ($status) {
        'draft' => ['Brouillon', 'bg-slate-100 text-slate-700'],
        'pending' => ['En attente', 'bg-amber-100 text-amber-800'],
        'in_review' => ['En revue', 'bg-blue-100 text-blue-800'],
        'returned' => ['À corriger', 'bg-orange-100 text-orange-800'],
        'approved' => ['Approuvée', 'bg-emerald-100 text-emerald-800'],
        'completed' => ['Terminée', 'bg-emerald-100 text-emerald-800'],
        'removed' => ['Retirée', 'bg-slate-100 text-slate-500'],
        default => [$status, 'bg-slate-100 text-slate-700'],
    };
@endphp
<span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold {{ $statusPresentation[1] }}">
    {{ $statusPresentation[0] }}
</span>
