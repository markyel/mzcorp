{{-- Лист в офис: QR на бота с меткой офиса — подписка, запись и код получения сразу. Печатается с этой же страницы. --}}
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Календарь {{ config('services.calendar_gift.campaign') }} — лист для офиса</title>
    <style>
        body { margin: 0; font-family: Inter, Arial, sans-serif; color: #14181f; background: #fff; }
        main { max-width: 760px; margin: 0 auto; padding: 40px 24px; text-align: center; }
        h1 { font-size: 40px; line-height: 1.15; margin: 0 0 12px; }
        p { font-size: 20px; line-height: 1.45; margin: 0 0 28px; }
        .codes { display: flex; justify-content: center; gap: 48px; flex-wrap: wrap; margin-bottom: 28px; }
        .codes img { width: 280px; height: 280px; display: block; }
        .codes b { font-size: 24px; }
        ol { display: inline-block; text-align: left; font-size: 20px; line-height: 1.6; margin: 0; padding-left: 28px; }
        .bar { padding: 12px; text-align: center; border-bottom: 1px solid #dfe3ea; }
        .bar button, .bar a { font: 500 14px Inter, Arial, sans-serif; padding: 8px 14px; margin: 0 4px; border: 1px solid #c3cad5; border-radius: 6px; background: #fff; color: #14181f; text-decoration: none; cursor: pointer; }
        @media print { .bar { display: none; } main { padding-top: 0; } }
    </style>
</head>
<body>
    <div class="bar"><button type="button" onclick="window.print()">Напечатать</button><a href="{{ route('calendar-gift.index') }}">К выдаче</a></div>
    <main>
        <h1>Календарь MyZip {{ config('services.calendar_gift.campaign') }} в подарок</h1>
        <p>Подписчикам нашего канала. Наведите камеру телефона на код.</p>
        <div class="codes">
            @foreach(\App\Livewire\CalendarGift\Recipients::officeLinks() as $link)
                <div>
                    <b>{{ $link['label'] }}</b>
                    @if($link['qr'])<img src="{{ $link['qr'] }}" alt="QR-код: {{ $link['url'] }}">@else<div style="width: 280px; padding: 40px 0; font-size: 16px; overflow-wrap: anywhere;">{{ $link['url'] }}</div>@endif
                </div>
            @endforeach
        </div>
        <ol>
            <li>Подпишитесь на канал.</li>
            <li>Оставьте имя, компанию и телефон.</li>
            <li>Назовите код секретарю или менеджеру.</li>
        </ol>
    </main>
</body>
</html>
