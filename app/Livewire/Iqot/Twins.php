<?php

namespace App\Livewire\Iqot;

use App\Models\IqotMonitoringItem;
use App\Models\MarketSellerDomain;
use App\Models\MarketSellerGroup;
use App\Models\MarketSellerTwinHint;
use App\Services\Iqot\SellerTwins;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * «Сайты-близнецы» (/dashboard/iqot/twins): одна компания под несколькими сайтами в ценах рынка IQOT — группы, их
 * домены и подсказки (пары сайтов с одинаковыми ценами). Логика — SellerTwins. Доступ — как у раздела IQOT.
 */
class Twins extends Component
{
    public string $newName = '';

    public string $newDomains = '';

    public string $newNote = '';

    /** @var array<int, string> группа => домен, который добавляют */
    public array $addDomain = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(Index::ROLES), 403, 'Раздел «IQOT» доступен РОПу, директорату, снабжению и админам.');
    }

    /** @return Collection<int, MarketSellerGroup> */
    #[Computed]
    public function groups(): Collection
    {
        return MarketSellerGroup::query()->with(['domains', 'createdBy:id,name'])->orderBy('name')->get();
    }

    /** @return Collection<int, MarketSellerTwinHint> */
    #[Computed]
    public function hints(): Collection
    {
        return MarketSellerTwinHint::query()->where('status', MarketSellerTwinHint::PENDING)->orderByDesc('shared')->limit(100)->get();
    }

    /** @return array<string, int> домен => позиций мониторинга, где у него есть цена */
    #[Computed]
    public function domainItems(): array
    {
        $out = [];
        IqotMonitoringItem::query()->where('active', true)->select(['id', 'sources'])->chunk(300, function ($items) use (&$out) {
            foreach ($items as $m) {
                foreach (array_unique(array_filter(array_map(fn ($s) => SellerTwins::norm($s['domain'] ?? null), (array) $m->sources))) as $d) {
                    $out[$d] = ($out[$d] ?? 0) + 1;
                }
            }
        });

        return $out;
    }

    public function createGroup(SellerTwins $twins): void
    {
        $this->authorizeIqot();
        $domains = array_values(array_filter(preg_split('/[\s,;]+/u', $this->newDomains) ?: []));
        $this->validate(['newName' => 'required|string|max:150', 'newDomains' => 'required|string', 'newNote' => 'nullable|string|max:2000'],
            ['newName.required' => 'Назовите компанию.', 'newDomains.required' => 'Перечислите сайты группы.']);
        if (count(array_filter(array_map(fn ($d) => SellerTwins::norm($d), $domains))) < 2) {
            $this->addError('newDomains', 'В группе нужно хотя бы два сайта, например: kone.su thyssen.su');

            return;
        }
        $twins->createGroup($this->newName, $this->newNote, $domains, auth()->user());
        $this->reset('newName', 'newDomains', 'newNote');
        $this->refresh('Группа создана — в ценах рынка её сайты считаются одной компанией.');
    }

    public function attach(int $groupId, SellerTwins $twins): void
    {
        $this->authorizeIqot();
        $group = MarketSellerGroup::query()->findOrFail($groupId);
        if (! $twins->addDomain($group, (string) ($this->addDomain[$groupId] ?? ''), auth()->user())) {
            $this->addError('addDomain.'.$groupId, 'Не похоже на адрес сайта: нужно вида thyssen.su');

            return;
        }
        unset($this->addDomain[$groupId]);
        $this->refresh('Сайт добавлен в группу.');
    }

    public function detach(int $domainId, SellerTwins $twins): void
    {
        $this->authorizeIqot();
        $twins->removeDomain(MarketSellerDomain::query()->findOrFail($domainId));
        $this->refresh('Сайт убран из группы.');
    }

    public function deleteGroup(int $groupId, SellerTwins $twins): void
    {
        $this->authorizeIqot();
        $twins->deleteGroup(MarketSellerGroup::query()->findOrFail($groupId));
        $this->refresh('Группа удалена — её сайты снова считаются разными компаниями.');
    }

    public function merge(int $hintId, SellerTwins $twins): void
    {
        $this->authorizeIqot();
        $group = $twins->merge(MarketSellerTwinHint::query()->findOrFail($hintId), auth()->user());
        $this->refresh('Объединено в группу «'.$group->name.'».');
    }

    public function reject(int $hintId, SellerTwins $twins): void
    {
        $this->authorizeIqot();
        $twins->reject(MarketSellerTwinHint::query()->findOrFail($hintId), auth()->user());
        $this->refresh('Отмечено: разные компании — подсказка больше не появится.');
    }

    public function scan(SellerTwins $twins): void
    {
        $this->authorizeIqot();
        $n = $twins->scanHints();
        $this->refresh('Подсказок: '.$n.'.');
    }

    private function refresh(string $message): void
    {
        unset($this->groups, $this->hints);
        $this->dispatch('toast', message: $message, type: 'success');
    }

    private function authorizeIqot(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(Index::ROLES), 403);
    }

    public function render()
    {
        return view('livewire.iqot.twins');
    }
}
