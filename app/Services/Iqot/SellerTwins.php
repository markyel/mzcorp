<?php

namespace App\Services\Iqot;

use App\Models\IqotMonitoringItem;
use App\Models\MarketSellerDomain;
use App\Models\MarketSellerGroup;
use App\Models\MarketSellerTwinHint;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Сайты-близнецы в ценах рынка IQOT (заказчик, 10.12.2026): одна компания под несколькими доменами — thyssen.su, kone.su,
 * sematic.su, eurasialift.ru… с одним телефоном и одинаковыми ценами. Каждый сайт шёл отдельным конкурентом и сдвигал
 * медиану, наше место и «предложений N». Теперь внутри группы в расчёт идёт одна цена — самая низкая; остальные видны
 * с отметкой «близнец», но в лучшую, медиану и место не входят (как «сомнительные»).
 *
 * Группы ведут руками (страница «Сайты-близнецы»). Подсказки: пары сайтов, у которых по общим позициям мониторинга
 * совпадают цены (у настоящих конкурентов цены до рубля почти не совпадают) — объединяются только по подтверждению.
 */
class SellerTwins
{
    /** Подсказка — от стольких общих позиций мониторинга… */
    public const HINT_MIN_SHARED = 5;

    /** …и такой доли одинаковых цен. */
    public const HINT_MIN_EQUAL = 0.8;

    /** Цены «одинаковые» — расхождение меньше этого (₽). */
    private const EQUAL_RUB = 0.5;

    private const CACHE_VERSION = 'iqot:seller-twins:version';

    /** @var array{0: int, 1: array<string, array{id: int, name: string}>}|null на время запроса */
    private static ?array $memo = null;

    /** Когда последний раз сверяли версию; между сверками — не дольше MEMO_SECONDS (воркеры живут долго). */
    private static float $checkedAt = 0;

    private const MEMO_SECONDS = 10;

    /** @var array<string, ?string> домен как пришёл => нормализованный, на время процесса */
    private static array $norms = [];

    /** Домен в одном виде: без схемы, пути и www., в нижнем регистре, кириллица — в punycode. */
    public static function norm(?string $value): ?string
    {
        $v = mb_strtolower(trim((string) $value));
        if ($v === '') {
            return null;
        }
        $v = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~', '', $v);
        $v = (string) preg_replace('~[/?#:].*$~', '', $v);
        $v = (string) preg_replace('~^www\.~', '', trim($v, '. '));
        if (preg_match('/[^\x20-\x7e]/', $v) && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($v, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $v = $ascii !== false ? $ascii : $v;
        }

        return str_contains($v, '.') && ! str_contains($v, ' ') ? $v : null;
    }

    /** Версия набора групп: входит в ключи кэшей расчётов по рынку (лента, продажи, «Работа с ценами»). */
    public static function version(): int
    {
        return (int) Cache::get(self::CACHE_VERSION, 0);
    }

    public static function changed(): void
    {
        Cache::forever(self::CACHE_VERSION, self::version() + 1);
        self::$memo = null;
    }

    /** @return array<string, array{id: int, name: string}> домен => группа */
    public static function map(): array
    {
        // Версию в кэше (он в базе) — не на каждую строку цены: сводка рынка дёргала её тысячи раз, 7–11 с (10.12.2026).
        if (self::$memo !== null && microtime(true) - self::$checkedAt < self::MEMO_SECONDS) {
            return self::$memo[1];
        }
        self::$checkedAt = microtime(true);
        try {
            $v = self::version();
            if (self::$memo === null || self::$memo[0] !== $v) {
                $map = Cache::rememberForever('iqot:seller-twins:map:'.$v, fn () => MarketSellerDomain::query()->with('group:id,name')->get()
                    ->mapWithKeys(fn (MarketSellerDomain $d) => [$d->domain => ['id' => (int) $d->market_seller_group_id, 'name' => (string) $d->group?->name]])->all());
                self::$memo = [$v, $map];
            }
        } catch (\Throwable $e) {
            // Без групп цены рынка считаются как раньше — расчёт не падает (таблицы ещё нет, база недоступна).
            Log::warning('Seller twins map unavailable', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            self::$memo = [-1, []];
        }

        return self::$memo[1];
    }

    /** @return array{id: int, name: string}|null */
    public static function groupOf(?string $domain): ?array
    {
        $map = self::map();
        if ($map === [] || $domain === null) {
            return null;
        }
        if (! array_key_exists($domain, self::$norms)) {
            if (count(self::$norms) > 5000) {
                self::$norms = [];
            }
            self::$norms[$domain] = self::norm($domain);
        }
        $d = self::$norms[$domain];

        return $d === null ? null : ($map[$d] ?? null);
    }

    /**
     * Строки цен рынка (IqotMarket, по возрастанию цены): у каждой строки группы — twin_group, у всех, кроме самой
     * дешёвой фактической, — twin_of (сайт, чья цена идёт в расчёт). Сомнительные не в счёт: их цена не идёт и так.
     *
     * @param  list<array>  $rows  с ключами domain, supplier, doubtful
     * @return list<array>
     */
    public static function mark(array $rows): array
    {
        if (self::map() === []) {
            return $rows;
        }
        $kept = [];
        foreach ($rows as $i => $r) {
            $g = self::groupOf($r['domain'] ?? null);
            if ($g === null) {
                continue;
            }
            $rows[$i]['twin_group'] = $g['name'];
            if (! empty($r['doubtful'])) {
                continue;
            }
            if (isset($kept[$g['id']])) {
                $rows[$i]['twin_of'] = $kept[$g['id']];
            } else {
                $kept[$g['id']] = (string) ($r['supplier'] ?? $r['domain']);
            }
        }

        return $rows;
    }

    /**
     * Цены источников мониторинга без близнецов: по группе — одна, самая низкая (IqotMonitoringItem::comparison).
     *
     * @param  list<float>  $nets  цены
     * @param  list<?string>  $domains  домены тех же источников
     * @return list<float>
     */
    public static function withoutTwins(array $nets, array $domains): array
    {
        if (self::map() === []) {
            return $nets;
        }
        $best = [];
        $out = [];
        foreach ($nets as $i => $net) {
            $g = self::groupOf($domains[$i] ?? null);
            if ($g === null) {
                $out[] = $net;
            } else {
                $best[$g['id']] = min($best[$g['id']] ?? INF, $net);
            }
        }

        return [...$out, ...array_values($best)];
    }

    /**
     * Пары сайтов с совпадающими ценами по общим позициям мониторинга — в подсказки. Пары внутри одной группы и
     * отклонённые («разные компании») не трогаем.
     *
     * @return int сколько подсказок ждут решения
     */
    public function scanHints(): int
    {
        $by = [];
        IqotMonitoringItem::query()->where('active', true)->select(['id', 'sources'])->chunk(300, function ($items) use (&$by) {
            foreach ($items as $m) {
                foreach ((array) $m->sources as $s) {
                    $d = self::norm($s['domain'] ?? null);
                    if ($d !== null && is_numeric($s['value'] ?? null)) {
                        $by[$m->id][$d] = (float) $s['value'];
                    }
                }
            }
        });
        $pairs = self::pairs($by);
        $map = self::map();
        $decided = MarketSellerTwinHint::query()->where('status', '!=', MarketSellerTwinHint::PENDING)->get()
            ->mapWithKeys(fn ($h) => [$h->domain_a.'|'.$h->domain_b => true])->all();
        $keep = [];
        foreach ($pairs as $key => [$shared, $equal]) {
            [$a, $b] = explode('|', $key);
            if ($shared < self::HINT_MIN_SHARED || $equal / $shared < self::HINT_MIN_EQUAL || isset($decided[$key])
                || (isset($map[$a], $map[$b]) && $map[$a]['id'] === $map[$b]['id'])) {
                continue;
            }
            MarketSellerTwinHint::query()->updateOrCreate(['domain_a' => $a, 'domain_b' => $b],
                ['shared' => $shared, 'equal' => $equal, 'status' => MarketSellerTwinHint::PENDING]);
            $keep[] = $key;
        }
        // Пара больше не похожа (или уже в одной группе) — подсказка уходит.
        MarketSellerTwinHint::query()->where('status', MarketSellerTwinHint::PENDING)->get()
            ->reject(fn ($h) => in_array($h->domain_a.'|'.$h->domain_b, $keep, true))->each->delete();

        return count($keep);
    }

    /**
     * @param  array<int, array<string, float>>  $by  позиция => домен => цена
     * @return array<string, array{0: int, 1: int}> «a|b» (a < b) => [общих, одинаковых]
     */
    public static function pairs(array $by): array
    {
        $pairs = [];
        foreach ($by as $prices) {
            $ds = array_keys($prices);
            sort($ds);
            $n = count($ds);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $k = $ds[$i].'|'.$ds[$j];
                    $pairs[$k] ??= [0, 0];
                    $pairs[$k][0]++;
                    if (abs($prices[$ds[$i]] - $prices[$ds[$j]]) < self::EQUAL_RUB) {
                        $pairs[$k][1]++;
                    }
                }
            }
        }

        return $pairs;
    }

    /** @param  list<string>  $domains */
    public function createGroup(string $name, ?string $note, array $domains, ?User $by): MarketSellerGroup
    {
        $group = DB::transaction(function () use ($name, $note, $domains, $by) {
            $group = MarketSellerGroup::query()->create(['name' => mb_substr(trim($name), 0, 150), 'note' => trim((string) $note) ?: null, 'created_by_user_id' => $by?->id]);
            foreach ($domains as $d) {
                $this->attach($group, $d, $by);
            }

            return $group;
        });
        self::changed();

        return $group;
    }

    /** Домен в группу; был в другой — переносится. @return bool false — не похоже на домен */
    public function addDomain(MarketSellerGroup $group, string $domain, ?User $by): bool
    {
        $ok = $this->attach($group, $domain, $by);
        self::changed();

        return $ok;
    }

    public function removeDomain(MarketSellerDomain $domain): void
    {
        $group = $domain->group;
        $domain->delete();
        // Группа из одного сайта — уже не близнецы.
        if ($group && $group->domains()->count() < 2) {
            $group->domains()->delete();
            $group->delete();
        }
        self::changed();
    }

    public function deleteGroup(MarketSellerGroup $group): void
    {
        $group->delete();
        self::changed();
    }

    /** «Объединить»: оба сайта — в одну группу (в группу одного из них; обе в группах — группы сливаются). */
    public function merge(MarketSellerTwinHint $hint, ?User $by): MarketSellerGroup
    {
        $group = DB::transaction(function () use ($hint, $by) {
            $ga = MarketSellerDomain::query()->where('domain', $hint->domain_a)->first()?->group;
            $gb = MarketSellerDomain::query()->where('domain', $hint->domain_b)->first()?->group;
            $group = $ga ?? $gb ?? MarketSellerGroup::query()->create(['name' => IqotMarket::readableDomain($hint->domain_a), 'created_by_user_id' => $by?->id]);
            if ($ga && $gb && $ga->id !== $gb->id) {
                MarketSellerDomain::query()->where('market_seller_group_id', $gb->id)->update(['market_seller_group_id' => $ga->id]);
                $gb->delete();
            }
            $this->attach($group, $hint->domain_a, $by);
            $this->attach($group, $hint->domain_b, $by);
            $hint->update(['status' => MarketSellerTwinHint::MERGED, 'decided_by_user_id' => $by?->id, 'decided_at' => now()]);

            return $group;
        });
        self::changed();

        return $group;
    }

    public function reject(MarketSellerTwinHint $hint, ?User $by): void
    {
        $hint->update(['status' => MarketSellerTwinHint::REJECTED, 'decided_by_user_id' => $by?->id, 'decided_at' => now()]);
    }

    private function attach(MarketSellerGroup $group, string $domain, ?User $by): bool
    {
        $d = self::norm($domain);
        if ($d === null) {
            return false;
        }
        MarketSellerDomain::query()->updateOrCreate(['domain' => $d], ['market_seller_group_id' => $group->id, 'added_by_user_id' => $by?->id]);

        return true;
    }
}
