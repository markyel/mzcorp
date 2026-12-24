<?php

namespace App\Services\QuoteParts;

use App\Models\CatalogItemSupplierChoice;
use App\Models\PricePosition;
use App\Models\QuotePartsOffer;
use App\Models\Supplier;
use App\Models\SupplierOrganization;
use App\Models\User;
use App\Services\Supplier\SupplierDirectorySearch;
use App\Services\Supplier\SupplierKeys;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Конкретный поставщик за ценой агента — для выгрузки в 1С (24.12.2026, заказчик): UniSystem даёт цену от Sicor Italy, и
 * в 1С она должна уйти под кодом SICOR, а не агента (у агента в 1С и кода нет). Агент пишет название по-своему
 * («Sicor Italy», «SCHAEFER», «C.O.A.M. SRL»), поэтому поставщика из справочника предлагаем, а подтверждает человек —
 * перед выгрузкой. Название, подтверждённое раньше, предлагается первым.
 */
class AgentSupplierService
{
    /** Сколько похожих поставщиков показываем на выбор. */
    private const SUGGESTIONS = 4;

    /** От какой похожести название считается совпавшим — предлагаем уже отмеченным, если такой один. */
    private const SURE = 60;

    /**
     * Формы собственности — не отличают поставщика, но говорят о стране: «Wittur GmbH» — это Wittur Germany, а не Wittur
     * Italy. Пустая страна — просто форма.
     */
    private const LEGAL_FORMS = ['gmbh' => 'germany', 'kg' => 'germany', 'ag' => '', 'co' => '', 'srl' => 'italy', 'spa' => 'italy', 'spzoo' => 'poland',
        'sro' => 'czech', 'doo' => '', 'ltd' => '', 'llc' => '', 'inc' => '', 'sa' => '', 'sas' => '', 'bv' => '', 'ооо' => '', 'ао' => '', 'зао' => '', 'оао' => '', 'пао' => '', 'ип' => ''];

    private const COUNTRIES = ['germany' => 'germany', 'deutschland' => 'germany', 'германия' => 'germany', 'italy' => 'italy', 'italia' => 'italy', 'италия' => 'italy',
        'poland' => 'poland', 'pl' => 'poland', 'польша' => 'poland', 'czech' => 'czech', 'чехия' => 'czech', 'france' => 'france', 'франция' => 'france', 'turkey' => 'turkey', 'турция' => 'turkey',
        'spain' => 'spain', 'испания' => 'spain', 'china' => 'china', 'китай' => 'china', 'austria' => 'austria', 'австрия' => 'austria'];

    /** Слова отрасли: есть у половины поставщиков, по ним не ищем. */
    private const COMMON = ['elevator', 'elevators', 'lift', 'lifts', 'aufzuge', 'aufzugturen', 'components', 'component', 'industrial', 'group', 'parts', 'the', 'and', 'und', 'лифт', 'через', 'запрос', 'запросы'];

    /** @var list<string>|null */
    private ?array $agentKeys = null;

    public function __construct(private readonly SupplierKeys $suppliers) {}

    /** @return list<string> ключи поставщиков-агентов */
    public function agentKeys(): array
    {
        return $this->agentKeys ??= SupplierOrganization::query()->whereNotNull('qp_key')
            ->whereIn('id', Supplier::query()->where('quoteparts_agent', true)->whereNotNull('supplier_organization_id')->select('supplier_organization_id'))
            ->pluck('qp_key')->map(fn ($k) => (string) $k)->all();
    }

    /** Предложение агента: за ним стоит другой поставщик (назван или нет). */
    public function concerns(QuotePartsOffer $offer): bool
    {
        return trim((string) $offer->origin_supplier) !== '' || in_array((string) $offer->supplier_key, $this->agentKeys(), true);
    }

    /**
     * Предложения агентов, по которым поставщик для 1С ещё не указан, — их спрашиваем перед выгрузкой.
     *
     * @param  Collection<int, QuotePartsOffer>  $offers
     * @return list<int>
     */
    public function pending(Collection $offers): array
    {
        return $offers->filter(fn (QuotePartsOffer $o) => $o->export_supplier_key === null && (float) $o->price > 0 && $o->ignored_at === null && $this->concerns($o))
            ->map(fn (QuotePartsOffer $o) => (int) $o->id)->values()->all();
    }

    /**
     * Предложения для окна выбора: по одному вопросу на поставщика агента (все его цены — разом); агент поставщика не
     * назвал — вопрос по каждому предложению.
     *
     * @param  Collection<int, QuotePartsOffer>  $offers
     * @return list<array{id: string, agent: string, agent_key: string, origin: ?string, offers: list<array{id: int, sku: string, price: ?float, currency: ?string, chosen: bool}>,
     *     suggestions: list<array{key: string, name: string, hint: string}>, picked: ?string}>
     */
    public function groups(Collection $offers): array
    {
        $chosen = CatalogItemSupplierChoice::query()->where('source', 'quoteparts')->whereIn('offer_ref', $offers->pluck('id'))->pluck('offer_ref')->map(fn ($id) => (int) $id)->all();
        $orgs = null;

        return $offers->groupBy(fn (QuotePartsOffer $o) => $o->supplier_key.'|'.(self::compact($o->origin_supplier) ?: 'offer:'.$o->id))
            ->map(function (Collection $g, string $id) use ($chosen, &$orgs) {
                $first = $g->first();
                $origin = trim((string) $first->origin_supplier) ?: null;
                // Уже указанный (меняют) — отмечен; иначе то, что подтверждали для этого названия раньше.
                $known = (string) ($first->export_supplier_key ?? ($origin !== null ? $this->remembered((string) $first->supplier_key, $origin) : null));
                $suggestions = [];
                $picked = null;
                if ($origin !== null) {
                    $orgs ??= SupplierOrganization::query()->notArchived()->get(['id', 'name', 'qp_key', 'onec_code', 'onec_name']);
                    [$suggestions, $picked] = self::similar($origin, $orgs->reject(fn ($o) => (string) $o->qp_key === (string) $first->supplier_key));
                }
                if ($known !== '') {
                    $picked = $known;
                    if ($known !== (string) $first->supplier_key && ! in_array($known, array_column($suggestions, 'key'), true) && ($org = $this->suppliers->organization($known)) !== null) {
                        array_unshift($suggestions, SupplierDirectorySearch::row($org));
                    }
                }

                return [
                    'id' => 'g'.substr(md5($id), 0, 10), 'agent' => (string) ($first->supplier_name ?: $first->supplier_key), 'agent_key' => (string) $first->supplier_key,
                    'origin' => $origin,
                    'offers' => $g->map(fn (QuotePartsOffer $o) => ['id' => (int) $o->id, 'sku' => (string) ($o->catalogItem?->sku ?? $o->sku),
                        'price' => $o->exportPrice(), 'currency' => $o->currency, 'chosen' => in_array((int) $o->id, $chosen, true)])
                        ->sortByDesc('chosen')->values()->all(),
                    'suggestions' => array_slice($suggestions, 0, self::SUGGESTIONS), 'picked' => $picked,
                ];
            })->sortByDesc(fn ($g) => collect($g['offers'])->contains('chosen', true))->values()->all();
    }

    /** Кого подтвердили для этого названия у этого агента в прошлый раз. */
    private function remembered(string $agentKey, string $origin): ?string
    {
        $name = self::compact($origin);
        $last = QuotePartsOffer::query()->where('supplier_key', $agentKey)->whereNotNull('export_supplier_key')->whereNotNull('origin_supplier')
            ->orderByDesc('export_supplier_at')->orderByDesc('id')->get(['id', 'origin_supplier', 'export_supplier_key'])
            ->first(fn (QuotePartsOffer $o) => self::compact($o->origin_supplier) === $name)?->export_supplier_key;

        // Поставщика с тех пор могли удалить из справочника.
        return $last !== null && ($last === $agentKey || $this->suppliers->organization($last) !== null) ? $last : null;
    }

    /**
     * Указать поставщика для 1С у предложений агента: ключ из справочника или ключ самого агента — «выгружать на агента».
     * Выбранное к закупке — выгрузить снова: в 1С ушёл прежний поставщик.
     *
     * @param  Collection<int, QuotePartsOffer>  $offers
     */
    public function assign(Collection $offers, string $supplierKey, User $by): void
    {
        $name = $this->suppliers->names([$supplierKey])->get($supplierKey);
        if ($name === null) {
            throw new \DomainException('Поставщик не найден в справочнике.');
        }
        DB::transaction(function () use ($offers, $supplierKey, $name, $by) {
            foreach ($offers as $o) {
                if ($o->export_supplier_key === $supplierKey) {
                    continue;
                }
                $o->forceFill(['export_supplier_key' => $supplierKey, 'export_supplier_name' => mb_substr((string) $name, 0, 255),
                    'export_supplier_by_user_id' => $by->id, 'export_supplier_at' => now()])->save();
                PricePosition::query()->where('sku', $o->catalogItem?->sku ?? $o->sku)->whereNull('closed_at')->whereNotNull('exported_at')->update(['exported_at' => null]);
            }
        });
        Log::info('Agent offer supplier for 1C set', ['offers' => $offers->pluck('id')->all(), 'supplier_key' => $supplierKey, 'by' => $by->id]);
    }

    /**
     * Похожие поставщики справочника и тот, кого отметить сразу (похож уверенно и один такой).
     *
     * @param  Collection<int, SupplierOrganization>  $orgs
     * @return array{0: list<array{key: string, name: string, hint: string}>, 1: ?string}
     */
    public static function similar(string $origin, Collection $orgs): array
    {
        $want = self::parts($origin);
        $scored = $orgs->map(fn (SupplierOrganization $o) => ['org' => $o, 'score' => max(self::score($want, self::parts((string) $o->name)), self::score($want, self::parts((string) $o->onec_name)))])
            // Из одинаково похожих — сначала с кодом 1С: без кода строка в 1С не загрузится.
            ->filter(fn ($r) => $r['score'] > 0)->sortBy([['score', 'desc'], fn ($a, $b) => ($b['org']->onec_code !== null) <=> ($a['org']->onec_code !== null), fn ($a, $b) => mb_strlen((string) $a['org']->name) <=> mb_strlen((string) $b['org']->name)])
            ->take(self::SUGGESTIONS)->values();
        $top = $scored->first();
        $sure = $top !== null && $top['score'] >= self::SURE && $top['org']->onec_code !== null && ($scored[1]['score'] ?? 0) < $top['score'];

        return [$scored->map(fn ($r) => SupplierDirectorySearch::row($r['org']))->all(), $sure ? SupplierDirectorySearch::row($top['org'])['key'] : null];
    }

    /** @param  array{words: list<string>, countries: list<string>}  $a  название от агента
     *  @param  array{words: list<string>, countries: list<string>}  $b  из справочника */
    private static function score(array $a, array $b): int
    {
        if ($a['words'] === [] || $b['words'] === []) {
            return 0;
        }
        $joined = fn (array $w) => implode('', $w);
        $score = match (true) {
            $joined($a['words']) === $joined($b['words']) => 80,
            // Первое слово — обычно само название: «SCHAEFER», «Sicor Italy» / «SICOR S.p.A», «Paul Schaab» / «PaulSchaab».
            $a['words'][0] === $b['words'][0], mb_strlen($joined($b['words'])) >= 4 && str_starts_with($joined($a['words']), $joined($b['words'])),
            mb_strlen($joined($a['words'])) >= 4 && str_starts_with($joined($b['words']), $joined($a['words'])) => 60 + 5 * (count(array_intersect($a['words'], $b['words'])) - 1),
            array_filter(array_intersect($a['words'], $b['words']), fn ($w) => mb_strlen($w) >= 4) !== [] => 40,
            default => 0,
        };
        if ($score === 0 || $a['countries'] === [] || $b['countries'] === []) {
            return $score;
        }

        return $score + (array_intersect($a['countries'], $b['countries']) !== [] ? 10 : -10);
    }

    /**
     * Название по частям: слова, которые отличают поставщика, и страны. «через PaulSchaab», «запрос в UniSystem» в нашем
     * справочнике — о том, как спрашивать, а не кто это.
     *
     * @return array{words: list<string>, countries: list<string>}
     */
    private static function parts(string $name): array
    {
        $s = mb_strtolower((string) preg_replace('/[\s(,-]*(?:через|запрос)[\p{L}]*\s.*$/iu', '', $name));
        $s = strtr($s, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'ě' => 'e', 'á' => 'a', 'í' => 'i', 'š' => 's', 'č' => 'c', 'ž' => 'z', 'ł' => 'l', 'ó' => 'o']);
        // «C.O.A.M.», «S.p.A», «s.r.o.», «Sp. z o.o.» — одним словом.
        $s = (string) preg_replace_callback('/(?<![\p{L}\p{N}])(?:\p{L}\.\s?){1,}\p{L}?(?![\p{L}\p{N}])/u', fn ($m) => str_replace(['.', ' '], '', $m[0]).' ', $s);
        $s = (string) preg_replace('/\bsp\.?\s*z\s*\.?\s*oo\b/u', 'spzoo', $s);
        $words = $countries = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            if (isset(self::LEGAL_FORMS[$w])) {
                $countries[] = self::LEGAL_FORMS[$w];
            } elseif (isset(self::COUNTRIES[$w])) {
                $countries[] = self::COUNTRIES[$w];
            } elseif (! in_array($w, self::COMMON, true)) {
                $words[] = $w;
            }
        }

        return ['words' => $words, 'countries' => array_values(array_unique(array_filter($countries)))];
    }

    /** Название без регистра, пробелов и знаков — одно ли это имя у агента. */
    private static function compact(?string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $name));
    }
}
