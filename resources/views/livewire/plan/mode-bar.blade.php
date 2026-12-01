{{-- Полоса «Режим плана» (Livewire Plan\ModeBar) — под шапкой, пока менеджер делает шаг из «Моего плана».
     Опрос раз в 30 с: система увидела результат — полоса зеленеет. Стили телефона — блоком <style>. --}}
@php
    $m = $gone ? null : $this->mode;
    $M = \App\Services\Plan\PlanMarkService::class;
    $S = \App\Services\Plan\PlanModeService::class;
@endphp
<div>
    @if($m)
        @php
            $st = $this->state;
            [$dot, $stText] = match ($st) {
                $S::DONE => ['var(--emerald-500, #10b981)', 'Готово — система увидела результат'],
                $S::CHECKING => ['var(--sky-500)', 'По заявке есть изменения — система проверяет'],
                default => ['var(--amber-600, #d97706)', 'Система ещё не видит результата'],
            };
            $planUrl = route('plan.index', $m['owner_id'] ? ['m' => $m['owner_id']] : []);
            $btn = 'display: inline-flex; align-items: center; justify-content: center; gap: 6px; height: 34px; padding: 0 12px; border: 1px solid rgba(255,255,255,.22); border-radius: 6px; background: transparent; font: 500 13px var(--font-sans); color: #fff; cursor: pointer; white-space: nowrap;';
        @endphp
        <div class="pmb" role="region" aria-label="Режим плана" wire:poll.30s x-data="{ hint: false, later: false }"
             style="position: sticky; top: var(--topbar-h); z-index: 29; background: var(--neutral-900); color: #fff;">
            <style>
                .pmb-later button:hover { background: var(--bg-hover) !important; }
                @media (max-width: 767px) {
                    .pmb-row { padding: 8px 10px !important; gap: 8px !important; }
                    .pmb-head { flex-basis: 100% !important; }
                    .pmb-label-long { display: none !important; }
                    .pmb-actions { flex-basis: 100%; }
                    .pmb-main { flex: 1 1 auto !important; height: 40px !important; }
                    .pmb-actions button, .pmb-actions > div > button { height: 40px !important; }
                }
            </style>
            <div class="pmb-row" style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 8px 16px 8px 20px;">
                <div class="pmb-head" style="flex: 1 1 360px; min-width: 0; display: flex; align-items: center; gap: 12px;">
                    <a href="{{ $planUrl }}" style="flex-shrink: 0; color: #fff; font-size: 13px; font-weight: 600; text-decoration: none;">
                        <span class="pmb-label-long">Мой план · </span>шаг {{ $m['position'] }} из {{ $m['total'] }}
                    </a>
                    <span style="width: 1px; height: 22px; background: rgba(255,255,255,.2); flex-shrink: 0;"></span>
                    <div style="min-width: 0; flex: 1;">
                        <div style="font-size: 14px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ $m['action'] }}</div>
                        <div style="display: flex; align-items: center; gap: 6px; margin-top: 1px; font-size: 12.5px; color: var(--neutral-300);">
                            <span style="width: 8px; height: 8px; border-radius: 999px; background: {{ $dot }}; flex-shrink: 0;"></span>
                            <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ $stText }} · <span class="mono">{{ $m['code'] }}</span></span>
                        </div>
                    </div>
                </div>
                <div class="pmb-actions" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <button type="button" x-on:click="hint = ! hint" :aria-expanded="hint" style="{{ $btn }}" :style="{ background: hint ? 'rgba(255,255,255,.12)' : 'transparent' }">
                        Что сделать <span x-text="hint ? '▴' : '▾'"></span>
                    </button>
                    <div style="position: relative;" x-on:click.outside="later = false">
                        <button type="button" x-on:click="later = ! later" style="{{ $btn }}">Отложить ▾</button>
                        <div x-show="later" x-cloak class="pmb-later" style="position: absolute; top: 40px; right: 0; z-index: 31; min-width: 200px; background: var(--bg-surface); border: 1px solid var(--border); border-radius: 8px; box-shadow: var(--shadow-md); padding: 4px;">
                            @foreach($M::POSTPONE as $key => $text)
                                <button type="button" wire:click="postpone(@js($key))" x-on:click="later = false"
                                        style="display: block; width: 100%; text-align: left; padding: 9px 10px; font-size: 13px; color: var(--fg-1); border-radius: 6px; background: none; border: 0; cursor: pointer;">{{ \Illuminate\Support\Str::ucfirst($text) }}</button>
                            @endforeach
                        </div>
                    </div>
                    <button type="button" class="pmb-main" wire:click="finish" wire:loading.attr="disabled"
                            style="{{ $btn }} background: var(--accent); border-color: var(--accent); font-weight: 600;">
                        {{ $st === $S::DONE ? 'К следующему шагу' : 'Сделал — к следующему шагу' }} ›
                    </button>
                    <button type="button" wire:click="leave" style="{{ $btn }} border-color: transparent; color: var(--neutral-300);">Выйти из плана</button>
                </div>
            </div>
            <div x-show="hint" x-cloak style="padding: 10px 20px 12px; border-top: 1px solid rgba(255,255,255,.1); background: var(--neutral-800);">
                <div style="font-size: 12px; font-weight: 600; color: var(--neutral-300); margin-bottom: 3px;">Что сделать · {{ $m['code'] }} · {{ $m['client'] }}</div>
                <div style="font-size: 14px; line-height: 1.5; max-width: 860px; overflow-wrap: anywhere;">{{ $m['comment'] !== '' ? $m['comment'] : $m['action'] }}</div>
            </div>
        </div>
    @endif
</div>
