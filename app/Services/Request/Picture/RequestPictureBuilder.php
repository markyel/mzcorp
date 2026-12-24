<?php

namespace App\Services\Request\Picture;

use App\Models\EmailAttachment;
use App\Models\EmailMessage;
use App\Models\Invoice;
use App\Models\OutboundQuote;
use App\Models\Request;
use App\Models\RequestItem;
use App\Services\Mail\CitedOutboundQuoteRouter;
use App\Services\Mail\ClientReplySignal;
use App\Services\Quotes\QuoteCoverageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Картина заявки по правилам, без ИИ: позиции и работа по каждой (закрыта / ждём / добавилась), кто кому что должен,
 * документы, поставщики, переписка, расхождения письма ↔ система, хроника. Отправная точка для совета ИИ менеджеру —
 * ИИ не гадает по разрозненным письмам («Напомнить клиенту», когда КП должны мы).
 *
 * Правила выверены прототипом на заявках после 09.11.2026 (tools/plan-mockup/picture3.php): объединённые заявки —
 * часть этой, копии одного письма — одно письмо, автописьма — не ответ менеджера, версии документа — вместе.
 * Только чтение.
 */
class RequestPictureBuilder
{
    /** Меняется вместе со структурой картины — картины прошлой версии пересобираются. */
    public const VERSION = 5;

    public const WHO_CLIENT = 'client';
    public const WHO_WE = 'we';
    public const WHO_SUPPLIER = 'supplier';

    /** Работа по позиции не закончена — по ней кто-то кому-то должен. */
    public const OPEN_STATES = ['unmatched', 'matched', 'matched_noprice', 'supplier_price', 'chosen', 'waiting_supplier', 'ask_more'];

    private const CLOSED = ['closed_won', 'closed_lost'];

    /** @var array<string, string> */
    private array $supplierNames = [];

    public function __construct(
        private readonly CitedOutboundQuoteRouter $router,
        private readonly ClientReplySignal $signal,
        private readonly QuoteCoverageService $coverage,
        private readonly \App\Services\QuoteParts\PriceRefreshReadiness $readiness,
        private readonly \App\Services\Supplier\UnaskedSuppliers $unasked,
    ) {
    }

    public function build(Request $r): array
    {
        $r->loadMissing('assignedUser:id,name');
        $mergedIds = Request::query()->where('merged_into_id', $r->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = array_merge([$r->id], $mergedIds);
        $children = Request::query()->where('inheritance_parent_id', $r->id)->get(['id', 'internal_code', 'created_at', 'inheritance_role', 'status']);
        $parent = $r->inheritance_parent_id ? Request::query()->find($r->inheritance_parent_id, ['id', 'internal_code']) : null;
        $relIds = array_merge($ids, $children->pluck('id')->all(), $parent ? [$parent->id] : []);
        $codeOf = Request::query()->whereIn('id', $relIds)->pluck('internal_code', 'id')->all();

        $letters = $this->letters($r, $ids, $relIds, $codeOf);
        $header = $this->header($r, $mergedIds, $children, $parent, $letters, $ids);

        $items = RequestItem::query()->where('request_id', $r->id)->with('catalogItem')->orderBy('position')->get();
        $quotes = OutboundQuote::query()->whereIn('request_id', $ids)->orderBy('id')->get();
        $docLines = DB::table('outbound_quote_items as l')->join('outbound_quotes as q', 'q.id', '=', 'l.outbound_quote_id')->whereIn('q.request_id', $ids)
            ->get(['l.outbound_quote_id', 'l.matched_request_item_id', 'l.matched_catalog_item_id', 'l.raw_name', 'l.raw_article', 'l.quantity', 'l.unit_price', 'l.is_analog',
                'q.document_type', 'q.document_number', 'q.currency']);
        // Версии одного документа (тот же тип и номер) — в расчёт идёт последняя.
        $latestQuoteIds = $quotes->groupBy(fn ($q) => $q->getRawOriginal('document_type').'|'.$q->document_number)->map(fn ($g) => (int) $g->last()->id)->values()->all();
        $invoices = Invoice::query()->whereIn('request_id', $ids)->orderBy('id')->get();
        $asked = DB::table('supplier_inquiry_items as sii')->join('supplier_inquiries as si', 'si.id', '=', 'sii.supplier_inquiry_id')
            ->whereIn('si.related_request_id', $ids)->get(['sii.request_item_id', 'si.id as inq', 'si.supplier_name', 'si.supplier_email', 'si.created_at', 'si.reply_state']);
        $offers = DB::table('supplier_offers as so')->join('supplier_inquiry_items as sii', 'sii.id', '=', 'so.supplier_inquiry_item_id')
            ->join('supplier_inquiries as si', 'si.id', '=', 'so.supplier_inquiry_id')->whereIn('si.related_request_id', $ids)
            ->get(['sii.request_item_id', 'so.outcome', 'so.price', 'so.currency', 'so.created_at', 'so.refusal_reason', 'si.supplier_name', 'si.supplier_email']);
        $qpRfqs = DB::table('quoteparts_rfqs')->whereIn('request_id', $ids)->orderBy('id')->get(['tag', 'created_at', 'snapshot']);
        $qpOffers = DB::table('quoteparts_offers')->whereIn('request_id', $ids)->whereNull('ignored_at')
            // Внесённую вручную цену убрали — её не было.
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', \App\Models\QuotePartsOffer::STATUS_WITHDRAWN))
            ->get(['catalog_item_id', 'sku', 'supplier_name', 'price', 'currency', 'manual_price', 'created_at', 'kind', 'lead_time_days', 'rfq_tag', 'source_type']);

        // Сбор цен по артикулам заявки (готовность «Актуализации цен») и выбор поставщика: позиция без актуальной цены не
        // готова к КП, пока цены не собраны, поставщик не выбран и цена не актуализирована (01.12.2026, MZ2026-03680).
        $priceCollect = $this->priceCollect($items, $ids);
        $choices = app(\App\Services\Procurement\SupplierChoiceService::class)
            ->forKeys($items->map(fn ($i) => $i->catalog_item_id ?: ($i->quoteparts_code ? mb_strtoupper((string) $i->quoteparts_code) : null))->filter()->all())
            ->filter(fn ($ch) => $ch->chosen_at === null || $ch->chosen_at->gte(now()->subDays(\App\Services\QuoteParts\PriceRefreshReadiness::WINDOW_DAYS)));

        $ctx = compact('r', 'ids', 'parent', 'items', 'quotes', 'docLines', 'latestQuoteIds', 'invoices', 'asked', 'offers', 'qpRfqs', 'qpOffers', 'priceCollect', 'choices');
        $positions = $this->positions($ctx);
        $discrepancies = [];
        $duplicates = $this->duplicates($items, $positions, $discrepancies);
        $this->unmatchedLines($ctx, $positions, $discrepancies);
        $documents = $this->documents($quotes, $docLines, $invoices);
        $suppliers = $this->suppliers($asked, $offers, $qpRfqs, $qpOffers, $letters, $discrepancies);
        $this->documentDiscrepancies($r, $letters, $documents, $invoices, $discrepancies);

        return [
            'version' => self::VERSION,
            'request' => $header,
            'positions' => $positions,
            'duplicates' => $duplicates,
            'documents' => $documents,
            'suppliers' => $suppliers,
            'owed' => $this->owed($r, $positions, $documents, $invoices, $suppliers, $letters, $offers),
            'discrepancies' => array_values(array_unique($discrepancies)),
            'letters' => $letters,
            'chronicle' => $this->chronicle($r, $letters, $positions, $quotes, $invoices, $asked, $offers, $qpRfqs, $qpOffers),
        ];
    }

    // ── Шапка ─────────────────────────────────────────────────────────────────────────────────────────────────

    private function header(Request $r, array $mergedIds, Collection $children, ?Request $parent, array $letters, array $ids): array
    {
        $related = [];
        foreach (Request::query()->whereIn('id', $mergedIds)->get(['internal_code', 'merged_at']) as $x) {
            $related[] = ['code' => $x->internal_code, 'relation' => 'объединена в эту', 'at' => self::at($x->merged_at)];
        }
        if ($parent) {
            $related[] = ['code' => $parent->internal_code, 'relation' => 'родитель (эта — '.($r->inheritance_role ?: 'продолжение').')', 'at' => self::at($r->created_at)];
        }
        foreach ($children as $x) {
            $related[] = ['code' => $x->internal_code, 'relation' => 'продолжена в ('.($x->inheritance_role ?: 'продолжение').', '.($x->status?->label() ?? '').')', 'at' => self::at($x->created_at)];
        }
        // Клиент ссылается на наш КП / счёт из другой заявки (родитель не записан — MZ2026-03139: «по КП №374185»).
        $cited = [];
        foreach ($letters as $l) {
            if ($l['who'] === 'client' && preg_match_all('/(?:КП|предложени\p{L}*|сч[её]т\p{L}*|МЗ)[\s:№#-]*(\d{5,6})/iu', $l['snippet'].' '.$l['subject'], $mm)) {
                foreach (array_unique($mm[1]) as $no) {
                    $own = DB::table('outbound_quotes')->where('document_number', $no)->whereNotIn('request_id', $ids)->first(['request_id', 'document_type']);
                    if ($own && ! isset($cited[$no])) {
                        $cited[$no] = true;
                        $related[] = ['code' => Request::query()->whereKey($own->request_id)->value('internal_code'),
                            'relation' => 'клиент ссылается на '.(str_contains((string) $own->document_type, 'invoice') ? 'счёт' : 'КП').' №'.$no.' из этой заявки', 'at' => $l['at']];
                    }
                }
            }
        }

        return [
            'id' => $r->id,
            'code' => $r->internal_code,
            'subject' => $r->subject,
            'status' => $r->status?->value,
            'status_label' => $r->status?->label(),
            'channel' => $r->messenger_chat_id ? ($r->source ?: 'мессенджер') : 'почта',
            'client' => array_filter([
                'company' => $r->client_company, 'name' => $r->client_name, 'email' => $r->client_email, 'phone' => $r->client_phone,
                'organization' => $r->organization_id ? DB::table('organizations')->where('id', $r->organization_id)->value('name') : null,
            ], fn ($v) => $v !== null && $v !== ''),
            'manager' => $r->assignedUser?->name,
            'created_at' => self::at($r->created_at),
            'last_activity_at' => self::at($r->last_activity_at),
            'attention' => $r->attention_reason?->label(),
            'paused_until' => self::at($r->paused_until),
            'closed' => $r->closed_at ? trim(self::at($r->closed_at).' '.($r->closed_lost_reason ?? '').' '.($r->closed_lost_comment ?? '')) : null,
            'related' => $related,
        ];
    }

    // ── Переписка: эта заявка + объединённые + продолжения/родитель (помечены номером) + мессенджер ─────────────

    private function letters(Request $r, array $ids, array $relIds, array $codeOf): array
    {
        $autoIds = DB::table('client_notifications_sent')->whereIn('request_id', $ids)->whereNotNull('outgoing_email_message_id')
            ->pluck('outgoing_email_message_id')->map(fn ($id) => (int) $id)->all();
        $inq = DB::table('supplier_inquiries')->whereIn('related_request_id', $ids)->pluck('id')->all();
        $client = self::domain($r->client_email);
        $letters = [];
        $messages = EmailMessage::query()->where('is_draft', false)
            ->where(fn ($q) => $q->whereIn('related_request_id', $relIds)->orWhereIn('supplier_inquiry_id', $inq ?: [0]))
            ->orderBy('sent_at')->orderBy('id')->get();
        foreach ($messages as $m) {
            $to = collect($m->to_recipients ?? [])->pluck('email')->map(fn ($e) => mb_strtolower(trim((string) $e)))->filter()->all();
            if ($m->getRawOriginal('direction') === 'outbound') {
                $external = array_values(array_filter($to, fn ($e) => ! self::isOurs($e)));
                if ($external === []) {
                    continue; // внутренняя пересылка (info@ → менеджеру)
                }
                $who = in_array((int) $m->id, $autoIds, true) ? 'auto'
                    : ($m->supplier_inquiry_id || ($client !== '' && ! in_array($client, array_map([self::class, 'domain'], $external), true)) ? 'we_supplier' : 'we_client');
            } else {
                if (self::isOurs($m->from_email)) {
                    continue;
                }
                $external = [];
                $who = $this->signal->isSupplierLetter($m) ? 'supplier' : (self::domain($m->from_email) === $client ? 'client' : 'other');
            }
            $text = trim((string) preg_replace('/\s+/u', ' ', $this->router->ownBodyText($m)));
            // Без картинок подписи (иконки, фото отправителя) — иначе «прислал 3 фото» (MZ2026-03752).
            $files = EmailAttachment::query()->where('email_message_id', $m->id)->where('is_inline', false)
                ->where('filename', 'not like', 'mylift-%')->get(['filename', 'mime_type', 'size_bytes', 'is_inline', 'content_id'])
                ->reject(fn ($a) => EmailAttachment::isSignatureImage($a))->pluck('filename')->all();
            $req = in_array((int) $m->related_request_id, $ids, true) || $m->supplier_inquiry_id ? null : ($codeOf[$m->related_request_id] ?? null);
            // Скрытая копия чужой переписки: входящее, где среди «Кому» и «Копии» нет нашего адреса. Unisystem шлёт наш
            // запрос своим поставщикам (Fermator, Sicor) с нами в скрытой копии — его «пришлите цену» не вопрос нам
            // (MZ2026-04054/04061/04130, сверка 04.12.2026).
            $addressed = collect(array_merge((array) ($m->to_recipients ?? []), (array) ($m->cc_recipients ?? [])))->pluck('email')->filter();
            $blind = $m->getRawOriginal('direction') !== 'outbound' && $addressed->isNotEmpty()
                && ! $addressed->contains(fn ($e) => self::isOurs((string) $e));
            // Подтверждение «письмо получено, принято в работу» — автоответ, не ответ менеджера.
            if ($who === 'we_client' && preg_match('/принято в работу|приняли его в работу|Номер вашей заявки/iu', mb_substr($text, 0, 400))) {
                $who = 'auto';
            }
            // Копии одного письма (входящее и копия в ящике менеджера; копия без текста, с одними вложениями) — одно
            // письмо: та же сторона в пределах 10 минут, тот же текст или у одной из копий текста нет.
            $copyOf = null;
            for ($k = count($letters) - 1; $k >= 0 && abs(Carbon::parse($letters[$k]['at'])->diffInMinutes($m->sent_at)) <= 10; $k--) {
                if ($letters[$k]['who'] === $who && $letters[$k]['request'] === $req
                    && ($text === '' || $letters[$k]['snippet'] === '' || mb_substr($letters[$k]['snippet'], 0, 300) === mb_substr($text, 0, 300))) {
                    $copyOf = $k;

                    break;
                }
            }
            if ($copyOf !== null) {
                if ($letters[$copyOf]['snippet'] === '') {
                    $letters[$copyOf]['snippet'] = mb_substr($text, 0, 900);
                }
                $letters[$copyOf]['files'] = array_values(array_unique(array_merge($letters[$copyOf]['files'], $files)));
                $letters[$copyOf]['copies']++;
                $letters[$copyOf]['blind'] = ($letters[$copyOf]['blind'] ?? false) && $blind;
                $letters[$copyOf]['origin'] = $letters[$copyOf]['origin'] || (int) $m->id === (int) $r->email_message_id;

                continue;
            }
            $letters[] = ['id' => (int) $m->id, 'at' => self::at($m->sent_at), 'who' => $who, 'from' => mb_strtolower((string) $m->from_email), 'to' => $external,
                'subject' => (string) $m->subject, 'snippet' => mb_substr($text, 0, 900), 'files' => $files, 'request' => $req, 'copies' => 1,
                'origin' => (int) $m->id === (int) $r->email_message_id, 'channel' => 'почта', 'blind' => $blind];
        }
        // Мессенджер (заявки из ботов Telegram/MAX): сообщения чата по этой заявке, без служебных сообщений бота.
        if ($r->messenger_chat_id) {
            // Сообщения чата без заявки — этой, но только до следующей заявки из того же чата: у клиента один долгий чат
            // на много заявок (MZ2026-03269 от 26.11 получила «M00706, M32149» от 01.12 — проверки цен и корзину
            // следующей заявки MZ2026-03726 — и шаг «уточнить, нужны ли они»).
            $nextInChat = Request::query()->where('messenger_chat_id', $r->messenger_chat_id)->where('created_at', '>', $r->created_at)->min('created_at');
            $until = collect([$r->closed_at, $nextInChat ? Carbon::parse($nextInChat) : null])->filter()->min() ?? now();
            $chat = DB::table('messenger_messages')->where(fn ($q) => $q->whereIn('request_id', $ids)
                ->orWhere(fn ($q) => $q->whereNull('request_id')->where('messenger_chat_id', $r->messenger_chat_id)
                    ->where('created_at', '>=', $r->created_at->copy()->subHour())->where('created_at', '<', $until)))
                ->whereNotIn('kind', ['start', 'callback', 'bot'])->orderBy('created_at')->get(['id', 'request_id', 'direction', 'kind', 'text', 'created_at']);
            foreach ($chat as $mm) {
                // После заявки один артикул без заявки — клиент узнаёт цену у бота, а не пишет по заявке.
                if ($mm->request_id === null && Carbon::parse($mm->created_at)->gt($r->created_at)
                    && preg_match('/^\s*(?:артикул:?\s*)?[MМ]\d{4,6}(?:\s+\d+)?\s*$/iu', (string) $mm->text) === 1) {
                    continue;
                }
                $letters[] = ['id' => 'm'.$mm->id, 'at' => self::at($mm->created_at), 'who' => in_array($mm->direction, ['in', 'inbound'], true) ? 'client' : 'we_client',
                    'from' => $r->source ?: 'мессенджер', 'to' => [], 'subject' => '',
                    'snippet' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $mm->text)).($mm->kind && $mm->kind !== 'text' ? ' ['.$mm->kind.']' : ''), 0, 900),
                    'files' => [], 'request' => null, 'copies' => 1, 'origin' => false, 'channel' => $r->source ?: 'мессенджер'];
            }
            usort($letters, fn ($a, $b) => strcmp($a['at'], $b['at']));
        }

        return $letters;
    }

    // ── Позиции: происхождение, количество в документах, поставщики, состояние работы ─────────────────────────

    private function positions(array $c): array
    {
        $r = $c['r'];
        $marks = $this->coverage->itemMarks($r);
        $merges = DB::table('request_state_changes')->where('request_id', $r->id)->where('event', 'merge_from')->get(['created_at', 'comment']);
        $links = DB::table('request_item_links as k')->join('request_items as ch', 'ch.id', '=', 'k.child_item_id')->join('requests as cr', 'cr.id', '=', 'ch.request_id')
            ->whereIn('k.parent_item_id', $c['items']->pluck('id'))->where('k.is_active', true)
            ->get(['k.parent_item_id', 'ch.parsed_qty as child_qty', 'cr.internal_code', 'ch.position']);
        $paidNumbers = $c['invoices']->whereNotNull('paid_at')->whereNull('cancelled_at')->pluck('invoice_number')->map(fn ($n) => (string) $n)->all();
        $letterAt = EmailMessage::query()->whereIn('id', $c['items']->pluck('source_email_message_id')->filter()->unique())->pluck('sent_at', 'id');

        $out = [];
        foreach ($c['items'] as $it) {
            $merge = $merges->first(fn ($mg) => abs(Carbon::parse($mg->created_at)->diffInSeconds($it->created_at)) < 120);
            [$kind, $originText] = match (true) {
                $it->data_source === 'manual' => ['manual', 'добавлена менеджером'],
                // Заявку из Max / Telegram заводит бот вместе с позициями — это первое сообщение, а не дописанное позже
                // (MZ2026-03726: рассказ «позиции из письма не завелись, клиент сам добавил в чате»).
                $it->data_source === 'bot' && $r->messenger_chat_id && $r->created_at && abs($r->created_at->diffInSeconds($it->created_at)) <= 600
                    => ['first_letter', 'из первого сообщения в чате'],
                $it->data_source === 'bot' => ['bot', 'добавил клиент в чате'],
                in_array($it->data_source, ['inherited_from_parent', 'successor_from_parent'], true) => ['inherited', $c['parent'] ? 'перешла из заявки '.$c['parent']->internal_code : 'перешла из другой заявки'],
                in_array($it->data_source, ['own_quote_seed', 'cited_quote', 'retro_quote'], true) => ['own_quote', 'из нашего КП'],
                in_array($it->data_source, ['retro_invoice', 'outbound_invoice'], true) => ['own_invoice', 'из нашего счёта'],
                $merge !== null => ['merge', 'при объединении заявок'.($merge->comment ? ' ('.mb_substr((string) $merge->comment, 0, 80).')' : '')],
                (int) $it->source_email_message_id === (int) $r->email_message_id || $it->source_email_message_id === null => ['first_letter', 'из первого письма'],
                default => ['client_letter', 'из письма клиента'],
            };
            $originAt = $kind === 'client_letter' ? self::at($letterAt[$it->source_email_message_id] ?? $it->created_at) : self::at($it->created_at);

            $lines = $this->itemLines($it, $c);
            $kp = $lines->filter(fn ($l) => ! str_contains((string) $l->document_type, 'invoice'));
            $inv = $lines->filter(fn ($l) => str_contains((string) $l->document_type, 'invoice'));
            $mark = $marks[$it->id] ?? null;
            $itemOffers = $c['offers']->where('request_item_id', $it->id);
            // Цена QuoteParts — по карточке или по коду QuoteParts позиции: у новой позиции без карточки цена приходит на её
            // T-код (MZ2026-03532: цена YuanQi есть, а позиция числилась «не подобрана»).
            $qpCode = $it->quoteparts_code ? mb_strtoupper((string) $it->quoteparts_code) : null;
            $itemQp = $c['qpOffers']->filter(fn ($o) => ($it->catalog_item_id && (int) $o->catalog_item_id === (int) $it->catalog_item_id)
                || ($qpCode !== null && mb_strtoupper((string) $o->sku) === $qpCode));
            $itemAsked = $c['asked']->where('request_item_id', $it->id);
            $skuKey = $it->catalogItem?->sku ? mb_strtoupper((string) $it->catalogItem->sku) : $qpCode;
            $collect = $skuKey !== null ? ($c['priceCollect'][$skuKey] ?? null) : null;
            $choice = $c['choices']->get($it->catalog_item_id ?: $qpCode);
            [$state, $label] = match (true) {
                // Строка из ответа клиента, предложенная менеджеру (RequestItemPersister) — не убрана, а ждёт решения.
                ! $it->is_active && $it->suggestion_status === 'pending' => ['suggested', 'предложена, ждёт решения менеджера'],
                ! $it->is_active => ['removed', 'убрана'],
                $inv->contains(fn ($l) => in_array((string) $l->document_number, $paidNumbers, true)) => ['paid', 'оплачена'],
                $inv->isNotEmpty() => ['invoiced', 'в счёте'],
                ($mark['state'] ?? null) === QuoteCoverageService::MARK_QUOTED || $kp->isNotEmpty() => ['quoted', 'в КП'],
                ($mark['state'] ?? null) === QuoteCoverageService::MARK_SPARE => ['quoted', 'в КП, видимо заменой'],
                ($mark['state'] ?? null) === QuoteCoverageService::MARK_RESOLVED => ['resolved', 'закрыта без КП'.(($mark['label'] ?? null) ? ': '.$mark['label'] : '')],
                ($mark['state'] ?? null) === QuoteCoverageService::MARK_DEFERRED => ['deferred', 'ответим позже'],
                // Цена в каталоге актуальна — к КП готова (собранные цены уже приняты в каталог).
                $it->catalogItem?->is_price_actual && (float) $it->catalogItem->price > 0 => ['matched', 'подобрана, цена актуальна — к КП готова'],
                $choice !== null => ['chosen', 'поставщик выбран — актуализировать цену'],
                // Цен нет, а срок сбора вышел или все спрошенные отказали — ждать некого: дозапросить других поставщиков
                // (MZ2026-02155: «ответили 0 из 1, ждём до 20.11» висело «Ждать поставщика» 11 дней).
                $collect !== null && $collect['offered'] === 0 && ($collect['overdue'] || $collect['all_declined'])
                    => ['ask_more', ''], // слова — ниже, с числом неспрошенных
                $collect !== null && ! $collect['ready'] => ['waiting_supplier', 'собираем цены: ответили '.$collect['offered'].' из '.$collect['asked'].', ждём до '.$collect['until']],
                $itemOffers->where('outcome', 'quoted')->isNotEmpty() || $itemQp->isNotEmpty() => ['supplier_price', 'цены собраны — выбрать поставщика'],
                $itemAsked->isNotEmpty() || ($c['qpRfqs']->isNotEmpty() && ($it->catalog_item_id || $qpCode)) => ['waiting_supplier', 'ждём цену поставщика'],
                $it->catalog_item_id !== null => ['matched_noprice', 'подобрана, актуальной цены нет'],
                default => ['unmatched', 'не подобрана, КП нет'],
            };
            $left = null;
            if ($state === 'ask_more') {
                $left = $this->unasked->forItem($it, $collect['asked_keys'], $itemAsked->pluck('supplier_email')->all());
                $label = self::askMoreLabel($collect, $left);
            }

            $inDocs = [];
            foreach ($kp->groupBy('document_number') as $no => $g) {
                $inDocs[] = ['type' => 'КП', 'number' => (string) $no, 'qty' => (float) $g->sum('quantity'), 'price' => (float) $g->first()->unit_price,
                    'currency' => $g->first()->currency, 'analog' => (bool) $g->contains('is_analog', true)];
            }
            foreach ($inv->groupBy('document_number') as $no => $g) {
                $inDocs[] = ['type' => 'счёт', 'number' => (string) $no, 'qty' => (float) $g->sum('quantity'), 'price' => (float) $g->first()->unit_price,
                    'currency' => $g->first()->currency, 'analog' => (bool) $g->contains('is_analog', true)];
            }
            $need = collect((array) ($it->identification_coverage['hints'] ?? []));
            $ci = $it->catalogItem;
            $out[] = [
                'id' => (int) $it->id,
                'n' => (int) $it->position,
                'name' => (string) $it->parsed_name,
                'article' => $it->parsed_article,
                'brand' => $it->parsed_brand,
                'qty' => (float) $it->parsed_qty,
                'unit' => (string) ($it->parsed_unit ?: 'шт.'),
                'active' => (bool) $it->is_active,
                'origin' => ['kind' => $kind, 'text' => $originText, 'at' => $originAt],
                'added_later' => in_array($kind, ['client_letter', 'manual', 'bot', 'merge'], true),
                'catalog' => $ci ? ['sku' => $ci->sku, 'name' => $ci->name] : null,
                'state' => $state,
                'state_label' => $label,
                // «Дозапросить»: сколько подходящих ещё не спросили; все спрошенные отказали и больше некого — no_offer.
                'unasked' => $left !== null && $left['known'] ? $left['left'] : null,
                'no_offer' => $left !== null && self::nobodyLeft($collect, $left),
                'in_documents' => $inDocs,
                'continued_in' => $links->where('parent_item_id', $it->id)->map(fn ($k) => ['code' => $k->internal_code, 'position' => (int) $k->position, 'qty' => (float) $k->child_qty])->values()->all(),
                'asked' => $itemAsked->map(fn ($a) => ['supplier' => $this->supplierName($a->supplier_name, $a->supplier_email), 'at' => self::at($a->created_at)])->values()
                    ->merge($it->catalog_item_id || $qpCode ? $c['qpRfqs']->map(fn ($q) => ['supplier' => 'QuoteParts '.$q->tag, 'at' => self::at($q->created_at)]) : [])->values()->all(),
                'prices' => $itemOffers->map(fn ($o) => ['supplier' => $this->supplierName($o->supplier_name, $o->supplier_email), 'at' => self::at($o->created_at),
                    'price' => $o->outcome === 'quoted' ? (float) $o->price : null, 'currency' => $o->currency,
                    'refused' => $o->outcome !== 'quoted', 'reason' => $o->refusal_reason])->values()
                    ->merge($itemQp->map(fn ($o) => ['supplier' => (string) $o->supplier_name, 'at' => self::at($o->created_at), 'price' => (float) ($o->manual_price ?? $o->price),
                        'currency' => $o->currency, 'refused' => false, 'reason' => null, 'kind' => $o->kind, 'lead_days' => $o->lead_time_days]))->values()->all(),
                'identification' => $need->isEmpty() ? null : [
                    'known' => $need->where('status', 'known')->map(fn ($h) => $h['label'].': '.$h['value'])->values()->all(),
                    'missing' => $need->whereIn('status', ['missing', 'partial'])->pluck('label')->values()->all(),
                ],
                'flags' => [],
            ];
        }

        return $out;
    }

    /** Строки последних версий документов, относящиеся к позиции: привязка, та же карточка каталога или наш артикул. */
    private function itemLines(RequestItem $it, array $c): Collection
    {
        $sku = $it->catalogItem?->sku ? mb_strtoupper((string) $it->catalogItem->sku) : null;

        return $c['docLines']->filter(fn ($l) => in_array((int) $l->outbound_quote_id, $c['latestQuoteIds'], true) && ((int) $l->matched_request_item_id === (int) $it->id
            || ($it->catalog_item_id && (int) $l->matched_catalog_item_id === (int) $it->catalog_item_id)
            || ($sku !== null && self::lineSku($l) === $sku)));
    }

    // ── Дубли позиций и непривязанные строки документов ─────────────────────────────────────────────────────

    private function duplicates(Collection $items, array &$positions, array &$discrepancies): array
    {
        $active = $items->where('is_active', true)->values();
        $group = [];
        foreach ($active as $i => $a) {
            foreach ($active as $j => $b) {
                if ($j > $i && ! isset($group[$b->id]) && self::sameItem($a, $b)) {
                    $group[$b->id] = $group[$a->id] ?? $a->id;
                }
            }
        }
        $byHead = [];
        foreach ($group as $dupId => $headId) {
            $byHead[$headId][] = $dupId;
        }
        $pos = fn ($id) => (int) $items->firstWhere('id', $id)?->position;
        $out = [];
        foreach ($byHead as $headId => $dups) {
            foreach ($positions as &$p) {
                if (in_array($p['id'], $dups, true)) {
                    $p['flags'][] = 'похоже на дубль позиции '.$pos($headId);
                }
            }
            unset($p);
            $out[] = ['position' => $pos($headId), 'duplicates' => array_map($pos, $dups)];
            $discrepancies[] = (count($dups) === 1 ? 'Позиция '.$pos($dups[0]).' похожа на дубль' : 'Позиции '.implode(', ', array_map($pos, $dups)).' похожи на дубли').' позиции '.$pos($headId);
        }

        return $out;
    }

    private function unmatchedLines(array $c, array &$positions, array &$discrepancies): void
    {
        // Строка, совпавшая с позицией по карточке каталога или нашему артикулу, — не «без позиции».
        $covered = $c['items']->flatMap(fn ($it) => $this->itemLines($it, $c)->keys())->unique()->all();
        $unmatched = $c['docLines']->filter(fn ($l, $key) => in_array((int) $l->outbound_quote_id, $c['latestQuoteIds'], true) && $l->matched_request_item_id === null
            && ! in_array($key, $covered, true));
        foreach ($unmatched as $l) {
            $codes = self::codesOf($l->raw_name.' '.$l->raw_article);
            if ($codes === []) {
                continue;
            }
            $doc = str_contains((string) $l->document_type, 'invoice') ? 'счёт' : 'КП';
            $similar = $c['items']->where('is_active', true)->filter(fn ($it) => array_intersect($codes, self::codesOf($it->parsed_name.' '.$it->parsed_article)) !== []);
            if ($similar->isEmpty()) {
                continue;
            }
            $discrepancies[] = ($doc === 'счёт' ? 'Счёт' : 'КП').' №'.$l->document_number.': строка «'.mb_substr((string) $l->raw_name, 0, 60).'» не привязана к позиции, похожа на '
                .($similar->count() === 1 ? 'позицию ' : 'позиции ').$similar->pluck('position')->implode(', ');
            // Позиция без документов, похожая на непривязанную строку, видимо, уже в документе — КП по ней не «должны».
            foreach ($positions as &$p) {
                if (! $similar->contains('id', $p['id']) || $p['in_documents'] !== []) {
                    continue;
                }
                $p['flags'] = array_values(array_unique([...$p['flags'], 'вероятно в '.($doc === 'счёт' ? 'счёте' : 'КП').' №'.$l->document_number.' (строка не привязана)']));
                if ($doc === 'счёт' && in_array($p['state'], [...self::OPEN_STATES, 'quoted_probably'], true)) {
                    [$p['state'], $p['state_label']] = ['invoiced_probably', 'вероятно в счёте (строка не привязана)'];
                } elseif (in_array($p['state'], self::OPEN_STATES, true)) {
                    [$p['state'], $p['state_label']] = ['quoted_probably', 'вероятно в КП (строка не привязана)'];
                }
            }
            unset($p);
        }
    }

    // ── Документы (версии вместе) ─────────────────────────────────────────────────────────────────────────

    private function documents(Collection $quotes, Collection $docLines, Collection $invoices): array
    {
        $out = [];
        foreach ($quotes->groupBy(fn ($q) => $q->getRawOriginal('document_type').'|'.$q->document_number) as $g) {
            $last = $g->last();
            $lines = $docLines->where('outbound_quote_id', $last->id);
            $isInvoice = str_contains((string) $last->getRawOriginal('document_type'), 'invoice');
            $invoice = $isInvoice ? $invoices->first(fn ($i) => (string) $i->invoice_number === (string) $last->document_number) : null;
            $out[] = [
                'type' => $isInvoice ? 'счёт' : 'КП',
                'number' => (string) $last->document_number,
                'at' => self::at($last->created_at),
                'total' => (float) $last->total_amount,
                'currency' => $last->currency,
                'lines' => $lines->count(),
                'unmatched_lines' => $lines->whereNull('matched_request_item_id')->count(),
                'versions' => $g->count(),
                'payment' => $invoice ? self::payment($invoice) : null,
            ];
        }
        // Счета, заведённые без нашего письма с документом (оплата из 1С) — тоже документы заявки.
        $numbers = array_column($out, 'number');
        foreach ($invoices as $i) {
            if (! in_array((string) $i->invoice_number, $numbers, true)) {
                $out[] = ['type' => 'счёт', 'number' => (string) $i->invoice_number, 'at' => self::at($i->issued_at ?? $i->created_at), 'total' => (float) $i->amount_snapshot,
                    'currency' => null, 'lines' => null, 'unmatched_lines' => null, 'versions' => 1, 'payment' => self::payment($i)];
            }
        }

        return $out;
    }

    private static function payment(Invoice $i): array
    {
        return [
            'state' => $i->cancelled_at ? 'cancelled' : ($i->paid_at ? 'paid' : ($i->partially_paid_at ? 'partial' : 'unpaid')),
            'at' => self::at($i->paid_at ?? $i->partially_paid_at ?? $i->cancelled_at),
            'expires_at' => self::at($i->expires_at),
        ];
    }

    // ── Поставщики: записи о запросах + QuoteParts; переписка без записи — расхождение ─────────────────────────

    private function suppliers(Collection $asked, Collection $offers, Collection $qpRfqs, Collection $qpOffers, array $letters, array &$discrepancies): array
    {
        $out = [];
        foreach ($asked->groupBy('inq') as $g) {
            $a = $g->first();
            $email = mb_strtolower((string) $a->supplier_email);
            $replies = $offers->filter(fn ($o) => mb_strtolower((string) $o->supplier_email) === $email);
            $out[] = [
                'who' => $this->supplierName($a->supplier_name, $a->supplier_email),
                'email' => $email,
                'channel' => 'письмо',
                'asked_at' => self::at($a->created_at),
                'positions' => $g->pluck('request_item_id')->unique()->count(),
                'prices' => $replies->where('outcome', 'quoted')->count(),
                'refusals' => $replies->where('outcome', '!=', 'quoted')->count(),
                'replied' => $replies->isNotEmpty() || in_array($a->reply_state, ['replied', 'answered', 'quoted'], true),
                'last_reply_at' => self::at($replies->max('created_at')),
            ];
        }
        foreach ($qpRfqs as $q) {
            $snapshot = json_decode((string) $q->snapshot, true);
            $n = $qpOffers->where('rfq_tag', $q->tag)->count();
            $out[] = [
                'who' => 'QuoteParts '.$q->tag,
                'email' => null,
                'channel' => 'QuoteParts',
                'asked_at' => self::at($q->created_at),
                'positions' => collect((array) ($snapshot['suppliers'] ?? []))->flatMap(fn ($sp) => array_column((array) ($sp['lines'] ?? []), 'code'))->unique()->count(),
                'prices' => $n,
                'refusals' => 0,
                'replied' => $n > 0,
                'last_reply_at' => self::at($qpOffers->where('rfq_tag', $q->tag)->max('created_at')),
            ];
        }
        // Переписка с адресом поставщика без записи о запросе: запрос ушёл мимо системы — цены не видны.
        $known = array_filter(array_column($out, 'email'));
        $byAddr = [];
        foreach ($letters as $l) {
            if ($l['request'] !== null) {
                continue;
            }
            if ($l['who'] === 'we_supplier') {
                foreach ($l['to'] as $e) {
                    $byAddr[$e]['out'][] = $l['at'];
                }
            } elseif (in_array($l['who'], ['supplier', 'other'], true)) {
                $byAddr[$l['from']]['in'][] = $l['at'];
            }
        }
        foreach ($byAddr as $addr => $t) {
            if (in_array($addr, $known, true) || str_contains($addr, 'quoteparts') || ! isset($t['out'])) {
                continue;
            }
            $out[] = ['who' => $addr, 'email' => $addr, 'channel' => 'письма без записи о запросе', 'asked_at' => $t['out'][0], 'positions' => null,
                'prices' => null, 'refusals' => null, 'replied' => isset($t['in']), 'last_reply_at' => isset($t['in']) ? end($t['in']) : null];
            $discrepancies[] = 'Переписка с '.$addr.' ('.count($t['out']).' наших, '.count($t['in'] ?? []).' от них) — в системе нет записи о запросе цены';
        }

        return $out;
    }

    // ── Расхождения документы ↔ статус ↔ письма ───────────────────────────────────────────────────────────────

    private function documentDiscrepancies(Request $r, array $letters, array $documents, Collection $invoices, array &$discrepancies): void
    {
        $st = $r->status?->value;
        $have = array_column($documents, 'number');
        // Наше сообщение называет КП/счёт («Предложение МЗ-373130»), которого у заявки нет (мессенджер, MZ2026-00881).
        foreach ($letters as $l) {
            if ($l['who'] !== 'we_client' || ! preg_match_all('/(Предложение|Сч[её]т)\s+МЗ-(\d{5,6})/u', $l['snippet'].' '.implode(' ', $l['files']), $mm, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($mm as $m) {
                if (in_array($m[2], $have, true)) {
                    continue;
                }
                $have[] = $m[2];
                $elsewhere = DB::table('outbound_quotes as q')->join('requests as rr', 'rr.id', '=', 'q.request_id')->where('q.document_number', $m[2])->value('rr.internal_code');
                $discrepancies[] = ($m[1] === 'Предложение' ? 'КП' : 'Счёт').' №'.$m[2].' отправлен клиенту '.self::human($l['at']).' ('.$l['channel'].'), а у заявки его нет'
                    .($elsewhere ? ' — он привязан к '.$elsewhere : ' — в системе не найден');
            }
        }
        $hasKp = in_array('КП', array_column($documents, 'type'), true);
        if (in_array($st, ['quoted', 'partially_quoted', 'under_review'], true) && ! $hasKp) {
            $discrepancies[] = 'Статус «'.$r->status->label().'», но КП в системе нет';
        }
        if ($st === 'invoiced' && $invoices->whereNull('cancelled_at')->isEmpty()) {
            $discrepancies[] = 'Статус «'.$r->status->label().'», но счёта в системе нет';
        }
    }

    // ── Кто кому что должен (правила; вопросы и утверждения из текста писем — этап ИИ) ─────────────────────────

    /**
     * Сбор цен по артикулам заявки (PriceRefreshReadiness): спросили / ответили, готов ли сбор, до какого числа ждём.
     * Запросы окна — этой заявки и любые, где встречается её артикул (цену могли собирать в другой заявке).
     *
     * @return array<string, array{asked: int, offered: int, ready: bool, until: string, overdue: bool, all_declined: bool, asked_keys: list<string>}>
     */
    private function priceCollect(Collection $items, array $ids): array
    {
        $skus = $items->filter(fn ($i) => $i->is_active)
            ->map(fn ($i) => $i->catalogItem?->sku ? mb_strtoupper((string) $i->catalogItem->sku) : ($i->quoteparts_code ? mb_strtoupper((string) $i->quoteparts_code) : null))
            ->filter()->unique()->values();
        if ($skus->isEmpty()) {
            return [];
        }
        $rfqs = \App\Models\QuotePartsRfq::query()->where('created_at', '>=', now()->subDays(\App\Services\QuoteParts\PriceRefreshReadiness::WINDOW_DAYS))
            ->where(function ($q) use ($ids, $skus) {
                $q->whereIn('request_id', $ids);
                foreach ($skus as $sku) {
                    $q->orWhereRaw('snapshot::text ilike ?', ['%'.$sku.'%']);
                }
            })->get(['id', 'tag', 'snapshot', 'created_at']);
        $out = [];
        foreach ($this->readiness->stats($rfqs) as $sku => $st) {
            $sku = mb_strtoupper((string) $sku);
            if ($skus->contains($sku)) {
                $out[$sku] = ['asked' => count($st['asked']), 'offered' => count($st['offered']), 'ready' => $this->readiness->isReady($st),
                    'until' => $this->readiness->waitUntil($st['requested_at'])->format('d.m'),
                    'overdue' => now()->gt($this->readiness->waitUntil($st['requested_at'])),
                    'all_declined' => $st['asked'] !== [] && array_diff($st['asked'], $st['declined'] ?? []) === [],
                    'asked_keys' => array_map('strval', $st['asked'])];
            }
        }

        return $out;
    }

    /**
     * Менеджер занялся заявкой дальше проверки позиций: написал клиенту сам (не автописьмо и не уведомление бота) или
     * запросил цены. Номер 1С — событием onec_number_set.
     *
     * @param  list<array<string, mixed>>  $letters
     * @param  list<array<string, mixed>>  $suppliers
     */
    public static function movedOn(string $createdAt, array $letters, array $suppliers): bool
    {
        foreach ($letters as $l) {
            if (($l['who'] ?? '') === 'we_client' && ($l['request'] ?? null) === null && (string) ($l['at'] ?? '') > $createdAt
                && ! str_ends_with((string) ($l['snippet'] ?? ''), '[notify]')) {
                return true;
            }
        }
        foreach ($suppliers as $s) {
            if ((string) ($s['asked_at'] ?? '') > $createdAt) {
                return true;
            }
        }

        return false;
    }

    /**
     * Отказали все спрошенные, а подходящие поставщики кончились — «не можем предложить» (решение заказчика 17.12.2026).
     * Молчат — не отказ; подходящих система не знает — тоже не «кончились».
     *
     * @param  array{all_declined: bool}  $collect
     * @param  array{known: bool, left: int}  $left
     */
    public static function nobodyLeft(array $collect, array $left): bool
    {
        return $collect['all_declined'] && $left['known'] && $left['left'] === 0;
    }

    /** «цен нет: ответили 0 из 1, срок вышел 24.11 — дозапросить поставщиков (подходящих не спрашивали ещё 17)». */
    public static function askMoreLabel(array $collect, array $left): string
    {
        $why = 'цен нет: '.($collect['all_declined'] ? 'отказали все спрошенные ('.$collect['asked'].')' : 'ответили 0 из '.$collect['asked'].', срок вышел '.$collect['until']);

        return $why.match (true) {
            self::nobodyLeft($collect, $left) => ', других подходящих поставщиков нет — не можем предложить',
            $left['known'] && $left['left'] === 0 => ' — напомнить им: других подходящих поставщиков нет',
            $left['known'] => ' — дозапросить поставщиков (подходящих не спрашивали ещё '.$left['left'].')',
            default => ' — дозапросить поставщиков',
        };
    }

    /** Что нужно, чтобы опознать позицию: данные от клиента или (артикул есть) цена у поставщиков. */
    public static function identifyNeed(array $p): string
    {
        $missing = (array) ($p['identification']['missing'] ?? []);
        if (trim((string) ($p['article'] ?? '')) === '' && $missing !== []) {
            return 'нужны данные от клиента: '.implode(', ', array_slice($missing, 0, 3));
        }

        return trim((string) ($p['article'] ?? '')) !== '' ? 'артикул '.$p['article'].' — цена у поставщиков' : 'подобрать по описанию';
    }

    private function owed(Request $r, array $positions, array $documents, Collection $invoices, array $suppliers, array $letters, Collection $offers): array
    {
        $st = $r->status?->value;
        if (in_array($st, self::CLOSED, true) || $r->merged_into_id) {
            return [];
        }
        $out = [];
        $nums = fn (array $ps) => implode(', ', array_map(fn ($p) => $p['n'], $ps));
        $since = fn (array $ps) => min(array_map(fn ($p) => $p['origin']['at'] ?? '', $ps));

        // Новая заявка: сначала менеджер проверяет состав и подбор (что заведено из письма, к каким карточкам каталога
        // привязано) — от этого зависят КП, цены и вся картина (решение заказчика 01.12.2026, особенно запросы с
        // M-артикулами). Снимается кнопкой «Позиции проверены» (событие items_checked), первым КП / счётом — или когда
        // менеджер уже пошёл дальше (movedOn): кнопку почти не жмут, и совет висел поверх сделанного (114 из 139, 17.12.2026).
        $checkSince = Carbon::parse((string) config('services.request_picture.check_items_since', '2026-12-01 16:09'));
        if ($documents === [] && $r->created_at !== null && $r->created_at->gte($checkSince)
            && ! DB::table('request_state_changes')->where('request_id', $r->id)->whereIn('event', ['items_checked', 'onec_number_set'])->exists()
            && ! self::movedOn((string) self::at($r->created_at), $letters, $suppliers)) {
            $active = array_values(array_filter($positions, fn ($p) => $p['active']));
            $out[] = ['key' => 'check', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT,
                'what' => $active !== [] ? 'проверить позиции и подбор: '.$nums($active) : 'завести позиции: из письма не заведено ни одной',
                'since' => self::at($r->created_at), 'positions' => array_column($active, 'n'), 'detail' => null];
        }

        // По этапам позиции: КП — только по готовым (подобрана в каталоге, есть цена поставщика); неопознанные — сначала
        // опознать (данные у клиента или цена у поставщиков). Не опознали — КП не дать (30.11.2026: «КП по позициям
        // 1, 2, 3», где 2 и 3 не опознаны, а про 3 мы ждём фото от клиента, — шаг «Подготовить КП» был неверным).
        // Позиции, о которых мы спросили клиента, переводит в ожидание клиента разбор переписки (RequestPictureDialog).
        // КП — только когда цена актуальна; до этого: нет цены — запросить, цены собраны / поставщик выбран — выбрать
        // поставщика и актуализировать цену, собираются — ждём поставщиков (их долг ниже).
        $ready = array_values(array_filter($positions, fn ($p) => $p['active'] && $p['state'] === 'matched'));
        if ($ready !== []) {
            $out[] = ['key' => 'quote', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'КП по позициям '.$nums($ready), 'since' => $since($ready),
                'positions' => array_column($ready, 'n'), 'detail' => implode('; ', array_map(fn ($p) => $p['n'].' — '.$p['state_label'], $ready))];
        }
        $choose = array_values(array_filter($positions, fn ($p) => $p['active'] && in_array($p['state'], ['supplier_price', 'chosen'], true)));
        if ($choose !== []) {
            $out[] = ['key' => 'choose', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'выбрать поставщика и актуализировать цену по позициям '.$nums($choose),
                'since' => $since($choose), 'positions' => array_column($choose, 'n'), 'detail' => implode('; ', array_map(fn ($p) => $p['n'].' — '.$p['state_label'], $choose))];
        }
        $noPrice = array_values(array_filter($positions, fn ($p) => $p['active'] && $p['state'] === 'matched_noprice'));
        if ($noPrice !== []) {
            $out[] = ['key' => 'price', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'запросить цену у поставщиков по позициям '.$nums($noPrice),
                'since' => $since($noPrice), 'positions' => array_column($noPrice, 'n'), 'detail' => null];
        }
        $noOffer = array_values(array_filter($positions, fn ($p) => $p['active'] && $p['state'] === 'ask_more' && ($p['no_offer'] ?? false)));
        if ($noOffer !== []) {
            $out[] = ['key' => 'no_offer', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'ответить «не можем предложить» по позициям '.$nums($noOffer),
                'since' => $since($noOffer), 'positions' => array_column($noOffer, 'n'), 'detail' => implode('; ', array_map(fn ($p) => $p['n'].' — '.$p['state_label'], $noOffer))];
        }
        $more = array_values(array_filter($positions, fn ($p) => $p['active'] && $p['state'] === 'ask_more' && ! ($p['no_offer'] ?? false)));
        if ($more !== []) {
            $out[] = ['key' => 'more', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'дозапросить поставщиков по позициям '.$nums($more),
                'since' => $since($more), 'positions' => array_column($more, 'n'), 'detail' => implode('; ', array_map(fn ($p) => $p['n'].' — '.$p['state_label'], $more))];
        }
        $unknown = array_values(array_filter($positions, fn ($p) => $p['active'] && $p['state'] === 'unmatched'));
        if ($unknown !== []) {
            $out[] = ['key' => 'identify', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'опознать позиции '.$nums($unknown), 'since' => $since($unknown),
                'positions' => array_column($unknown, 'n'), 'detail' => implode('; ', array_map(fn ($p) => $p['n'].' — '.self::identifyNeed($p), $unknown))];
        }
        // Поставщик должен цену: запрос без ответа.
        $waiting = array_values(array_filter($positions, fn ($p) => $p['active'] && $p['state'] === 'waiting_supplier'));
        foreach ($suppliers as $s) {
            if (! $s['replied'] && $s['channel'] !== 'письма без записи о запросе') {
                $out[] = ['key' => 'price:'.$s['who'], 'who' => self::WHO_SUPPLIER, 'to' => self::WHO_WE, 'what' => 'цену: '.$s['who'], 'since' => $s['asked_at'],
                    'positions' => array_column(array_filter($waiting, fn ($p) => in_array($s['who'], array_column($p['asked'], 'supplier'), true)), 'n'), 'detail' => null];
            }
        }
        // Последнее слово в переписке с клиентом за клиентом — ответ за нами.
        // Наше письмо из связанной заявки (продолжение, родитель) — тоже ответ; письма клиента — только этой заявки.
        $lastClient = collect($letters)->last(fn ($l) => $l['who'] === 'client' && $l['request'] === null);
        $lastOurs = collect($letters)->last(fn ($l) => $l['who'] === 'we_client');
        if ($lastClient && (! $lastOurs || $lastClient['at'] > $lastOurs['at']) && ! $lastClient['origin']) {
            $out[] = ['key' => 'reply:client', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'ответ на письмо клиента', 'since' => $lastClient['at'],
                'positions' => [], 'detail' => mb_substr($lastClient['snippet'], 0, 200)];
        }
        // Вопросы поставщиков (номер лифта, фото) — из текста писем, этап ИИ: правило «поставщик написал последним»
        // шумит — цены, пришедшие мимо записи о запросе, выглядят так же.
        // КП отправлено, клиент после него молчит — решение за клиентом.
        $lastKp = collect($documents)->where('type', 'КП')->sortBy('at')->last();
        if ($lastKp && in_array($st, ['quoted', 'partially_quoted', 'under_review'], true) && (! $lastClient || $lastClient['at'] < $lastKp['at'])) {
            $out[] = ['key' => 'decision:'.$lastKp['number'], 'who' => self::WHO_CLIENT, 'to' => self::WHO_WE, 'what' => 'решение по КП №'.$lastKp['number'], 'since' => $lastKp['at'], 'positions' => [], 'detail' => null];
        }
        // Счета: ждёт счёт — должны мы; выставлен, не оплачен — клиент; оплачен — отгрузка за нами.
        if ($st === 'awaiting_invoice') {
            $out[] = ['key' => 'invoice', 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'счёт', 'since' => self::at($this->statusSince($r)), 'positions' => [], 'detail' => null];
        }
        foreach ($invoices->whereNull('cancelled_at') as $i) {
            if ($i->paid_at === null) {
                [$since, $due] = self::paymentTerm(self::at($i->issued_at ?? $i->created_at), self::at($i->expires_at), $documents, (string) $i->invoice_number);
                $out[] = ['key' => 'payment:'.$i->invoice_number, 'who' => self::WHO_CLIENT, 'to' => self::WHO_WE, 'what' => 'оплату счёта №'.$i->invoice_number.($i->partially_paid_at ? ' (оплачен частично)' : ''),
                    'since' => $since, 'positions' => [], 'detail' => null, 'due' => $due];
            } elseif ($st === 'paid') {
                $out[] = ['key' => 'shipment:'.$i->invoice_number, 'who' => self::WHO_WE, 'to' => self::WHO_CLIENT, 'what' => 'отгрузку по оплаченному счёту №'.$i->invoice_number, 'since' => self::at($i->paid_at), 'positions' => [], 'detail' => null];
            }
        }
        if ($st === 'awaiting_client_clarification') {
            $sent = DB::table('clarification_batches')->where('request_id', $r->id)->where('status', 'sent')->max('sent_at');
            $out[] = ['key' => 'clarification', 'who' => self::WHO_CLIENT, 'to' => self::WHO_WE, 'what' => 'ответы на наши уточняющие вопросы', 'since' => self::at($sent ?? $this->statusSince($r)), 'positions' => [], 'detail' => null];
        }

        usort($out, fn ($a, $b) => strcmp((string) $a['since'], (string) $b['since']));

        return $out;
    }

    /**
     * Ожидание оплаты по последней версии счёта: перевыставили тот же номер (другое количество, 01.12 вместо 12.11) —
     * ждём с новой отправки, срок — тот же по длине от неё. Иначе «Напомнить об оплате» по сроку старой версии
     * (MZ2026-01201).
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function paymentTerm(?string $issued, ?string $due, array $documents, string $number): array
    {
        $resent = collect($documents)->first(fn ($d) => $d['type'] === 'счёт' && (string) $d['number'] === $number && ($d['versions'] ?? 1) > 1);
        if ($resent === null || $issued === null || (string) $resent['at'] <= $issued) {
            return [$issued, $due];
        }
        if ($due !== null && $due < (string) $resent['at']) {
            $days = (int) Carbon::parse($issued)->startOfDay()->diffInDays(Carbon::parse($due)->startOfDay());
            $due = self::at(Carbon::parse($resent['at'])->addDays($days)->endOfDay());
        }

        return [(string) $resent['at'], $due];
    }

    private function statusSince(Request $r): ?string
    {
        return DB::table('request_state_changes')->where('request_id', $r->id)->where('to_status', $r->status?->value)->max('created_at');
    }

    // ── Хроника ───────────────────────────────────────────────────────────────────────────────────────────

    private function chronicle(Request $r, array $letters, array $positions, Collection $quotes, Collection $invoices, Collection $asked, Collection $offers, Collection $qpRfqs, Collection $qpOffers): array
    {
        $who = ['client' => 'клиент', 'we_client' => 'мы → клиенту', 'we_supplier' => 'мы → поставщику', 'supplier' => 'поставщик', 'other' => 'другой адрес', 'auto' => 'автописьмо клиенту'];
        $out = [];
        foreach ($letters as $l) {
            $party = $who[$l['who']].(in_array($l['who'], ['supplier', 'other'], true) ? ' '.$l['from'] : ($l['who'] === 'we_supplier' ? ' '.implode(', ', $l['to']) : ''));
            $text = $l['who'] === 'auto' ? mb_substr($l['subject'], 0, 100) : mb_substr($l['snippet'] !== '' ? $l['snippet'] : '(без текста)', 0, $l['origin'] ? 600 : 160);
            // head / tail — чтобы разбор переписки (RequestPictureDialog) подставил суть письма вместо начала текста.
            $head = ($l['request'] ? '['.$l['request'].'] ' : '').($l['origin'] ? 'заявка: ' : '').$party.($l['channel'] !== 'почта' ? ' ('.$l['channel'].')' : '');
            $tail = $l['files'] ? ' [вложений '.count($l['files']).']' : '';
            $out[] = ['at' => $l['at'], 'kind' => 'letter', 'letter_id' => $l['id'], 'head' => $head, 'tail' => $tail, 'text' => $head.': '.$text.$tail];
        }
        foreach ($positions as $p) {
            if ($p['added_later']) {
                $out[] = ['at' => $p['origin']['at'], 'kind' => 'position', 'text' => ($p['state'] === 'suggested' ? 'предложена менеджеру позиция ' : 'добавлена позиция ').$p['n'].' «'.mb_substr($p['name'], 0, 60).'» — '.$p['origin']['text']];
            }
        }
        foreach (DB::table('request_state_changes')->where('request_id', $r->id)->orderBy('id')->get(['created_at', 'from_status', 'to_status', 'event', 'comment']) as $s) {
            if ($s->from_status === $s->to_status && $s->event !== 'merge_from') {
                continue;
            }
            $label = fn ($v) => $v ? (\App\Enums\RequestStatus::tryFrom($v)?->label() ?? $v) : '—';
            $out[] = ['at' => self::at($s->created_at), 'kind' => 'status', 'text' => $s->event === 'merge_from'
                ? 'объединение заявок'.($s->comment ? ': '.mb_substr((string) $s->comment, 0, 100) : '')
                : 'статус: '.$label($s->from_status).' → '.$label($s->to_status).($s->comment ? ' — '.mb_substr((string) $s->comment, 0, 100) : '')];
        }
        foreach ($quotes as $q) {
            $out[] = ['at' => self::at($q->created_at), 'kind' => 'document',
                'text' => (str_contains((string) $q->getRawOriginal('document_type'), 'invoice') ? 'счёт' : 'КП').' №'.$q->document_number.' на '.self::money((float) $q->total_amount, $q->currency)];
        }
        foreach ($invoices as $i) {
            if ($i->paid_at) {
                $out[] = ['at' => self::at($i->paid_at), 'kind' => 'document', 'text' => 'счёт №'.$i->invoice_number.' оплачен'];
            }
        }
        foreach ($asked->groupBy('inq') as $g) {
            $out[] = ['at' => self::at($g->first()->created_at), 'kind' => 'supplier',
                'text' => 'запрос цены: '.$this->supplierName($g->first()->supplier_name, $g->first()->supplier_email).' ('.$g->pluck('request_item_id')->unique()->count().' поз.)'];
        }
        foreach ($qpRfqs as $q) {
            $out[] = ['at' => self::at($q->created_at), 'kind' => 'supplier', 'text' => 'запрос цен в QuoteParts '.$q->tag];
        }
        foreach ($offers as $o) {
            $out[] = ['at' => self::at($o->created_at), 'kind' => 'price', 'text' => $o->outcome === 'quoted'
                ? 'цена от '.$this->supplierName($o->supplier_name, $o->supplier_email).': '.self::money((float) $o->price, $o->currency)
                : 'отказ '.$this->supplierName($o->supplier_name, $o->supplier_email).($o->refusal_reason ? ' — '.$o->refusal_reason : '')];
        }
        foreach ($qpOffers as $o) {
            $out[] = ['at' => self::at($o->created_at), 'kind' => 'price', 'text' => (isset(\App\Models\QuotePartsOffer::ENTERED_SOURCES[$o->source_type ?? '']) ? 'внесена вручную цена от ' : 'цена QuoteParts от ').$o->supplier_name.': '.self::money((float) ($o->manual_price ?? $o->price), $o->currency)];
        }
        usort($out, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return $out;
    }

    // ── Помощники ─────────────────────────────────────────────────────────────────────────────────────────

    private function supplierName(?string $name, ?string $email): string
    {
        if (trim((string) $name) !== '') {
            return trim((string) $name);
        }
        $email = mb_strtolower(trim((string) $email));
        if (! isset($this->supplierNames[$email])) {
            $s = DB::table('suppliers as s')->leftJoin('supplier_organizations as o', 'o.id', '=', 's.supplier_organization_id')
                ->whereRaw('lower(s.email) = ?', [$email])->first(['s.name', 'o.name as org']);
            $this->supplierNames[$email] = ($s->name ?? null) ?: ($s->org ?? null) ?: $email;
        }

        return $this->supplierNames[$email];
    }

    /** Похожи ли две позиции на одну деталь: та же карточка (или нет карточек), то же количество, числа одной среди чисел другой, ≥50% общих слов. */
    public static function sameItem(object $a, object $b): bool
    {
        if ($a->catalog_item_id && $b->catalog_item_id && (int) $a->catalog_item_id !== (int) $b->catalog_item_id) {
            return false; // разные карточки — разные детали (ролик концентрический ≠ эксцентриковый, MZ2026-03139)
        }
        if (abs((float) $a->parsed_qty - (float) $b->parsed_qty) > 0.001) {
            return false;
        }
        // Разные артикулы — разные детали, даже при общих словах («Этажный индикатор Sigma M11675» и «Плафон
        // этажный Sigma LZS04373», MZ2026-03330).
        $codes = fn ($x) => array_values(array_filter(array_map(fn ($c) => (string) preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtoupper($c)),
            preg_split('/[,;]+/u', (string) ($x->parsed_article ?? '')) ?: []), fn ($c) => mb_strlen($c) >= 4));
        if ($codes($a) !== [] && $codes($b) !== [] && array_intersect($codes($a), $codes($b)) === []) {
            return false;
        }
        [$ta, $na] = self::tokens((string) $a->parsed_name);
        [$tb, $nb] = self::tokens((string) $b->parsed_name);
        if ($ta === [] || $tb === []) {
            return false;
        }

        return (array_diff($na, $nb) === [] || array_diff($nb, $na) === []) && count(array_intersect($ta, $tb)) / min(count($ta), count($tb)) >= 0.5;
    }

    /** @return array{0: list<string>, 1: list<string>} значащие слова (по 5 букв) и числа */
    private static function tokens(string $s): array
    {
        $s = mb_strtolower($s);
        preg_match_all('/\p{L}{3,}/u', $s, $w);
        $stop = ['для', 'лифт', 'лифта', 'лифтов', 'шт', 'штук', 'под', 'это', 'или', 'без', 'при', 'зав'];
        $t = array_values(array_unique(array_map(fn ($x) => mb_substr($x, 0, 5), array_filter($w[0], fn ($x) => ! in_array($x, $stop, true)))));
        preg_match_all('/\d+(?:[.,]\d+)?/u', $s, $n);

        return [$t, array_values(array_unique($n[0]))];
    }

    /** Коды в тексте (RS-14, GAA177HR1, LC1D188): буквы+цифры, от 4 знаков, без наших номеров заявок. */
    public static function codesOf(string $s): array
    {
        preg_match_all('/(?<![\p{L}\p{N}])[\p{L}]{1,6}[-\s]?\d[\p{L}\p{N}.\/-]{1,14}/u', mb_strtoupper($s), $m);

        return array_values(array_unique(array_filter(array_map(fn ($c) => (string) preg_replace('/[^\p{L}\p{N}]/u', '', $c), $m[0]),
            fn ($c) => mb_strlen($c) >= 4 && preg_match('/\d/', $c) && preg_match('/\p{L}/u', $c) && ! preg_match('/^(MZ|M-?20)\d/u', $c))));
    }

    private static function lineSku(object $l): ?string
    {
        foreach ([(string) $l->raw_article, (string) $l->raw_name] as $t) {
            if (preg_match('/(?<![\p{L}\p{N}])[MМ](\d{4,6})(?![\p{L}\p{N}])/u', $t, $m)) {
                return 'M'.$m[1];
            }
        }

        return null;
    }

    public static function isOurs(?string $email): bool
    {
        $domain = self::domain($email);
        $ours = array_unique(array_map('mb_strtolower', array_merge(
            (array) config('services.mail.internal_domains', []),
            (array) config('retro.internal_domains', []),
        )));

        return $domain !== '' && in_array($domain, $ours, true);
    }

    public static function domain(?string $email): string
    {
        $at = strrchr(trim((string) $email), '@');

        return $at === false ? '' : mb_strtolower(substr($at, 1));
    }

    /** Время в картине — «Y-m-d H:i» (сортируется строкой). */
    public static function at(mixed $t): ?string
    {
        return $t ? Carbon::parse($t)->format('Y-m-d H:i') : null;
    }

    public static function human(?string $at): string
    {
        return $at ? Carbon::parse($at)->format(str_ends_with($at, ' 00:00') ? 'd.m.y' : 'd.m.y H:i') : '—';
    }

    public static function money(float $v, ?string $currency = null): string
    {
        return number_format($v, 2, ',', ' ').' '.(in_array($currency, [null, '', 'RUB', 'RUR'], true) ? '₽' : $currency);
    }
}
