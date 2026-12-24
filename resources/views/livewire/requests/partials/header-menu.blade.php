{{-- Меню в шапке заявки: $menuLabel, $menuKey, $menuBody = status | more; остальное — из header.blade.php. --}}
<div class="rh-more" wire:key="menu-{{ $menuKey }}" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false; $refs.b.focus()">
    <button type="button" class="btn" x-ref="b" x-on:click="open = ! open" aria-haspopup="true" :aria-expanded="open">{{ $menuLabel }}
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
    </button>
    <div class="rh-menu" x-show="open" x-cloak x-on:click="open = false">
        @if($menuBody === 'status')
            @foreach($menuActs as $key => $a)
                @if($key === 'won' || ($key === 'lost' && ! isset($menuActs['won'])))<hr>@endif
                <button type="button" wire:click="{{ $a['call'] }}" class="{{ $a['danger'] ? 'is-danger' : '' }}"
                        @if($a['confirm']) wire:confirm="{{ $a['confirm'] }}" @endif @if($a['title']) title="{{ $a['title'] }}" @endif>{{ $a['label'] }}</button>
            @endforeach
        @else
            @if($canFlag)<button type="button" wire:click="toggleManualAttention">{{ $manualFlag ? 'Снять флаг внимания' : 'Отметить: требует внимания' }}</button>@endif
            @if($canReassign)<button type="button" wire:click="$dispatch('open-reassign-dialog')">Переподчинить</button>@endif
            @if($canMerge)<button type="button" wire:click="$dispatch('open-merge-dialog')">Объединить с другой заявкой</button>@endif
            @if($canSplitHere)<button type="button" wire:click="$dispatch('open-split-dialog')" title="Вынести часть писем и позиций в отдельную заявку">Разъединить заявку</button>@endif
            @if($canUnlink)
                <button type="button" wire:click="unlinkInheritance" title="Если заявка по ошибке считается продолжением архивной"
                        wire:confirm="Отвязать эту заявку от архивной {{ $req->inheritanceParent?->internal_code }}? Связи позиций будут деактивированы (история сохранится).">Отвязать от {{ $req->inheritanceParent?->internal_code ?? 'архивной' }}</button>
            @endif
            @if($canSeeMail)<a href="{{ route('mail.inbox', ['request' => $req->id]) }}">Письма заявки в «Почте»</a>@endif
            @if($canMarkReseller)<button type="button" wire:click="toggleReseller" title="Отметка на адресе клиента, видна во всех его заявках">{{ $this->clientIsReseller ? 'Снять отметку «перепродавец»' : 'Отметить клиента перепродавцом' }}</button>@endif
        @endif
    </div>
</div>
