{{-- Шапка раздела «Календари» (Livewire CalendarGift\Tabs). --}}
<div style="display: flex; flex-direction: column; gap: 14px;">
    <div style="display: flex; align-items: baseline; gap: 12px; flex-wrap: wrap;">
        <h1 style="font-size: 18px; font-weight: 600; margin: 0;">Календари {{ config('services.calendar_gift.campaign') }}</h1>
        <span style="font-size: 13px; color: var(--fg-3);">@if($balance['kept'])в офисе <b style="color: {{ $balance['office'] < 0 ? 'var(--red-700)' : 'var(--fg-1)' }};">{{ $balance['office'] }}</b> · всего осталось {{ $balance['total'] }} · @endif выдано {{ $balance['issued'] }} шт. · ждут {{ $waiting }}</span>
        @if($plan && $plan['shortFrom'])<a href="{{ route('calendar-gift.index', ['tab' => 'stock']) }}" class="chip chip-danger">привезти в офис {{ $plan['short'] }} шт. к {{ $plan['shortFrom']->format('d.m') }}</a>@endif
        <span style="flex: 1;"></span>
        <a href="{{ route('calendar-gift.poster') }}" class="btn btn-sm">Лист с QR для офиса</a>
    </div>
    <div style="display: flex; gap: 4px; flex-wrap: wrap; border-bottom: 1px solid var(--border);">
        @foreach(\App\Livewire\CalendarGift\Tabs::TABS as $key => $label)
            <a href="{{ route('calendar-gift.index', $key === 'issue' ? [] : ['tab' => $key]) }}" @if($tab === $key) aria-current="page" @endif
               style="padding: 8px 12px; font-size: 13px; font-weight: 500; white-space: nowrap; margin-bottom: -1px; border-bottom: 2px solid {{ $tab === $key ? 'var(--accent)' : 'transparent' }}; color: {{ $tab === $key ? 'var(--fg-1)' : 'var(--fg-2)' }};">{{ $label }}@isset($counts[$key]) <span style="color: var(--fg-3); font-variant-numeric: tabular-nums;">{{ $counts[$key] }}</span>@endisset</a>
        @endforeach
    </div>
</div>
