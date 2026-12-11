<?php

namespace App\Services\Iqot;

use App\Models\AppSetting;
use App\Models\IqotMonitoringFeedback;
use App\Models\IqotMonitoringItem;
use App\Models\User;
use App\Services\Settings\SettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Обратная связь по результатам мониторинга IQOT (API «feedback», 08.12.2026):
 *  - «не тот товар» по источнику цены — кнопкой на странице IQOT; источник сразу уходит из нашей сводки,
 *    IQOT его перепроверяет; «Отменить» — отметка «верно» по тому же источнику;
 *  - «сомнительно» по позиции — автоматом: наша цена в N раз дороже самой высокой цены рынка или в N раз дешевле
 *    самой низкой (почти всегда сопоставлен не тот товар); IQOT строго перепроверяет все её источники;
 *  - итоги перепроверки — раз в час вместе с ценами (GET …/feedback?since).
 * Журнал — iqot_monitoring_feedback. Сбой IQOT не валит синхронизацию: ошибка пишется в журнал и лог.
 */
class IqotFeedbackService
{
    public function __construct(
        private readonly IqotApiService $api,
        private readonly IqotMonitoringService $monitoring,
        private readonly SettingsService $settings,
    ) {}

    /** «Не тот товар» по источнику: отправить в IQOT и сразу скрыть источник из нашей сводки. */
    public function markWrongProduct(IqotMonitoringItem $mon, string $sourceId, ?string $comment, User $by): IqotMonitoringFeedback
    {
        $fb = $this->send($mon, $sourceId, IqotMonitoringFeedback::VERDICT_WRONG_PRODUCT, $comment, $by);
        if ($fb->error === null) {
            $this->setLocalFlags($mon, $sourceId, rejected: true);
        }

        return $fb;
    }

    /**
     * «Цена неактуальна» по источнику: товар тот, а цена уже другая (11.12.2026). В IQOT — wrong_price, у нас — как
     * «не тот товар»: источник сразу уходит из сводки, IQOT перепроверяет страницу.
     */
    public function markWrongPrice(IqotMonitoringItem $mon, string $sourceId, ?string $comment, User $by): IqotMonitoringFeedback
    {
        $fb = $this->send($mon, $sourceId, IqotMonitoringFeedback::VERDICT_WRONG_PRICE, $comment, $by);
        if ($fb->error === null) {
            $this->setLocalFlags($mon, $sourceId, rejected: true);
        }

        return $fb;
    }

    /** Отменить свою отметку: «верно» по тому же источнику — он возвращается в сводку. */
    public function undo(IqotMonitoringItem $mon, string $sourceId, User $by): IqotMonitoringFeedback
    {
        $fb = $this->send($mon, $sourceId, IqotMonitoringFeedback::VERDICT_OK, null, $by);
        if ($fb->error === null) {
            $this->setLocalFlags($mon, $sourceId, rejected: false);
        }

        return $fb;
    }

    /**
     * Экстремальное расхождение с рынком: наша цена (без НДС) в $ratio раз дороже максимума рынка или в $ratio раз
     * дешевле минимума.
     */
    public static function isExtreme(?float $ourNet, ?float $min, ?float $max, float $ratio): bool
    {
        if ($ourNet === null || $ourNet <= 0 || $ratio <= 1) {
            return false;
        }

        return ($max !== null && $max > 0 && $ourNet >= $ratio * $max) || ($min !== null && $min > 0 && $ourNet * $ratio <= $min);
    }

    /**
     * Отправлять ли позицию на авто-перепроверку (без зацикливания, 09.12.2026):
     *  - ещё не отправляли — да;
     *  - прошлая отправка с ошибкой IQOT по позиции — не чаще раза в сутки;
     *  - прошлая ещё проверяется — нет;
     *  - IQOT уже $maxFruitless раз перепроверил и ничего не снял и не поменял — больше не отправляем: сопоставление,
     *    похоже, верное, а цена действительно в разы другая — это вопрос к человеку;
     *  - иначе — прошло $repeatDays и цены рынка с тех пор менялись.
     *
     * @param  list<IqotMonitoringFeedback>  $history  авто-отметки позиции по времени
     */
    public static function shouldSendDoubtful(array $history, ?Carbon $pricesChangedAt, Carbon $now, int $repeatDays, int $maxFruitless): bool
    {
        if ($history === []) {
            return true;
        }
        $last = end($history);
        $sent = $last->sent_at ?? $now;
        if ($last->error !== null) {
            return $sent->lt($now->copy()->subDay());
        }
        if (in_array($last->status, [null, 'checking'], true)) {
            return false;
        }
        $fruitless = count(array_filter($history, fn ($f) => $f->error === null && $f->status === 'done'
            && (int) ($f->result['removed'] ?? 0) === 0 && (int) ($f->result['price_changed'] ?? 0) === 0));
        if ($fruitless >= $maxFruitless) {
            return false;
        }

        return $sent->lt($now->copy()->subDays($repeatDays)) && $pricesChangedAt !== null && $pricesChangedAt->gt($sent);
    }

    /**
     * Авто-«сомнительно»: экстремальные позиции — на перепроверку пакетом. Повторы — по shouldSendDoubtful.
     *
     * @return int сколько позиций отправлено
     */
    public function autoDoubtful(): int
    {
        $programId = $this->monitoring->programId();
        if ($programId === null) {
            return 0;
        }
        $ratio = (float) config('services.iqot.monitoring.doubtful_ratio', 3);
        $repeat = (int) config('services.iqot.monitoring.doubtful_repeat_days', 14);
        $vat = 1 + (float) app_setting('tax.vat_percent', config('services.tax.vat_percent', 22)) / 100;
        $maxFruitless = (int) config('services.iqot.monitoring.doubtful_max_fruitless', 2);
        // История авто-отметок по позиции — с ошибочными (иначе ошибка IQOT по позиции повторялась бы каждый час).
        $history = IqotMonitoringFeedback::query()->where('verdict', IqotMonitoringFeedback::VERDICT_DOUBTFUL)
            ->orderBy('sent_at')->get(['client_ref', 'sent_at', 'status', 'result', 'error'])->groupBy('client_ref');

        $due = $this->doubtfulDue($ratio, $vat)
            ->filter(fn (array $x) => self::shouldSendDoubtful(($history[$x['mon']->client_ref] ?? collect())->all(), $x['mon']->prices_changed_at, now(), $repeat, $maxFruitless))
            ->values();
        if ($due->isEmpty()) {
            return 0;
        }

        $sent = 0;
        foreach ($due->chunk(1000) as $chunk) {
            $items = $chunk->map(fn (array $x) => ['client_ref' => $x['mon']->client_ref, 'verdict' => IqotMonitoringFeedback::VERDICT_DOUBTFUL, 'comment' => $x['comment']])->values()->all();
            $chunk = $chunk->map(fn (array $x) => $x['mon']);
            try {
                $res = $this->api->monitoringFeedback($programId, $items);
            } catch (Throwable $e) {
                Log::warning('IQOT feedback: auto doubtful failed', ['count' => count($items), 'error' => $e->getMessage()]);

                break;
            }
            foreach ($chunk->values() as $i => $m) {
                $r = collect((array) ($res['results'] ?? []))->firstWhere('index', $i) ?? [];
                $this->record($m, null, IqotMonitoringFeedback::VERDICT_DOUBTFUL, $items[$i]['comment'], null, $r, auto: true);
                $sent += empty($r['error']) ? 1 : 0;
            }
        }
        Log::info('IQOT feedback: auto doubtful sent', ['sent' => $sent, 'ratio' => $ratio]);

        return $sent;
    }

    /**
     * Позиции, по которым рынок, похоже, найден не тот (без учёта истории отправок):
     *  - наша цена каталога в $ratio раз расходится с рынком (isExtreme);
     *  - или мы ПРОДАЛИ её по цене от services.iqot.monitoring.sold_above_ratio (1,5) максимума рынка (10.12.2026, график
     *    «позиция в рынке и продажи»: в зоне «сильно выше» доля КП, дошедших до продажи, не падала с ростом цены — 13–19%
     *    и при ×1,1, и при ×3 к максимуму, — значит, там часто рынок по другому товару или комплектности).
     * Продажа — позиция в счёте заявки, счёт оплачен или заявка закрыта как выполненная; цена счёта — без НДС.
     *
     * @return \Illuminate\Support\Collection<int, array{mon: IqotMonitoringItem, comment: string, reason: string, sold_ratio: ?float}>
     */
    public function doubtfulDue(float $ratio, float $vat): \Illuminate\Support\Collection
    {
        $soldRatio = (float) config('services.iqot.monitoring.sold_above_ratio', 1.5);
        $mons = IqotMonitoringItem::query()->where('active', true)->where('match_status', 'matched')->where('sources_priced', '>', 0)
            ->with('catalogItem:id,price')->get();
        $sold = $soldRatio > 1 ? self::soldNetPrices($mons->pluck('catalog_item_id')->all(), $vat, (int) config('services.iqot.monitoring.sold_window_days', 365)) : [];
        $num = fn (float $v) => rtrim(rtrim(number_format($v, 1, ',', ''), '0'), ',');

        return $mons->map(function (IqotMonitoringItem $m) use ($ratio, $vat, $sold, $soldRatio, $num) {
            $price = (float) ($m->catalogItem?->price ?? 0);
            $min = $m->price_min !== null ? (float) $m->price_min : null;
            $max = $m->price_max !== null ? (float) $m->price_max : null;
            if (self::isExtreme($price > 0 ? $price / $vat : null, $min, $max, $ratio)) {
                return ['mon' => $m, 'reason' => 'extreme', 'sold_ratio' => null,
                    'comment' => 'Автоматически: наша цена в '.$num($ratio).' раза и больше расходится с рынком — вероятно, сопоставлен не тот товар.'];
            }
            $top = $sold[$m->catalog_item_id] ?? null;
            if ($top !== null && $max !== null && $max > 0 && $top >= $soldRatio * $max) {
                return ['mon' => $m, 'reason' => 'sold_above', 'sold_ratio' => round($top / $max, 2),
                    'comment' => 'Автоматически: мы продаём эту позицию по цене в '.$num($top / $max).' раза выше максимума рынка, и её покупают — вероятно, в мониторинге другой товар или другая комплектность.'];
            }

            return null;
        })->filter()->values();
    }

    /**
     * Наибольшая цена продажи без НДС по позиции каталога за $days дней: строка счёта заявки, счёт оплачен или заявка
     * закрыта как выполненная.
     *
     * @param  list<int>  $catalogIds
     * @return array<int, float>
     */
    public static function soldNetPrices(array $catalogIds, float $vat, int $days): array
    {
        if ($catalogIds === []) {
            return [];
        }
        $rows = \Illuminate\Support\Facades\DB::table('outbound_quote_items as l')->join('outbound_quotes as q', 'q.id', '=', 'l.outbound_quote_id')
            ->join('requests as r', 'r.id', '=', 'q.request_id')
            ->where('q.document_type', 'outbound_invoice')->whereIn('l.matched_catalog_item_id', $catalogIds)->where('l.unit_price', '>', 0)
            ->where('q.created_at', '>=', now()->subDays($days))
            ->where(fn ($w) => $w->where('r.status', 'closed_won')
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('invoices as i')->whereColumn('i.request_id', 'r.id')->whereNotNull('i.paid_at')))
            ->where(fn ($w) => $w->whereNull('q.currency')->orWhereRaw("upper(q.currency) = 'RUB'"))
            ->get(['l.matched_catalog_item_id as cid', 'l.unit_price', 'q.prices_include_vat']);
        $out = [];
        foreach ($rows as $x) {
            $net = $x->prices_include_vat === false ? (float) $x->unit_price : (float) $x->unit_price / $vat;
            $out[(int) $x->cid] = max($out[(int) $x->cid] ?? 0.0, $net);
        }

        return $out;
    }

    /**
     * Итоги перепроверки: отметки, изменившиеся с прошлого раза (since = server_time прошлого ответа).
     *
     * @return int сколько отметок обновлено
     */
    public function syncResults(): int
    {
        $programId = $this->monitoring->programId();
        if ($programId === null || ! IqotMonitoringFeedback::query()->exists()) {
            return 0;
        }
        $since = trim((string) app_setting('iqot.monitoring_feedback_since', '')) ?: null;
        $cursor = null;
        $serverTime = null;
        $n = 0;
        do {
            $page = $this->api->monitoringFeedbackList($programId, $since, $cursor, 500);
            $serverTime ??= $page['server_time'] ?? null;
            foreach ((array) ($page['feedback'] ?? []) as $f) {
                $n += IqotMonitoringFeedback::query()->where('feedback_id', (string) ($f['feedback_id'] ?? ''))->update([
                    'status' => $f['status'] ?? null,
                    'result' => isset($f['result']) ? json_encode($f['result'], JSON_UNESCAPED_UNICODE) : null,
                    'resolved_at' => isset($f['resolved_at']) ? Carbon::parse($f['resolved_at']) : null,
                    'updated_at' => now(),
                ]);
            }
            $cursor = $page['next_cursor'] ?? null;
        } while ($cursor !== null);
        if ($serverTime !== null) {
            $this->settings->set('iqot.monitoring_feedback_since', (string) $serverTime, AppSetting::TYPE_STRING);
        }

        return $n;
    }

    /** Последняя отметка по каждому источнику позиции: source_id → отметка (для карточки). */
    public static function latestBySource(string $clientRef): array
    {
        return IqotMonitoringFeedback::query()->where('client_ref', $clientRef)->whereNotNull('source_id')
            ->orderBy('id')->get()->keyBy('source_id')->all();
    }

    private function send(IqotMonitoringItem $mon, string $sourceId, string $verdict, ?string $comment, User $by): IqotMonitoringFeedback
    {
        $programId = $this->monitoring->programId();
        if ($programId === null) {
            throw new RuntimeException('Мониторинг IQOT не настроен.');
        }
        if (! preg_match('/^[LK]\d+$/', $sourceId)) {
            throw new RuntimeException('Неверный источник цены.');
        }
        $comment = trim((string) $comment) !== '' ? mb_substr(trim((string) $comment), 0, 1000) : null;
        $item = array_filter(['client_ref' => $mon->client_ref, 'source_id' => $sourceId, 'verdict' => $verdict, 'comment' => $comment], fn ($v) => $v !== null);
        try {
            $res = $this->api->monitoringFeedback($programId, [$item]);
            $r = (array) (($res['results'] ?? [])[0] ?? []);
        } catch (Throwable $e) {
            Log::warning('IQOT feedback: send failed', ['client_ref' => $mon->client_ref, 'source_id' => $sourceId, 'verdict' => $verdict, 'error' => $e->getMessage()]);
            $r = ['error' => 'сбой связи с IQOT'];
        }

        return $this->record($mon, $sourceId, $verdict, $comment, $by, $r, auto: false);
    }

    private function record(IqotMonitoringItem $mon, ?string $sourceId, string $verdict, ?string $comment, ?User $by, array $r, bool $auto): IqotMonitoringFeedback
    {
        return IqotMonitoringFeedback::create([
            'catalog_item_id' => $mon->catalog_item_id, 'client_ref' => $mon->client_ref, 'source_id' => $sourceId,
            'verdict' => $verdict, 'comment' => $comment, 'auto' => $auto, 'user_id' => $by?->id,
            'feedback_id' => empty($r['duplicate']) ? ($r['feedback_id'] ?? null) : null,
            'status' => $r['status'] ?? null, 'error' => isset($r['error']) ? mb_substr((string) $r['error'], 0, 255) : null,
            'sent_at' => now(),
        ]);
    }

    /** Сразу, не дожидаясь синхронизации: признак «отклонено нами» у источника и пересчёт сводки позиции. */
    private function setLocalFlags(IqotMonitoringItem $mon, string $sourceId, bool $rejected): void
    {
        $sources = (array) ($mon->sources ?? []);
        foreach ($sources as &$s) {
            if (($s['source_id'] ?? null) === $sourceId) {
                $s['rejected'] = $rejected;
                $s['rechecking'] = $rejected;
                $s['flags'] = array_merge((array) ($s['flags'] ?? []), ['client_rejected' => $rejected, 'rechecking' => $rejected]);
            }
        }
        unset($s);
        IqotMonitoringItem::query()->whereKey($mon->id)->update(IqotMonitoringService::summaryFields($sources));
    }
}
