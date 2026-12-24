<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Livewire\Livewire;

/** Карточка товара каталога для позиции заявки: разметка готового компонента, вкладка вставляет её под строку. */
class CatalogItemCardController extends Controller
{
    public function __invoke(int $id): Response
    {
        return response(Livewire::mount('catalog.item-card', ['catalogItemId' => $id]))
            ->header('Cache-Control', 'private, no-store');
    }
}
