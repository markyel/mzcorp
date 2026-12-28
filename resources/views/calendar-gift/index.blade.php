{{-- «Календари» — выдача фирменных календарей: вкладка = свой Livewire-компонент. --}}
@php($tab = array_key_exists((string) request('tab'), \App\Livewire\CalendarGift\Tabs::TABS) ? (string) request('tab') : 'issue')
<x-app-layout>
    <div class="py-4 px-4">
        <div class="max-w-[1440px] mx-auto" style="display: flex; flex-direction: column; gap: 14px;">
            <livewire:calendar-gift.tabs :tab="$tab" />
            @if($tab === 'pickup')
                <livewire:calendar-gift.pickup />
            @elseif($tab === 'orders')
                <livewire:calendar-gift.orders />
            @elseif($tab === 'stock')
                <livewire:calendar-gift.stock />
            @elseif($tab === 'surveys')
                <livewire:calendar-gift.surveys />
            @elseif($tab === 'videos')
                <livewire:calendar-gift.videos />
            @elseif($tab === 'all')
                <livewire:calendar-gift.recipients />
            @else
                <livewire:calendar-gift.issue />
            @endif
        </div>
    </div>
</x-app-layout>
