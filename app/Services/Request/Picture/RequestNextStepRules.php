<?php

namespace App\Services\Request\Picture;

use Illuminate\Support\Carbon;

/**
 * Следующий шаг менеджера по картине заявки — правилами, не моделью: модель путала стороны и порядок («Решить: дубли»,
 * когда не передан поставщику ответ клиента; «Напомнить об оплате», когда до срока 5 дней — проба 29.11.2026), как и
 * в макете «Мой план» (13.11.2026). Модель потом пишет только предмет и комментарий (RequestNextStepService).
 *
 * Порядок: расхождения «оплатили / отказались» → наши долги по важности → напоминания, когда пора (по дням,
 * services.request_picture.remind_days) → ожидание → ничего.
 */
class RequestNextStepRules
{
    /** Шага нет — ход не за нами. */
    public const IDLE = ['Ждать клиента', 'Ждать поставщика', 'Ничего не делать'];

    /** Ответ клиенту: модель может уточнить глагол внутри этой семьи — по сути просьбы клиента. */
    public const REPLY_FAMILY = ['Ответить клиенту', 'Выставить счёт', 'Исправить счёт', 'Подготовить отгрузку'];

    /** Наши долги по важности (меньше — раньше). */
    /** КП по готовым позициям — раньше, чем опознание остальных: КП на готовые сразу, остальные продолжаем (30.11.2026). */
    private const WE_ORDER = ['check' => 0, 'reply' => 1, 'shipment' => 2, 'chain' => 3, 'rejected' => 4, 'invoice' => 5, 'quote' => 6, 'choose' => 7, 'price' => 8, 'more' => 8, 'identify' => 9, 'supplier' => 10, 'no_offer' => 11];

    /** @return array{verb: string, owed: ?array, family: list<string>, why: string} */
    /**
     * @param  list<string>  $auto  включённые автописьма клиенту (ClientNotificationTemplate::enabledTypes): что система шлёт
     *                              сама, менеджеру не напоминать — «Напоминание после КП» уходит на 3-й день, дальше заявка
     *                              закрывается сама (343 лишних шага «Напомнить о КП» на пробе 30.11.2026)
     */
    /**
     * Шаг заявки и остальные наши действия по ней («also»: глагол, основание, ключ долга) — каждое со своей кнопкой:
     * «Подготовить КП» по готовым позициям, «Запросить цену» по другим, «Опознать» по третьим — разные дела, и сделав
     * одно, остальное упускали (MZ2026-03737, 01.12.2026).
     */
    public static function decide(array $picture, Carbon $now, array $auto = []): array
    {
        $main = self::main($picture, $now, $auto);
        $also = [];
        $seen = [($main['verb'] ?? '').'|'.($main['why'] ?? '') => true];
        foreach (self::ourDebts($picture) as $o) {
            if (($main['owed']['key'] ?? null) === $o['key']) {
                continue;
            }
            $s = self::stepOf($picture, $o);
            if (isset($seen[$s['verb'].'|'.$s['why']])) {
                continue;
            }
            $seen[$s['verb'].'|'.$s['why']] = true;
            // Одно и то же действие (запросить цену: по одним позициям — цена, по другой — опознать по артикулу) — одной
            // строкой с одной кнопкой, основания друг под другом.
            if (isset($also[$s['verb']])) {
                $also[$s['verb']]['why'] .= "\n".$s['why'];

                continue;
            }
            $also[$s['verb']] = ['verb' => $s['verb'], 'why' => $s['why'], 'key' => (string) $o['key']];
        }

        return $main + ['also' => array_values($also)];
    }

    /** Наши долги по важности действия, внутри — по давности. */
    private static function ourDebts(array $picture): array
    {
        $ours = array_values(array_filter((array) ($picture['owed'] ?? []), fn ($o) => $o['who'] === RequestPictureBuilder::WHO_WE));
        usort($ours, fn ($a, $b) => [self::WE_ORDER[self::type($a)], (string) $a['since']] <=> [self::WE_ORDER[self::type($b)], (string) $b['since']]);

        return $ours;
    }

    /** Действие по одному нашему долгу: глагол и основание — только о нём. */
    private static function stepOf(array $picture, array $o): array
    {
        $w = fn (array $o) => RequestPictureWords::owed($o, $picture)['text'];
        $step = fn (string $verb, ?array $o, string $why, array $family = []) => ['verb' => $verb, 'owed' => $o, 'family' => $family ?: [$verb], 'why' => $why];
        $basis = fn (string $only) => RequestPictureWords::positionsBasis($picture, $only) ?: $w($o);

        return match (self::type($o)) {
            'reply' => $step('Ответить клиенту', $o, $w($o), self::REPLY_FAMILY),
            'shipment' => $step('Подготовить отгрузку', $o, $w($o)),
            'chain' => $step($o['to'] === RequestPictureBuilder::WHO_SUPPLIER ? 'Переслать поставщику ответ клиента' : 'Спросить клиента (вопрос поставщика)', $o, $w($o)),
            'rejected' => $step('Предложить замену', $o, $w($o)),
            'invoice' => $step('Выставить счёт', $o, $w($o)),
            'quote' => $step(self::quoteVerb($picture, $o), $o, $basis('quote')),
            'identify' => $step(self::quoteVerb($picture, $o), $o, $basis('identify')),
            // Цены собраны (или поставщик выбран) — выбрать победителя, рассчитать цену и срок; потом КП (01.12.2026).
            'choose' => $step('Выбрать поставщика и актуализировать цену', $o, $basis('choose')),
            // Новая заявка — сначала проверить, что заведено и к чему подобрано (решение заказчика 01.12.2026).
            'check' => $step('Проверить позиции и подбор', $o, RequestPictureWords::checkBasis($picture) ?: $w($o)),
            'price' => $step('Запросить цену у поставщиков', $o, $basis('price')),
            // Срок сбора цен вышел без цены — спросить тех, кого не спрашивали («Не всех спросили» во вкладке «Поставщики»).
            'more' => $step('Дозапросить поставщиков', $o, $basis('more')),
            // Отказали все спрошенные, и подходящие поставщики кончились (решение заказчика 17.12.2026). Закрывает менеджер.
            'no_offer' => $step('Закрыть: не можем предложить', $o, $basis('no_offer')),
            default => $step('Ответить поставщику', $o, $w($o)),
        };
    }

    private static function main(array $picture, Carbon $now, array $auto = []): array
    {
        $owed = (array) ($picture['owed'] ?? []);
        // Основание — словами для менеджера (RequestPictureWords), не служебными формулировками картины.
        $w = fn (array $o) => RequestPictureWords::owed($o, $picture)['text'];
        $step = fn (string $verb, ?array $o, string $why, array $family = []) => ['verb' => $verb, 'owed' => $o, 'family' => $family ?: [$verb], 'why' => $why];

        foreach ((array) ($picture['dialog']['claims'] ?? []) as $c) {
            if ($c['who'] !== 'клиент') {
                continue;
            }
            // Оплата, о которой клиент написал до счёта, — не об этом счёте (MZ2026-01849: июльское «ранее оплатили
            // поставку» из старой заявки и счёт от 25.11 — «Сверить оплату» первым шагом плана).
            $unpaid = collect($picture['documents'] ?? [])->contains(fn ($d) => $d['type'] === 'счёт' && ($d['payment']['state'] ?? null) === 'unpaid'
                && (string) ($d['at'] ?? '') <= (string) $c['at']);
            if ($c['kind'] === 'оплатили' && $unpaid) {
                return $step('Сверить оплату', null, 'клиент '.RequestPictureBuilder::human($c['at']).' пишет: '.$c['text']);
            }
            if ($c['kind'] === 'отказались' && $owed !== []) {
                return $step('Закрыть заявку', null, 'клиент '.RequestPictureBuilder::human($c['at']).' отказался: '.$c['text']);
            }
        }

        $ours = self::ourDebts($picture);
        if ($ours !== []) {
            return self::stepOf($picture, $ours[0]);
        }

        $days = (array) config('services.request_picture.remind_days', []);
        $age = fn (?string $at) => $at ? Carbon::parse($at)->diffInHours($now, false) / 24 : 0.0;
        $waitClient = $waitSupplier = null;
        // Клиент пообещал оплатить — несколько дней ждём, не напоминаем (MZ2026-01201: «сейчас оплатим, пришлите 5 шт»).
        $promise = collect((array) ($picture['dialog']['claims'] ?? []))->last(fn ($c) => $c['who'] === 'клиент' && $c['kind'] === 'обещали оплатить');
        $promised = $promise !== null && $age($promise['at']) < (float) ($days['payment_promise'] ?? 2);
        foreach ($owed as $o) {
            $key = (string) $o['key'];
            if ($o['who'] === RequestPictureBuilder::WHO_CLIENT) {
                $waitClient ??= $o;
                if (str_starts_with($key, 'payment:') && $promised) {
                    return $step('Ждать клиента', $o, $w($o).' — клиент '.RequestPictureBuilder::human($promise['at']).' пишет: '.$promise['text']);
                }
                if (str_starts_with($key, 'payment:') && ($o['due'] ?? null) && Carbon::parse($o['due'])->diffInHours($now, false) > -24 * (float) ($days['payment_due'] ?? 1)) {
                    return $step('Напомнить об оплате', $o, $w($o).', срок до '.RequestPictureBuilder::human($o['due']));
                }
                if (str_starts_with($key, 'decision:') && ! in_array('quote_followup_reminder', $auto, true) && $age($o['since']) >= (float) ($days['quote_decision'] ?? 3)) {
                    return $step('Напомнить клиенту о КП', $o, $w($o));
                }
                if ((str_starts_with($key, 'ai:q:') || $key === 'clarification') && $age($o['since']) >= (float) ($days['client_answer'] ?? 2)) {
                    return $step('Напомнить про уточнение', $o, $w($o).' — ждём с '.RequestPictureBuilder::human($o['since']));
                }
            } elseif ($o['who'] === RequestPictureBuilder::WHO_SUPPLIER) {
                $waitSupplier ??= $o;
                // Запрос через QuoteParts менеджер не напоминает (поставщикам пишет площадка) — только ждём.
                if (! str_contains((string) $o['what'], 'QuoteParts') && $age($o['since']) >= (float) ($days['supplier_price'] ?? 2)) {
                    return $step('Напомнить поставщику', $o, $w($o).' — ждём с '.RequestPictureBuilder::human($o['since']));
                }
            }
        }
        if ($waitClient !== null) {
            $autoKp = str_starts_with((string) $waitClient['key'], 'decision:') && in_array('quote_followup_reminder', $auto, true);
            $sent = $autoKp ? collect($picture['letters'] ?? [])->last(fn ($l) => $l['who'] === 'auto' && $l['at'] > (string) $waitClient['since']) : null;

            return $step('Ждать клиента', $waitClient, $w($waitClient).' — '.($autoKp
                ? ($sent ? 'автонапоминание ушло '.RequestPictureBuilder::human($sent['at']).', без ответа заявка закроется сама' : 'автонапоминание уйдёт само')
                : 'напоминать рано'));
        }
        if ($waitSupplier !== null) {
            return $step('Ждать поставщика', $waitSupplier, RequestPictureWords::positionsBasis($picture) ?: $w($waitSupplier).' — напоминать рано');
        }

        return $step('Ничего не делать', null, 'долгов нет');
    }

    /** КП по позициям: дубли → решить; есть цена или карточка → КП; без артикула и данных для опознания → спросить клиента; иначе — цены поставщиков. */
    private static function quoteVerb(array $picture, array $o): string
    {
        $ps = collect($picture['positions'] ?? [])->whereIn('n', (array) $o['positions'])->where('active', true);
        if ($ps->contains(fn ($p) => collect($p['flags'])->contains(fn ($f) => str_starts_with($f, 'похоже на дубль')))) {
            return 'Решить: дубли позиций';
        }
        if ($ps->contains(fn ($p) => in_array($p['state'], ['supplier_price', 'matched'], true))) {
            return 'Подготовить КП';
        }
        if ($ps->contains(fn ($p) => $p['state'] === 'unmatched' && trim((string) $p['article']) === '' && ($p['identification']['missing'] ?? []) !== [])) {
            return 'Запросить данные у клиента';
        }

        return 'Запросить цену у поставщиков';
    }

    private static function type(array $o): string
    {
        $key = (string) $o['key'];

        return match (true) {
            $key === 'reply:client' || (str_starts_with($key, 'ai:q:') && $o['to'] === RequestPictureBuilder::WHO_CLIENT) => 'reply',
            str_starts_with($key, 'shipment:') => 'shipment',
            str_starts_with($key, 'ai:chain:') => 'chain',
            str_starts_with($key, 'ai:rejected:') => 'rejected',
            $key === 'invoice' => 'invoice',
            $key === 'quote' => 'quote',
            $key === 'identify' => 'identify',
            $key === 'choose' => 'choose',
            $key === 'price' => 'price',
            $key === 'check' => 'check',
            $key === 'more' => 'more',
            $key === 'no_offer' => 'no_offer',
            default => 'supplier',
        };
    }
}
