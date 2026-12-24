{{--
    Copy-to-clipboard кнопка. Использование:
        <x-copy-button :value="$mylinkSku" />
        <x-copy-button value="M01935" />
        <x-copy-button :value="$sku" title="Скопировать M-артикул" />

    Параметры:
        $value (required) — что копируем в буфер.
        $title (optional) — tooltip. По умолчанию «Скопировать в буфер».
        $size (optional)  — 'sm' (default 16px) | 'md' (18px).

    Без Livewire round-trip. На успех на ~1.5с подсвечивается «✓ скопировано».
--}}
@props([
    'value' => '',
    'title' => 'Скопировать в буфер',
    'size' => 'sm',
])

@php
    $dims = $size === 'md' ? 'h-[18px] px-1.5 text-[12px]' : 'h-[16px] px-1 text-[10.5px]';
@endphp

{{-- Обработчик — один на страницу (layouts.app, [data-copy]): код в каждой кнопке давал 2 КБ, на заявке в 68 позиций
     кнопок 130. onclick — для вкладок, открытых до выкладки: общего обработчика в них ещё нет (новый сюда не пускает). --}}
<button type="button" data-copy="{{ $value }}" title="{{ $title }}" onclick="navigator.clipboard.writeText(this.dataset.copy)"
        class="inline-flex items-center justify-center {{ $dims }} rounded-sm border bg-app border-border text-fg-3 hover:bg-surface-2 hover:text-fg-1 transition-colors">📋</button>
