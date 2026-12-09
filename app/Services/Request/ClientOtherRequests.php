<?php

namespace App\Services\Request;

use App\Enums\RequestStatus;
use App\Models\Request;
use App\Models\RequestItem;
use App\Services\RequestItemParsingService;
use Illuminate\Support\Collection;

/**
 * Другие открытые заявки того же клиента (тот же e-mail или организация): позиция из его ответа, которая уже ведётся
 * в одной из них, не дописывается в эту сама — ни из письма, ни из бота.
 *
 * MZ2026-04290 (07.12.2026): клиент ответил Сергею «жду ответ по второму запросу на вкладыш башмака. Хотелось бы
 * заказы объединить» — детектор принял это за «добавил позиции», «Вкладыш башмака» дописался в заявку, хотя его вёл
 * Андрей в MZ2026-04674; после оплаты он ушёл в заявку-остаток MZ2026-04853 — дубль чужой заявки.
 *
 * Своя цепочка (родитель, остатки, наследники — один inheritance_group_id) и слитые заявки — не «другие».
 */
class ClientOtherRequests
{
    /** «по второму запросу», «по другой заявке», «в отдельном заказе», «объединить заказы». */
    private const REFERS = '/(?<!\p{L})(?:по|на|в|во|о|об|из)\s+(?:втор|друг|предыдущ|соседн|отдельн|параллельн|прошл)\p{L}*\s+(?:запрос|заявк|заказ)'
        .'|(?<!\p{L})объедин\p{L}*\s+(?:\p{L}+\s+)?(?:заказ|заявк|сч[её]т)/iu';

    /**
     * Открытые заявки клиента, кроме этой и её цепочки.
     *
     * @return Collection<int, Request>
     */
    public static function of(Request $request): Collection
    {
        $email = mb_strtolower(trim((string) $request->client_email));
        if ($email === '' && $request->organization_id === null) {
            return collect();
        }

        return Request::query()
            ->whereKeyNot($request->id)
            ->whereNull('merged_into_id')
            ->whereNull('closed_at')
            ->whereNotIn('status', [RequestStatus::ClosedWon->value, RequestStatus::ClosedLost->value])
            ->where('created_at', '>=', now()->subDays((int) config('services.requests.other_open_days', 90)))
            ->when($request->inheritance_group_id !== null, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('inheritance_group_id')->orWhere('inheritance_group_id', '!=', $request->inheritance_group_id)))
            ->where(function ($q) use ($email, $request) {
                if ($email !== '') {
                    $q->whereRaw('lower(client_email) = ?', [$email]);
                }
                if ($request->organization_id !== null) {
                    $q->orWhere('organization_id', $request->organization_id);
                }
            })
            ->with(['items' => fn ($q) => $q->where('is_active', true), 'items.catalogItem:id,sku'])
            ->latest('id')
            ->limit(10)
            ->get();
    }

    /** Клиент пишет про другой свой запрос: «по второму запросу», «объединить заказы». */
    public static function refersToAnother(string $text): bool
    {
        return preg_match(self::REFERS, $text) === 1;
    }

    /** Номера наших заявок в тексте (MZ2026-04674). @return list<string> */
    public static function codesIn(string $text): array
    {
        return preg_match_all('/(?<![\p{L}\p{N}])MZ\d{4}-\d{4,6}(?![\p{N}])/iu', $text, $m) ? array_values(array_unique(array_map('mb_strtoupper', $m[0]))) : [];
    }

    /**
     * Заявка, о которой пишет клиент: названа номером или — когда пишет «по второму запросу» — единственная другая.
     *
     * @param  Collection<int, Request>  $others
     */
    public static function referenced(string $text, Collection $others): ?Request
    {
        $codes = self::codesIn($text);
        $named = $others->first(fn (Request $r) => in_array(mb_strtoupper((string) $r->internal_code), $codes, true));
        if ($named !== null) {
            return $named;
        }

        return self::refersToAnother($text) && $others->count() === 1 ? $others->first() : null;
    }

    /**
     * Позиция ответа, которая уже есть в другой открытой заявке клиента: тот же наш артикул M…. По названию
     * ($byName, только без артикула вообще: первые два слова одной основы, «Вкладыш башмака» ⊂ «Вкладыш башмака
     * L=110мм … M22754») — лишь когда клиент сам пишет «по второму запросу»: на 60 днях ответов сопоставление по
     * названию путало «Блок питания DR-30-24» с «DR-60-24».
     *
     * @param  array{name?: ?string, article?: ?string}  $item
     * @param  Collection<int, Request>  $others
     * @return array{request: Request, item: RequestItem}|null
     */
    public static function itemIn(array $item, Collection $others, bool $byName = false): ?array
    {
        $skus = RequestItemParsingService::ownSkusIn(str_replace('М', 'M', ($item['article'] ?? '').' '.($item['name'] ?? '')));
        $words = $byName && $skus === [] && trim((string) ($item['article'] ?? '')) === '' ? self::leadWords((string) ($item['name'] ?? '')) : [];
        if ($skus === [] && $words === []) {
            return null;
        }
        foreach ($others as $other) {
            foreach ($other->items as $ex) {
                $theirs = array_merge(RequestItemParsingService::ownSkusIn(str_replace('М', 'M', (string) $ex->parsed_article)), array_filter([$ex->catalogItem?->sku ? mb_strtoupper($ex->catalogItem->sku) : null]));
                if ($skus !== [] ? array_intersect($skus, $theirs) !== [] : self::sameLead($words, self::leadWords((string) $ex->parsed_name))) {
                    return ['request' => $other, 'item' => $ex];
                }
            }
        }

        return null;
    }

    /** Наши артикулы M…, которые уже есть в другой открытой заявке: артикул → заявка. @param Collection<int, Request> $others @return array<string, Request> */
    public static function skusIn(array $skus, Collection $others): array
    {
        $out = [];
        foreach ($skus as $sku) {
            $hit = self::itemIn(['article' => $sku], $others);
            if ($hit !== null) {
                $out[mb_strtoupper($sku)] = $hit['request'];
            }
        }

        return $out;
    }

    /** Первые два слова названия от 4 букв, в нижнем регистре. @return list<string> */
    private static function leadWords(string $name): array
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [], fn ($w) => mb_strlen($w) >= 4));

        return array_slice($words, 0, 2);
    }

    /** Два слова одной основы (первые 5 букв или начало длинного): «вкладыш башмака» / «вкладыши башмаков». */
    private static function sameLead(array $a, array $b): bool
    {
        if (count($a) < 2 || count($b) < 2) {
            return false;
        }
        $same = fn (string $x, string $y) => mb_substr($x, 0, 5) === mb_substr($y, 0, 5) || str_starts_with($x, $y) || str_starts_with($y, $x);

        return $same($a[0], $b[0]) && $same($a[1], $b[1]);
    }
}
