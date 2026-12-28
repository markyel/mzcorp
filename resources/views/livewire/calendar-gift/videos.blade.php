{{-- «Календари» → «Ролики» (Livewire CalendarGift\Videos): просмотры по QR-кодам. --}}
@php
    $th = 'padding: 8px 10px; font-weight: 500; text-align: right; white-space: nowrap;';
    $td = 'padding: 8px 10px; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums;';
    $n = fn (int $v) => $v ?: '—';
@endphp
<div style="display: flex; flex-direction: column; gap: 14px;">
    <div style="font-size: 13px; color: var(--fg-2);">Сколько людей открыли ролик по QR-коду. Один телефон считаем один раз; повторы видны в «Запусков».</div>
    @if($rows->isEmpty())
        <div style="padding: 24px; text-align: center; font-size: 13px; color: var(--fg-3); border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface);">Роликов пока нет.</div>
    @else
        <div style="overflow-x: auto; border: 1px solid var(--border); border-radius: 8px; background: var(--bg-surface);">
            <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                <thead><tr style="color: var(--fg-3); font-size: 12px; border-bottom: 1px solid var(--border-strong);">
                    <th style="{{ $th }} text-align: left;">Лист календаря</th>
                    <th style="{{ $th }}">Открыли</th>
                    <th style="{{ $th }}">Смотрели</th>
                    <th style="{{ $th }}">Досмотрели</th>
                    <th style="{{ $th }}">Запусков</th>
                    <th style="{{ $th }}">Открыли раньше времени</th>
                </tr></thead>
                <tbody>
                @foreach($rows as ['video' => $video, 'clip' => $clip, 'stub' => $stub])
                    <tr wire:key="v-{{ $video->id }}" style="border-top: 1px solid var(--border-subtle);">
                        <td style="padding: 8px 10px;"><a href="{{ $video->url() }}" target="_blank" rel="noopener" style="font-weight: 600; color: var(--fg-1);">{{ $video->title() }}</a>
                            @if(! $video->has_clip)<span style="color: var(--fg-3);">· пока «Ещё рано!»</span>@endif</td>
                        @foreach(['opened', 'watched', 'finished', 'plays'] as $key)<td style="{{ $td }}">{{ $n($clip[$key]) }}</td>@endforeach
                        <td style="{{ $td }} color: var(--fg-3);">{{ $n($stub['opened']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
