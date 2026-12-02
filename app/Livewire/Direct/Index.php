<?php

namespace App\Livewire\Direct;

use App\Models\AppSetting;
use App\Models\CatalogItem;
use App\Models\DirectAdText;
use App\Models\DirectOperation;
use App\Models\DirectPublishedAd;
use App\Models\DirectQueryReview;
use App\Services\Direct\DirectAdPlanService;
use App\Services\Direct\DirectAdTextService;
use App\Services\Direct\DirectAdTone;
use App\Services\Direct\DirectApiClient;
use App\Services\Direct\DirectBidService;
use App\Services\Direct\DirectCandidateService;
use App\Services\Direct\DirectNegativeService;
use App\Services\Direct\DirectPublisherService;
use App\Services\Direct\DirectStatsService;
use App\Services\Direct\DirectSyncService;
use App\Services\Settings\SettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Раздел «Директ» — управление рекламой по складу через API. Только админ.
 *
 * Первый шаг: сколько объявлений держим в Директе, очередь позиций под эту
 * настройку и проверка связи с API. Создание и остановка объявлений придут
 * следующими шагами — здесь пока ничего наружу не пишется.
 */
class Index extends Component
{
    /** Ключ настройки «сколько объявлений держим» в app_settings. */
    public const SETTING_ADS_LIMIT = 'direct.ads_limit';

    public const DEFAULT_ADS_LIMIT = 10;

    public const MIN_ADS_LIMIT = 1;

    /** Показываем не больше, чем держим готовыми. */
    public const MAX_ADS_LIMIT = DirectSyncService::MAX_BENCH;

    /** Ключ настройки «тон рекламных текстов». */
    public const SETTING_AD_TONE = 'direct.ad_tone';

    /**
     * Насколько глубже лимита готовим тексты. Объявление правится без
     * повторной модерации только до публикации, поэтому очередь «на подходе»
     * должна быть написана и вычитана заранее.
     */
    public const PREPARE_AHEAD = 10;

    /** За сколько дней показываем статистику в разделе. */
    public const STATS_DAYS = 7;

    /** Период карточки Метрики: 7 или 30 дней. */
    public int $metrikaDays = 30;

    /** Разрез по фразам: 'leads' — фразы и запросы с обращениями, 'all' — все фразы по визитам. */
    public string $phraseMode = 'leads';

    /** Чьи фразы: 'ours' — наш аккаунт Директа, 'agency' — кампании агентства (тот же счётчик Метрики). */
    public string $phraseScope = 'ours';

    /** Сколько позиций пишем за одно нажатие — чтобы запрос не висел минутами. */
    public const BULK_LIMIT = 25;

    /** Сколько объявлений создаём за нажатие: три вызова API на позицию. */
    public const PUBLISH_BATCH = 10;

    /** Сколько отправляем на модерацию за нажатие. */
    public const MODERATE_BATCH = 25;

    public int $adsLimit = self::DEFAULT_ADS_LIMIT;

    /** Сколько держим готовыми: написаны, созданы, прошли модерацию, ждут. */
    public int $benchSize = DirectSyncService::DEFAULT_BENCH;

    public string $adTone = DirectAdTone::DEFAULT;

    public ?string $notice = null;

    public ?string $error = null;

    /** Результат последней проверки связи: баллы и кампании аккаунта. */
    public ?array $check = null;

    /** Построчный итог последней публикации. */
    public array $publishLog = [];

    /** Потолок ставки за клик и итог последнего опроса аукциона. */
    public float $bidCap = DirectBidService::DEFAULT_CAP;

    public array $bidPlan = [];

    /** Итог последнего прогона синхронизации. */
    public array $syncReport = [];

    public function mount(SettingsService $settings): void
    {
        $this->ensureAdmin();
        $this->adsLimit = self::clamp((int) $settings->get(self::SETTING_ADS_LIMIT, self::DEFAULT_ADS_LIMIT));
        $this->benchSize = app(DirectSyncService::class)->benchSize();
        $this->adTone = DirectAdTone::normalize($settings->get(self::SETTING_AD_TONE, DirectAdTone::DEFAULT));
        $this->bidCap = app(DirectBidService::class)->cap();
    }

    public static function clamp(int $value): int
    {
        return max(self::MIN_ADS_LIMIT, min(self::MAX_ADS_LIMIT, $value));
    }

    public function saveLimit(SettingsService $settings): void
    {
        $this->ensureAdmin();
        $before = (int) $settings->get(self::SETTING_ADS_LIMIT, self::DEFAULT_ADS_LIMIT);
        $this->adsLimit = self::clamp($this->adsLimit);

        $settings->set(
            self::SETTING_ADS_LIMIT,
            (string) $this->adsLimit,
            AppSetting::TYPE_INT,
            Auth::id(),
            'Сколько объявлений держим в Яндекс.Директе одновременно',
        );

        // Скамейка не может быть меньше показа: резерв на то и резерв.
        $this->benchSize = max($this->adsLimit, min(DirectSyncService::MAX_BENCH, $this->benchSize));
        $settings->set(
            DirectSyncService::SETTING_BENCH,
            (string) $this->benchSize,
            AppSetting::TYPE_INT,
            Auth::id(),
            'Сколько объявлений держим готовыми (написаны, созданы, прошли модерацию)',
        );

        unset($this->queue, $this->plan, $this->syncState);
        $this->notice = ($before === $this->adsLimit
            ? "В показе {$this->adsLimit} позиций"
            : "Было {$before}, стало {$this->adsLimit} позиций в показе")
            .", готовыми держим {$this->benchSize}.";
    }

    /** Очередь: берём с запасом, чтобы показать и тех, кто ждёт за порогом. */
    #[Computed]
    public function queue()
    {
        return app(DirectCandidateService::class)->queue($this->planDepth());
    }

    /**
     * Глубина списка — ровно тот резерв, который готовит конвейер: раздел
     * обещает «держим готовыми N», значит эти N и должны быть на экране.
     * PREPARE_AHEAD остаётся запасом на случай, если резерв меньше показа.
     */
    public function planDepth(): int
    {
        return max(20, $this->benchSize, $this->adsLimit + self::PREPARE_AHEAD);
    }

    #[Computed]
    public function readyCount(): int
    {
        return app(DirectCandidateService::class)->readyCount();
    }

    /** Связь с API: живой запрос campaigns.get — он же показывает остаток баллов. */
    public function checkConnection(DirectApiClient $api): void
    {
        $this->ensureAdmin();
        $this->error = null;
        $this->notice = null;

        $res = $api->call('campaigns', 'get', [
            'SelectionCriteria' => (object) [],
            'FieldNames' => ['Id', 'Name', 'Type', 'State', 'Status'],
        ]);

        if (! $res['ok']) {
            $this->check = null;
            $this->error = sprintf(
                'Директ ответил: %s%s',
                $res['error']['message'] ?? 'ошибка',
                ($res['error']['code'] ?? 0) ? ' (код '.$res['error']['code'].')' : '',
            );

            return;
        }

        $this->check = [
            'units' => $res['units'],
            'campaigns' => array_map(fn ($c) => [
                'id' => $c['Id'] ?? null,
                'name' => $c['Name'] ?? '',
                'state' => $c['State'] ?? '',
                'status' => $c['Status'] ?? '',
            ], $res['result']['Campaigns'] ?? []),
            'at' => now()->format('H:i'),
        ];
        $this->notice = 'Связь есть.';
    }

    public function refreshQueue(): void
    {
        app(DirectCandidateService::class)->forget();
        unset($this->queue, $this->readyCount, $this->excluded, $this->plan);
        $this->notice = 'Очередь пересобрана.';
    }

    /** Позиции, снятые с рекламы вручную. */
    #[Computed]
    public function excluded()
    {
        return app(DirectCandidateService::class)->excluded();
    }

    /**
     * План публикации: что уйдёт в Директ при текущем лимите и что готовим
     * следом. Тексты пишем на всю глубину, а не только на ротацию.
     */
    #[Computed]
    public function plan()
    {
        return app(DirectAdPlanService::class)->plan($this->adsLimit, $this->planDepth());
    }

    /**
     * Убрать позицию из рекламы: по складу и цене она проходит, но сама по себе
     * спросом не пользуется (комплектующее к другому товару, расходник).
     * Исключение действует и на очередь, и на YML-фид.
     */
    public function excludeItem(string $sku, ?string $reason = null): void
    {
        $this->ensureAdmin();
        $excluded = app(DirectCandidateService::class)->exclude($sku, $reason, Auth::user());
        unset($this->queue, $this->readyCount, $this->excluded, $this->plan);

        $this->notice = $excluded === null
            ? "Позиция {$sku} не найдена в каталоге."
            : "{$sku} убрана из рекламы — из очереди и из фида.";
    }

    /** Тон рекламных текстов — на уже написанные объявления не влияет. */
    public function saveTone(SettingsService $settings): void
    {
        $this->ensureAdmin();
        $this->adTone = DirectAdTone::normalize($this->adTone);

        $settings->set(
            self::SETTING_AD_TONE,
            $this->adTone,
            AppSetting::TYPE_STRING,
            Auth::id(),
            'Каким тоном модель пишет тексты объявлений Директа',
        );

        unset($this->plan);
        $this->notice = 'Тон рекламы: '.mb_strtolower(DirectAdTone::label($this->adTone))
            .'. Уже написанные объявления остались прежними — перепишите их кнопкой, если нужно.';
    }

    /**
     * Написать объявление моделью. Правила остаются страховкой: если модель
     * выдумала бренд или модель оборудования, поле отбрасывается и остаётся
     * прежний вариант.
     */
    public function generateAd(string $sku, DirectAdTextService $texts): void
    {
        $this->ensureAdmin();
        $item = $this->queue->firstWhere('sku', $sku);
        if ($item === null) {
            $this->error = "Позиция {$sku} не найдена в очереди.";

            return;
        }

        $result = $texts->generate($item, Auth::user(), $this->adTone);
        unset($this->plan);

        if ($result === null) {
            $this->error = "{$sku}: модель не дала пригодного текста — оставил вариант правила.";

            return;
        }
        $this->notice = "{$sku}: объявление написано — «{$result->title}».";
    }

    /**
     * Написать тексты всем позициям очереди, где их ещё нет — включая те, что
     * ждут за порогом ротации. В этом и смысл: объявление правится без
     * повторной модерации только до публикации.
     */
    public function generateMissing(DirectAdTextService $texts): void
    {
        $this->ensureAdmin();
        $done = 0;
        $skipped = 0;

        foreach ($this->plan as $row) {
            if ($row['source'] !== DirectAdText::SOURCE_RULE) {
                continue;
            }
            if ($done + $skipped >= self::BULK_LIMIT) {
                break;
            }
            $item = $this->queue->firstWhere('sku', $row['sku']);
            if ($item === null) {
                continue;
            }
            $texts->generate($item, Auth::user(), $this->adTone) === null ? $skipped++ : $done++;
        }

        unset($this->plan);
        $this->notice = $done + $skipped === 0
            ? 'Все позиции очереди уже написаны.'
            : "Написано объявлений: {$done}".($skipped ? ", отклонено проверкой: {$skipped}." : '.');
    }

    /** Правка поля руками — она сильнее и правила, и модели. */
    public function saveField(string $sku, string $field, string $value, DirectAdTextService $texts): void
    {
        $this->ensureAdmin();
        if (! in_array($field, DirectAdText::FIELDS, true)) {
            return;
        }

        $item = CatalogItem::query()->where('sku', $sku)->first(['id', 'sku', 'name']);
        if ($item === null || trim($value) === '') {
            $this->error = 'Пустое поле не сохраняю.';

            return;
        }

        $saved = $texts->save($item, [$field => $value], DirectAdText::SOURCE_MANUAL, Auth::user(), null, $this->adTone);
        unset($this->plan);
        $this->notice = "{$sku}: сохранено — «{$saved->{$field}}».";
    }

    /**
     * Подтянуть ставки по аукциону. Без этого фразы не участвуют в торгах:
     * выставленные при создании 3 ₽ ниже входа (медиана входа — 12 ₽).
     */
    public function refreshBids(DirectBidService $bids, bool $apply = false): void
    {
        $this->ensureAdmin();
        $plan = $bids->plan(Auth::user());

        if ($plan['error'] !== null) {
            $this->error = $plan['error'];

            return;
        }

        $this->bidPlan = [
            'total' => count($plan['rows']),
            'changes' => count(array_filter($plan['rows'], fn ($r) => $r['changes'])),
            'cap' => $plan['cap'],
            'at_cap' => count(array_filter($plan['rows'], fn ($r) => $r['entry'] > $plan['cap'])),
        ];

        if (! $apply) {
            $this->notice = "Аукцион опрошен: фраз {$this->bidPlan['total']}, к изменению {$this->bidPlan['changes']}.";

            return;
        }

        $res = $bids->apply($plan['rows'], Auth::user());
        unset($this->operations);
        $this->notice = $res['message'];
    }

    /** Потолок ставки — единственная защита от дорогого аукциона. */
    public function saveBidCap(SettingsService $settings): void
    {
        $this->ensureAdmin();
        $this->bidCap = max(1.0, min(1000.0, (float) $this->bidCap));

        $settings->set(
            DirectBidService::SETTING_CAP,
            (string) $this->bidCap,
            AppSetting::TYPE_STRING,
            Auth::id(),
            'Потолок ставки за клик в Яндекс.Директе',
        );

        $this->notice = "Потолок ставки: {$this->bidCap} ₽ за клик.";
    }

    /** Создать кампанию-контейнер (остановленную) или подхватить готовую. */
    public function createCampaign(DirectPublisherService $publisher): void
    {
        $this->ensureAdmin();
        $res = $publisher->ensureCampaign(Auth::user());
        unset($this->campaign, $this->publishedAds, $this->operations);

        $res['ok'] ? $this->notice = $res['message'] : $this->error = $res['message'];
    }

    /**
     * Создать структуру по позициям в ротации: группа, объявление-черновик,
     * фразы. На модерацию ничего не уходит — это отдельный шаг.
     */
    public function publishAds(DirectPublisherService $publisher): void
    {
        $this->ensureAdmin();
        $res = $publisher->publish($this->plan, Auth::user(), self::PUBLISH_BATCH);
        unset($this->publishedAds, $this->operations);

        $this->notice = "Опубликовано: {$res['published']}"
            .($res['skipped'] ? ", пропущено: {$res['skipped']}" : '')
            .($res['failed'] ? ", с ошибкой: {$res['failed']}" : '').'.';
        $this->publishLog = array_slice($res['messages'], 0, 20);
    }

    /**
     * Отправить черновики на модерацию. Пачкой — все, что ждут; с артикулом —
     * только одно, чтобы первые отправить поштучно и посмотреть на вердикт.
     */
    public function moderateAds(DirectPublisherService $publisher, ?string $sku = null): void
    {
        $this->ensureAdmin();

        $ads = DirectPublishedAd::query()
            ->whereNotNull('ad_id')
            ->where('status', 'DRAFT')
            ->when($sku !== null, fn ($q) => $q->where('sku', $sku))
            ->limit(self::MODERATE_BATCH)
            ->pluck('ad_id')
            ->all();

        $res = $publisher->moderate($ads, Auth::user());
        unset($this->publishedAds, $this->operations);

        $res['ok'] ? $this->notice = $res['message'] : $this->error = $res['message'];
    }

    /** Подтянуть статусы модерации из Директа. */
    public function refreshStates(DirectSyncService $sync): void
    {
        $this->ensureAdmin();
        $campaignId = app(DirectPublisherService::class)->campaignId();
        if ($campaignId === null) {
            $this->error = 'Кампания ещё не создана.';

            return;
        }

        $states = $sync->pullStates($campaignId, Auth::user());
        unset($this->publishedAds, $this->operations);
        $this->notice = 'Статусы обновлены: '.count($states).' объявлений.';
    }

    /**
     * Прогон синхронизации руками. По умолчанию — предложения: показать, что
     * изменилось бы, ничего не трогая в Директе.
     */
    public function runSync(DirectSyncService $sync, bool $apply = false): void
    {
        $this->ensureAdmin();
        $report = $sync->run($apply, Auth::user());
        unset($this->publishedAds, $this->operations, $this->syncState);

        $this->syncReport = $report;
        $this->notice = sprintf(
            '%s: показ −%d/+%d, тексты %d, создать %d, на модерацию %d.',
            $report['applied'] ? 'Применено' : 'Предложения',
            count($report['suspend']),
            count($report['resume']),
            count($report['texts']),
            count($report['published']),
            count($report['moderated']),
        );
        if ($report['errors'] !== []) {
            $this->error = implode(' · ', $report['errors']);
        }
    }

    /** Выключатель автосинхронизации и режим «только предложения». */
    public function toggleSync(string $key, SettingsService $settings): void
    {
        $this->ensureAdmin();
        $map = [
            'enabled' => [DirectSyncService::SETTING_ENABLED, 'Автосинхронизация рекламы с наличием', false],
            'dry' => [DirectSyncService::SETTING_DRY_RUN, 'Синхронизация только предлагает, ничего не меняет', true],
        ];
        if (! isset($map[$key])) {
            return;
        }
        [$setting, $label, $default] = $map[$key];

        $next = ! (bool) $settings->get($setting, $default);
        $settings->set($setting, $next ? '1' : '0', AppSetting::TYPE_BOOL, Auth::id(), $label);
        unset($this->syncState);

        $this->notice = $key === 'enabled'
            ? ($next ? 'Автосинхронизация включена — прогон раз в час.' : 'Автосинхронизация выключена.')
            : ($next ? 'Режим «только предложения»: прогон ничего не меняет.' : 'Прогон применяет изменения в Директе.');
    }

    /** Состояние автосинхронизации для карточки. */
    #[Computed]
    public function syncState(): array
    {
        $sync = app(DirectSyncService::class);

        return [
            'enabled' => $sync->enabled(),
            'dry' => $sync->dryRun(),
            'bench' => $sync->benchSize(),
            'ready' => DirectPublishedAd::query()->where('status', 'ACCEPTED')->count(),
            'onAir' => DirectPublishedAd::query()->where('state', 'ON')->count(),
            'last' => app(SettingsService::class)->get(DirectSyncService::SETTING_LAST_RUN),
        ];
    }

    /**
     * Что принесло показы: наши фразы или подбор Яндекса, и по каким реальным
     * запросам пришли люди. Данные кладёт `direct:stats` — сервис отчётов
     * отстаёт от живого счётчика на часы, поэтому читаем сохранённое.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function stats(): array
    {
        return app(DirectStatsService::class)->summary(self::STATS_DAYS);
    }

    /**
     * Что люди делают на сайте после клика — по Метрике, для наших и
     * агентских кампаний по одним и тем же целям. Расход знаем только по
     * нашему аккаунту Директа; у агентских кампаний его нет.
     *
     * @return array{days: int, campaigns: Collection<int, array<string, mixed>>, spend: array<int, float>, groups: array<string, array{label: string, ids: list<int>}>}
     */
    #[Computed]
    public function metrika(): array
    {
        $days = in_array($this->metrikaDays, [7, 30], true) ? $this->metrikaDays : 30;
        $since = now()->subDays($days - 1)->toDateString();
        $spend = \App\Models\DirectStat::query()
            ->where('kind', \App\Models\DirectStat::KIND_CAMPAIGN)
            ->where('date', '>=', $since)
            ->whereNotNull('campaign_id')
            ->groupBy('campaign_id')
            ->selectRaw('campaign_id, SUM(cost) AS cost')
            ->pluck('cost', 'campaign_id')
            ->map(fn ($v) => (float) $v)
            ->all();
        $ours = \App\Models\DirectStat::query()->where('kind', \App\Models\DirectStat::KIND_CAMPAIGN)
            ->whereNotNull('campaign_id')->distinct()->pluck('campaign_id')->map(fn ($v) => (int) $v)->all();

        return [
            'days' => $days,
            'campaigns' => app(\App\Services\Metrika\MetrikaStatsService::class)->campaigns($days, $ours),
            'spend' => $spend,
            'groups' => (array) config('services.yandex_metrika.goal_groups', []),
        ];
    }

    public function setMetrikaDays(int $days): void
    {
        $this->metrikaDays = in_array($days, [7, 30], true) ? $days : 30;
        unset($this->metrika, $this->metrikaPhrases);
    }

    /**
     * Фразы наших кампаний по Метрике: какая фраза и какой запрос привели
     * обращение, и где визиты есть, а обращений нет.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function metrikaPhrases(): Collection
    {
        $ids = $this->metrika['campaigns']->where('ours', $this->phraseScope !== 'agency')->pluck('id')->map(fn ($v) => (int) $v)->all();

        return app(\App\Services\Metrika\MetrikaStatsService::class)
            ->phrases($this->metrika['days'], $ids, $this->phraseMode !== 'all');
    }

    public function setPhraseScope(string $scope): void
    {
        $this->phraseScope = $scope === 'agency' ? 'agency' : 'ours';
        unset($this->metrikaPhrases);
    }

    public function setPhraseMode(string $mode): void
    {
        $this->phraseMode = $mode === 'all' ? 'all' : 'leads';
        unset($this->metrikaPhrases);
    }

    /**
     * Вердикты модели по запросам: чей запрос и что из него вычесть.
     *
     * @return Collection<string, DirectQueryReview>
     */
    #[Computed]
    public function reviews()
    {
        return DirectQueryReview::query()->get()->keyBy(fn ($r) => mb_strtolower($r->query));
    }

    /**
     * Чужие запросы, ждущие решения. Отдельно от общего списка: показов у них
     * единицы, в списке по убыванию показов они уезжают вниз — а это как раз
     * те строки, ради которых раздел и открывают.
     *
     * @return Collection<int, DirectQueryReview>
     */
    #[Computed]
    public function pendingForeign()
    {
        return DirectQueryReview::query()
            ->whereNull('decision')
            ->where('verdict', DirectQueryReview::FOREIGN)
            ->whereNotNull('phrase')
            ->orderByDesc('impressions')
            ->limit(25)
            ->get();
    }

    /** Отмеченные галочками запросы (идентификаторы вердиктов). */
    public array $pickedQueries = [];

    /**
     * Отметить все чужие запросы разом — обычный случай при разборе.
     *
     * Кампании Мастера кампаний API не отдаёт: отмечать их строки бессмысленно,
     * «вычесть» по ним вернёт только объяснение, почему не вышло.
     */
    public function pickAllQueries(): void
    {
        $manageable = app(DirectNegativeService::class)->manageable();

        $this->pickedQueries = $this->pendingForeign
            ->filter(fn ($r) => in_array((int) $r->campaign_id, $manageable, true))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    public function clearPickedQueries(): void
    {
        $this->pickedQueries = [];
    }

    /**
     * Вычесть отмеченные. Одна правка на кампанию: Директ перезаписывает
     * список минус-фраз целиком, и построчная отправка затирала бы сама себя.
     */
    public function excludePicked(): void
    {
        $this->ensureAdmin();
        $reviews = DirectQueryReview::query()->whereKey($this->pickedQueries)->get();
        if ($reviews->isEmpty()) {
            $this->notice = 'Не отмечено ни одного запроса.';

            return;
        }

        $res = app(DirectNegativeService::class)->excludeMany($reviews, Auth::user());
        $this->notice = "Вычтено запросов: {$res['applied']}. ".implode(' ', array_slice($res['messages'], 0, 3));
        $this->pickedQueries = [];
        unset($this->reviews, $this->pendingForeign);
    }

    /** Оставить отмеченные: модель ошиблась, запросы наши. */
    public function keepPicked(): void
    {
        $this->ensureAdmin();
        $negatives = app(DirectNegativeService::class);
        $reviews = DirectQueryReview::query()->whereKey($this->pickedQueries)->get();

        foreach ($reviews as $review) {
            $negatives->keep($review, Auth::user());
        }

        $this->notice = 'Оставлено как наши: '.$reviews->count().'.';
        $this->pickedQueries = [];
        unset($this->reviews, $this->pendingForeign);
    }

    /** Исключить запрос: минус-фраза уходит в ту кампанию, где он показался. */
    public function excludeQuery(int $reviewId): void
    {
        $this->ensureAdmin();
        $review = DirectQueryReview::query()->find($reviewId);
        if ($review === null) {
            return;
        }

        $res = app(DirectNegativeService::class)->exclude($review, Auth::user());
        $res['ok'] ? $this->notice = $res['message'] : $this->error = $res['message'];
        unset($this->reviews, $this->pendingForeign);
    }

    /** Оставить: запрос наш, минус-фраза не нужна. */
    public function keepQuery(int $reviewId): void
    {
        $this->ensureAdmin();
        $review = DirectQueryReview::query()->find($reviewId);
        if ($review === null) {
            return;
        }

        app(DirectNegativeService::class)->keep($review, Auth::user());
        $this->notice = 'Запрос «'.mb_substr($review->query, 0, 40).'» оставлен как наш.';
        unset($this->reviews, $this->pendingForeign);
    }

    /**
     * Автоматический режим минус-фраз: применять уверенные «чужие» вердикты
     * без человека. По умолчанию выключен — ошибочная минус-фраза выключает
     * живой трафик молча, и заметить это можно только по отсутствию показов.
     */
    public function toggleNegativesAuto(SettingsService $settings): void
    {
        $this->ensureAdmin();
        $on = ! app(DirectNegativeService::class)->autoEnabled();

        $settings->set(
            DirectNegativeService::SETTING_AUTO,
            $on,
            AppSetting::TYPE_BOOL,
            Auth::id(),
            'Применять минус-фразы Директа автоматически, без подтверждения',
        );

        $this->notice = $on
            ? 'Минус-фразы теперь применяются автоматически — по уверенно чужим запросам.'
            : 'Минус-фразы снова применяются только вручную.';
        unset($this->reviews, $this->pendingForeign);
    }

    /** Разобрать новые запросы моделью прямо сейчас. */
    public function judgeQueries(): void
    {
        $this->ensureAdmin();
        $res = app(DirectNegativeService::class)->judge();
        $this->notice = $res['error'] ?? "Разобрано запросов: {$res['judged']}, из них чужих: {$res['foreign']}.";
        unset($this->reviews, $this->pendingForeign);
    }

    /** Наша кампания глазами Директа: состояние, статус, число объявлений. */
    #[Computed]
    public function campaign(): ?array
    {
        $id = app(DirectPublisherService::class)->campaignId();
        if ($id === null) {
            return null;
        }

        return ['id' => $id, 'name' => DirectAdPlanService::campaignName()];
    }

    /** @return Collection<int, DirectPublishedAd> */
    #[Computed]
    public function publishedAds()
    {
        // Состояние нужно КАЖДОЙ строке списка, а не полусотне свежих: с
        // лимитом у позиций, созданных раньше, плашка врала «не опубликована»,
        // и «идут показы» насчитывалось вдвое меньше, чем показывается на деле.
        // Объявлений столько же, сколько мест в показе плюс резерв — десятки.
        return DirectPublishedAd::query()->orderByDesc('id')->get();
    }

    /** @return Collection<int, DirectOperation> */
    #[Computed]
    public function operations()
    {
        return DirectOperation::query()->with('user:id,name')->orderByDesc('id')->limit(15)->get();
    }

    /** Вернуть тексты, собранные правилами. */
    public function resetAd(string $sku, DirectAdTextService $texts): void
    {
        $this->ensureAdmin();
        $texts->forget($sku);
        unset($this->plan);
        $this->notice = "{$sku}: вернул тексты по правилам.";
    }

    public function restoreItem(string $sku): void
    {
        $this->ensureAdmin();
        app(DirectCandidateService::class)->restore($sku);
        unset($this->queue, $this->readyCount, $this->excluded, $this->plan);
        $this->notice = "{$sku} возвращена в очередь.";
    }

    public function dismiss(): void
    {
        $this->notice = null;
        $this->error = null;
    }

    public function render()
    {
        $cfg = config('services.yandex_direct');

        return view('livewire.direct.index', [
            'tones' => DirectAdTone::all(),
            'sandbox' => (bool) ($cfg['sandbox'] ?? true),
            'endpoint' => (string) ($cfg['endpoint'] ?? ''),
            'hasToken' => trim((string) ($cfg['token'] ?? '')) !== '',
            'feedToken' => trim((string) ($cfg['feed']['token'] ?? '')) !== '',
        ]);
    }

    private function ensureAdmin(): void
    {
        abort_unless(Auth::user()?->hasRole('admin'), 403);
    }
}
