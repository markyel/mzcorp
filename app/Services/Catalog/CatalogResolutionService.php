<?php

namespace App\Services\Catalog;

use App\Models\CatalogItem;
use App\Models\RequestItem;
use App\Services\Catalog\CatalogImportService;
use App\Services\Request\Dialog\RequestSignalRecorder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * Резолв позиций заявок, помеченных `internal_catalog_pending`, против
 * `catalog_items` после импорта (Phase 2 — use-case A).
 *
 * Логика на одну `RequestItem`:
 *  1. Извлекаем internal SKU из payload (`quality_assessment_payload.internal_catalog_sku`)
 *     или повторно через regex `M\d{4,}` из parsed_article.
 *  2. Ищем `catalog_items` по `sku`, активные (is_active=true).
 *  3. Если нашли — обновляем item:
 *     - parsed_name: если был пустой / 'M02016' (только артикул) → берём из каталога;
 *     - parsed_brand: если пустой → из каталога;
 *     - quality_assessment_status: `sufficient`;
 *     - quality_assessment_payload: добавляем секцию catalog с snapshot полей.
 *  4. Если не нашли — оставляем `internal_catalog_pending`, ждём следующего snapshot'а.
 *
 * НЕ трогает позиции с другими статусами (sufficient/insufficient/not_covered/...) —
 * у них уже определились через KB-цепочку, перетирать нельзя.
 */
class CatalogResolutionService
{
    /**
     * Минимальная длина нормализованного токена для ТОЧНОГО article-матча
     * (sku / brand_article / articles[]). Короткие обрывки вроде «2», «04»
     * (напр. хвост «АИР80S6/2» после split по «/») неинформативны и ловят мусор
     * в articles[]. Кейс M-2026-3418: токен «2» сматчился с кнопкой M18255, у
     * которой в articles[] лежит "2" (из названия «Кнопка приказа "2"»). Такие
     * токены пропускаем — их подберёт C-step (поиск по name).
     */
    private const MIN_ARTICLE_TOKEN_LEN = 4;

    /** Среди скольких ближайших по смыслу карточек искать не менее похожую на выбранную (так мерили 24.12.2026). */
    private const RIVALS_AMONG = 25;

    /** Последний matchByArticle нашёл карточку, но оставил её на подтверждение: искать дальше по названию не нужно. */
    private bool $leftToConfirm = false;

    /** Один артикул бывает у десятков карточек (кнопки одной серии) — больше не разбираем. */
    private const MAX_SAME_ARTICLE = 60;

    /** Сколько карточек по обозначениям добавить к кандидатам модели. */
    private const DESIGNATION_CANDIDATES = 5;

    /**
     * Use-case A: резолв одной позиции, помеченной internal_catalog_pending.
     * Если в каталоге найден M-SKU — заполняем catalog_item_id, выставляем
     * status=sufficient и фиксируем catalog в payload.
     *
     * Возвращает true если применили апдейт.
     */
    public function resolveItem(RequestItem $item): bool
    {
        if ($item->quality_assessment_status !== 'internal_catalog_pending') {
            return false;
        }

        $sku = $this->extractSku($item);
        if ($sku === null) {
            return false;
        }

        $catalog = CatalogItem::query()
            ->where('sku', $sku)
            ->where('is_active', true)
            ->first();
        if ($catalog === null) {
            return false;
        }

        if (! $this->applyCatalogToItem($item, $catalog, promoteStatus: true, matchMethod: 'A_internal_sku')) {
            return false;
        }

        Log::info('CatalogResolutionService: item resolved (A:internal-sku)', [
            'request_item_id' => $item->id,
            'sku' => $sku,
            'catalog_item_id' => $catalog->id,
        ]);

        return true;
    }

    /**
     * Use-case B: матчинг позиции по `parsed_article` через `brand_article`
     * (или sku) каталога — для непользовательских M-кодов. Например клиент
     * написал «3RT2016-2GG22» (артикул Siemens), мы находим в каталоге
     * соответствующую запись и привязываем catalog_item_id.
     *
     * НЕ трогаем quality_assessment_status — статус всё равно определяется
     * KB-цепочкой. Это аддитивная привязка, чтобы в UI можно было
     * показать цену/наличие + бэдж «в каталоге».
     *
     * Идемпотентность: если catalog_item_id уже стоит — выходим, ничего
     * не делаем (даже если можно было бы нашли другое совпадение —
     * нынешняя привязка считается приоритетнее).
     *
     * `parsed_article` может содержать несколько токенов через ", " или "/".
     * Берём первый, который успешно сматчится.
     *
     * Артикул у нескольких карточек — не привязываем, а предлагаем менеджеру ($mayAsk; из 59 таких в КП оказалась другая
     * у 22, 24.12.2026): false, карточки — в catalog_choice.
     *
     * Возвращает true если применили апдейт.
     */
    public function matchByArticle(RequestItem $item, bool $mayAsk = true): bool
    {
        $this->leftToConfirm = false;
        if ($item->catalog_item_id !== null) {
            return false;
        }
        // Priority 1: оператор пометил позицию как «нет в каталоге» —
        // не перепривязываем через bulk passes, ждём ручной refresh.
        if ($item->quality_assessment_status === 'internal_catalog_not_found') {
            return false;
        }
        $article = (string) ($item->parsed_article ?? '');

        // Fallback: parsed_article пуст, но parsed_name выглядит как
        // одиночный код (например, Vision положил «M04557» в name,
        // а article остался пустым). Считаем name SKU-подобным если:
        // нет пробелов, есть и буква, и цифра, длина 3..32. Это отсекает
        // обычные названия вроде «Плата ПКЛ-32» (есть пробел) и пустые
        // паттерны типа «AAAA» / «32» (нет смеси букв+цифр).
        if ($article === '') {
            $name = trim((string) ($item->parsed_name ?? ''));
            $isSkuLikeName = $name !== ''
                && mb_strlen($name) >= 3
                && mb_strlen($name) <= 32
                && ! preg_match('/\s/u', $name)
                && preg_match('/\p{L}/u', $name)
                && preg_match('/\d/u', $name);
            if ($isSkuLikeName) {
                $article = $name;
            }
        }

        if ($article === '') {
            return false;
        }

        // Разбиваем по запятой/слэшу — клиент может прислать «GAA638JR1, 3RT2016-2GG22»
        // (наш парсер сам тоже так пишет — см. ParseItemsPrompt v5).
        $tokens = preg_split('/\s*[,\/]\s*/', $article) ?: [$article];
        // Наш M-артикул — первым: «XO-508, M27285» (уточнение клиента дописало M-код) уводило по коду модели XO-508
        // к датчику M11915 вместо слайдера M27285 (проверка 20.11.2026).
        usort($tokens, fn ($a, $b) => (int) (preg_match('/^\s*[MМ]\d{5}\s*$/u', (string) $b) === 1) <=> (int) (preg_match('/^\s*[MМ]\d{5}\s*$/u', (string) $a) === 1));
        // Карточки, которые менеджер снял с этой позиции, — не предлагать снова (MZ2026-06054).
        $rejected = self::rejectedCards($item);
        foreach ($tokens as $tok) {
            // Локальные коды поставщика (LW-..., см. LocalSupplierCodePattern)
            // в каталоге заведомо отсутствуют (там лежит оригинальный
            // OEM-артикул вроде DAA332N2 или GAA50AHA1-6M). Пропускаем,
            // чтобы не тратить DB-запросы и не вводить в заблуждение
            // последующие шаги — пусть C-step ищет по name.
            if (LocalSupplierCodePattern::isLocalToken($tok)) {
                continue;
            }
            $norm = CatalogImportService::normalizeArticle($tok);
            if ($norm === null || $norm === '') {
                continue;
            }
            // Слишком короткий токен — неинформативен для точного article-матча
            // и ловит мусор в articles[] (см. MIN_ARTICLE_TOKEN_LEN). Отдаём C-step.
            if (mb_strlen($norm) < self::MIN_ARTICLE_TOKEN_LEN) {
                continue;
            }

            // Вердикт по коду (KB-маска / кэш ИИ-разбора): часть «кодов» —
            // не OEM-артикулы, а маркировка модели с шильдика или внутренний
            // номер клиента. Точный матч по ним бессмыслен, а digit-signature
            // опасен ложными совпадениями. Обрывки пропускаем совсем; для
            // маркировок/кодов клиента пробуем только выученный алиас (менеджеры
            // могли уже показать, какому товару соответствует эта маркировка).
            $insight = app(\App\Services\Kb\ArticleInsightService::class)->resolve($tok);
            $insightKind = $insight?->kind;
            $insightConfident = ($insight?->confidence ?? 0) >= 0.6;
            if ($insightConfident && $insightKind === \App\Models\ArticleCodeInsight::KIND_FRAGMENT) {
                continue;
            }
            if ($insightConfident && in_array($insightKind, [
                \App\Models\ArticleCodeInsight::KIND_MODEL,
                \App\Models\ArticleCodeInsight::KIND_INTERNAL,
            ], true)) {
                $learned = app(LearnedAliasService::class)->lookup($norm, (string) $item->parsed_name);
                if ($learned !== null && $this->applyCatalogToItem($item, $learned, promoteStatus: false, matchMethod: 'D_learned_alias', extraPayload: [
                    'matched_token' => $tok,
                    'matched_token_normalized' => $norm,
                ])) {
                    Log::info('CatalogResolutionService: non-OEM token matched via learned alias', [
                        'request_item_id' => $item->id,
                        'matched_token' => $tok,
                        'kind' => $insightKind,
                        'catalog_item_id' => $learned->id,
                    ]);

                    return true;
                }

                continue; // маркировку/код клиента подберёт C-step по названию
            }

            // Сначала пробуем как sku (на случай если клиент написал точный
            // M-SKU, например «M02016»), потом как brand_article_normalized
            // (primary OEM-артикул). Если и это не нашло — лезем в массив
            // `articles[]`: у multi-OEM позиций там лежат ВСЕ артикулы
            // совместимых исполнений, а `brand_article` хранит только первый.
            //
            // Кейс M-2026-0921 (M16660 «Плата ПКЛ32-04»):
            //   brand_article = "ЕИЛА.758727.772-04"   ← primary
            //   articles      = ["ЕИЛА.758727.772-04", "ЕИЛА.687255.008-04"]
            // Клиент написал второй артикул — без поиска по articles[] match
            // не находил, хотя товар в каталоге явно есть.
            //
            // Normalize применяем на каждом элементе jsonb-массива на стороне
            // Postgres: pattern такой же как в normalizeArticle (cyrillic-fold
            // делать в SQL не нужно — на стороне Postgres сравниваем raw vs
            // raw, fold уже отработал в clientskй $norm и при импорте).
            $cards = $this->cardsWithArticle($norm, $rejected);
            // Клиент назвал наш M-артикул — это она, у кого бы ещё он ни стоял в артикулах.
            $named = $cards->firstWhere('sku', $norm);
            $cards = $this->rankSameArticle($item, $cards);
            $confirmed = $cards->first(fn (CatalogItem $c) => (int) $c->id === self::confirmedCard($item));
            if ($mayAsk && $named === null && $confirmed === null && self::confirmsDoubtful() && CatalogDesignationMatcher::ambiguous($cards)) {
                $this->askToConfirm($item, $cards->first(), $cards->slice(1)->values()->all(), CardChoiceService::BY_ARTICLE);
                $this->leftToConfirm = true;

                return false;
            }
            $catalog = $confirmed ?? $named ?? $cards->first();
            if ($catalog === null) {
                // Шаг D: выученный алиас — менеджеры уже повторно привязывали
                // этот код к конкретной M-позиции руками (LearnedAliasService).
                // Точный матч бессилен (код в склейке/названии/опечатке 1С),
                // а подтверждённое людьми соответствие — надёжный сигнал.
                $learned = app(LearnedAliasService::class)->lookup($norm, (string) $item->parsed_name);
                if ($learned !== null && $this->applyCatalogToItem(
                    $item,
                    $learned,
                    promoteStatus: false,
                    matchMethod: 'D_learned_alias',
                    extraPayload: [
                        'matched_token' => $tok,
                        'matched_token_normalized' => $norm,
                    ],
                )) {
                    Log::info('CatalogResolutionService: item matched (D:learned-alias)', [
                        'request_item_id' => $item->id,
                        'matched_token' => $tok,
                        'normalized' => $norm,
                        'catalog_item_id' => $learned->id,
                        'catalog_sku' => $learned->sku,
                    ]);

                    return true;
                }

                continue;
            }

            if (! $this->applyCatalogToItem(
                $item,
                $catalog,
                promoteStatus: false,
                matchMethod: 'B_brand_article',
                extraPayload: [
                    // matched_token нужен complexity-определителю
                    // (MatchPath::detect) чтобы понять: клиент дал M-арт
                    // (matched_token = M\d+) или OEM-код (всё прочее).
                    // cat_sku сам по себе всегда M (наш внутренний SKU)
                    // и не различает эти случаи.
                    'matched_token' => $tok,
                    'matched_token_normalized' => $norm,
                    'same_article_cards' => $cards->count(),
                    // Остальные с этим артикулом — менеджеру на выбор (CardChoiceService::sameArticleIds).
                    'same_article_ids' => $cards->reject(fn (CatalogItem $c) => $c->id === $catalog->id)->take(CardChoiceService::MAX_SAME_ARTICLE)->map(fn (CatalogItem $c) => (int) $c->id)->values()->all(),
                ],
            )) {
                continue;
            }

            Log::info('CatalogResolutionService: item matched (B:brand-article)', [
                'request_item_id' => $item->id,
                'matched_token' => $tok,
                'normalized' => $norm,
                'catalog_item_id' => $catalog->id,
                'catalog_sku' => $catalog->sku,
                'catalog_primary_article' => $catalog->brand_article,
            ]);

            return true;
        }

        return false;
    }

    /**
     * Действующие карточки с таким артикулом: своим, одним из articles[] или с теми же цифрами.
     *
     * @param  list<int>  $rejected  снятые менеджером
     * @return \Illuminate\Support\Collection<int, CatalogItem>
     */
    protected function cardsWithArticle(string $norm, array $rejected): \Illuminate\Support\Collection
    {
        // Digit-only signature — устойчивый сигнал для multi-OEM поиска
        // когда буквы не совпадают (cyrillic vs Latin или Vision OCR ошибки).
        // Применяем только когда цифр ≥8 (защита от ложных совпадений
        // на коротких числовых обрывках типа «GAA638»).
        $digitSig = preg_replace('/\D/', '', $norm) ?? '';
        $useDigitSig = strlen($digitSig) >= 8;

        return CatalogItem::query()
            ->where('is_active', true)
            ->when($rejected !== [], fn ($q) => $q->whereNotIn('id', $rejected))
            ->where(function ($q) use ($norm, $digitSig, $useDigitSig) {
                $q->where('sku', $norm)
                    ->orWhere('brand_article_normalized', $norm)
                    // EXISTS по массиву articles[] — точное совпадение
                    // полной normalized-формы любого из артикулов товара.
                    ->orWhereRaw(
                        "EXISTS (SELECT 1 FROM jsonb_array_elements_text(articles) AS a
                                 WHERE upper(regexp_replace(a, '[\\s\\-_./]', '', 'g')) = ?)",
                        [$norm]
                    );
                if ($useDigitSig) {
                    // EXISTS по digit-only сигнатуре. Это «спасает» case'ы
                    // когда буквенная часть отличается: Vision OCR
                    // «EMMA.687255.008-04» vs catalog «ЕИЛА.687255.008-04»
                    // (галлюцинация букв), или Latin-vs-Cyrillic letters
                    // где cyrillic-fold не покрывает (И, Л, Я и т.п.).
                    // Цифровая часть однозначна.
                    $q->orWhereRaw(
                        "EXISTS (SELECT 1 FROM jsonb_array_elements_text(articles) AS a
                                 WHERE regexp_replace(a, '\\D', '', 'g') = ?)",
                        [$digitSig]
                    );
                }
            })
            ->orderBy('sku')->limit(self::MAX_SAME_ARTICLE)->get();
    }

    /**
     * Один артикул у нескольких карточек (исполнения, аналоги, надписи кнопок): берём ту, что ближе к словам клиента и
     * к прошлым КП. Раньше бралась первая попавшаяся. Модель на почти одинаковых карточках (Megadyne и Megadelta)
     * угадывает хуже этого счёта: 4 из 9 против 6.
     *
     * @param  \Illuminate\Support\Collection<int, CatalogItem>  $cards
     * @return \Illuminate\Support\Collection<int, CatalogItem>  лучшая первой
     */
    private function rankSameArticle(RequestItem $item, \Illuminate\Support\Collection $cards): \Illuminate\Support\Collection
    {
        if ($cards->count() <= 1) {
            return $cards;
        }
        try {
            $cards = $cards->map(fn (CatalogItem $c) => self::followReplacement($c))->unique('id')->values();

            return collect(array_column(app(CatalogDesignationMatcher::class)->rank($item, $cards), 'card'));
        } catch (\Throwable $e) {
            Log::warning('CatalogResolutionService: choice among cards with one article failed (non-fatal)', ['request_item_id' => $item->id, 'error' => $e->getMessage()]);

            return $cards;
        }
    }

    /**
     * Карточка по обозначениям, без модели: код уже не раз выдавали этой карточкой или он стоит в её названии, деталь
     * та же и ничего не противоречит.
     */
    private function matchByDesignations(RequestItem $item, CatalogDesignationMatcher $matcher): bool
    {
        if (($past = $matcher->byPastQuotes($item)) !== null) {
            return $this->applyCatalogToItem($item, $past['card'], promoteStatus: false, matchMethod: 'F_past_quotes', extraPayload: ['past_quotes' => $past['quotes'], 'past_by' => $past['by']]);
        }
        $code = $matcher->byNameCode($item);

        return $code !== null && $code['sure']
            && $this->applyCatalogToItem($item, $code['cards'][0], promoteStatus: false, matchMethod: 'E_name_code', extraPayload: ['matched_token' => $code['code']]);
    }

    /** @return list<CatalogItem> кандидаты для модели: сначала с кодом клиента, затем ближайшие по обозначениям */
    private function designationCandidates(RequestItem $item, CatalogDesignationMatcher $matcher): array
    {
        $cards = [...array_slice($matcher->byNameCode($item)['cards'] ?? [], 0, self::DESIGNATION_CANDIDATES), ...$matcher->similar($item, self::DESIGNATION_CANDIDATES)];

        return array_values(collect($cards)->unique('id')->all());
    }

    /**
     * Use-case C: семантический матчинг по name через pgvector-эмбеддинги.
     * Запускается только когда A и B не нашли. Использует общий
     * embedding-индекс (см. CatalogEmbeddingService).
     *
     * Возвращает true если применили апдейт.
     */
    /**
     * Fast-path C-step: точное уникальное совпадение по имени.
     *
     * Сравнение нормализованное: btrim + lower + схлопывание пробелов (тем же
     * рецептом с обеих сторон). Матчим ТОЛЬКО если под нормализованное имя
     * подходит ровно одна активная запись каталога — иначе (0 или ≥2) отдаём
     * решение обычному эмбеддинг+LLM C-step'у.
     *
     * promoteStatus=false: как и остальной C-step, только привязываем
     * catalog_item_id (цена/наличие/бэдж), не трогаем KB-статус.
     *
     * Возвращает true если применили привязку.
     */
    private function matchByExactName(RequestItem $item): bool
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) ($item->parsed_name ?? ''))) ?? '';
        // Слишком короткие имена (< 5 симв.) не считаем надёжным идентификатором —
        // риск коллизии обобщённых имён («Плата», «Реле»). Их подберёт C-step.
        if ($name === '' || mb_strlen($name) < 5) {
            return false;
        }

        $matches = CatalogItem::query()
            ->where('is_active', true)
            ->whereRaw("lower(regexp_replace(btrim(name), '\\s+', ' ', 'g')) = ?", [mb_strtolower($name)])
            ->limit(2)
            ->get();
        if ($matches->count() !== 1) {
            return false;
        }

        /** @var CatalogItem $catalog */
        $catalog = $matches->first();
        if (! $this->applyCatalogToItem($item, $catalog, promoteStatus: false, matchMethod: 'C_exact_name', extraPayload: [
            'exact_name' => true,
            'name_match_method' => 'exact_name',
        ])) {
            return false;
        }

        Log::info('CatalogResolutionService: item matched (C:exact-name)', [
            'request_item_id' => $item->id,
            'catalog_item_id' => $catalog->id,
            'catalog_sku' => $catalog->sku,
        ]);

        return true;
    }

    /**
     * Карточка из группы вариантов не определилась текстом клиента — записываем, чего не хватает (позиция покажет вопрос
     * клиенту), вместо молчаливого «не привязано»; и карточки, между которыми подбор остановился (CardChoiceService).
     */
    private function rememberChoice(RequestItem $item, CatalogEmbeddingService $svc): void
    {
        $payload = $before = is_array($item->quality_assessment_payload) ? $item->quality_assessment_payload : [];
        if ($svc->lastMissing !== []) {
            $payload['catalog_missing'] = ['at' => now()->toIso8601String(), 'items' => $svc->lastMissing];
        }
        try {
            $choice = CardChoiceService::payload($item, $svc->lastVariants, $svc->lastClosest(), $svc->lastPick['warnings'] ?? []);
            unset($payload['catalog_choice']);
            if ($choice !== null) {
                $payload['catalog_choice'] = $choice;
            }
        } catch (\Throwable $e) {
            Log::warning('CatalogResolutionService: card choice failed (non-fatal)', ['request_item_id' => $item->id, 'error' => $e->getMessage()]);
        }
        if ($payload !== $before) {
            $item->forceFill(['quality_assessment_payload' => $payload])->saveQuietly();
        }
    }

    /** Сомнительные карточки предлагаем на подтверждение, а не привязываем. */
    private static function confirmsDoubtful(): bool
    {
        return (bool) app_setting('catalog.name_match.confirm_doubtful', config('services.catalog_name_match.confirm_doubtful', true));
    }

    /**
     * Карточки, не менее похожие на просьбу клиента, чем выбранная моделью; есть хоть одна — выбор сомнителен.
     * Поиск не удался — не сомневаемся: привязываем, как раньше.
     *
     * @return list<CatalogItem>
     */
    private function rivals(RequestItem $item, CatalogItem $catalog, CatalogEmbeddingService $svc): array
    {
        $pick = self::followReplacement($catalog);
        $rejected = self::rejectedCards($item);
        // Снятую менеджером карточку не предлагаем: её отсеет applyCatalogToItem. Поставленную им — не переспрашиваем.
        if (! self::confirmsDoubtful() || array_intersect([(int) $catalog->id, (int) $pick->id], $rejected) !== [] || self::confirmedCard($item) === (int) $pick->id) {
            return [];
        }
        try {
            $near = array_column($svc->nearestByMeaning([$svc->buildQueryText($item)], self::RIVALS_AMONG)[0] ?? [], 'catalog_id');
            $cards = CatalogItem::query()->where('is_active', true)->whereIn('id', $near)->get()
                ->map(fn (CatalogItem $c) => self::followReplacement($c))->unique('id')
                ->reject(fn (CatalogItem $c) => in_array((int) $c->id, $rejected, true))->values();

            return app(CatalogDesignationMatcher::class)->rivals($item, $pick, $cards,
                (float) app_setting('catalog.name_match.confirm_gap', config('services.catalog_name_match.confirm_gap', 0.05)));
        } catch (\Throwable $e) {
            Log::warning('CatalogResolutionService: check for equally similar cards failed (non-fatal)', ['request_item_id' => $item->id, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Карточка вероятная, но не наверняка — не привязываем: в позиции «Вероятно, M…» и кнопка «Привязать».
     *
     * @param  list<CatalogItem>  $rivals
     */
    private function askToConfirm(RequestItem $item, CatalogItem $pick, array $rivals, string $by): void
    {
        $payload = is_array($item->quality_assessment_payload) ? $item->quality_assessment_payload : [];
        $choice = CardChoiceService::likelyPayload($item, $pick, $rivals, $by);
        if (Arr::except((array) ($payload['catalog_choice'] ?? []), 'at') == Arr::except($choice, 'at')) {
            return; // повторный подбор решил то же — заявку не трогаем
        }
        unset($payload['catalog_missing']);
        $payload['catalog_choice'] = $choice;
        $item->quality_assessment_payload = $payload;
        $item->save();
        RequestSignalRecorder::itemSuggested($item, $pick, $by);

        Log::info('CatalogResolutionService: card left to confirm', [
            'request_item_id' => $item->id, 'catalog_sku' => $pick->sku, 'by' => $by, 'rivals' => array_map(fn (CatalogItem $c) => $c->sku, array_slice($rivals, 0, 3)),
        ]);
    }

    public function matchByName(RequestItem $item): bool
    {
        if ($item->catalog_item_id !== null) {
            return false;
        }
        // Priority 1: оператор пометил позицию как «нет в каталоге» —
        // C-step (vector + LLM) тоже не запускаем. Возврат — только через
        // ручной refresh (RequestItemEditor::refreshFromCatalog), он сам
        // обнулит status перед вызовом matchByName().
        if ($item->quality_assessment_status === 'internal_catalog_not_found') {
            return false;
        }

        // Fast-path: точное и ОДНОЗНАЧНОЕ совпадение имени позиции с ровно одной
        // активной каталожной записью → матчим напрямую, минуя эмбеддинг-ретрив
        // и LLM-rerank. Кейс M-2026-11722: имя «Блок VTA-CAN CPU BETACONTROL»
        // 1:1 совпадало с каталогом (M15849), но blended-ретрив ранжировал
        // похожую-но-другую позицию («…VTA-CAN MOT…») ВЫШЕ (её primary-бренд
        // совпал с брендом клиента, у точной записи primary-бренд другой →
        // вектор просел), а LLM-rerank в итоге не выбирал никого. Точное
        // уникальное имя — сигнал сильнее любого fuzzy-скора, ему доверяем.
        // Гард «ровно одна активная запись» исключает неоднозначность
        // (одинаковые имена под разными SKU уводим в обычный C-step + LLM).
        if ($this->matchByExactName($item)) {
            return true;
        }

        // Сначала понимаем, что просят (код, надпись, напряжение, размеры), и ищем по этому; общая похожесть — потом.
        $designated = [];
        if ((bool) app_setting('catalog.name_match.designations_enabled', config('services.catalog_name_match.designations_enabled', true))) {
            try {
                $matcher = app(CatalogDesignationMatcher::class);
                if ($this->matchByDesignations($item, $matcher)) {
                    Log::info('CatalogResolutionService: item matched (E:designations)', [
                        'request_item_id' => $item->id, 'catalog_item_id' => $item->catalog_item_id,
                        'method' => $item->quality_assessment_payload['catalog_match']['method'] ?? null,
                    ]);

                    return true;
                }
                $designated = $this->designationCandidates($item, $matcher);
            } catch (\Throwable $e) {
                Log::warning('CatalogResolutionService: designations failed (non-fatal)', ['request_item_id' => $item->id, 'error' => $e->getMessage()]);
            }
        }

        if (! (bool) app_setting('catalog.name_match.enabled', config('services.catalog_name_match.enabled', true))) {
            return false;
        }

        $svc = app(\App\Services\Catalog\CatalogEmbeddingService::class);
        $match = $svc->matchByRequestItem($item, designated: $designated);
        if ($match === null) {
            $this->rememberChoice($item, $svc);

            return false;
        }

        /** @var CatalogItem $catalog */
        $catalog = $match['catalog'];
        $similarity = (float) $match['similarity'];

        $rivals = $this->rivals($item, $catalog, $svc);
        if ($rivals !== []) {
            $this->askToConfirm($item, self::followReplacement($catalog), $rivals, CardChoiceService::BY_NAME);

            return false;
        }

        $extra = [
            // Backwards-compat: имя поля «name_vector_similarity», хотя теперь
            // это blended score (code+trgm+vector). Для UI / диагностики
            // дополнительно пишем method и sub-scores.
            'name_vector_similarity' => $similarity,
            'name_match_method' => $match['method'] ?? null,        // code | trgm | vector | multi
            'name_match_sub_scores' => [
                'code' => $match['code_score'] ?? null,
                'trgm' => $match['trgm_score'] ?? null,
                'vector' => $match['vector_score'] ?? null,
            ],
            'llm_validation' => $match['llm_validation'] ?? null,
        ];
        if (! empty($match['llm_reason'])) {
            $extra['llm_reason'] = $match['llm_reason'];
        }
        if (! $this->applyCatalogToItem($item, $catalog, promoteStatus: false, matchMethod: 'C_name_vector', extraPayload: $extra)) {
            return false;
        }

        Log::info('CatalogResolutionService: item matched (C:name-vector)', [
            'request_item_id' => $item->id,
            'catalog_item_id' => $catalog->id,
            'catalog_sku' => $catalog->sku,
            'similarity' => $similarity,
            'method' => $match['method'] ?? null,
            'llm_validation' => $match['llm_validation'] ?? null,
        ]);

        return true;
    }

    /**
     * Try A (internal-sku resolve), then B (article-match), then C
     * (name-vector match). Используется после импорта каталога и при
     * пост-парсе позиций.
     */
    public function matchOrResolve(RequestItem $item): bool
    {
        if ($this->resolveItem($item)) {
            return true;
        }
        if ($this->matchByArticle($item)) {
            return true;
        }

        return ! $this->leftToConfirm && $this->matchByName($item);
    }

    /**
     * Bulk: pass over всех несматченных позиций (use-case A + B + C).
     *
     * Сканирует:
     *  - items со status=internal_catalog_pending — пытается резолвить через
     *    M-SKU (resolveItem);
     *  - items с catalog_item_id IS NULL и непустым parsed_article — пытается
     *    сматчить через brand_article / sku (matchByArticle);
     *  - если и B не нашёл — пробует C (matchByName) если у item есть
     *    parsed_name.
     *
     * Используется после успешного импорта каталога (ResolvePendingFromCatalogJob).
     *
     * @return array{checked: int, resolved_a: int, matched_b: int, matched_c: int}
     */
    public function resolveAllPending(): array
    {
        $checked = 0;
        $resolvedA = 0;
        $matchedB = 0;
        $matchedC = 0;

        RequestItem::query()
            ->where('is_active', true)
            ->whereNull('catalog_item_id')
            ->where(function ($q) {
                $q->where('quality_assessment_status', 'internal_catalog_pending')
                    ->orWhereNotNull('parsed_article')
                    ->orWhereNotNull('parsed_name');
            })
            ->chunkById(200, function ($items) use (&$checked, &$resolvedA, &$matchedB, &$matchedC) {
                foreach ($items as $item) {
                    $checked++;
                    if ($this->resolveItem($item)) {
                        $resolvedA++;
                        continue;
                    }
                    if ($this->matchByArticle($item)) {
                        $matchedB++;
                        continue;
                    }
                    if (! $this->leftToConfirm && $this->matchByName($item)) {
                        $matchedC++;
                    }
                }
            });

        Log::info('CatalogResolutionService: bulk pass done', [
            'checked' => $checked,
            'resolved_a' => $resolvedA,
            'matched_b' => $matchedB,
            'matched_c' => $matchedC,
        ]);

        return [
            'checked' => $checked,
            'resolved_a' => $resolvedA,
            'matched_b' => $matchedB,
            'matched_c' => $matchedC,
            // Совместимость с прежним именованием:
            'resolved' => $resolvedA,
        ];
    }

    private function extractSku(RequestItem $item): ?string
    {
        $payload = is_array($item->quality_assessment_payload) ? $item->quality_assessment_payload : [];
        if (! empty($payload['internal_catalog_sku'])) {
            return CatalogImportService::cyrillicLookalikeFold((string) $payload['internal_catalog_sku']);
        }
        $article = (string) ($item->parsed_article ?? '');
        if ($article === '') {
            return null;
        }
        // Cyrillic→latin fold перед regex (см. QualityAssessmentService::detectInternalCatalogSku).
        $article = CatalogImportService::cyrillicLookalikeFold($article);
        $pattern = '/(?<![\p{L}\p{N}_])(M\d{4,})(?![\p{L}\p{N}_])/u';
        if (preg_match($pattern, $article, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * @param bool   $promoteStatus  Если true — выставит status=sufficient и
     *                               запишет reason=catalog_resolved в payload
     *                               (use-case A: M-SKU точно идентифицирует
     *                               товар). Если false — только привязываем
     *                               catalog_item_id, status не трогаем
     *                               (use-case B: brand_article-match — KB может
     *                               ещё что-то сказать про категорию/extractors).
     * @param string $matchMethod    Маркер метода матчинга, пишется в payload:
     *                               'A_internal_sku' | 'B_brand_article' | 'C_name_vector'.
     *                               Используется для точечного rollback'а
     *                               (например, переcматчинг только C-step
     *                               после смены threshold).
     * @param array<string, mixed> $extraPayload  Доп. поля в payload->catalog_match
     *                               (например, similarity для C-step).
     */
    /**
     * M-артикул замены из названия снятой карточки: «(ЗАМЕНЕНО НА M05793) Ролик…», «(ЗАМЕНЕН НА M01120 или M05365) …» —
     * первый. «(замена B153ACJX03)» — наоборот, эта карточка сама замена, не трогаем.
     */
    public static function replacementSku(?string $name): ?string
    {
        if (preg_match('/ЗАМЕНЕН[А-Я]*\s+НА\s+([MМ])\s*(\d{5})/ui', (string) $name, $m) !== 1) {
            return null;
        }

        return 'M'.$m[2];
    }

    /** Замена снятой карточки (по цепочке, до трёх шагов); нет активной замены — сама карточка. */
    public static function followReplacement(CatalogItem $catalog): CatalogItem
    {
        $current = $catalog;
        for ($hop = 0; $hop < 3; $hop++) {
            $sku = self::replacementSku($current->name);
            $next = $sku !== null && $sku !== $current->sku
                ? CatalogItem::query()->where('sku', $sku)->where('is_active', true)->first()
                : null;
            if ($next === null) {
                break;
            }
            $current = $next;
        }

        return $current;
    }

    /**
     * К позиции дописали артикул (уточнение клиента — автоматически или кнопкой менеджера) — подбор каталога заново.
     * Раньше подбор шёл только при разборе письма: клиент ответил «M15555» / «GLS126NT2, M01290», а карточка у позиции
     * так и не появлялась до КП (38 позиций за 2 недели, разбор 20.11.2026). Позиция без карточки — полный подбор;
     * с карточкой «по похожему названию» — только точный подбор по артикулу, и он её заменяет. Остальные карточки
     * (по коду, ручные, из КП) не трогаем.
     */
    public function rematchAfterArticleAdded(RequestItem $item): bool
    {
        if ($item->catalog_item_id === null) {
            return $this->matchOrResolve($item);
        }
        $payload = is_array($item->quality_assessment_payload) ? $item->quality_assessment_payload : [];
        if (($payload['catalog_match']['method'] ?? null) !== 'C_name_vector') {
            return false;
        }

        $previous = $item->catalog_item_id;
        $item->catalog_item_id = null;
        // Карточка уже стоит, и по догадке: ближайшая из карточек с названным артикулом точнее её — не спрашиваем.
        if (! $this->matchByArticle($item, mayAsk: false)) {
            $item->catalog_item_id = $previous;
            $item->syncOriginalAttribute('catalog_item_id');

            return false;
        }
        if ((int) $item->catalog_item_id === (int) $previous) {
            return false;
        }

        $payload = is_array($item->quality_assessment_payload) ? $item->quality_assessment_payload : [];
        $payload['manual_edits'] = [...(array) ($payload['manual_edits'] ?? []), [
            'action' => 'rematch_after_article',
            'old' => ['catalog_item_id' => $previous],
            'new' => ['catalog_item_id' => $item->catalog_item_id],
            'by' => 'system',
            'at' => now()->toIso8601String(),
        ]];
        $item->quality_assessment_payload = $payload;
        $item->save();

        return true;
    }

    private function applyCatalogToItem(
        RequestItem $item,
        CatalogItem $catalog,
        bool $promoteStatus,
        string $matchMethod,
        array $extraPayload = [],
    ): bool {
        // Снятая карточка «(ЗАМЕНЕНО НА M05793) …» — ставим её замену: по КП за 2 недели (20.11.2026) менеджер
        // в 19 случаях из 19 выдал именно замену. Снятую — в payload, видно, что клиент спрашивал.
        $replaced = self::followReplacement($catalog);

        // Менеджер снял эту карточку с позиции — автоматически её не возвращаем (MZ2026-06054: снимал дважды,
        // подбор после ответа клиента дважды ставил её обратно). Поставить вручную можно.
        $rejected = self::rejectedCards($item);
        if (in_array((int) $catalog->id, $rejected, true) || in_array((int) $replaced->id, $rejected, true)) {
            Log::info('CatalogResolutionService: card removed by a manager — not bound again', [
                'request_item_id' => $item->id,
                'catalog_item_id' => $catalog->id,
                'match_method' => $matchMethod,
            ]);

            return false;
        }

        if ($replaced->id !== $catalog->id) {
            $extraPayload['replaced_from_sku'] = $catalog->sku;
            $extraPayload['replaced_from_catalog_item_id'] = $catalog->id;
            $catalog = $replaced;
        }

        $item->catalog_item_id = $catalog->id;

        // parsed_name: если у позиции имя пустое или это просто SKU
        // (типичный сценарий — клиент прислал «Артикул: M02016 — 5 шт»,
        // парсер записал name=«M02016»), берём название из каталога.
        $name = (string) ($item->parsed_name ?? '');
        if ($name === '' || $name === $catalog->sku) {
            $item->parsed_name = mb_substr((string) $catalog->name, 0, 250);
        }

        // Бренд из каталога наследуем в пустой parsed_brand — НО не наш
        // house-brand «Мой ЗиП»: у 752 позиций каталога brand='Мой ЗиП', и без
        // фильтра клиентская позиция получала бы бренд из ниоткуда (ri#24363).
        // И только когда позиция опознана по коду/точному имени: матч по
        // похожему названию (C_name_vector) — догадка, а бренд, записанный в
        // позицию, выглядит как слова клиента и уходит поставщикам в запрос.
        // M-2026-17149: «Кнопка закрытия» по двум фото без надписей получила
        // «Silver Elevator, Korea» от M22474, и бренд остался после отвязки.
        $brandInherited = false;
        // Прошлые КП по одному названию (F_past_quotes, past_by = name) — такая же догадка.
        if (empty($item->parsed_brand) && $matchMethod !== 'C_name_vector' && ($extraPayload['past_by'] ?? null) !== 'name') {
            $item->parsed_brand = \App\Support\HouseBrand::filter($catalog->brand);
            $brandInherited = $item->parsed_brand !== null;
        }

        $payload = is_array($item->quality_assessment_payload) ? $item->quality_assessment_payload : [];
        unset($payload['catalog_missing'], $payload['catalog_choice']); // позиция привязана — «не хватает» больше не актуально

        // Маркер метода для DB-аналитики и точечного rollback'а.
        $payload['catalog_match'] = array_merge([
            'method' => $matchMethod,
            'matched_at' => now()->toIso8601String(),
            'catalog_item_id' => $catalog->id,
            'catalog_sku' => $catalog->sku,
            // unbindCatalog снимает бренд вместе с привязкой.
            'brand_inherited' => $brandInherited,
        ], $extraPayload);

        if ($promoteStatus) {
            $payload['phase'] = 'completed';
            $payload['resolved_at'] = now()->toIso8601String();
            $payload['reason'] = 'catalog_resolved';
            $payload['catalog'] = [
                'catalog_item_id' => $catalog->id,
                'sku' => $catalog->sku,
                'brand' => $catalog->brand,
                'brand_article' => $catalog->brand_article,
                'unit_name' => $catalog->unit_name,
                'part_type' => $catalog->part_type,
                'form_factor' => $catalog->form_factor,
                'price' => $catalog->price,
                'stock_available' => $catalog->stock_available,
            ];
            $item->quality_assessment_status = 'sufficient';
        }

        $item->quality_assessment_payload = $payload;
        $item->save();

        return true;
    }

    /** Карточка, которую менеджер сам поставил этой позиции последней и не снимал: «Подобрать заново» о ней не переспрашивает. */
    public static function confirmedCard(RequestItem $item): ?int
    {
        $card = null;
        foreach ((array) (($item->quality_assessment_payload ?? [])['manual_edits'] ?? []) as $edit) {
            if (is_array($edit) && ! empty($edit['by_user_id'])) {
                $card = match ($edit['action'] ?? '') {
                    'link' => (int) ($edit['new']['catalog_item_id'] ?? 0) ?: null,
                    'unbind' => null,
                    default => $card,
                };
            }
        }

        return $card;
    }

    /**
     * Карточки, которые менеджер снял с позиции («Отвязать», RequestItemEditor::unbindCatalog) и с тех пор сам не
     * ставил обратно. Автоподбор их не предлагает: менеджер уже сказал, что это не та деталь.
     *
     * @return list<int>
     */
    public static function rejectedCards(RequestItem $item): array
    {
        $payload = is_array($item->quality_assessment_payload) ? $item->quality_assessment_payload : [];
        $rejected = [];
        foreach ((array) ($payload['manual_edits'] ?? []) as $edit) {
            if (! is_array($edit) || empty($edit['by_user_id'])) {
                continue;
            }
            $action = (string) ($edit['action'] ?? '');
            if ($action === 'unbind' && ! empty($edit['old']['catalog_item_id'])) {
                $rejected[(int) $edit['old']['catalog_item_id']] = true;
            }
            // Менеджер потом сам поставил ту же карточку — запрет снят.
            if ($action === 'link' && ! empty($edit['new']['catalog_item_id'])) {
                unset($rejected[(int) $edit['new']['catalog_item_id']]);
            }
        }

        return array_keys($rejected);
    }
}
