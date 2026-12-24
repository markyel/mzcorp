<?php

namespace App\Http\Controllers;

use App\Models\CatalogItem;
use App\Models\Request as RequestModel;
use App\Services\Catalog\CatalogHintService;
use Illuminate\Http\JsonResponse;

/**
 * Похожие карточки к позициям заявки без карточки — для строк вкладки «Позиции» (MZ2026-07008: строка говорила
 * «Карточка не подобрана», а форма запроса поставщикам показывала три похожие). Отдельным запросом: поиск по смыслу —
 * до секунды, вкладка его не ждёт. Те же карточки, что в раскрытой позиции и в форме запроса поставщикам.
 */
class RequestSimilarCardsController extends Controller
{
    public function __invoke(RequestModel $request, CatalogHintService $hints): JsonResponse
    {
        abort_unless($request->isAccessibleBy(auth()->user()), 403);

        $items = $request->items()->where('is_active', true)->whereNull('catalog_item_id')->with(['brand:id,name', 'kbCategory'])->get();
        $rows = array_map(
            fn (array $cards) => array_map(fn (CatalogItem $c) => ['sku' => $c->sku, 'name' => $c->name], $cards),
            array_filter($hints->similarRemembered($items)),
        );

        return response()->json((object) $rows)->header('Cache-Control', 'private, no-store');
    }
}
