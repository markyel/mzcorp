<?php

namespace App\Services\Request\Reading;

use App\Models\EmailMessage;
use App\Models\Request;
use App\Models\RequestSignal;
use App\Services\Mail\CitedOutboundQuoteRouter;
use App\Services\Mail\EmailTextCleanerService;
use App\Services\Request\Picture\RequestPictureBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Твёрдые факты заявки для нового чтения (v4): из базы, без модели. Два вида одного и того же:
 *   hard — для таблицы шагов (RequestStepTable);
 *   text — вход модели: позиции с номерами и лента — письма целиком, статусы, документы, оплаты, запросы поставщикам.
 * Перенос tools/request-model/export.php + facts.mjs; источник — та же картина, что у боевого шага (RequestPictureBuilder).
 */
class RequestFacts
{
    private const WHO = ['client' => 'клиент', 'other' => 'клиент (другой адрес)', 'we_client' => 'мы → клиенту', 'we_supplier' => 'мы → поставщику',
        'supplier' => 'поставщик', 'auto' => 'автописьмо системы клиенту'];

    /** Действия в системе, которых не видно ни в позициях, ни в документах. */
    private const SIGNALS = [RequestSignal::ITEM_REMOVED, RequestSignal::ITEM_RESTORED, RequestSignal::ITEM_UNMATCHED, RequestSignal::ITEMS_REVIEWED,
        RequestSignal::BALL_CLIENT, RequestSignal::SUPPLIER_CHOSEN, RequestSignal::STRUCTURE, RequestSignal::ITEM_QTY];

    /** Письмо целиком, но не больше: ссылки, прайсы в теле. */
    private const LETTER_CHARS = 3000;

    public function __construct(private readonly RequestPictureBuilder $builder, private readonly CitedOutboundQuoteRouter $router) {}

    /** @return array{hard: array<string, mixed>, text: string, hash: string}  hash — по письмам: новое письмо — новое чтение */
    public function build(Request $r): array
    {
        $pic = $this->builder->build($r);
        $T = (string) RequestPictureBuilder::at(now());
        $full = $this->fullTexts($pic['letters']);
        $essence = DB::table('request_dialog_steps')->where('request_id', $r->id)->whereNotNull('essence')->pluck('essence', 'letter_key')
            ->map(fn ($e) => (array) json_decode((string) $e, true))->all();
        $changes = DB::table('request_state_changes')->where('request_id', $r->id)->orderBy('id')->get(['created_at', 'event', 'from_status', 'to_status', 'comment', 'by_user_id']);
        $signals = RequestSignal::query()->where('request_id', $r->id)->whereIn('kind', self::SIGNALS)->orderBy('at')->get();

        $hard = $this->hard($r, $pic, $T);

        return ['hard' => $hard, 'text' => $this->text($r, $pic, $hard, $full, $essence, $changes, $signals), 'hash' => self::lettersHash($pic['letters'])];
    }

    /** @param  list<array<string, mixed>>  $letters */
    public static function lettersHash(array $letters): string
    {
        return sha1(implode('|', array_map(fn ($l) => $l['id'].':'.$l['who'], $letters)));
    }

    private function hard(Request $r, array $pic, string $T): array
    {
        $at = fn ($s) => $s === null || $s === '' ? null : mb_substr(str_replace('T', ' ', (string) $s), 0, 16);
        $documents = array_map(fn ($d) => ['type' => $d['type'], 'number' => (string) $d['number'], 'at' => (string) $at($d['at'] ?? null), 'total' => $d['total'] ?? null,
            'currency' => $d['currency'] ?? null, 'lines' => $d['lines'] ?? null, 'expires' => $at($d['payment']['expires_at'] ?? null),
            'paid' => ($d['payment']['state'] ?? null) === 'paid', 'paid_at' => ($d['payment']['state'] ?? null) === 'paid' ? $at($d['payment']['at'] ?? null) : null], $pic['documents']);
        $paid = array_filter(array_column($documents, 'paid_at'));

        return [
            'code' => $r->internal_code, 'status' => $r->status?->value, 'created_at' => $at($r->created_at), 'T' => $T,
            'positions' => array_map(fn ($p) => [
                'n' => (int) $p['n'], 'name' => $p['name'], 'article' => trim((string) ($p['article'] ?? '')) ?: null, 'qty' => $p['qty'], 'unit' => $p['unit'], 'active' => (bool) $p['active'],
                'state' => $p['state'], 'state_label' => $p['state_label'], 'no_offer' => (bool) ($p['no_offer'] ?? false),
                'sku' => $p['catalog']['sku'] ?? null, 'catalog_name' => $p['catalog']['name'] ?? null,
                'in_kp' => array_values(array_column(array_filter($p['in_documents'] ?? [], fn ($d) => $d['type'] === 'КП'), 'number')),
                'in_invoice' => array_values(array_column(array_filter($p['in_documents'] ?? [], fn ($d) => $d['type'] === 'счёт'), 'number')),
                'asked' => array_map(fn ($a) => ['supplier' => $a['supplier'], 'at' => $at($a['at'])], $p['asked'] ?? []),
                'prices' => array_map(fn ($x) => ['supplier' => $x['supplier'] ?? null, 'at' => $at($x['at'] ?? null), 'refused' => (bool) ($x['refused'] ?? false)], $p['prices'] ?? []),
                'missing' => array_values((array) ($p['identification']['missing'] ?? [])),
                'dup_of' => collect($p['flags'] ?? [])->map(fn ($f) => preg_match('/дубль позиции (\d+)/u', (string) $f, $m) ? (int) $m[1] : null)->filter()->first(),
            ], $pic['positions']),
            'documents' => $documents,
            'suppliers' => array_map(fn ($s) => ['who' => $s['who'], 'channel' => $s['channel'], 'asked_at' => $at($s['asked_at']), 'positions' => $s['positions'],
                'prices' => $s['prices'], 'refusals' => $s['refusals'], 'replied' => (bool) $s['replied'], 'last_reply_at' => $at($s['last_reply_at'] ?? null)], $pic['suppliers']),
            'letters' => array_map(fn ($l) => ['id' => $l['id'], 'at' => (string) $at($l['at']), 'who' => $l['who'], 'channel' => $l['channel'], 'foreign' => $l['request'] ?? null], $pic['letters']),
            'paid_at' => $paid === [] ? null : min($paid),
        ];
    }

    private function text(Request $r, array $pic, array $hard, array $full, array $essence, $changes, $signals): string
    {
        $feed = [];
        $put = function (?string $at, int $order, string $text) use (&$feed): void {
            if ($at !== null && $at !== '') {
                $feed[] = ['at' => $at, 'order' => $order, 'text' => $text];
            }
        };
        foreach ($pic['letters'] as $l) {
            $e = $essence[(string) $l['id']] ?? [];
            $head = (self::WHO[$l['who']] ?? $l['who']).(! empty($l['request']) ? ' [из заявки '.$l['request'].']' : '').(! empty($l['blind']) ? ' [мы в скрытой копии]' : '').' · '.$l['channel']
                .' · от '.$l['from'].(! empty($l['to']) ? ' → '.implode(', ', $l['to']) : '');
            $put((string) $l['at'], 0, 'ПИСЬМО '.$l['id'].' · '.$head."\n".implode("\n", array_filter([
                trim((string) $l['subject']) !== '' ? 'Тема: '.$l['subject'] : null,
                trim((string) ($full[$l['id']] ?? $l['snippet'])) ?: '(без текста)',
                ! empty($l['files']) ? 'Вложения: '.implode(', ', $l['files']) : null,
                ! empty($e['files']) ? 'Что на вложениях (описание модели, не факт): '.implode(' | ', array_map(fn ($f) => ($f['name'] ?? '').': '.($f['what'] ?? ''), $e['files'])) : null,
                ! empty($e['docs']) ? 'Наш документ строками: '.implode(' | ', array_map(fn ($d) => is_scalar($d) ? (string) $d : (string) json_encode($d, JSON_UNESCAPED_UNICODE), $e['docs'])) : null,
            ])));
        }
        foreach ($changes as $c) {
            $put(RequestPictureBuilder::at($c->created_at), 1, 'СТАТУС · '.$c->event.($c->from_status !== $c->to_status ? ' · '.($c->from_status ?? '—').' → '.($c->to_status ?? '—') : '')
                .($c->by_user_id ? ' · человек' : ' · система').($c->comment ? ' · '.mb_substr((string) $c->comment, 0, 200) : ''));
        }
        foreach ($signals as $s) {
            $put(RequestPictureBuilder::at($s->at), 2, 'ДЕЙСТВИЕ В СИСТЕМЕ · '.$s->kind.($s->user_id ? ' · человек' : ' · система').' · '.mb_substr((string) json_encode($s->payload ?? [], JSON_UNESCAPED_UNICODE), 0, 400));
        }
        foreach ($hard['suppliers'] as $s) {
            $put($s['asked_at'], 3, 'ЗАПРОС ПОСТАВЩИКУ (база) · '.$s['who'].' · '.$s['channel'].' · позиций '.$s['positions']);
            $s['replied'] && $put($s['last_reply_at'], 3, 'ОТВЕТ ПОСТАВЩИКА (база) · '.$s['who'].' · цен '.$s['prices'].', отказов '.$s['refusals']);
        }
        foreach ($hard['documents'] as $d) {
            $put($d['at'], 4, 'ДОКУМЕНТ (база) · '.$d['type'].' №'.$d['number'].' · сумма '.$d['total'].' '.$d['currency'].' · строк '.$d['lines'].($d['expires'] ? ' · оплатить до '.$d['expires'] : ''));
            $put($d['paid_at'], 4, 'ОПЛАТА (база; время условное) · '.$d['type'].' №'.$d['number']);
        }
        usort($feed, fn ($a, $b) => [$a['at'], $a['order']] <=> [$b['at'], $b['order']]);

        $origin = array_column($pic['positions'], 'origin', 'n');
        $pos = array_map(function ($p) use ($origin) {
            $ok = count(array_filter($p['prices'], fn ($x) => ! $x['refused']));

            return '  '.$p['n'].'. '.$p['name'].($p['article'] ? ' ['.$p['article'].']' : '').' — '.$p['qty'].' '.$p['unit'].($p['active'] ? '' : ' (неактивна)').' · '.$p['state_label']
                .' · заведена: '.($origin[$p['n']]['text'] ?? '—').' '.mb_substr((string) ($origin[$p['n']]['at'] ?? ''), 0, 16)
                .($p['sku'] ? ' · карточка '.$p['sku'].' «'.$p['catalog_name'].'»' : '').($p['in_kp'] ? ' · в КП '.implode(', ', $p['in_kp']) : '').($p['in_invoice'] ? ' · в счёте '.implode(', ', $p['in_invoice']) : '')
                .($p['asked'] ? ' · спрошено поставщиков: '.count($p['asked']) : '').($p['prices'] ? ' · ответов: '.$ok.' цен, '.(count($p['prices']) - $ok).' отказов' : '')
                .($p['dup_of'] ? ' · система: похоже на дубль позиции '.$p['dup_of'] : '');
        }, $hard['positions']);

        $related = $pic['request']['related'] ?? [];
        $lines = ['ЗАЯВКА '.$hard['code'].' · '.($pic['request']['channel'] ?? 'почта').' · создана '.$hard['created_at'], 'Тема: '.$r->subject, 'ОЦЕНИТЬ НА МОМЕНТ: '.$hard['T']];
        if ($related !== []) {
            $lines[] = 'Связанные заявки: '.implode('; ', array_map(fn ($x) => $x['code'].' ('.$x['relation'].')', $related));
        }
        array_push($lines, '', '=== ИЗ БАЗЫ: ПОЗИЦИИ ===', ...$pos);
        array_push($lines, '', '=== ЛЕНТА до '.$hard['T'].' ===');
        foreach ($feed as $i => $f) {
            $lines[] = "\n[".($i + 1).'] '.$f['at'].' · '.$f['text'];
        }

        // Нулевой байт из чужого письма база не примет.
        return mb_scrub(str_replace("\0", '', implode("\n", $lines)), 'UTF-8');
    }

    /** Свой текст писем целиком (в картине — первые 900 знаков). @return array<int|string, string> */
    private function fullTexts(array $letters): array
    {
        $ids = array_values(array_filter(array_column($letters, 'id'), 'is_int'));

        return EmailMessage::withHistory()->withoutRawSource()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (EmailMessage $m) => [$m->id => mb_substr(trim((string) preg_replace('/[ \t]+/u', ' ', self::withoutSignatures($this->router->ownBodyText($m)))), 0, self::LETTER_CHARS)])->all();
    }

    /**
     * Подпись — шум: реквизиты, телефоны, приписки бухгалтерии. MZ2026-06137: «Просьба направить нам Приглашение на обмен
     * ЭДО» из подписи модель прочла как просьбу клиента и выбрала «Ответить клиенту». Режем подпись в каждом куске письма
     * отдельно: пересланное письмо под подписью (шапка «От кого:», «-------- Пересылаемое») — часть просьбы, его оставляем.
     */
    public static function withoutSignatures(string $text): string
    {
        return self::splitSignatures($text)['text'];
    }

    /**
     * Письмо без подписей и сами срезанные подписи — их показывает куратору лента разбора (ReviewTimeline).
     *
     * @return array{text: string, cut: string}
     */
    public static function splitSignatures(string $text): array
    {
        $cleaner = new EmailTextCleanerService;
        $parts = preg_split('/^(?=[ \t]*(?:-{2,}[ \t]*(?:Пересылаемое|Пересланное|Перенаправленное|Forwarded|Original)|(?:От кого|From)[ \t]*:))/imu', $text) ?: [$text];
        $kept = $cut = [];
        foreach ($parts as $p) {
            $raw = $cleaner->removeSignature($p);
            $k = self::tidy($raw);
            $k !== '' && $kept[] = $k;
            // Срезанное — хвост куска; строку «--» перед товарными строками removeSignature пропускает, сравниваем без неё.
            $whole = trim((string) preg_replace('/^[ \t]*--[ \t]*\r?\n/mu', '', $p));
            $head = trim((string) preg_replace('/^[ \t]*--[ \t]*\r?\n/mu', '', $raw));
            $tail = str_starts_with($whole, $head) ? trim(substr($whole, strlen($head))) : '';
            $tail !== '' && $cut[] = self::tidy($tail);
        }

        return ['text' => trim(implode("\n\n", $kept)), 'cut' => implode("\n\n", $cut)];
    }

    /** Пустые строки из неразрывных пробелов и висящий разделитель подписи «--» в конце. */
    private static function tidy(string $text): string
    {
        $t = (string) preg_replace('/^[\h\x{00A0}]+$/mu', '', str_replace("\r", '', $text));
        $t = (string) preg_replace('/\n[\h\x{00A0}]*-{2,}[\h\x{00A0}]*$/u', '', rtrim($t));

        return trim((string) preg_replace('/\n{3,}/u', "\n\n", $t));
    }
}
