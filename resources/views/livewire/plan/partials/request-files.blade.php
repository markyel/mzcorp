{{-- «Файлы» заявки шага в «Моём плане» (MyPlan::requestFiles): картинки — миниатюрами с листанием в просмотрщике,
     PDF — во встроенном просмотре, остальное — скачать (просмотрщики — в layouts.app). --}}
@php
    $files = $this->requestFiles;
    $gallery = collect($files)->where('image', true)->values()->map(fn ($f) => ['src' => $f['preview'], 'name' => $f['name'], 'dl' => $f['download']])->all();
    $imgIdx = 0;
@endphp
@if($files !== [])
    <div class="ds-card" style="min-width: 0;" x-data="{ items: @js($gallery) }">
        <div class="ds-card-header">
            <h3>Файлы</h3>
            <span class="chip chip-neutral">{{ count($files) }}</span>
        </div>
        <div class="ds-card-body" style="display: flex; flex-direction: column; gap: 10px;">
            @if($gallery !== [])
                <div style="display: flex; flex-wrap: wrap; gap: 6px;">
                    @foreach($files as $f)
                        @continue(! $f['image'])
                        <button type="button" x-on:click="$dispatch('open-image', { items: items, index: {{ $imgIdx++ }} })" title="{{ $f['name'] }}{{ $f['at'] ? ' · '.$f['at'] : '' }}"
                                style="display: block; width: 64px; height: 64px; padding: 0; border: 1px solid var(--border); border-radius: 6px; overflow: hidden; background: var(--bg-app); cursor: zoom-in;">
                            <img src="{{ $f['preview'] }}" alt="{{ $f['name'] }}" loading="lazy" style="width: 100%; height: 100%; object-fit: cover; display: block;">
                        </button>
                    @endforeach
                </div>
            @endif
            @foreach($files as $f)
                @continue($f['image'])
                <div style="display: flex; gap: 8px; align-items: baseline; font-size: 13px; min-width: 0;">
                    @include('partials.file-link', ['url' => $f['preview'], 'name' => $f['name'], 'mime' => $f['mime'], 'fileDl' => $f['download'],
                        'fileClass' => 'chip chip-neutral', 'fileStyle' => 'max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;'])
                    @if($f['doc'])<span class="chip chip-info" style="white-space: nowrap;">{{ $f['doc'] }}</span>@endif
                    @if($f['at'])<span style="font-size: 12px; color: var(--fg-3); white-space: nowrap;">{{ $f['at'] }}</span>@endif
                </div>
            @endforeach
        </div>
    </div>
@endif
