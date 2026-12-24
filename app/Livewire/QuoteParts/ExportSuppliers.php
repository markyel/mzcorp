<?php

namespace App\Livewire\QuoteParts;

use App\Models\QuotePartsOffer;
use App\Services\QuoteParts\AgentSupplierService;
use App\Services\Supplier\SupplierDirectorySearch;
use App\Services\Supplier\SupplierKeys;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Окно «Поставщик для 1С» (24.12.2026): за ценой агента стоит конкретный поставщик — перед выгрузкой человек подтверждает
 * найденного в справочнике, указывает другого или оставляет самого агента. Открывается само перед «Выгрузить в 1С», если в
 * выгрузке есть цены агентов без указанного поставщика, и ссылкой в строке предложения. Отдельный компонент, чтобы поиск
 * не перерисовывал страницу.
 */
class ExportSuppliers extends Component
{
    /** @var list<array<string, mixed>> вопросы окна (AgentSupplierService::groups); пусто — закрыто */
    #[Locked]
    public array $groups = [];

    /** @var array<string, string> вопрос => ключ выбранного поставщика */
    #[Locked]
    public array $picked = [];

    /** После подтверждения — выгрузить: false — просто, true — и завершить сбор цен; null — только сохранить. */
    #[Locked]
    public ?bool $finish = null;

    /** В каком вопросе ищут другого поставщика. */
    public ?string $searching = null;

    public string $term = '';

    /** @param  list<int>  $offerIds */
    #[On('qp-export-suppliers')]
    public function open(array $offerIds, AgentSupplierService $agents, ?bool $finish = null): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        $this->reset();
        $this->resetErrorBag();
        $offers = QuotePartsOffer::query()->with('catalogItem:id,sku')->whereIn('id', array_map('intval', $offerIds))->get()
            ->filter(fn (QuotePartsOffer $o) => $agents->concerns($o));
        $this->groups = $agents->groups($offers);
        $this->picked = collect($this->groups)->whereNotNull('picked')->pluck('picked', 'id')->all();
        $this->finish = $finish;
    }

    public function close(): void
    {
        $this->reset();
        $this->resetErrorBag();
    }

    public function pick(string $group, string $key, SupplierKeys $suppliers): void
    {
        $i = collect($this->groups)->search(fn ($g) => $g['id'] === $group);
        if ($i === false) {
            return;
        }
        // Найденный поиском — в список вариантов, чтобы было видно, кого выбрали.
        if ($key !== $this->groups[$i]['agent_key'] && ! in_array($key, array_column($this->groups[$i]['suggestions'], 'key'), true)) {
            $row = collect($this->found)->firstWhere('key', $key);
            if ($row === null) {
                return;
            }
            array_unshift($this->groups[$i]['suggestions'], $row);
        }
        $this->picked[$group] = $key;
        $this->searching = null;
        $this->term = '';
        $this->resetErrorBag();
    }

    public function search(string $group): void
    {
        $this->searching = $this->searching === $group ? null : $group;
        $this->term = '';
    }

    /** @return list<array{key: string, name: string, hint: ?string}> */
    #[Computed]
    public function found(): array
    {
        return $this->searching === null ? [] : app(SupplierDirectorySearch::class)->search($this->term);
    }

    public function save(AgentSupplierService $agents): void
    {
        abort_unless(PriceRequest::canSend(), 403);
        $open = collect($this->groups)->reject(fn ($g) => isset($this->picked[$g['id']]));
        if ($open->isNotEmpty()) {
            foreach ($open as $g) {
                $this->addError($g['id'], 'Выберите поставщика или оставьте агента.');
            }

            return;
        }
        foreach ($this->groups as $g) {
            try {
                $agents->assign(QuotePartsOffer::query()->with('catalogItem:id,sku')->whereIn('id', array_column($g['offers'], 'id'))->get(), $this->picked[$g['id']], auth()->user());
            } catch (\DomainException $e) {
                $this->addError($g['id'], $e->getMessage());

                return;
            }
        }
        $finish = $this->finish;
        $this->close();
        // Выгрузку делает страница (PriceOffers) — она и пересчитает экран; без выгрузки — просто обновить предложения.
        if ($finish !== null) {
            $this->dispatch('qp-export-go', finish: $finish);
        } else {
            $this->dispatch('qp-offers-changed');
            $this->dispatch('toast', type: 'success', message: 'Поставщик для 1С указан.');
        }
    }

    public function render()
    {
        return view('livewire.quoteparts.export-suppliers');
    }
}
