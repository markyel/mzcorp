<?php

namespace App\Livewire\Requests;

use App\Services\Procurement\RequestSupplierNews;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Следит за новым на открытой вкладке «Поставщики»: пришла цена, фото, вопрос — вкладка обновляется сама (25.12.2026).
 * Отдельным компонентом: проверка раз в несколько секунд не гоняет туда-обратно состояние вкладки и не трогает то, что
 * менеджер набирает в форме запроса. Пока он печатает (и 20 с после) или вкладка браузера скрыта — не проверяем.
 */
class SupplierNewsWatch extends Component
{
    public const EVERY_SECONDS = 15;

    #[Locked]
    public int $requestId;

    #[Locked]
    public string $seen = '';

    public function mount(int $requestId, RequestSupplierNews $news): void
    {
        $this->requestId = $requestId;
        $this->seen = $news->version($requestId);
    }

    public function check(RequestSupplierNews $news): void
    {
        $this->skipRender();
        $now = $news->version($this->requestId);
        if ($now !== $this->seen) {
            $this->seen = $now;
            $this->dispatch('supplier-news');
        }
    }

    public function render()
    {
        return view('livewire.requests.supplier-news-watch');
    }
}
