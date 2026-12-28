{{-- Анкета клиента вместо подписки на канал (CalendarSurveyController). Открывается на myzipcalendar.ru/anketa — оформление
     как у public/myzipcalendar/index.html, вопросы как в бланке public/myzipcalendar/anketa.pdf. --}}
@php
    use App\Enums\SurveyGrade;
    use App\Models\CalendarGiftRecipient;
    use App\Models\CalendarGiftSurvey;

    $site = rtrim((string) config('services.calendar_gift.site_url'), '/');
    $hours = trim((string) config('services.calendar_gift.pickup_hours'));
    $address = CalendarGiftRecipient::pickupAddress();
    $n = 0;
@endphp
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Анкета клиента — календарь Мой ЗиП {{ $campaign }}</title>
    <link rel="icon" href="{{ $site }}/logo.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;700&display=swap&subset=cyrillic" rel="stylesheet">
    <style>
        :root { --red: #e94a4b; --red-dark: #c93536; --dark: #373d53; --ink: #050505; --muted: #636878; --line: #d9dce3; --soft: #f6f7f8; --footer: #23272a; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Roboto, Arial, sans-serif; color: var(--ink); background: var(--soft); font-size: 16px; line-height: 1.5; }
        a { color: inherit; }
        .wrap { max-width: 860px; margin: 0 auto; padding-inline: 20px; }
        .top { border-bottom: 1px solid var(--line); background: #fff; }
        .top .wrap { display: flex; align-items: center; gap: 10px 16px; padding-block: 14px; flex-wrap: wrap; }
        .brand { display: flex; align-items: center; gap: 12px; text-decoration: none; }
        .brand img { width: 52px; height: auto; display: block; }
        .brand b { display: block; font-size: 20px; color: var(--dark); }
        .brand span span { display: block; font-size: 13px; color: var(--muted); }
        .top .tel { margin-left: auto; font-size: 15px; font-weight: 500; text-decoration: none; white-space: nowrap; }
        main { padding-block: 36px 56px; }
        h1 { margin: 0 0 10px; font-size: clamp(28px, 4vw, 38px); line-height: 1.15; font-weight: 500; color: var(--dark); }
        .lead { margin: 0 0 24px; font-size: 17px; color: #3d4252; max-width: 38em; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 6px; padding: 22px 24px 24px; margin: 0 0 16px; min-width: 0; }
        fieldset.card { display: block; }
        .q { display: block; padding: 0; margin: 0; font-size: 18px; font-weight: 500; color: var(--dark); }
        .q i { font-style: normal; color: var(--red-dark); }
        fieldset.card > legend { float: left; width: 100%; }
        fieldset.card > legend + * { clear: both; }
        .ask { margin: 2px 0 14px; color: #3d4252; }
        .grades { display: flex; flex-wrap: wrap; gap: 7px; }
        .grades label { position: relative; }
        .grades input { position: absolute; opacity: 0; inset: 0; width: 100%; height: 100%; margin: 0; cursor: pointer; }
        .grades span { display: flex; align-items: center; min-height: 44px; padding: 8px 10px; border: 1px solid #b9bdc9; border-radius: 5px; font-size: 15px; color: var(--dark); background: #fff; }
        .grades input:hover + span { border-color: var(--dark); }
        .grades input:checked + span { background: var(--dark); border-color: var(--dark); color: #fff; font-weight: 500; }
        .grades input:focus-visible + span { outline: 3px solid rgba(233, 74, 75, .45); outline-offset: 2px; }
        .grades svg { display: none; }
        .grades em { font-style: normal; }
        .ends { display: none; }
        .field { display: block; margin-top: 16px; font-size: 15px; font-weight: 500; color: var(--dark); }
        .field small { font-size: 14px; font-weight: 400; color: var(--muted); }
        .field input, .field textarea { display: block; width: 100%; margin-top: 6px; padding: 11px 12px; border: 1px solid #b9bdc9; border-radius: 5px; font: 400 16px/1.4 Roboto, Arial, sans-serif; color: var(--ink); background: #fff; }
        .field textarea { min-height: 48px; resize: vertical; }
        .field input:focus-visible, .field textarea:focus-visible { outline: 3px solid rgba(233, 74, 75, .35); border-color: var(--red); }
        .two { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 20px; }
        .pick { display: flex; align-items: flex-start; gap: 10px; min-height: 44px; padding: 11px 0; cursor: pointer; }
        .pick input { width: 20px; height: 20px; margin: 2px 0 0; flex: none; accent-color: var(--red-dark); }
        .pick small { display: block; font-size: 14px; color: var(--muted); }
        .err { display: block; margin-top: 8px; font-size: 14px; font-weight: 500; color: #b3261e; }
        .alert { padding: 14px 18px; margin: 0 0 16px; border: 1px solid #b3261e; border-radius: 6px; background: #fff; color: #b3261e; font-weight: 500; }
        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 52px; padding: 14px 30px; border-radius: 5px; font: 500 16px/1.4 Roboto, Arial, sans-serif; text-decoration: none; border: 2px solid var(--red-dark); cursor: pointer; }
        .btn-red { background: var(--red-dark); color: #fff; }
        .btn-red:hover { background: #ad2a2b; }
        .btn-line { background: #fff; color: var(--red-dark); }
        .btn:disabled { opacity: .6; cursor: default; }
        .btn:focus-visible, a:focus-visible { outline: 3px solid rgba(233, 74, 75, .45); outline-offset: 2px; }
        .code { display: inline-block; margin: 6px 0 4px; font-size: 44px; line-height: 1.2; font-weight: 700; letter-spacing: .12em; color: var(--dark); font-variant-numeric: tabular-nums; }
        .trap { position: absolute; left: -9999px; }
        footer { background: var(--footer); color: #c9ccd3; font-size: 14px; }
        footer .wrap { display: flex; gap: 10px 24px; flex-wrap: wrap; justify-content: space-between; padding-block: 24px; }
        @media (max-width: 640px) {
            .card { padding: 18px 16px 20px; }
            .two { grid-template-columns: minmax(0, 1fr); }
            .top .tel { margin-left: 0; }
            .card { margin-bottom: 12px; }
            /* Оценки в один ряд: лица от недовольного до счастливого, слова — по краям и у выбранной. */
            .ask { margin-bottom: 10px; }
            .grades { flex-flow: row-reverse nowrap; gap: 5px; }
            .grades label { flex: 1 1 0; min-width: 0; }
            .grades span { justify-content: center; padding: 0; }
            .grades svg { display: block; width: min(30px, 88%); height: auto; }
            .grades:has(input:checked) input:not(:checked) + span svg { opacity: .45; }
            .grades input:checked + span { background: #fff; box-shadow: inset 0 0 0 1px var(--dark); }
            .grades input:checked + span svg { width: min(34px, 96%); }
            .grades em { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
            .ends { display: flex; justify-content: space-between; gap: 8px; margin-top: 6px; font-size: 13px; line-height: 18px; color: var(--muted); }
            .ends strong { font-weight: 700; color: var(--dark); }
            fieldset .field { margin-top: 12px; }
            fieldset .field small { display: none; }
            .btn { width: 100%; }
        }
    </style>
</head>
<body>
<header class="top">
    <div class="wrap">
        <a class="brand" href="{{ $site }}/">
            <img src="{{ $site }}/logo.svg" alt="Мой ЗиП">
            <span><b>Мой ЗиП</b><span>Запчасти для лифтов и эскалаторов</span></span>
        </a>
        <a class="tel" href="tel:+74955653772">+7 (495) 565-37-72</a>
    </div>
</header>
<main>
    <div class="wrap">
    @if($mine)
        <h1>Спасибо за ваши ответы!</h1>
        <div class="card">
            @if(! $created)
                <p style="margin: 0;">Вы уже в списке получателей календаря Мой ЗиП {{ $campaign }}, второй раз записываться не нужно. @if($mine->isIssued())Календарь вы уже получили.@elseif($mine->delivery === CalendarGiftRecipient::DELIVERY_PICKUP)Его выдадут в офисе по имени и телефону.@elseПоложим его в ваш заказ.@endif</p>
            @elseif($mine->delivery === CalendarGiftRecipient::DELIVERY_PICKUP)
                <p style="margin: 0;">Календарь Мой ЗиП {{ $campaign }} за вами. Код получения:</p>
                <div class="code">{{ $mine->pickup_code }}</div>
                <p style="margin: 0 0 12px;">Запишите его или сделайте снимок экрана: по этому коду календарь выдадут в офисе.</p>
                <p style="margin: 0;">{{ $ready ? 'Приезжайте в рабочий день.' : 'Когда календарь можно будет забрать, сообщим: '.$mine->phone.'.' }}<br>Адрес: {{ $address }}{{ $hours !== '' ? ', '.$hours : '' }}.</p>
            @else
                <p style="margin: 0;">Календарь Мой ЗиП {{ $campaign }} за вами. {{ $mine->invoice_number ? 'Положим его в заказ по счёту № '.$mine->invoice_number.'.' : 'Положим его в ваш следующий заказ. Когда будет счёт, назовите его номер по телефону +7 (495) 565-37-72 или напишите на info@myzip.ru.' }}</p>
            @endif
        </div>
        <a class="btn btn-line" href="{{ route('calendar-survey.show', ['new' => 1], false) }}">Заполнить анкету на другого человека</a>
    @elseif(! $open)
        <h1>Запись на календарь закончилась</h1>
        <p class="lead">Календари {{ $campaign }} уже распределены. Спасибо, что вы с нами!</p>
        <a class="btn btn-line" href="{{ $site }}/">На страницу календаря</a>
    @else
        <h1>Анкета клиента</h1>
        <p class="lead">Нет Telegram и MAX — ответьте на несколько вопросов о нашей работе, и календарь Мой ЗиП {{ $campaign }} ваш. Обязательны только оценки и контакты.</p>
        @if($errors->any())
            <div class="alert" role="alert">Анкета ещё не отправлена: проверьте отмеченные места.</div>
        @endif
        <form method="post" action="{{ route('calendar-survey.store', [], false) }}" id="survey" novalidate>
            <div class="trap" aria-hidden="true"><label>Сайт <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
            @foreach(CalendarGiftSurvey::RATINGS as $key => [$title, $question])
                <fieldset class="card" id="q-{{ $key }}">
                    <legend class="q"><i>{{ ++$n }}.</i> {{ $title }}</legend>
                    <p class="ask">{{ $question }}</p>
                    <div class="grades">
                        @foreach(SurveyGrade::cases() as $grade)
                            <label><input type="radio" name="{{ $key }}" value="{{ $grade->value }}" @checked((string) old($key) === (string) $grade->value)><span>@include('calendar-gift._face')<em>{{ $grade->label() }}</em></span></label>
                        @endforeach
                    </div>
                    <div class="ends" aria-hidden="true"><span>{{ SurveyGrade::Unacceptable->label() }}</span><strong></strong><span>{{ SurveyGrade::Excellent->label() }}</span></div>
                    @error($key)<span class="err">{{ $message }}</span>@enderror
                    <label class="field">Комментарии и предложения <small>по желанию</small>
                        <textarea name="{{ $key }}_comment" rows="1" maxlength="2000">{{ old($key.'_comment') }}</textarea></label>
                    @error($key.'_comment')<span class="err">{{ $message }}</span>@enderror
                </fieldset>
            @endforeach
            @foreach(CalendarGiftSurvey::TEXTS as $key => [$title, $question])
                <div class="card" id="q-{{ $key }}">
                    <label class="field" style="margin-top: 0; font-weight: 400;"><span class="q"><i>{{ ++$n }}.</i> {{ $title }} <small>по желанию</small></span>
                        @if($question)<span style="font-size: 16px; color: #3d4252;">{{ $question }}</span>@endif
                        <textarea name="{{ $key }}" rows="2" maxlength="4000">{{ old($key) }}</textarea></label>
                    @error($key)<span class="err">{{ $message }}</span>@enderror
                </div>
            @endforeach
            <div class="card">
                <h2 class="q">Кому передать календарь</h2>
                <label class="field">ФИО<input type="text" name="contact_name" value="{{ old('contact_name') }}" maxlength="255" autocomplete="name"></label>
                @error('contact_name')<span class="err">{{ $message }}</span>@enderror
                <div class="two">
                    <div><label class="field">Организация<input type="text" name="company_name" value="{{ old('company_name') }}" maxlength="255" autocomplete="organization"></label>
                        @error('company_name')<span class="err">{{ $message }}</span>@enderror</div>
                    <div><label class="field">Телефон или e-mail<input type="text" name="phone" value="{{ old('phone') }}" maxlength="50"></label>
                        @error('phone')<span class="err">{{ $message }}</span>@enderror</div>
                </div>
                <div role="radiogroup" aria-label="Как получить календарь" style="margin-top: 14px;">
                    <label class="pick"><input type="radio" name="delivery" value="{{ CalendarGiftRecipient::DELIVERY_PICKUP }}" @checked(old('delivery') === CalendarGiftRecipient::DELIVERY_PICKUP)>
                        <span>Заберу сам из офиса<small>{{ $address }}{{ $hours !== '' ? ', '.$hours : '' }}</small></span></label>
                    <label class="pick"><input type="radio" name="delivery" value="{{ CalendarGiftRecipient::DELIVERY_WITH_ORDER }}" @checked(old('delivery') === CalendarGiftRecipient::DELIVERY_WITH_ORDER)>
                        <span>Положите в мой очередной заказ</span></label>
                    @error('delivery')<span class="err">{{ $message }}</span>@enderror
                </div>
                <div id="invoice"><label class="field" style="margin-top: 4px;">Номер счёта <small>если счёт уже есть</small>
                    <input type="text" name="invoice_number" value="{{ old('invoice_number') }}" maxlength="60" inputmode="numeric" style="max-width: 240px;"></label>
                    @error('invoice_number')<span class="err">{{ $message }}</span>@enderror</div>
            </div>
            <label class="pick"><input type="checkbox" name="consent" value="1" @checked(old('consent'))>
                <span>Согласен на обработку указанных данных ООО «Мой Лифт», чтобы со мной связались, передали календарь и учли мои ответы. <a href="https://www.myzip.ru/politika.pdf" target="_blank" rel="noopener">Политика обработки данных</a></span></label>
            @error('consent')<span class="err" style="margin: 0 0 8px;">{{ $message }}</span>@enderror
            <button type="submit" class="btn btn-red" style="margin-top: 12px;">Отправить анкету</button>
        </form>
        <script>
            (function () {
                var form = document.getElementById('survey'), invoice = document.getElementById('invoice');
                function sync() {
                    var d = form.querySelector('input[name=delivery]:checked');
                    invoice.hidden = !d || d.value !== '{{ CalendarGiftRecipient::DELIVERY_WITH_ORDER }}';
                }
                // На телефоне оценки — лицами: выбранную подписываем словами. Крайние подписаны и так.
                function name() {
                    form.querySelectorAll('.grades').forEach(function (g) {
                        var on = g.querySelector('input:checked'), ends = g.nextElementSibling;
                        var word = on ? on.parentNode.querySelector('em').textContent : '';
                        ends.children[1].textContent = on && on.value !== '1' && on.value !== '7' ? word : '';
                        ends.children[0].style.cssText = on && on.value === '1' ? 'font-weight:700;color:var(--dark)' : '';
                        ends.children[2].style.cssText = on && on.value === '7' ? 'font-weight:700;color:var(--dark)' : '';
                    });
                }
                form.addEventListener('change', function () { sync(); name(); });
                sync();
                name();
                form.addEventListener('submit', function () { form.querySelector('button[type=submit]').disabled = true; });
                window.addEventListener('pageshow', function () { form.querySelector('button[type=submit]').disabled = false; });
                var err = form.querySelector('.err');
                if (err) { err.closest('.card, label, form').scrollIntoView({ block: 'center' }); }
            })();
        </script>
    @endif
    </div>
</main>
<footer>
    <div class="wrap">
        <span>© ООО «Мой Лифт» · Мой ЗиП — запчасти для лифтов и эскалаторов</span>
        <a href="{{ $site }}/">О календаре</a>
    </div>
</footer>
</body>
</html>
