<?php

namespace App\Livewire\Requests\Items;

use App\Models\CatalogItem;
use App\Models\RequestItem;
use App\Services\Catalog\CardChoiceService;
use App\Services\Catalog\CatalogHintService;
use App\Services\Catalog\CatalogSearchService;
use App\Services\Catalog\IdentificationHintService;
use App\Services\Catalog\RequestItemEditor;
use App\Services\Kb\PositionSlotResolver;
use App\Services\Request\ClarificationQuestionText;
use App\Services\Supplier\RequestItemEnglishName;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Раскрытая позиция вкладки «Позиции»: слева — что просит клиент (правится на месте, сохраняется само), справа —
 * карточка каталога, ниже — вопросы клиенту. Отдельный компонент: правка и поиск не перерисовывают весь список.
 *
 * Английское название — для позиции без карточки: сменили русское — перевод готовится сразу (translateName отдельным
 * запросом, чтобы сохранение не ждало модель); его можно поправить, с ним уйдёт запрос поставщику.
 */
class PositionPanel extends Component
{
    private const FOUND_SHOWN = 8;

    #[Locked]
    public int $requestId;

    #[Locked]
    public int $itemId;

    public string $name = '';

    public string $nameEn = '';

    public string $article = '';

    public string $brand = '';

    public string $qty = '';

    public string $unit = '';

    public string $note = '';

    /** Поиск карточки каталога. */
    public string $query = '';

    /** Русское название сменили — перевод ещё не готов. */
    public bool $translating = false;

    /** Похожие по смыслу ищем отдельным запросом: до секунды. */
    public bool $similarReady = false;

    private const FIELDS = ['name' => 'parsed_name', 'article' => 'parsed_article', 'brand' => 'parsed_brand', 'qty' => 'parsed_qty', 'unit' => 'parsed_unit', 'note' => 'supplier_note'];

    public function mount(int $requestId, int $itemId): void
    {
        $this->requestId = $requestId;
        $this->itemId = $itemId;
        abort_unless($this->item->request?->isViewableBy(auth()->user()) ?? false, 403);
        $this->fillFields();
    }

    #[Computed]
    public function item(): RequestItem
    {
        return RequestItem::query()->where('request_id', $this->requestId)->whereKey($this->itemId)
            ->with(['request', 'brand:id,name', 'kbCategory:id,slug,name', 'catalogItem', 'photos', 'imageAttachment'])->firstOrFail();
    }

    #[Computed]
    public function canEdit(): bool
    {
        return $this->item->is_active && $this->item->request->isAccessibleBy(auth()->user());
    }

    /** Поле изменили — сохраняем сразу. */
    public function saveField(string $field, RequestItemEditor $editor): void
    {
        if (! isset(self::FIELDS[$field])) {
            return;
        }
        $this->resetErrorBag($field);
        $value = trim($this->{$field});
        if ($field === 'name' && $value === '') {
            $this->addError('name', 'Название нужно: по нему ищут карточку и пишут поставщику.');

            return;
        }
        if ($field === 'qty' && $value !== '' && ! (is_numeric(str_replace(',', '.', $value)) && (float) str_replace(',', '.', $value) > 0)) {
            $this->addError('qty', 'Число больше нуля');

            return;
        }
        $renamed = $field === 'name' && $value !== trim((string) $this->item->parsed_name);
        $editor->editFields($this->item, [self::FIELDS[$field] => $value], auth()->user());
        unset($this->item);
        $english = $this->nameEn;
        $this->fillFields();
        if ($renamed && $this->item->catalog_item_id === null) {
            // Прежний перевод остаётся на экране, пока готовится новый.
            $this->nameEn = $this->nameEn !== '' ? $this->nameEn : $english;
            $this->translating = $this->item->englishName() === null;
        }
        $this->dispatch('item-edited');
    }

    /** Перевести название; вызывается сам после переименования и кнопкой. */
    public function translateName(RequestItemEnglishName $english, bool $force = false): void
    {
        abort_unless($this->canEdit, 403);
        $this->resetErrorBag('nameEn');
        $this->translating = false;
        // Нажали «Перевести заново» — вписанное вручную заменяем по прямой просьбе.
        $en = $english->prepare($this->item, force: $force);
        unset($this->item);
        $this->nameEn = (string) $this->item->englishName();
        if ($en === null) {
            $this->addError('nameEn', 'Не удалось перевести. Впишите название сами или попробуйте ещё раз.');
        }
    }

    public function saveEnglish(RequestItemEditor $editor): void
    {
        $this->resetErrorBag('nameEn');
        try {
            $editor->setEnglishName($this->item, $this->nameEn, auth()->user());
        } catch (\InvalidArgumentException $e) {
            $this->addError('nameEn', $e->getMessage());

            return;
        }
        $this->translating = false;
        unset($this->item);
        $this->nameEn = (string) $this->item->englishName();
    }

    public function loadSimilar(): void
    {
        $this->similarReady = true;
    }

    /** Другие карточки с тем же артикулом: подбор поставил ближайшую к словам клиента, решает менеджер. @return list<CatalogItem> */
    #[Computed]
    public function sameArticle(): array
    {
        $ids = CardChoiceService::sameArticleIds($this->item);
        $cards = CatalogItem::query()->where('is_active', true)->whereIn('id', $ids)->get()->keyBy('id');

        return array_values(array_filter(array_map(fn (int $id) => $cards->get($id), $ids)));
    }

    /** Карточка, которую осталось подтвердить. @return array{sku: string, name: string, by: string}|null */
    #[Computed]
    public function likely(): ?array
    {
        return CardChoiceService::likely($this->item);
    }

    /** @return list<CatalogItem> найденное по запросу; без запроса — карточки, названные в позиции, и похожие */
    #[Computed]
    public function candidates(): array
    {
        $item = $this->item;
        $query = trim($this->query);
        if (mb_strlen($query) >= 2) {
            $ids = app(CatalogSearchService::class)->search($query, self::FOUND_SHOWN)->where('is_active', true)->pluck('id');
            $cards = CatalogItem::query()->whereIn('id', $ids)->get()->keyBy('id');

            return $ids->map(fn ($id) => $cards->get($id))->filter()->values()->all();
        }
        if ($item->catalog_item_id !== null) {
            return $this->sameArticle;
        }
        $hints = app(CatalogHintService::class);
        $exact = CatalogItem::query()->whereIn('id', array_map(fn ($h) => $h['card']->id, $hints->exact(collect([$item]))[$item->id] ?? []))->get()->all();
        $similar = $this->similarReady ? ($hints->near(collect([$item]))[$item->id] ?? []) : [];
        // Подбор назвал вероятную — она первая, с соперницами; названное в позиции — следом.
        if ($this->likely !== null) {
            $exact = [...$this->cardsToTell()->all(), ...$exact];
        }

        return collect([...$exact, ...$similar])->unique('id')->values()->all();
    }

    public function link(int $cardId, RequestItemEditor $editor): void
    {
        $card = CatalogItem::query()->where('is_active', true)->find($cardId);
        if ($card === null) {
            $this->dispatch('toast', message: 'Карточка исключена из каталога — привязать нельзя.', type: 'error');

            return;
        }
        $editor->linkToCatalog($this->item, $card, auth()->user());
        $this->query = '';
        $this->changed("Позиция привязана к {$card->sku}.");
    }

    public function unlink(RequestItemEditor $editor): void
    {
        $sku = $this->item->catalogItem?->sku;
        $editor->unbindCatalog($this->item, auth()->user());
        $this->changed($sku ? "Отвязана от {$sku}." : 'Отвязана от каталога.');
    }

    public function notInCatalog(RequestItemEditor $editor): void
    {
        $editor->markCatalogNotFound($this->item, auth()->user());
        $this->changed('Отмечено: в каталоге такой карточки нет.');
    }

    /**
     * Чего не хватает и что спросить: незакрытые вопросы по типу детали, пустые параметры категории, общие вопросы.
     *
     * @return array{known: list<string>, ask: list<array{key: string, label: string, question: string}>}
     */
    #[Computed]
    public function questions(): array
    {
        $item = $this->item;
        $known = $ask = [];
        $add = function (string $key, string $label, string $question) use (&$ask, $item) {
            // Текст — ровно тот, что ляжет в черновик: по нему кнопка видна нажатой и убирает вопрос.
            $ask[mb_strtolower($label)] ??= ['key' => $key, 'label' => $label, 'question' => ClarificationQuestionText::resolve($item, $question, $label)];
        };
        foreach ((array) (($item->quality_assessment_payload ?? [])['catalog_missing']['items'] ?? []) as $i => $m) {
            $options = array_slice((array) ($m['options'] ?? []), 0, 10);
            $add('type:missing:'.$i, (string) ($m['name'] ?? ''), trim((string) ($m['question'] ?? '')).($options !== [] ? ' (в каталоге есть: '.implode(', ', $options).')' : ''));
        }
        $hint = app(IdentificationHintService::class)->forItem($item);
        // Чем отличаются карточки на выбор, а клиент не сказал; о том же своими словами справочник уже не спрашивает.
        $differ = array_filter(CardChoiceService::differences($item, $this->cardsToTell()), fn (array $d) => ! collect($hint['hints'] ?? [])
            ->contains(fn (array $h) => $h['status'] === 'known' && CardChoiceService::asksSame($d['name'], $h['label'])));
        foreach ($differ as $i => $d) {
            $add('type:differ:'.$i, $d['name'], $d['question'].' (в каталоге есть: '.implode(', ', $d['options']).')');
        }
        if ($hint !== null) {
            foreach ($hint['hints'] as $h) {
                if ($h['status'] === 'known') {
                    $known[mb_strtolower($h['label'])] = $h['label'].': '.$h['value'];
                }
            }
            foreach (IdentificationHintService::toAsk($hint) as $i => $h) {
                if (collect($differ)->contains(fn (array $d) => CardChoiceService::asksSame($d['name'], $h['label']))) {
                    continue;
                }
                $add('type:'.$hint['key'].':'.$i, $h['label'], $h['question']);
            }
        }
        foreach (app(PositionSlotResolver::class)->resolve($item) as $slot) {
            $label = mb_strtolower($slot['label']);
            if ($slot['status'] === 'filled') {
                if (str_starts_with($slot['key'], 'kb:')) {
                    $known[$label] ??= $slot['label'].(trim((string) $slot['value']) !== '' ? ': '.$slot['value'] : ': на фото');
                }
            } elseif (! isset($known[$label]) && ($slot['photo_attachments'] ?? []) === [] && ! in_array($slot['key'], ['category', 'brand'], true)) {
                $add($slot['key'], $slot['label'], (string) ($slot['question_template'] ?? ''));
            }
        }
        foreach ((array) config('identification_hints.common', []) as $i => $c) {
            $add('quick:'.$i, $c['label'], $c['question']);
        }

        return ['known' => array_values($known), 'ask' => array_values(array_filter($ask, fn ($a) => $a['label'] !== ''))];
    }

    /** Карточки, между которыми выбирать: на них остановился подбор или у них общий артикул. @return Collection<int, CatalogItem> */
    private function cardsToTell(): Collection
    {
        $item = $this->item;

        return $item->catalog_item_id !== null
            ? collect($this->sameArticle === [] ? [] : [$item->catalogItem, ...$this->sameArticle])->filter()->values()
            : CatalogItem::query()->where('is_active', true)->whereIn('id', $ids = CardChoiceService::cardIds($item))->get()
                ->sortBy(fn (CatalogItem $c) => array_search((int) $c->id, $ids, true))->values();
    }

    private function changed(string $message): void
    {
        unset($this->item, $this->sameArticle, $this->likely, $this->candidates, $this->questions);
        $this->fillFields();
        $this->dispatch('item-relinked');
        $this->dispatch('toast', message: $message, type: 'success');
    }

    private function fillFields(): void
    {
        $item = $this->item;
        foreach (self::FIELDS as $prop => $column) {
            $this->{$prop} = $column === 'parsed_qty'
                ? ($item->parsed_qty !== null ? rtrim(rtrim((string) $item->parsed_qty, '0'), '.') : '')
                : (string) $item->{$column};
        }
        $this->nameEn = (string) $item->englishName();
    }

    public function render()
    {
        return view('livewire.requests.items.position-panel');
    }
}
