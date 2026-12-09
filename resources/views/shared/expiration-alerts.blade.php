@if ($alerts !== [])
    <div class="mt-2 space-y-1 whitespace-normal" aria-label="Alertes d’expiration">
        @foreach ($alerts as $alert)
            <div class="text-xs leading-4 {{ $alert['tone'] === 'expired' ? 'text-red-700' : 'text-amber-800' }}">
                <span class="font-semibold">{{ $alert['message'] }}</span>
                <span class="block text-slate-600">{{ $alert['label'] }}</span>
                @if (($showExpirationDate ?? false) && isset($alert['expires_at']))
                    <span class="block text-slate-500">{{ \Illuminate\Support\Carbon::parse($alert['expires_at'])->format('d/m/Y') }}</span>
                @endif
            </div>
        @endforeach
    </div>
@endif
