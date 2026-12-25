<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $title ?? config('app.name', 'MyLift CRM') }}</title>

        @auth
            @if(auth()->user()->hasAnyRole(['manager', 'head_of_sales', 'admin', 'director']))
                {{-- Сигнал о новой почте в любом разделе: resources/js/mail-signal.js. --}}
                <meta name="mail-signal" content="{{ route('mail.signal') }}"
                      data-user="{{ auth()->id() }}"
                      data-mail-page="{{ request()->routeIs('mail.inbox') ? '1' : '0' }}">
                {{-- Почта как отдельное приложение (своё окно, значок в панели задач). --}}
                <link rel="manifest" href="{{ asset('mail-manifest.json') }}">
                {{-- Адресная книга почты: resources/js/address-book.js. --}}
                <meta name="address-book" content="{{ route('address-book.suggest') }}"
                      data-browse="{{ route('address-book.browse') }}"
                      data-store="{{ route('address-book.store') }}"
                      data-destroy="{{ route('address-book.destroy', 0) }}">
                <meta name="theme-color" content="#ffffff">
            @endif
        @endauth

        {{-- Шрифты дизайн-системы. Inter — основной UI; JetBrains Mono — коды/таймстампы. --}}
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="antialiased bg-app text-fg-1">
        <div class="min-h-screen flex flex-col">
            @include('layouts.navigation')

            {{-- Полоса «Режим плана»: менеджер делает шаг из «Моего плана» (Plan\ModeBar). В самом плане не нужна. --}}
            @auth
                @if(session()->has(\App\Services\Plan\PlanModeService::SESSION) && ! request()->routeIs('plan.*'))
                    <livewire:plan.mode-bar />
                @endif
            @endauth

            {{-- Опциональная sub-шапка для legacy-страниц (профиль, mail-rules).
                 Новые экраны (dashboard, requests) рисуют subnav внутри себя. --}}
            @isset($header)
                <header class="bg-surface border-b border-border-subtle">
                    <div class="max-w-[1440px] mx-auto px-6 py-3">
                        {{ $header }}
                    </div>
                </header>
            @endisset

            @php
                // Auto-detect active по route name если не передано явно.
                $resolvedRailActive = ($railActive ?? null) ?: match (true) {
                    request()->routeIs('dashboard')         => 'dashboard',
                    request()->routeIs('plan.*')            => 'plan',
                    request()->routeIs('requests.*')        => 'requests',
                    request()->routeIs('catalog-sync.*')    => 'catalog-sync',
                    request()->routeIs('catalog.*')         => 'catalog',
                    request()->routeIs('mail.*')            => 'mail',
                    request()->routeIs('invoices.*')        => 'invoices',
                    request()->routeIs('clients.*')         => 'clients',
                    request()->routeIs('suppliers.*')       => 'suppliers',
                    request()->routeIs('procurement.*')     => 'procurement',
                    request()->routeIs('calendar-gift.*')   => 'calendar-gift',
                    default                                  => null,
                };
                $showRail = ($rail ?? true);
            @endphp

            @auth
                @if($showRail)
                    {{-- Глобальный rail (72px) + main. Wrapper'ы могут отключить
                         через :rail="false" если строят свой grid с доп. колонками
                         (pool — rail+list+main, catalog.search — rail+main внутри). --}}
                    <main class="flex-1 grid" style="grid-template-columns: 72px 1fr; min-height: calc(100vh - var(--topbar-h));">
                        <x-left-rail :active="$resolvedRailActive" />
                        <div class="min-w-0">
                            {{ $slot }}
                        </div>
                    </main>
                @else
                    <main class="flex-1">
                        {{ $slot }}
                    </main>
                @endif
            @else
                <main class="flex-1">
                    {{ $slot }}
                </main>
            @endauth

            {{-- Глобальная модалка «связь с создателем». Открывается из шапки
                 через Livewire-событие `open-support-modal` с контекстом. --}}
            @auth
                <livewire:support.new-ticket-modal wire:key="support-modal-{{ auth()->id() }}" />
            @endauth
        </div>

        {{-- Глобальные тосты: ловят window-событие `toast` из
             $this->dispatch('toast', message: …, type: …) любого компонента. --}}
        <x-toast-stack />

        @auth
            @if(auth()->user()->hasAnyRole(['manager', 'head_of_sales', 'admin', 'director']))
                {{-- Окно адресной книги для полей адресатов обоих композеров. --}}
                <x-mail.address-book-modal />
                {{-- Живой чат с клиентом бота: менеджер взял чат на себя — окно на любой странице (BotLiveChatService). --}}
                <livewire:bots.live-chat wire:key="live-chat-{{ auth()->id() }}" />
            @endif
        @endauth

        @auth
            <script>
                // Триггер «связь с создателем»: собирает на клике URL/route/viewport/UA
                // и диспатчит Livewire-событие, которое ловит NewTicketModal.
                // Делегирование — чтобы Livewire-перерисовки шапки не ломали handler.
                document.addEventListener('click', function (e) {
                    const btn = e.target.closest('[data-support-trigger]');
                    if (!btn) return;
                    e.preventDefault();
                    if (typeof Livewire === 'undefined') return;
                    Livewire.dispatch('open-support-modal', {
                        context: {
                            url: window.location.href,
                            route_name: btn.dataset.routeName || '',
                            viewport: window.innerWidth + 'x' + window.innerHeight,
                            user_agent: navigator.userAgent || '',
                            referrer: document.referrer || '',
                        }
                    });
                });
            </script>

            {{-- Кнопки «скопировать» (x-copy-button) — один обработчик на страницу. Перехват на погружении: клик не
                 доходит до строки, внутри которой стоит кнопка. --}}
            <script>
                document.addEventListener('click', function (e) {
                    const btn = e.target.closest ? e.target.closest('[data-copy]') : null;
                    if (!btn) return;
                    e.preventDefault();
                    e.stopPropagation();
                    if (btn.dataset.copied) return;
                    const text = btn.dataset.copy;
                    const idle = ['bg-app', 'border-border', 'text-fg-3', 'hover:bg-surface-2', 'hover:text-fg-1'];
                    const done = ['bg-emerald-50', 'border-emerald-300', 'text-emerald-700'];
                    const finish = function () {
                        const title = btn.title;
                        btn.dataset.copied = '1';
                        btn.textContent = '✓';
                        btn.title = '✓ скопировано';
                        btn.classList.remove(...idle);
                        btn.classList.add(...done);
                        setTimeout(function () {
                            delete btn.dataset.copied;
                            btn.textContent = '📋';
                            btn.title = title;
                            btn.classList.remove(...done);
                            btn.classList.add(...idle);
                        }, 1500);
                    };
                    const legacy = function () {
                        const ta = document.createElement('textarea');
                        ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
                        document.body.appendChild(ta); ta.select();
                        try { document.execCommand('copy'); finish(); } catch (err) {}
                        document.body.removeChild(ta);
                    };
                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(text).then(finish).catch(legacy);
                    } else {
                        legacy();
                    }
                }, true);
            </script>

            {{-- Heartbeat присутствия: пока вкладка видима, шлём лёгкий ping
                 раз в минуту. Бэкенд (HeartbeatController) дедупит по минуте.
                 Питает раздел «Использование системы» (метрика времени). --}}
            <script>
                (function () {
                    var token = document.querySelector('meta[name="csrf-token"]');
                    if (!token) return;
                    var url = "{{ route('heartbeat.ping') }}";

                    function beat() {
                        if (document.visibilityState !== 'visible') return;
                        fetch(url, {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': token.content },
                            credentials: 'same-origin',
                            keepalive: true,
                        }).catch(function () { /* присутствие — best-effort, молча */ });
                    }

                    beat(); // отметить заход сразу
                    setInterval(beat, 60000);
                    document.addEventListener('visibilitychange', function () {
                        if (document.visibilityState === 'visible') beat();
                    });
                })();
            </script>

            {{-- Просмотрщик фото на любой странице: открывается событием open-image (см. partials.image-lightbox). --}}
            @include('partials.image-lightbox')
            {{-- …и PDF: событие open-pdf (partials.pdf-preview). Вложения смотрим во встроенном просмотрщике, не в новой вкладке. --}}
            @include('partials.pdf-preview')
        @endauth
    </body>
</html>
