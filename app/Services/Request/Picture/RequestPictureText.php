<?php

namespace App\Services\Request\Picture;

/**
 * Картина заявки текстом — так её читает ИИ при совете менеджеру (и так её смотрим при сверке: requests:picture).
 * Сначала то, из чего выводится следующий шаг: позиции и работа по ним, кто кому что должен, расхождения; хроника —
 * последней, свежие события.
 */
class RequestPictureText
{
    public const CHRONICLE_LIMIT = 40;

    /**
     * @param  \DateTimeInterface|null  $now  для совета: к долгам и срокам счетов — сколько дней прошло / осталось
     *                                        (считает код: модель ошибается в днях — «более 2 дней» через 1,5 дня)
     */
    public static function render(array $p, ?\DateTimeInterface $now = null): string
    {
        $h = $p['request'];
        $t = RequestPictureBuilder::class;
        $d = fn (?string $at) => $t::human($at);
        $ago = fn (?string $at) => $now === null || $at === null ? '' : self::ago(\Illuminate\Support\Carbon::parse($at), \Illuminate\Support\Carbon::instance($now));
        $left = fn (?string $at) => $now === null || $at === null ? '' : self::left(\Illuminate\Support\Carbon::parse($at), \Illuminate\Support\Carbon::instance($now));
        $lines = [];
        $lines[] = 'Заявка '.$h['code'].' · '.($h['status_label'] ?? $h['status']).' · менеджер: '.($h['manager'] ?? 'не назначен').' · канал: '.$h['channel'].' · создана '.$d($h['created_at']);
        $client = array_filter([$h['client']['organization'] ?? null, $h['client']['company'] ?? null, $h['client']['name'] ?? null, $h['client']['email'] ?? null]);
        $lines[] = 'Клиент: '.(implode(', ', array_unique($client)) ?: '—');
        if (($h['subject'] ?? '') !== '') {
            $lines[] = 'Тема: '.$h['subject'];
        }
        foreach (array_filter(['Внимание: '.($h['attention'] ?? ''), 'Отложена до: '.($h['paused_until'] ? $d($h['paused_until']) : ''), 'Закрыта: '.($h['closed'] ?? '')], fn ($x) => ! str_ends_with($x, ': ')) as $x) {
            $lines[] = $x;
        }
        foreach ($h['related'] as $rel) {
            $lines[] = 'Связана: '.$rel['code'].' — '.$rel['relation'].($rel['at'] ? ' ('.$d($rel['at']).')' : '');
        }

        $active = array_values(array_filter($p['positions'], fn ($x) => $x['active']));
        // Неактивная строка — либо убрана, либо предложена разбором и ждёт решения менеджера (MZ2026-05496: предложение
        // «Пост вызова лифта (LOP)» значилось «убрана»).
        $suggested = array_values(array_filter($p['positions'], fn ($x) => ! $x['active'] && ($x['state'] ?? null) === 'suggested'));
        $removed = array_values(array_filter($p['positions'], fn ($x) => ! $x['active'] && ($x['state'] ?? null) !== 'suggested'));
        $lines[] = '';
        $lines[] = 'ПОЗИЦИИ: в работе '.count($active).($suggested !== [] ? ', предложено '.count($suggested) : '').($removed !== [] ? ', убрано '.count($removed) : '');
        foreach ($active as $x) {
            $head = $x['n'].'. '.$x['name'].($x['article'] ? ' [арт. '.$x['article'].']' : '').($x['brand'] ? ' ('.$x['brand'].')' : '')
                .' — '.self::num($x['qty']).' '.$x['unit'];
            $lines[] = $head.' · '.$x['state_label'].' · '.$x['origin']['text'].($x['added_later'] ? ' '.$d($x['origin']['at']) : '');
            $sub = [];
            if ($x['catalog']) {
                $sub[] = 'каталог '.$x['catalog']['sku'];
            }
            foreach ($x['in_documents'] as $doc) {
                $sub[] = $doc['type'].' №'.$doc['number'].': '.self::num($doc['qty']).' по '.$t::money($doc['price'], $doc['currency']).($doc['analog'] ? ' (аналог)' : '');
            }
            foreach ($x['continued_in'] as $c) {
                $sub[] = 'продолжена в '.$c['code'].' (поз. '.$c['position'].', '.self::num($c['qty']).')';
            }
            if ($x['asked'] !== []) {
                $sub[] = 'спросили: '.implode(', ', array_map(fn ($a) => $a['supplier'].' '.$d($a['at']), $x['asked']));
            }
            if ($x['prices'] !== []) {
                $sub[] = 'ответы: '.implode(', ', array_map(fn ($o) => $o['supplier'].' — '.($o['refused'] ? 'отказ'.($o['reason'] ? ' ('.$o['reason'].')' : '') : $t::money((float) $o['price'], $o['currency'])), $x['prices']));
            }
            if (($x['identification']['missing'] ?? []) !== []) {
                $sub[] = 'для опознания не хватает: '.implode(', ', $x['identification']['missing']);
            }
            foreach ($x['flags'] as $f) {
                $sub[] = '⚠ '.$f;
            }
            if ($sub !== []) {
                $lines[] = '   '.implode('; ', $sub);
            }
        }
        foreach ($suggested as $x) {
            $lines[] = '? '.$x['n'].'. '.$x['name'].' — предложена, ждёт решения менеджера · '.$x['origin']['text'];
        }
        foreach ($removed as $x) {
            $lines[] = '× '.$x['n'].'. '.$x['name'].' — убрана';
        }

        $lines[] = '';
        $lines[] = 'КТО КОМУ ЧТО ДОЛЖЕН:';
        $party = ['we' => 'Мы', 'client' => 'Клиент', 'supplier' => 'Поставщик'];
        $to = ['we' => 'нам', 'client' => 'клиенту', 'supplier' => 'поставщику'];
        foreach ($p['owed'] as $o) {
            $lines[] = '- '.$party[$o['who']].' → '.$to[$o['to']].': '.$o['what'].' (с '.$d($o['since']).$ago($o['since']).')'
                .(($o['due'] ?? null) ? ', срок до '.$d($o['due']).$left($o['due']) : '').($o['detail'] ? ' — '.$o['detail'] : '');
        }
        if ($p['owed'] === []) {
            $lines[] = '- никто никому (заявка закрыта или работа завершена)';
        }

        $dialog = $p['dialog'] ?? null;
        if ($dialog !== null) {
            $open = array_values(array_filter($dialog['questions'], fn ($q) => $q['answer_letter_id'] === null));
            $lines[] = '';
            $lines[] = 'ПЕРЕПИСКА'.($dialog['stale'] ? ' (разобрана до письма от '.$d($dialog['analyzed_until']).'; более новые письма — в хронике)' : '').':';
            foreach ($open as $q) {
                $lines[] = '- без ответа: '.$q['from'].' → '.$q['to'].', '.$d($q['at']).': '.$q['q'];
            }
            foreach ($dialog['claims'] as $c) {
                $lines[] = '- '.$c['who'].' '.$d($c['at']).': '.$c['kind'].' — '.$c['text'];
            }
            foreach ($dialog['chains'] as $c) {
                $lines[] = '- поставщик '.$d($c['at']).' спросил «'.$c['q'].'»: клиента спросили '.($c['asked_client_at'] ? $d($c['asked_client_at']) : 'нет')
                    .', клиент ответил '.($c['client_answered_at'] ? $d($c['client_answered_at']) : 'нет').', поставщику передали '.($c['passed_back_at'] ? $d($c['passed_back_at']) : 'нет');
            }
            if ($open === [] && $dialog['claims'] === [] && $dialog['chains'] === []) {
                $lines[] = '- открытых вопросов и утверждений нет';
            }
        }

        if ($p['discrepancies'] !== []) {
            $lines[] = '';
            $lines[] = 'РАСХОЖДЕНИЯ:';
            foreach ($p['discrepancies'] as $x) {
                $lines[] = '- '.$x;
            }
        }

        if ($p['documents'] !== []) {
            $lines[] = '';
            $lines[] = 'ДОКУМЕНТЫ:';
            foreach ($p['documents'] as $doc) {
                $pay = $doc['payment'] ?? null;
                $lines[] = '- '.$doc['type'].' №'.$doc['number'].' от '.$d($doc['at']).' на '.$t::money($doc['total'], $doc['currency'])
                    .($doc['versions'] > 1 ? ' (версий '.$doc['versions'].')' : '')
                    .($doc['unmatched_lines'] ? ', строк без позиции: '.$doc['unmatched_lines'] : '')
                    .($pay ? ' · '.['paid' => 'оплачен '.$d($pay['at']), 'partial' => 'оплачен частично', 'cancelled' => 'отменён', 'unpaid' => 'не оплачен'.($pay['expires_at'] ? ', срок до '.$d($pay['expires_at']).$left($pay['expires_at']) : '')][$pay['state']] : '');
            }
        }

        if ($p['suppliers'] !== []) {
            $lines[] = '';
            $lines[] = 'ПОСТАВЩИКИ:';
            foreach ($p['suppliers'] as $s) {
                $lines[] = '- '.$s['who'].' ('.$s['channel'].'), запрос '.$d($s['asked_at'])
                    .($s['positions'] !== null ? ', позиций '.$s['positions'] : '').': '
                    .($s['replied'] ? 'ответил'.($s['prices'] ? ', цен '.$s['prices'] : '').($s['refusals'] ? ', отказов '.$s['refusals'] : '') : 'нет ответа');
            }
        }

        $lines[] = '';
        $chron = $p['chronicle'];
        $lines[] = 'ХРОНИКА'.(count($chron) > self::CHRONICLE_LIMIT ? ' (последние '.self::CHRONICLE_LIMIT.' из '.count($chron).')' : '').':';
        foreach (array_slice($chron, -self::CHRONICLE_LIMIT) as $c) {
            $lines[] = $d($c['at']).' '.$c['text'];
        }

        return implode("\n", $lines);
    }

    /** «, 2 дн. назад» / «, меньше суток назад» */
    private static function ago(\Illuminate\Support\Carbon $at, \Illuminate\Support\Carbon $now): string
    {
        $days = intdiv(max(0, (int) $at->diffInHours($now, false)), 24);

        return $days === 0 ? ', меньше суток назад' : ', '.$days.' дн. назад';
    }

    /** «, осталось 2 дн.» / «, просрочен на 3 дн.» */
    private static function left(\Illuminate\Support\Carbon $due, \Illuminate\Support\Carbon $now): string
    {
        $hours = (int) $now->diffInHours($due, false);
        if ($hours < 0) {
            return ', просрочен на '.max(1, intdiv(-$hours, 24)).' дн.';
        }

        return $hours < 24 ? ', истекает в ближайшие сутки' : ', осталось '.intdiv($hours, 24).' дн.';
    }

    private static function num(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
    }
}
