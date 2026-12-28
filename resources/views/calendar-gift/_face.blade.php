{{-- Лицо к оценке анкеты: от недовольного (1) до счастливого (7). Свой рисунок, а не эмодзи: те на каждом телефоне разные. $grade — SurveyGrade. --}}
@php
    [$color, $mouth] = [
        1 => ['#e0605a', 'M10 24Q16 16 22 24M8 8.3l5 2.4M24 8.3l-5 2.4'],
        2 => ['#e88052', 'M10 23.6Q16 17 22 23.6'],
        3 => ['#efa24b', 'M10.5 22.8Q16 18.6 21.5 22.8'],
        4 => ['#f3c14f', 'M11 21.8Q16 20.2 21 21.8'],
        5 => ['#cdcf5c', 'M11 20.4Q16 23.4 21 20.4'],
        6 => ['#93c464', 'M10 19.4Q16 26 22 19.4'],
        7 => ['#58b06c', 'M9 18.4H23Q22 26.6 16 26.6T9 18.4Z'],
    ][$grade->value];
@endphp
<svg viewBox="0 0 32 32" aria-hidden="true"><circle cx="16" cy="16" r="15" fill="{{ $color }}"/><circle cx="11" cy="13.4" r="1.9" fill="#2b3044"/><circle cx="21" cy="13.4" r="1.9" fill="#2b3044"/><path d="{{ $mouth }}" fill="{{ $grade->value === 7 ? '#2b3044' : 'none' }}" stroke="#2b3044" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
