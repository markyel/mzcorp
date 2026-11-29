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

    public static function render(array $p): string
    {
        $h = $p['request'];
        $t = RequestPictureBuilder::class;
        $d = fn (?string $at) => $t::human($at);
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
        $removed = array_values(array_filter($p['positions'], fn ($x) => ! $x['active']));
        $lines[] = '';
        $lines[] = 'ПОЗИЦИИ: в работе '.count($active).($removed !== [] ? ', убрано '.count($removed) : '');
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
        foreach ($removed as $x) {
            $lines[] = '× '.$x['n'].'. '.$x['name'].' — убрана';
        }

        $lines[] = '';
        $lines[] = 'КТО КОМУ ЧТО ДОЛЖЕН:';
        $party = ['we' => 'Мы', 'client' => 'Клиент', 'supplier' => 'Поставщик'];
        $to = ['we' => 'нам', 'client' => 'клиенту', 'supplier' => 'поставщику'];
        foreach ($p['owed'] as $o) {
            $lines[] = '- '.$party[$o['who']].' → '.$to[$o['to']].': '.$o['what'].' (с '.$d($o['since']).')'.($o['detail'] ? ' — '.$o['detail'] : '');
        }
        if ($p['owed'] === []) {
            $lines[] = '- никто никому (заявка закрыта или работа завершена)';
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
                    .($pay ? ' · '.['paid' => 'оплачен '.$d($pay['at']), 'partial' => 'оплачен частично', 'cancelled' => 'отменён', 'unpaid' => 'не оплачен'.($pay['expires_at'] ? ', срок до '.$d($pay['expires_at']) : '')][$pay['state']] : '');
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

    private static function num(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
    }
}
