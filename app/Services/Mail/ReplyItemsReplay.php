<?php

namespace App\Services\Mail;

use App\Models\ClarificationBatch;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Models\RequestItem;
use App\Services\Request\Picture\RequestPictureBrief;
use App\Services\Request\RequestItemPersister;
use App\Services\RequestItemParsingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Экзамен разбора позиций из ответов клиентов (mail:reply-items-replay): корпус реальных ответов с замороженным входом
 * второго прохода (строки первого прохода, позиции заявки на момент письма, картина кратко) и эталон по каждой строке —
 * new / same:N / not_item / dup:i. Прогон считает, что стало бы со строкой в заявке, и сравнивает с эталоном.
 *
 * Зачем: ответ клиента, разобранный неверно, искажает картину заявки — дубли позиций раздувают долг «КП», мусор
 * становится позицией (корпус 16–30.11.2026: у прежнего разбора четверть строк — повторы, ставшие новыми позициями).
 *
 * Итог строки: active — станет позицией; pending — предложение менеджеру; same:N — та же позиция N (уточнение или
 * отсеянный повтор); same:? — отсеяна как повтор, позиция неизвестна.
 */
class ReplyItemsReplay
{
    /** Тип ответа (ai_decisions.detector_type) → intent классификатора. */
    private const INTENTS = [
        'inbound_clarification_response' => 'clarification_response', 'inbound_extension' => 'additional_items',
        'inbound_invoice_request' => 'invoice_request', 'inbound_unclear' => 'unclear', 'inbound_under_review' => 'under_review_acknowledgment',
        'inbound_decline' => 'decline_with_reason', 'inbound_postponed' => 'postponement_request',
    ];

    public function __construct(
        private readonly RequestItemParsingService $parser,
        private readonly ReplyParseGate $gate,
        private readonly RequestPictureBrief $brief,
        private readonly EmailTextCleanerService $cleaner,
    ) {}

    /**
     * Ответы клиентов в заявки за период, которые ушли бы в разбор позиций.
     *
     * @return Collection<int, int> id писем
     */
    public function replyIds(string $from, string $to): Collection
    {
        return DB::table('mail_decisions')->where('stage', 'thread_reply')->where('outcome', 'linked')
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->pluck('email_message_id')->unique()->sort()->values()->map(fn ($v) => (int) $v);
    }

    /** Запись корпуса по письму: первый проход заново, вход второго — как был до письма. Null — письмо не для разбора. */
    public function record(int $id): ?array
    {
        $m = EmailMessage::query()->find($id);
        if (! $m || $m->direction->value !== 'inbound') {
            return null;
        }
        $r = Request::query()->find($m->related_request_id);
        if (! $r || (int) $r->email_message_id === $m->id) {
            return null;
        }
        $existing = RequestItem::query()->where('request_id', $r->id)->where('created_at', '<', $m->created_at)
            ->where(fn ($q) => $q->whereNull('source_email_message_id')->orWhere('source_email_message_id', '!=', $m->id))
            ->orderBy('position')->get();
        if ($existing->isEmpty()) {
            return null;
        }
        $det = DB::table('ai_decisions')->where('email_message_id', $id)->where('request_id', $r->id)
            ->where('detector_type', 'like', 'inbound_%')->orderBy('id')->first(['detector_type', 'confidence']);
        $intent = self::INTENTS[$det->detector_type ?? ''] ?? null;
        if (! $this->gate->shouldParse($m) && ! ($intent === 'additional_items' && (float) ($det->confidence ?? 0) >= 0.7)) {
            return null;
        }
        $candidates = $this->parser->parseItemsFromInboundMessage($m);

        return [
            'msg' => $id, 'code' => $r->internal_code, 'request_id' => $r->id, 'sent_at' => (string) $m->sent_at, 'intent' => $intent,
            'batch_sent' => ClarificationBatch::query()->where('request_id', $r->id)->where('status', ClarificationBatch::STATUS_SENT)
                ->whereNotNull('sent_at')->where('sent_at', '<', $m->sent_at ?? now())->exists(),
            'subject' => (string) $m->subject,
            'reply' => mb_substr(trim($this->cleaner->cleanInboundReferenceText((string) ($m->body_plain ?: strip_tags((string) $m->body_html)))), 0, 2000),
            'body' => mb_substr((string) ($m->body_plain ?? $m->body_html ?? ''), 0, 4000),
            'existing' => $existing->map(fn (RequestItem $e) => ['id' => (int) $e->id, 'position' => (int) $e->position, 'parsed_name' => (string) $e->parsed_name,
                'parsed_brand' => $e->parsed_brand, 'parsed_article' => $e->parsed_article, 'parsed_qty' => (string) $e->parsed_qty,
                'parsed_unit' => (string) $e->parsed_unit, 'is_active' => (bool) $e->is_active])->values()->all(),
            'candidates' => array_map(fn ($c) => array_intersect_key($c, array_flip(['name', 'brand', 'article', 'qty', 'unit', 'confidence', 'note'])), $candidates),
            'context' => $this->brief->forLetter($r, $m, $intent),
        ];
    }

    /**
     * Что стало бы со строками письма корпуса при текущем коде: те же условия запуска второго прохода, что в
     * ParseRequestItemsJob (не при дозаказе и не после рассылки уточнений), и те же отсевы, что в RequestItemPersister.
     *
     * @return array{res: list<string>, gated: bool}
     */
    public function outcome(array $r): array
    {
        $items = $r['candidates'];
        // Корпус первой сборки (30.11.2026) без id позиций — по номеру; id нужен для наших кодов позиции.
        $ids = isset($r['existing'][0]['id']) ? collect() : RequestItem::query()->where('request_id', $r['request_id'])
            ->whereIn('position', array_column($r['existing'], 'position'))->pluck('id', 'position');
        $existing = collect($r['existing'])->map(fn ($e) => (new RequestItem)->forceFill($e + ['id' => $ids[$e['position']] ?? null]));
        $res = array_fill(0, count($items), null);
        $gated = $r['batch_sent'] || $r['intent'] === 'additional_items';
        $low = [];
        if (! $gated) {
            $split = $this->parser->decideClarifications($items, $existing, $r['msg'], $r['body'], $r['context']);
            $clarIdx = array_values(array_diff(array_keys($items), $split['new_indexes']));
            $targets = $split['clarifications'];
            // Пустые повторы не хранятся — тогда номер позиции неизвестен.
            foreach ($clarIdx as $k => $i) {
                $c = count($targets) === count($clarIdx) ? $targets[$k] : null;
                $res[$i] = $c ? 'same:'.$c['target_position'].' ('.$c['confidence'].')' : 'same:*';
            }
            foreach ($split['new_low_indexes'] ?? [] as $i) {
                $low[$i] = true;
            }
        }
        $ours = RequestItemParsingService::ourSkusByItem($existing->where('is_active', true));
        $positionOf = $existing->pluck('position', 'id');
        foreach ($items as $i => $it) {
            if ($res[$i] !== null) {
                continue;
            }
            $mine = RequestItemParsingService::ownSkusIn(str_replace('М', 'M', ($it['article'] ?? '').' '.($it['name'] ?? '')));
            foreach ($ours as $itemId => $skus) {
                if (array_intersect($mine, $skus) !== []) {
                    $res[$i] = 'same:'.$positionOf[$itemId];

                    continue 2;
                }
            }
            if ($this->parser->filterNewItems([$it], $existing)['new'] === [] || self::sameArticle($it, $existing)) {
                $res[$i] = 'same:?';

                continue;
            }
            $sameKind = trim((string) ($it['article'] ?? '')) === '' && RequestItemPersister::sameKindExists((string) ($it['name'] ?? ''), $existing);
            $res[$i] = isset($low[$i]) || $sameKind || (float) ($it['confidence'] ?? 1.0) < (float) config('services.mail.parser.reply_auto_apply_threshold', 0.95) ? 'pending' : 'active';
        }

        return ['res' => $res, 'gated' => $gated];
    }

    /**
     * Оценка итога строки по эталону: ok — как надо; soft — решение отдано менеджеру; bad — дубль или мусор в заявке,
     * настоящая позиция потеряна или приклеена не туда, мусор сам применён к позиции.
     *
     * @return array{0: string, 1: string}
     */
    public static function judge(string $gold, string $outcome): array
    {
        $kind = explode(':', $gold)[0];
        $same = str_starts_with($outcome, 'same:');
        $pos = $same ? (int) explode(':', $outcome)[1] : 0;
        if ($kind === 'new') {
            return $outcome === 'active' ? ['ok', ''] : ($outcome === 'pending' ? ['soft', 'настоящая — предложением'] : ['bad', 'настоящая потеряна (склеена)']);
        }
        if ($kind === 'same') {
            if ($same) {
                return $pos > 0 && $pos !== (int) explode(':', $gold)[1] ? ['bad', 'приклеена не к той позиции'] : ['ok', ''];
            }

            return $outcome === 'pending' ? ['soft', 'повтор позиции — предложением'] : ['bad', 'повтор позиции стал новой'];
        }
        if ($outcome === 'active') {
            return ['bad', $kind === 'dup' ? 'дубль строки стал позицией' : 'мусор стал позицией'];
        }

        return $same && str_contains($outcome, '(high)') ? ['bad', 'мусор сам применён к позиции'] : ['ok', ''];
    }

    /** Тот же артикул, что у имеющейся позиции (RequestItemPersister: сходство артикула ≥ 0.999 — повтор). */
    private static function sameArticle(array $item, Collection $existing): bool
    {
        $a = mb_strtolower(trim((string) ($item['article'] ?? '')));

        return $a !== '' && $existing->contains(fn ($e) => $e->is_active && mb_strtolower(trim((string) $e->parsed_article)) === $a);
    }
}
