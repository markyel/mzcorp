<?php

namespace App\Services\Direct;

use App\Models\AppSetting;
use App\Models\DirectAdText;
use App\Models\DirectPublishedAd;
use App\Models\User;
use App\Services\Settings\SettingsService;
use Illuminate\Support\Collection;

/**
 * Конвейер рекламы по складу: то, ради чего всё затевалось.
 *
 * Объявление живёт, пока позиция «в наличии и с актуальной ценой» — тот же
 * критерий, по которому заявка получает автоматическое КП. Пропала с остатка,
 * устарела цена, сняли вручную — объявление гаснет. Вернулась — зажигается.
 *
 * Показываем `direct.ads_limit` объявлений, но готовим `direct.bench_size`:
 * скамейка запасных — написанные, созданные и ПРОШЕДШИЕ МОДЕРАЦИЮ объявления,
 * которые ждут выключенными. Модерацию можно проходить заранее, и тогда замена
 * выпавшей позиции — это включение готового объявления, а не путь с нуля.
 *
 * Правило безопасности: ВЫКЛЮЧАТЬ можно всегда и без лимита — это экономит.
 * Всё, что создаёт, тратит или показывает, идёт под потолком за прогон: ошибка
 * автомата должна упираться в предел, а не в дневной бюджет.
 */
class DirectSyncService
{
    public const SETTING_ENABLED = 'direct.sync_enabled';

    public const SETTING_DRY_RUN = 'direct.sync_dry_run';

    public const SETTING_LAST_RUN = 'direct.sync_last_run';

    /** Сколько объявлений держим готовыми (показываем — direct.ads_limit). */
    public const SETTING_BENCH = 'direct.bench_size';

    public const DEFAULT_BENCH = 25;

    /**
     * Потолок «держим готовыми» — он же потолок показа и очереди кандидатов. Каждая позиция — своя группа
     * объявлений, а в кампании Директа их не больше 1000 (готовые в запасе тоже группы). Было 500 — упёрлись
     * 02.12.2026 при 2 460 годных позициях.
     */
    public const MAX_BENCH = 1000;

    /** Потолки «дорогих» действий за прогон. */
    public const MAX_RESUMES = 25;

    public const MAX_TEXTS = 10;

    public const MAX_PUBLISH = 10;

    public const MAX_MODERATE = 25;

    /** Сколько отклонённых переписываем за прогон. */
    public const MAX_FIXES = 5;

    /** Сколько объявлений за прогон приводим по фразам к плану. */
    public const MAX_KEYWORD_SYNC = 20;

    public function __construct(
        private readonly DirectPublisherService $publisher,
        private readonly DirectCandidateService $candidates,
        private readonly DirectAdPlanService $plan,
        private readonly DirectAdTextService $texts,
        private readonly DirectBidService $bids,
        private readonly DirectDemandService $demand,
        private readonly SettingsService $settings,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(self::SETTING_ENABLED, false);
    }

    /** По умолчанию — только предложения: автомат в рекламном кабинете заводят осторожно. */
    public function dryRun(): bool
    {
        return (bool) $this->settings->get(self::SETTING_DRY_RUN, true);
    }

    public function adsLimit(): int
    {
        return \App\Livewire\Direct\Index::clamp((int) $this->settings->get(
            \App\Livewire\Direct\Index::SETTING_ADS_LIMIT,
            \App\Livewire\Direct\Index::DEFAULT_ADS_LIMIT,
        ));
    }

    public function benchSize(): int
    {
        $bench = (int) $this->settings->get(self::SETTING_BENCH, self::DEFAULT_BENCH);

        return max($this->adsLimit(), min(self::MAX_BENCH, $bench));
    }

    /**
     * Прогон. $apply=null — брать режим из настроек.
     *
     * @return array{applied: bool, checked: int, states: int, suspend: array<int, string>, resume: array<int, string>, texts: array<int, string>, published: array<int, string>, moderated: array<int, string>, fixed: array<int, string>, retired: array<int, string>, bids: array<int, string>, bids_set: int, attention: array<int, string>, errors: array<int, string>}
     */
    public function run(?bool $apply = null, ?User $by = null): array
    {
        $apply ??= ! $this->dryRun();
        $report = [
            'applied' => $apply, 'checked' => 0, 'states' => 0,
            'suspend' => [], 'resume' => [], 'texts' => [], 'published' => [],
            'moderated' => [], 'fixed' => [], 'retired' => [], 'bids' => [], 'bids_set' => 0, 'deduped' => 0,
            'keywords' => [], 'demand' => 0, 'autotargeting' => 0,
            'attention' => [], 'errors' => [],
        ];

        $campaignId = $this->publisher->campaignId();
        if ($campaignId === null) {
            $report['errors'][] = 'Кампания ещё не создана — синхронизировать нечего.';

            return $report;
        }

        // Состояние из Директа главнее нашего снимка: объявление могли
        // остановить руками в кабинете, и переспорить человека мы не должны.
        $states = $this->pullStates($campaignId, $by);
        $report['states'] = count($states);

        $this->candidates->forget();
        $bench = $this->benchSize();
        $queue = $this->candidates->queue($bench)->take($bench);

        // Спрос на тематические фразы — до плана: померенная в этом прогоне
        // фраза попадает в объявления тем же прогоном, а не следующим.
        if ($apply) {
            $candidates = $queue->flatMap(fn ($item) => DirectAdPlanService::themeKeywords($item))->unique()->values()->all();
            $fresh = $this->demand->measure($this->demand->unknown($candidates));
            if ($fresh > 0) {
                $report['demand'] = $fresh;
            }
        }
        $queueSkus = $queue->pluck('sku')->map(fn ($s) => (string) $s)->all();

        $published = DirectPublishedAd::query()->whereNotNull('ad_id')->where('state', '!=', 'ARCHIVED')->get();
        $report['checked'] = $published->count();

        // Позицию сняли с рекламы вручную — объявление убираем из кабинета, а
        // не просто гасим: «не рекламировать» должно доводиться до конца.
        $excludedIds = DirectCandidateService::excludedItemIds();
        $retire = $published->filter(fn ($ad) => in_array((int) $ad->catalog_item_id, $excludedIds, true));
        $report['retired'] = $retire->pluck('sku')->values()->all();
        $published = $published->reject(fn ($ad) => $retire->contains('sku', $ad->sku));

        // 1. Показ: гасим лишнее, зажигаем готовое.
        [$suspend, $resume] = $this->decide($queueSkus, $published, $states, $this->adsLimit());
        foreach ($suspend as $row) {
            $report['suspend'][] = $row['sku'].' — '.$row['reason'];
        }
        foreach ($resume as $row) {
            $report['resume'][] = $row['sku'].' — из резерва в показ';
        }

        // 2. Скамейка: у кого нет текстов, объявлений, модерации.
        $plan = $this->plan->plan($this->adsLimit(), $bench);
        $byKey = $published->keyBy('sku');

        $needTexts = $plan->filter(fn ($row) => $row['source'] === DirectAdText::SOURCE_RULE)
            ->take(self::MAX_TEXTS);
        $needPublish = $plan->filter(fn ($row) => $row['keywords'] !== [] && ! ($byKey[$row['sku']] ?? null)?->isComplete())
            ->take(self::MAX_PUBLISH);

        $report['texts'] = $needTexts->pluck('sku')->all();
        $report['published'] = $needPublish->pluck('sku')->all();
        // Что уйдёт на модерацию, считаем ПОСЛЕ создания: иначе свежий черновик
        // ждал бы следующего часа, хотя создан этим же прогоном.
        $report['moderated'] = $this->draftsToModerate($queueSkus)->pluck('sku')->values()->all();
        // Отклонённое переотправляем, только если текст ИЗМЕНИЛСЯ: причина
        // отказа обычно чинится в правилах, а тот же текст даст тот же вердикт.
        $planBySku = $plan->keyBy('sku');
        $rejected = $published->filter(fn ($ad) => $ad->isRejected());
        $fixable = $rejected->filter(fn ($ad) => isset($planBySku[$ad->sku]) && $ad->differsFrom($planBySku[$ad->sku]))
            ->take(self::MAX_FIXES);

        $report['fixed'] = $fixable->pluck('sku')->values()->all();
        $report['attention'] = $rejected->reject(fn ($ad) => $fixable->contains('sku', $ad->sku))
            ->map(fn ($ad) => $ad->sku.' — '.($ad->status_note ?: 'отклонено модерацией'))
            ->values()->all();
        // Объявление без фраз показов не даст никогда: у позиции нет кодов,
        // пригодных для Директа. Само не починится — нужен человек.
        foreach ($published->filter(fn ($ad) => ($ad->keyword_ids ?? []) === []) as $ad) {
            $report['attention'][] = $ad->sku.' — объявление без фраз: у позиции нет пригодных кодов';
        }

        if (! $apply) {
            return $report;
        }

        if ($suspend !== []) {
            $this->act('suspend', array_column($suspend, 'ad_id'), $report, $by);
        }
        if ($resume !== []) {
            $this->act('resume', array_column(array_slice($resume, 0, self::MAX_RESUMES), 'ad_id'), $report, $by);
        }

        foreach ($needTexts as $row) {
            $item = $queue->firstWhere('sku', $row['sku']);
            if ($item !== null) {
                $this->texts->generate($item, $by, DirectAdPlanService::currentTone());
            }
        }
        if ($needPublish->isNotEmpty()) {
            $res = $this->publisher->publish($needPublish->map(function ($row) {
                // Публикуем и резерв — он для того и нужен, чтобы лежать готовым.
                $row['in_rotation'] = true;

                return $row;
            }), $by, self::MAX_PUBLISH);
            $report['errors'] = array_merge($report['errors'], array_filter(
                $res['messages'],
                fn ($m) => str_contains($m, ':') && ! str_contains($m, 'группа #'),
            ));
        }
        foreach ($retire as $ad) {
            $res = $this->publisher->retire($ad, $by);
            if (! $res['ok']) {
                $report['errors'][] = $res['message'];
            }
        }

        foreach ($fixable as $ad) {
            $res = $this->publisher->updateAd($ad, $planBySku[$ad->sku], $by);
            if (! $res['ok']) {
                $report['errors'][] = $res['message'];
            }
        }

        // Фразы живых объявлений — к плану: генератор меняется (убрали
        // «артикул купить», добавили тематические), и без этого шага правка
        // достаётся только новым объявлениям.
        // Берём те, у кого набор фраз разошёлся с планом: сделанное объявление
        // из отбора выпадает само, и за несколько прогонов очередь доходит до
        // всех — в отличие от «первых двадцати», которые брались бы всегда.
        $needKeywords = $published->filter(function ($ad) use ($planBySku) {
            $row = $planBySku[$ad->sku] ?? null;

            return $row !== null && ($row['keywords'] ?? []) !== [] && $ad->keywordsDifferFrom($row['keywords']);
        })->take(self::MAX_KEYWORD_SYNC);

        foreach ($needKeywords as $ad) {
            $res = $this->publisher->syncKeywords($ad, $planBySku[$ad->sku]['keywords'], $by);
            if ($res['message'] !== '') {
                $report['keywords'][] = $res['message'];
            }
        }
        $report['keywords'] = array_slice($report['keywords'], 0, 5);

        // Дубли фраз — до ставок: гасим лишние копии, чтобы не платить за то,
        // что всё равно не покажется, и чтобы аукцион считался по живым фразам.
        $dedupe = $this->publisher->dedupeKeywords($campaignId, $by);
        if ($dedupe['suspended'] > 0) {
            $report['deduped'] = $dedupe['suspended'];
            $report['attention'][] = 'Одинаковые фразы у разных позиций: выключено копий '
                .$dedupe['suspended'].' — по совпавшей фразе Директ показывает только одно наше объявление';
        }

        // Автотаргетинг держим на заданной ставке каждым прогоном, а не только
        // при публикации: иначе настройка вступала бы в силу лишь тогда, когда
        // в кабинете появляется новое объявление.
        $tamed = $this->publisher->tameAutotargeting($campaignId, $by);
        if ($tamed > 0) {
            $report['autotargeting'] = $tamed;
        }

        // Ставки по аукциону — последним шагом, когда новые фразы уже созданы.
        // Без этого свежая партия стоит со стартовыми 3 ₽ и в торгах не
        // участвует: вход в аукцион у наших фраз 7–36 ₽. Потолок ставки
        // (direct.bid_cap) остаётся единственным ограничителем цены клика.
        $bidPlan = $this->bids->plan($by);
        if ($bidPlan['error'] === null) {
            $changes = array_values(array_filter($bidPlan['rows'], fn ($r) => $r['changes']));
            $report['bids'] = array_map(
                fn ($r) => $r['keyword_id'].': '.$r['current'].' → '.$r['wanted'].' ₽',
                array_slice($changes, 0, 5),
            );
            if ($changes !== []) {
                $res = $this->bids->apply($bidPlan['rows'], $by);
                $report['bids_set'] = $res['set'];
            }
            $overCap = count(array_filter($bidPlan['rows'], fn ($r) => $r['entry'] > $bidPlan['cap']));
            if ($overCap > 0) {
                $report['attention'][] = "Фраз дороже потолка {$bidPlan['cap']} ₽: {$overCap} — показов по ним не будет";
            }
        } elseif ($bidPlan['error'] !== null) {
            $report['errors'][] = 'ставки: '.$bidPlan['error'];
        }

        // Перечитываем черновики: в списке уже и те, что созданы шагом выше.
        $drafts = $this->draftsToModerate($queueSkus);
        if ($drafts->isNotEmpty()) {
            $report['moderated'] = $drafts->pluck('sku')->values()->all();
            $res = $this->publisher->moderate($drafts->pluck('ad_id')->all(), $by);
            if (! $res['ok']) {
                $report['errors'][] = $res['message'];
            }
        }

        $this->settings->set(
            self::SETTING_LAST_RUN,
            now()->toDateTimeString(),
            AppSetting::TYPE_STRING,
            $by?->id,
            'Последний прогон синхронизации Директа',
        );

        return $report;
    }

    /**
     * Черновики, которым пора на модерацию: только свои, только из очереди и
     * никогда отклонённые — у отказа не делась причина, второй заход даст тот
     * же вердикт.
     *
     * @param  array<int, string>  $queueSkus
     * @return \Illuminate\Database\Eloquent\Collection<int, DirectPublishedAd>
     */
    public function draftsToModerate(array $queueSkus)
    {
        return DirectPublishedAd::query()
            ->whereNotNull('ad_id')
            ->where('status', 'DRAFT')
            ->whereIn('sku', $queueSkus)
            ->limit(self::MAX_MODERATE)
            ->get();
    }

    /**
     * Кому показываться, а кому погаснуть.
     *
     * Показываем первые $adsLimit позиций очереди, у которых объявление уже
     * принято модерацией. Всё остальное, что горит, — гасим: либо позиция
     * выпала из наличия, либо её вытеснили более денежные.
     *
     * @param  array<int, string>  $queueSkus  очередь по порядку
     * @param  Collection<int, DirectPublishedAd>  $published
     * @param  array<int, array<string, mixed>>  $states
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    public function decide(array $queueSkus, Collection $published, array $states, int $adsLimit): array
    {
        $byKey = $published->keyBy('sku');
        $state = fn (DirectPublishedAd $ad) => $states[(int) $ad->ad_id]['State'] ?? $ad->state;
        $status = fn (DirectPublishedAd $ad) => $states[(int) $ad->ad_id]['Status'] ?? $ad->status;

        // Кто достоин показа: по порядку очереди, только принятые модерацией.
        $target = [];
        foreach ($queueSkus as $sku) {
            if (count($target) >= $adsLimit) {
                break;
            }
            $ad = $byKey[$sku] ?? null;
            if ($ad !== null && $ad->ad_id !== null && $status($ad) === 'ACCEPTED') {
                $target[$sku] = $ad;
            }
        }

        $suspend = [];
        $resume = [];

        foreach ($published as $ad) {
            $isTarget = isset($target[$ad->sku]);
            $now = $state($ad);

            // OFF у объявления значит «не показывается, потому что остановлена
            // кампания», а не «выключено нами» — наше выключение это SUSPENDED.
            // Поэтому гасим и OFF: иначе запуск кампании разом поднимет все
            // созданные объявления мимо лимита показа.
            // Черновик остановить нельзя («Объявление является черновиком и не
            // может быть остановлено») — да и незачем: показов он не даёт.
            // Пройдёт модерацию — погасим следующим прогоном.
            if (! $isTarget && in_array($now, ['ON', 'OFF'], true) && $status($ad) !== 'DRAFT') {
                $suspend[] = [
                    'sku' => $ad->sku,
                    'ad_id' => (int) $ad->ad_id,
                    'reason' => in_array($ad->sku, $queueSkus, true)
                        ? 'вытеснена более денежными позициями'
                        : 'нет остатка или цена неактуальна',
                ];
            }
            if ($isTarget && $now === 'SUSPENDED') {
                $resume[] = ['sku' => $ad->sku, 'ad_id' => (int) $ad->ad_id];
            }
        }

        return [$suspend, $resume];
    }

    /**
     * Состояние наших объявлений глазами Директа.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pullStates(int $campaignId, ?User $by = null): array
    {
        $res = $this->publisher->call('ads', 'get', [
            'SelectionCriteria' => ['CampaignIds' => [$campaignId]],
            'FieldNames' => ['Id', 'AdGroupId', 'State', 'Status', 'StatusClarification'],
        ], null, $by);

        $out = [];
        foreach ($res['result']['Ads'] ?? [] as $ad) {
            $id = (int) ($ad['Id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[$id] = $ad;

            DirectPublishedAd::query()->where('ad_id', $id)->update([
                'state' => $ad['State'] ?? null,
                'status' => $ad['Status'] ?? null,
                // Причина отказа: без неё «Отклонено» не говорит, что править.
                'status_note' => mb_substr((string) ($ad['StatusClarification'] ?? ''), 0, 1000) ?: null,
                'synced_at' => now(),
            ]);
        }

        return $out;
    }

    /**
     * @param  array<int, int>  $adIds
     * @param  array<string, mixed>  $report
     */
    private function act(string $method, array $adIds, array &$report, ?User $by): void
    {
        if ($adIds === []) {
            return;
        }

        $res = $this->publisher->call('ads', $method, [
            'SelectionCriteria' => ['Ids' => array_values($adIds)],
        ], null, $by);

        if (! $res['ok']) {
            $report['errors'][] = $method.': '.DirectPublisherService::errorText($res);

            return;
        }

        $errors = DirectPublisherService::resultErrors($res['result']);
        // «Объявление не остановлено» на resume значит «оно и так идёт» —
        // это не ошибка, а гонка нашего снимка с состоянием Директа.
        if ($errors !== '' && ! preg_match('/не (остановлен|запущен)/iu', $errors)) {
            $report['errors'][] = $method.': '.$errors;
        }
    }
}
