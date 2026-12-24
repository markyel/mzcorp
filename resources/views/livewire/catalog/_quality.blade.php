{{-- Точность подбора: что прислал клиент × верно / другая карточка / не подобрала, и доля верных по неделям --}}
@php
    $share = fn (int $n, int $of) => $of > 0 ? round(100 * $n / $of).' %' : '—';
    $tone = fn (?int $p) => $p === null ? 'var(--fg-3)' : ($p >= 80 ? 'var(--emerald-700)' : ($p >= 50 ? 'var(--amber-700)' : 'var(--red-700)'));
    $thisWeek = now()->startOfWeek()->toDateString();
@endphp
@if($q['weeks'] !== [])
    <div class="ds-card mb-4" style="overflow: hidden" data-quality>
        <div style="padding: 12px 16px 8px">
            <div style="font-size: 14px; font-weight: 600; color: var(--fg-1)">Как система подбирает карточки сама</div>
            <div style="font-size: 12.5px; color: var(--fg-2); margin-top: 2px">
                Первая карточка, поставленная до КП, против карточки в КП. Итог — за последние недели ({{ $q['summed'] }}), по дате прихода позиции. «Предложена» — система не уверена и просит менеджера подтвердить карточку; рядом — как часто она угадала.
                @if($q['counted_at']) Посчитано {{ $q['counted_at']->format('d.m.Y H:i') }}.@endif
            </div>
        </div>
        <div style="overflow-x: auto">
            <table style="width: 100%; border-collapse: collapse; font-size: 13px; font-variant-numeric: tabular-nums">
                <thead>
                    <tr style="color: var(--fg-2); font-size: 12px">
                        <th style="text-align: left; padding: 6px 16px; font-weight: 500; white-space: nowrap">Что прислал клиент</th>
                        @foreach(['Позиций с КП', 'Верно', 'Другая карточка', 'Предложена', 'Не подобрала'] as $h)
                            <th style="text-align: right; padding: 6px 12px; font-weight: 500; white-space: nowrap">{{ $h }}</th>
                        @endforeach
                        @foreach($q['weeks'] as $w)
                            <th style="text-align: right; padding: 6px 10px; font-weight: 500; white-space: nowrap{{ $loop->first ? '; border-left: 1px solid var(--border); padding-left: 16px' : '' }}" title="Верно за неделю с {{ \Illuminate\Support\Carbon::parse($w)->format('d.m.Y') }}{{ $w === $thisWeek ? ' — неделя не закончилась, КП ещё придут' : '' }}">{{ $loop->first ? 'Верно, неделя с ' : '' }}{{ \Illuminate\Support\Carbon::parse($w)->format('d.m') }}{{ $w === $thisWeek ? '…' : '' }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($q['kinds'] as $key => $k)
                        <tr wire:key="quality-{{ $key }}" style="border-top: 1px solid var(--border){{ $key === 'total' ? '; font-weight: 600' : '' }}">
                            <td style="padding: 7px 16px; white-space: nowrap">{{ $k['label'] }}</td>
                            <td style="text-align: right; padding: 7px 12px">{{ $k['quoted'] }}</td>
                            <td style="text-align: right; padding: 7px 12px; color: {{ $tone($k['quoted'] > 0 ? (int) round(100 * $k['matched'] / $k['quoted']) : null) }}">{{ $share($k['matched'], $k['quoted']) }}</td>
                            <td style="text-align: right; padding: 7px 12px">{{ $share($k['other'], $k['quoted']) }}</td>
                            <td style="text-align: right; padding: 7px 12px; white-space: nowrap">{{ $share($k['suggested'], $k['quoted']) }}@if($k['suggested'] > 0) <span style="color: var(--fg-2); font-weight: 400" title="Предложенная карточка оказалась в КП: {{ $k['suggested_right'] }} из {{ $k['suggested'] }}">верно {{ $share($k['suggested_right'], $k['suggested']) }}</span>@endif</td>
                            <td style="text-align: right; padding: 7px 12px">{{ $share($k['missed'], $k['quoted']) }}</td>
                            @foreach($k['weeks'] as $w => $p)
                                <td style="text-align: right; padding: 7px 10px; color: var(--fg-1){{ $loop->first ? '; border-left: 1px solid var(--border)' : '' }}">{{ $p === null ? '—' : $p.' %' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
