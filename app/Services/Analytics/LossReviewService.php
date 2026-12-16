<?php

namespace App\Services\Analytics;

use App\Enums\ClosedLostReason;
use App\Enums\MailDirection;
use App\Enums\RequestStatus;
use App\Models\ClientNotificationSent;
use App\Models\EmailMessage;
use App\Models\LossReview;
use App\Models\Request;
use App\Models\RequestStateChange;
use App\Models\User;
use App\Services\Request\ClientContact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Разбор потерь без КП (решение заказчика 16.12.2026, на основе ручного разбора 125 заявок за 6–16.12): заявка закрыта
 * потерей, КП не выдавали, номера 1С нет. Ошибочная это заявка или недоработка — по правилам из данных заявки, без
 * модели. Группы:
 *   system_error       — заявки быть не должно (остаток, дубль, переписка вне заявок, постпродажа, поставщик, пустое);
 *   honest_refusal     — запрос настоящий, поставить нечего (не наша номенклатура, снято с производства);
 *   client_declined    — клиент сам отказался;
 *   client_silent      — спросили по делу, клиент не ответил;
 *   possible_underwork — переспросили, хотя позиция подобрана в нашем каталоге — КП, вероятно, можно было дать;
 *   underwork          — не писали клиенту / предложили товар ссылкой без КП;
 *   other              — правила не узнали, смотреть руками.
 * Правка руководителя (manual_*) — поверх, пересчёт её не трогает. system_error — журнал для правки правил системы.
 */
class LossReviewService
{
    public const GROUPS = [
        'system_error' => 'Ошибка системы',
        'honest_refusal' => 'Честный отказ',
        'client_declined' => 'Клиент отказался',
        'client_silent' => 'Клиент не ответил на вопрос',
        'possible_underwork' => 'Можно было дать КП',
        'underwork' => 'Недоработка',
        'other' => 'Не разобрано',
    ];

    public const KINDS = [
        'remainder' => 'остаток по оплаченной заявке',
        'duplicate' => 'дубль',
        'post_sale' => 'переписка по сделке / постпродажа',
        'supplier' => 'письмо поставщика',
        'spam' => 'спам',
        'empty' => 'пустое письмо',
        'not_request' => 'не заявка (переписка, вопрос)',
        'off_topic' => 'не по теме, нам не писали',
        'we_cant_offer' => 'не можем предложить',
        'not_our_range' => 'не наша номенклатура / снято',
        'declined' => 'клиент отказался',
        'silent' => 'не ответил на вопрос',
        'silent_with_article' => 'не ответил, артикул был (не из каталога)',
        'known_item' => 'переспросили при известной позиции',
        'not_written' => 'клиенту не писали',
        'link_without_quote' => 'товар ссылкой, без КП',
        'other' => 'не разобрано',
    ];

    /** Наш ответ-отказ: «не поставим», «не наша номенклатура», «снято с производства». */
    public const REFUSAL = '/(не\s+(?:с)?можем\s+(?:вам\s+)?(?:предложить|поставить|помочь|выслать)|(?:предложить|поставить|помочь)\s+не\s+(?:с)?можем|не\s+(?:предложим|поставим|поставляем|поставляется\s+отдельно)|отдельно\s+не\s+поставл|не\s+(?:наша|наш)\s+(?:номенклатур|профил)|не\s+входит\s+в\s+нашу\s+номенклатур|снят\p{L}*\s+с\s+производства|завод\s+закрыт|не\s+лифтов|не\s+сможем\s+помочь|помочь\s+не\s+сможем|ничем\s+помочь\s+не)/iu';

    /** Наша ссылка на товар каталога вместо КП: mylift.ru/?code=M… */
    public const CATALOG_LINK = '/mylift\.ru\/\S*code=/iu';

    /** Заявки разбора за период закрытия. @return Builder<Request> */
    public function scope(Carbon $from, Carbon $to): Builder
    {
        return Request::query()
            ->where('status', RequestStatus::ClosedLost->value)->whereNull('merged_into_id')
            ->whereBetween('closed_at', [$from, $to])
            ->where(fn ($q) => $q->whereNull('onec_number')->orWhere('onec_number', ''))
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('outbound_quotes as q')->whereColumn('q.request_id', 'requests.id')->where('q.document_type', 'like', 'outbound_quotation%'))
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('quotations as q')->whereColumn('q.request_id', 'requests.id')->whereNotNull('q.sent_at'));
    }

    /** Пересчитать группы по правилам за период (правки руководителя остаются). @return int сколько разобрано */
    public function refresh(Carbon $from, Carbon $to): int
    {
        $n = 0;
        $ids = [];
        foreach ($this->scope($from, $to)->with('items')->orderBy('id')->cursor() as $r) {
            $facts = $this->facts($r);
            $d = self::decide($facts);
            LossReview::query()->updateOrCreate(['request_id' => $r->id], [
                'manager_id' => $r->assigned_user_id, 'closed_at' => $r->closed_at,
                'auto_group' => $d['group'], 'auto_kind' => $d['kind'], 'reasons' => $d['reasons'],
                'facts' => $facts, 'computed_at' => now(),
            ]);
            $ids[] = $r->id;
            $n++;
        }
        // Заявку реанимировали, выдали КП или присвоили 1С — из разбора долой (правки руководителя тоже: заявки там уже нет).
        LossReview::query()->whereBetween('closed_at', [$from, $to])->whereNotIn('request_id', $ids)->delete();

        return $n;
    }

    /** Правка руководителя: своя группа (и вид ошибки системы) с пояснением; пустая группа — вернуть правила. */
    public function override(int $requestId, ?string $group, ?string $kind, ?string $note, User $by): void
    {
        $review = LossReview::query()->where('request_id', $requestId)->firstOrFail();
        $group = $group !== null && isset(self::GROUPS[$group]) ? $group : null;
        $review->forceFill([
            'manual_group' => $group,
            'manual_kind' => $group !== null && $kind !== null && isset(self::KINDS[$kind]) ? $kind : null,
            'manual_note' => $group !== null ? (trim((string) $note) ?: null) : null,
            'manual_by_user_id' => $group !== null ? $by->id : null,
            'manual_at' => $group !== null ? now() : null,
        ])->save();
    }

    /** Факты заявки для правил (и для показа «почему»). */
    public function facts(Request $r): array
    {
        $close = RequestStateChange::query()->where('request_id', $r->id)->where('to_status', RequestStatus::ClosedLost->value)->latest('id')->first();
        $auto = ClientNotificationSent::query()->where('request_id', $r->id)->whereNotNull('outgoing_email_message_id')->pluck('outgoing_email_message_id')->all();
        $ours = EmailMessage::withHistory()->withoutRawSource()->where('related_request_id', $r->id)
            ->where('direction', MailDirection::Outbound->value)->where('is_draft', false)->whereNull('supplier_inquiry_id')
            ->when($auto !== [], fn ($q) => $q->whereNotIn('id', $auto))->orderBy('sent_at')->get();
        $cleaner = app(\App\Services\Mail\EmailTextCleanerService::class);
        $ourTexts = $ours->map(fn ($m) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $cleaner->clientOwnText($m))), 0, 600))->all();
        $botTexts = \App\Models\MessengerMessage::query()->where('request_id', $r->id)->whereIn('kind', ['manager', 'live'])->whereNull('meta->event')
            ->pluck('text')->map(fn ($t) => trim(strip_tags((string) $t)))->all();
        $first = $r->email_message_id ? EmailMessage::withHistory()->withoutRawSource()->find($r->email_message_id) : null;
        $items = $r->items->where('is_active', true);
        $last = ClientContact::last($r);

        return [
            'reason' => $r->closed_lost_reason?->value ?? $r->closed_lost_reason,
            'comment' => (string) $r->closed_lost_comment,
            'closed_by_user' => $close?->by_user_id,
            'close_event' => $close?->event,
            'remainder' => str_starts_with((string) $r->subject, 'Остаток по ')
                || RequestStateChange::query()->where('request_id', $r->id)->where('event', 'created_partial_quote_remainder')->exists(),
            'items' => $items->count(),
            'matched' => $items->whereNotNull('catalog_item_id')->count(),
            'with_article' => $items->filter(fn ($i) => trim((string) $i->parsed_article) !== '')->count(),
            'asked' => $last !== null,
            'our_last' => $last ? mb_substr($last['text'], 0, 300) : null,
            'our_texts' => array_values(array_merge($ourTexts, $botTexts)),
            'client_first' => $first ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $cleaner->clientOwnText($first) ?: strip_tags((string) $first->body_html))), 0, 300) : null,
            'subject' => (string) $r->subject,
        ];
    }

    /**
     * Чистая часть: факты → группа, вид, доводы.
     *
     * @return array{group: string, kind: string, reasons: list<string>}
     */
    public static function decide(array $f): array
    {
        $reason = (string) ($f['reason'] ?? '');
        $comment = mb_strtolower((string) ($f['comment'] ?? ''));
        $ours = implode("\n", (array) ($f['our_texts'] ?? []));
        $refused = preg_match(self::REFUSAL, $ours) === 1 || preg_match(self::REFUSAL, $comment) === 1;
        $by = ($f['closed_by_user'] ?? null) === null ? 'закрыла система' : 'закрыл менеджер';
        $out = fn (string $g, string $k, array $why) => ['group' => $g, 'kind' => $k, 'reasons' => array_values(array_filter($why))];

        if (! empty($f['remainder'])) {
            return $out('system_error', 'remainder', ['Заявка-остаток по оплаченной заявке — позиции, вероятно, уже в КП или счёте под другим названием']);
        }
        $systemReasons = [
            ClosedLostReason::Duplicate->value => 'duplicate', ClosedLostReason::PostSaleCorrespondence->value => 'post_sale',
            ClosedLostReason::SupplierReply->value => 'supplier', ClosedLostReason::Spam->value => 'spam', ClosedLostReason::ParserNoContent->value => 'empty',
        ];
        if (isset($systemReasons[$reason])) {
            return $out('system_error', $systemReasons[$reason], ['Причина закрытия: «'.(ClosedLostReason::tryFrom($reason)?->label() ?? $reason).'»', $by]);
        }
        if ($reason === ClosedLostReason::ManualOther->value) {
            if (($f['items'] ?? 0) === 0 || preg_match('/не\s+заявк|переписк|бред|непонятн|дубл|ошибочн|календар/u', $comment)) {
                return $out('system_error', 'not_request', ['Закрыта как «прочее»: '.($comment !== '' ? '«'.$f['comment'].'»' : 'без позиций')]);
            }

            return $out('other', 'other', ['Закрыта как «прочее»'.($comment !== '' ? ': «'.$f['comment'].'»' : '')]);
        }
        if ($reason === ClosedLostReason::WeCantOffer->value) {
            return $out('honest_refusal', 'we_cant_offer', ['Причина закрытия: «не можем предложить»']);
        }
        if ($reason === ClosedLostReason::OffTopic->value) {
            return trim($ours) !== '' || $refused
                ? $out('honest_refusal', 'not_our_range', ['Мы ответили отказом, причина закрытия «не по теме» — по сути «не можем предложить»'])
                : $out('system_error', 'off_topic', ['Не по теме, клиенту не писали — заявки, вероятно, быть не должно']);
        }
        if (str_starts_with($reason, 'client_declined')) {
            return $out('client_declined', 'declined', ['Клиент отказался: «'.(ClosedLostReason::tryFrom($reason)?->label() ?? $reason).'»']);
        }
        if ($reason === ClosedLostReason::NoClientResponseToClarification->value) {
            if ($refused) {
                return $out('honest_refusal', 'not_our_range', ['Мы ответили отказом, а закрыта как «не ответил на уточнение»']);
            }
            if (empty($f['asked'])) {
                return $out('underwork', 'not_written', ['Клиенту ничего не писали, кроме автоответа, а закрыта как «не ответил на уточнение»', $by]);
            }
            if (preg_match(self::CATALOG_LINK, $ours)) {
                return $out('underwork', 'link_without_quote', ['Предложили товар ссылкой на сайт, КП с ценой и сроком не ушло']);
            }
            // Позиция есть в нашем каталоге — КП, вероятно, можно было дать вместе с вопросом. Артикул не из каталога
            // («DT-42H», «LINAK 365A12») — уточнение часто законно (поставщику нужно фото): только пометка.
            if (($f['matched'] ?? 0) > 0) {
                return $out('possible_underwork', 'known_item', [
                    'Подобрано в каталоге позиций: '.$f['matched'].' — вместо КП ушёл вопрос клиенту, КП, вероятно, можно было дать',
                ]);
            }
            if (($f['with_article'] ?? 0) > 0) {
                return $out('client_silent', 'silent_with_article', ['Спросили, хотя в запросе был артикул (не из каталога) — клиент не ответил', $by]);
            }

            return $out('client_silent', 'silent', ['Спросили по делу, клиент не ответил', $by]);
        }

        return $out('other', 'other', ['Причина закрытия: «'.(ClosedLostReason::tryFrom($reason)?->label() ?? $reason).'»']);
    }
}
