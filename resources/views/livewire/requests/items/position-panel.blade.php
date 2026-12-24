{{-- Раскрытая позиция: слева — что просит клиент, справа — карточка каталога, ниже — вопросы клиенту (PositionPanel).
     drafts, shownAfterOpen — из x-data списка (detail.blade.php): вопросы лежат в черновике письма (ClarificationPanel). --}}
@php
    $item = $this->item;
    $can = $this->canEdit;
    $ci = $item->catalogItem;
    $photos = $item->photos->isNotEmpty() ? $item->photos : collect([$item->imageAttachment])->filter();
    $photos = $photos->filter(fn ($p) => str_starts_with((string) $p->mime_type, 'image/'))->values();
    $gallery = $photos->map(fn ($p) => ['src' => route('attachments.preview', $p), 'name' => $p->filename, 'dl' => route('attachments.download', $p)])->all();
    $q = $this->questions;
    $askShown = 8;
@endphp
<div style="padding: 4px 16px 16px 138px; display: flex; flex-direction: column; gap: 16px">
    <div style="display: grid; grid-template-columns: minmax(0,1fr) 76px minmax(0,1fr) 128px 112px 64px; column-gap: 14px; align-items: start">

        {{-- Что просит клиент --}}
        <div style="grid-column: span 2; padding-right: 14px; display: flex; flex-direction: column; gap: 12px; min-width: 0">
            @if($photos->count() > 0)
                <div style="display: flex; flex-wrap: wrap; gap: 6px">
                    @foreach($photos->take(6) as $photo)
                        <button type="button" class="pos-photo" style="width: 72px; height: 72px" wire:key="panel-photo-{{ $photo->id }}"
                                x-on:click="$dispatch('open-image', { items: {{ \Illuminate\Support\Js::from($gallery) }}, index: {{ $loop->index }} })" title="{{ $photo->filename }} — открыть">
                            <img src="{{ route('attachments.preview', $photo) }}" alt="{{ $photo->filename }}" loading="lazy" style="width: 70px; height: 70px">
                        </button>
                    @endforeach
                </div>
            @endif

            <div>
                <label class="pos-lab" for="pos-name-{{ $itemId }}">Название</label>
                <textarea id="pos-name-{{ $itemId }}" class="pos-in" rows="2" maxlength="500" wire:model="name" wire:change="saveField('name')" @disabled(! $can)></textarea>
                @error('name')<div class="pos-err">{{ $message }}</div>@enderror
            </div>

            @if(! $ci)
                <div>
                    <div style="display: flex; align-items: baseline; gap: 10px">
                        <label class="pos-lab" for="pos-en-{{ $itemId }}" style="flex: 1">Название на английском</label>
                        <span style="font-size: 12px; margin-bottom: 4px" wire:loading.remove wire:target="translateName">
                            @if($translating)
                                <span wire:key="translate-{{ md5($name) }}" x-init="$wire.translateName()" style="color: var(--sky-700)">Перевожу…</span>
                            @elseif($item->englishName() !== null)
                                <span style="color: {{ $item->name_en_manual ? 'var(--amber-700)' : 'var(--emerald-700)' }}">{{ $item->name_en_manual ? 'Вписано вручную' : 'Перевод автоматический' }}</span>
                            @endif
                        </span>
                        <span style="font-size: 12px; margin-bottom: 4px; color: var(--sky-700)" wire:loading wire:target="translateName">Перевожу…</span>
                    </div>
                    <textarea id="pos-en-{{ $itemId }}" class="pos-in" rows="2" maxlength="500" wire:model="nameEn" wire:change="saveEnglish"
                              wire:loading.attr="readonly" wire:target="translateName" @disabled(! $can)
                              placeholder="Появится само, когда поправите название"></textarea>
                    @error('nameEn')<div class="pos-err">{{ $message }}</div>@enderror
                    <div style="display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 10px; margin-top: 4px">
                        <span class="pos-hint" style="flex: 1">Уйдёт в запрос поставщику на английском.</span>
                        @if($can)
                            <button type="button" class="pos-link" style="font-size: 12px" wire:click="translateName(true)" wire:loading.attr="disabled" wire:target="translateName">{{ $item->englishName() !== null ? 'Перевести заново' : 'Перевести сейчас' }}</button>
                        @endif
                    </div>
                </div>
            @else
                <div class="pos-hint">Поставщику уйдёт название из карточки: <span style="color: var(--fg-1)">{{ $ci->name_en ?: $ci->name }}</span></div>
            @endif

            <div style="display: grid; grid-template-columns: minmax(0,1.4fr) minmax(0,1.1fr) 64px 64px; gap: 10px; align-items: start">
                @foreach([['article', 'Артикул', 'не указан', 500], ['brand', 'Бренд', 'не указан', 250], ['qty', 'Кол-во', '', 12], ['unit', 'Ед.', 'шт.', 16]] as [$f, $label, $ph, $max])
                    <div style="min-width: 0" wire:key="pos-field-{{ $f }}">
                        <label class="pos-lab" for="pos-{{ $f }}-{{ $itemId }}">{{ $label }}</label>
                        <input id="pos-{{ $f }}-{{ $itemId }}" class="pos-in" type="text" @if($f === 'qty') inputmode="decimal" @endif maxlength="{{ $max }}" placeholder="{{ $ph }}"
                               wire:model="{{ $f }}" wire:change="saveField('{{ $f }}')" x-on:keydown.enter.prevent="$el.blur()" @disabled(! $can)>
                        @error($f)<div class="pos-err">{{ $message }}</div>@enderror
                    </div>
                @endforeach
            </div>

            <div x-data="{ open: @js($note !== '') }">
                @if($can)
                    <button type="button" class="pos-link" style="font-size: 13px" x-show="! open" x-on:click="open = true; $nextTick(() => $refs.note.focus())">Добавить примечание для поставщика</button>
                @endif
                <div x-show="open" x-cloak>
                    <label class="pos-lab" for="pos-note-{{ $itemId }}">Примечание для поставщика</label>
                    <textarea id="pos-note-{{ $itemId }}" x-ref="note" class="pos-in" rows="2" maxlength="1000" wire:model="note" wire:change="saveField('note')" @disabled(! $can)></textarea>
                </div>
            </div>
        </div>

        {{-- Карточка каталога --}}
        <div style="grid-column: span 4; display: flex; flex-direction: column; gap: 8px; min-width: 0" x-data="{ replace: @js($ci !== null && $this->sameArticle !== []) }">
            <label class="pos-lab" style="margin: 0" for="pos-find-{{ $itemId }}">Карточка каталога</label>
            @if($ci)
                <div style="border: 1px solid var(--border); border-radius: 6px; background: var(--bg-surface); padding: 12px; display: flex; flex-direction: column; gap: 10px">
                    <div style="display: flex; gap: 12px; min-width: 0">
                        @if($ci->photo_url)
                            @php $cardPhoto = \App\Services\Catalog\CatalogPhotoCache::proxyUrl((int) $ci->id, $ci->photo_url); @endphp
                            <button type="button" class="pos-photo" style="width: 72px; height: 72px; flex: none" title="Фото из каталога — открыть"
                                    x-on:click="$dispatch('open-image', {{ \Illuminate\Support\Js::from(['src' => $cardPhoto, 'name' => $ci->sku.' · '.$ci->name]) }})"><img src="{{ $cardPhoto }}" alt="{{ $ci->name }}" loading="lazy" style="width: 70px; height: 70px"></button>
                        @endif
                        <div style="flex: 1; min-width: 0; line-height: 1.4; font-size: 13px"><span class="mono" style="font-weight: 600; color: var(--sky-700)">{{ $ci->sku }}</span> {{ $ci->name }}</div>
                    </div>
                    <dl style="display: grid; grid-template-columns: 90px minmax(0,1fr); gap: 4px 12px; margin: 0; font-size: 13px">
                        @if($ci->brand || $ci->brand_article)<dt style="color: var(--fg-2)">Артикул</dt><dd style="margin: 0">{{ collect([$ci->brand_article, $ci->brand])->filter()->implode(' · ') }}</dd>@endif
                        <dt style="color: var(--fg-2)">Цена</dt><dd style="margin: 0">{{ $ci->price !== null ? number_format((float) $ci->price, 2, ',', ' ').' ₽'.($ci->is_price_actual === false ? ', устарела' : '') : 'не указана' }}</dd>
                        <dt style="color: var(--fg-2)">Наличие</dt>
                        <dd style="margin: 0">{{ collect([
                            $ci->stock_available > 0 ? $ci->stock_available.' шт. на складе' : 'нет на складе',
                            ! empty($ci->stock_in_transit) ? 'в пути '.$ci->stock_in_transit[0]['qty'].' шт. к '.\Illuminate\Support\Carbon::parse($ci->stock_in_transit[0]['date'])->format('d.m.Y') : null,
                            ! ($ci->stock_available > 0) && $ci->lead_time_days > 0 ? 'срок '.$ci->lead_time_days.' дн.' : null,
                        ])->filter()->implode(', ') }}</dd>
                    </dl>
                    <div style="display: flex; flex-wrap: wrap; gap: 8px">
                        @if($can)
                            <button type="button" class="btn btn-sm" x-on:click="replace = ! replace; $nextTick(() => replace && $refs.find.focus())">Заменить карточку</button>
                            <button type="button" class="btn btn-sm" wire:click="unlink" wire:loading.attr="disabled">Отвязать</button>
                            <button type="button" class="btn btn-sm" x-on:click="$dispatch('open-variant-rows', { ids: [{{ $itemId }}] })" title="Предложить клиенту другой бренд или модель на выбор — цена из каталога">Добавить вариант</button>
                        @endif
                        <button type="button" class="btn btn-sm" x-on:click="catOpen = ! catOpen" x-text="catOpen ? 'Свернуть карточку' : 'Вся карточка'">Вся карточка</button>
                    </div>
                </div>
            @endif

            @if($can)
                <div @if($ci) x-show="replace" x-cloak @endif style="display: flex; flex-direction: column; gap: 8px">
                    <input id="pos-find-{{ $itemId }}" x-ref="find" type="search" class="pos-in" autocomplete="off" wire:model.live.debounce.400ms="query" placeholder="M-артикул, артикул производителя или название">
                    @php $cards = $this->candidates; @endphp
                    @if($ci && trim($query) === '' && $cards !== [])
                        <div class="pos-hint">С этим же артикулом в каталоге ещё {{ count($cards) }} — проверьте, та ли карточка</div>
                    @endif
                    @if(! $ci && trim($query) === '' && $this->likely !== null)
                        <div class="pos-hint">Вероятно, {{ $this->likely['sku'] }}, но {{ $this->likely['by'] === \App\Services\Catalog\CardChoiceService::BY_ARTICLE ? 'этот артикул есть и у других карточек' : 'в каталоге есть не менее похожие' }} — выберите нужную</div>
                    @endif
                    @if($cards !== [])
                        <div style="border: 1px solid var(--border); border-radius: 6px; background: var(--bg-surface)">
                            @foreach($cards as $card)
                                <div wire:key="cand-{{ $card->id }}" style="display: flex; align-items: center; gap: 12px; padding: 8px 10px; {{ $loop->first ? '' : 'border-top: 1px solid var(--border)' }}">
                                    @if($card->photo_url)
                                        @php $src = \App\Services\Catalog\CatalogPhotoCache::proxyUrl((int) $card->id, $card->photo_url); @endphp
                                        <button type="button" class="pos-photo" style="flex: none" title="Фото из каталога — открыть" x-on:click="$dispatch('open-image', {{ \Illuminate\Support\Js::from(['src' => $src, 'name' => $card->sku.' · '.$card->name]) }})"><img src="{{ $src }}" alt="" loading="lazy"></button>
                                    @endif
                                    <div style="flex: 1; min-width: 0; font-size: 13px; line-height: 1.35">
                                        <span class="mono" style="font-weight: 600; color: var(--sky-700)">{{ $card->sku }}</span> {{ $card->name }}
                                        <div class="pos-hint" style="margin-top: 2px">{{ collect([$card->brand_article, $card->price !== null ? number_format((float) $card->price, 2, ',', ' ').' ₽'.($card->is_price_actual === false ? ', устарела' : '') : 'без цены', $card->stock_available > 0 ? $card->stock_available.' шт. на складе' : 'нет на складе'])->filter()->implode(' · ') }}</div>
                                    </div>
                                    @if($card->id !== $item->catalog_item_id)
                                        <button type="button" class="btn btn-sm pos-sky" style="flex: none" wire:click="link({{ $card->id }})" wire:loading.attr="disabled" wire:target="link">Привязать</button>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @elseif(mb_strlen(trim($query)) >= 2)
                        <div class="pos-hint">В каталоге ничего не нашлось. Попробуйте артикул производителя или часть названия.</div>
                    @endif
                    @if(! $ci && ! $similarReady && trim($query) === '')
                        <div class="pos-hint" wire:init="loadSimilar">Ищу похожие в каталоге…</div>
                    @endif
                    <div style="display: flex; flex-wrap: wrap; gap: 4px 16px; font-size: 13px">
                        <button type="button" class="pos-link" x-on:click="Livewire.dispatch('open-catalog-similar', { itemId: {{ $itemId }} })">Поиск с фильтрами и сравнением</button>
                        @if($item->quality_assessment_status === \App\Enums\QualityAssessmentStatus::InternalCatalogPending->value)
                            <button type="button" class="pos-link" wire:click="notInCatalog" wire:confirm="Подтвердить, что {{ $item->parsed_article }} нет в каталоге?">Нет в каталоге</button>
                        @endif
                    </div>
                </div>
            @elseif(! $ci)
                <div class="pos-hint">Карточка не подобрана.</div>
            @endif
        </div>
    </div>

    {{-- Вопросы клиенту: лежат в общем черновике письма внизу списка --}}
    <div style="padding-top: 14px; border-top: 1px solid var(--border-strong); display: flex; flex-direction: column; gap: 8px">
        <div style="display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 12px">
            <span style="font-size: 13px; font-weight: 600; color: var(--fg-1)">{{ $can ? 'Спросить клиента' : 'Данные для подбора' }}</span>
            @if($q['known'] !== [])<span class="pos-hint">Уже известно: {{ implode(' · ', $q['known']) }}</span>@endif
        </div>
        @if($can)
            <div wire:ignore wire:key="ask-{{ md5(json_encode($q['ask'])) }}" x-data="{
                     all: false,
                     draft() { return (drafts[{{ $itemId }}] ?? '').trim(); },
                     seq() { return this.sent === undefined ? null : ++this.sent; },
                     asked(a) { return this.draft().includes(a.question); },
                     {{-- Нажатая кнопка — вопрос уже в черновике; отжали — убираем только его, остальной текст остаётся. --}}
                     toggle(a) {
                         const text = this.draft();
                         if (this.asked(a)) {
                             drafts[{{ $itemId }}] = text.replaceAll(a.question, () => '').split('\n').map(l => l.trim()).filter(l => l !== '').join('\n');
                             Livewire.dispatch('clarification-set-question', { itemId: {{ $itemId }}, text: drafts[{{ $itemId }}], dropSlot: a.key, seq: this.seq() });
                         } else {
                             drafts[{{ $itemId }}] = text === '' ? a.question : text + '\n' + a.question;
                             Livewire.dispatch('clarification-add-slot-question', { itemId: {{ $itemId }}, slotKey: a.key, slotLabel: a.label, template: a.question, itemName: null, seq: this.seq() });
                         }
                     },
                 }" style="display: flex; flex-direction: column; gap: 8px">
                <div style="display: flex; flex-wrap: wrap; gap: 6px">
                    @foreach($q['ask'] as $i => $a)
                        @php $js = \Illuminate\Support\Js::from($a); @endphp
                        <button type="button" class="pos-chip" :class="asked({{ $js }}) && 'on'" :aria-pressed="asked({{ $js }})"
                                @if($i >= $askShown) x-show="all || asked({{ $js }})" x-cloak @endif
                                x-on:click="toggle({{ $js }})" title="{{ $a['question'] }}">{{ $a['label'] }}<span x-show="asked({{ $js }})" x-cloak aria-hidden="true" style="margin-left: 7px; font-size: 15px; line-height: 1">×</span></button>
                    @endforeach
                    @if(count($q['ask']) > $askShown)
                        <button type="button" class="pos-link" style="font-size: 13px; padding: 4px 6px" x-show="! all" x-on:click="all = true">ещё {{ count($q['ask']) - $askShown }}</button>
                    @endif
                </div>
                <textarea class="pos-in" rows="2" style="field-sizing: content; min-height: 50px" maxlength="2000" aria-label="Вопрос клиенту по этой позиции" data-question="{{ $itemId }}" placeholder="Выберите, чего не хватает, или напишите свой вопрос"
                          x-model="drafts[{{ $itemId }}]" x-on:change="Livewire.dispatch('clarification-set-question', { itemId: {{ $itemId }}, text: $el.value, seq: seq() })"></textarea>
            </div>
        @elseif($q['ask'] !== [])
            <div class="pos-hint">Не хватает: {{ implode(' · ', array_slice(array_column($q['ask'], 'label'), 0, $askShown)) }}</div>
        @endif
    </div>

    <div style="display: flex; align-items: center; gap: 10px">
        @if($can)
            <span class="pos-hint"><span wire:loading.remove wire:target="saveField,saveEnglish">Изменения сохраняются сами</span><span wire:loading wire:target="saveField,saveEnglish">Сохраняю…</span></span>
        @endif
        <span style="flex: 1"></span>
        <button type="button" class="btn btn-sm" wire:click="$parent.togglePositionExpand({{ $itemId }})">Свернуть</button>
        @if($can)
            <button type="button" class="btn btn-sm pos-skyfill" x-show="hasNext({{ $itemId }})" x-cloak wire:click="$parent.openNextUnlinked({{ $itemId }})">Следующая без карточки</button>
        @endif
    </div>
</div>
