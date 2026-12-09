<?php

namespace App\Services\Supplier;

use App\Models\QuotePartsRfq;
use App\Models\Request;
use App\Models\RequestStateChange;
use App\Models\SupplierInquiry;
use App\Models\User;
use App\Services\QuoteParts\QuotePartsRfqService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Сбор цен у поставщиков, который ещё идёт по закрытой заявке (MZ2026-03813, 09.12.2026: клиент отказался раньше, чем
 * мы дали КП, а поставщики готовили цены на лебёдку и получали напоминания). Только НОВАЯ номенклатура — позиции не из
 * каталога (черновые коды QuoteParts T-…, позиции запроса письмом без позиции каталога): цены позиций каталога нужны
 * для актуализации каталога и без заявки.
 *
 * Решает менеджер (владелец продукта: «не автоматизировать — уведомить менеджера и дать возможность остановить»):
 * письмо ему при закрытии заявки (NotifyOpenPriceCollectionJob), плашка и кнопка во вкладке «Поставщики».
 * Остановка: QuoteParts снимает позиции и пишет не ответившим поставщикам; запрос письмом — письмо в его тред и
 * закрытие запроса. Ответившим поставщикам не пишем.
 */
class OpenPriceCollection
{
    public function __construct(
        private readonly QuotePartsRfqService $rfqs,
        private readonly SupplierReminderService $mail,
    ) {}

    /**
     * Что ещё ждём по новой номенклатуре заявки.
     *
     * @return array{quoteparts: list<array{rfq: QuotePartsRfq, items: array<string, string>, suppliers: list<string>}>, email: list<array{inquiry: SupplierInquiry, items: list<string>}>}
     */
    public function forRequest(Request $r): array
    {
        $qp = [];
        foreach (QuotePartsRfq::query()->where('request_id', $r->id)->where('status', 'open')->orderBy('id')->get() as $rfq) {
            ['items' => $items, 'keys' => $keys] = self::awaitedDrafts((array) ($rfq->snapshot ?? []));
            if ($items !== []) {
                $names = $this->rfqs->namesByKeys(array_unique(array_filter($keys)));
                $qp[] = ['rfq' => $rfq, 'items' => $items, 'suppliers' => array_values(array_unique(array_map(fn ($k) => (string) ($names[$k] ?? $k), array_filter($keys))))];
            }
        }

        $email = [];
        foreach (SupplierInquiry::query()->where('related_request_id', $r->id)->where('status', 'open')->with('items')->orderBy('id')->get() as $inq) {
            $items = $inq->items->filter(fn ($i) => $i->catalog_item_id === null && $i->status === 'pending')->pluck('item_name')->map(fn ($n) => (string) $n)->values()->all();
            if ($items !== []) {
                $email[] = ['inquiry' => $inq, 'items' => $items];
            }
        }

        return ['quoteparts' => $qp, 'email' => $email];
    }

    /**
     * Позиции новой номенклатуры (черновые), по которым поставщик ещё не ответил или задал вопрос, и ключи таких
     * поставщиков — по снимку запроса QuoteParts.
     *
     * @return array{items: array<string, string>, keys: list<string>}
     */
    public static function awaitedDrafts(array $snapshot): array
    {
        $items = [];
        $keys = [];
        foreach ((array) ($snapshot['suppliers'] ?? []) as $sp) {
            foreach ((array) ($sp['lines'] ?? []) as $l) {
                if (! empty($l['draft']) && in_array($l['status'] ?? '', ['pending', 'question'], true) && ($l['code'] ?? '') !== '') {
                    $items[(string) $l['code']] = (string) (($l['name_ru'] ?? null) ?: ($l['name'] ?? $l['code']));
                    $keys[] = (string) ($sp['external_id'] ?? '');
                }
            }
        }

        return ['items' => $items, 'keys' => array_values(array_unique(array_filter($keys)))];
    }

    public static function isEmpty(array $open): bool
    {
        return $open['quoteparts'] === [] && $open['email'] === [];
    }

    /**
     * Остановить сбор: снять позиции в QuoteParts, написать поставщикам по запросам письмом. Сбой одного запроса не
     * останавливает остальные.
     *
     * @return array{items: int, letters: int, failed: list<string>}
     */
    public function stop(Request $r, User $by): array
    {
        $open = $this->forRequest($r);
        $items = 0;
        $letters = 0;
        $failed = [];
        foreach ($open['quoteparts'] as $x) {
            try {
                $res = $this->rfqs->withdraw($x['rfq'], array_keys($x['items']), $by);
                $items += $res['withdrawn'];
                $letters += $res['letters'];
            } catch (Throwable $e) {
                $failed[] = (string) $x['rfq']->tag;
                Log::warning('OpenPriceCollection: QuoteParts withdraw failed', ['request_id' => $r->id, 'rfq' => $x['rfq']->remote_id, 'error' => $e->getMessage()]);
            }
        }
        foreach ($open['email'] as $x) {
            $sent = $this->mail->notifyWithdrawn($x['inquiry'], $x['items'], $by);
            $items += count($x['items']);
            $letters += $sent ? 1 : 0;
            if (! $sent) {
                $failed[] = (string) $x['inquiry']->supplier_email;
            }
            $x['inquiry']->items()->whereNull('catalog_item_id')->where('status', 'pending')->update(['status' => 'cancelled']);
        }

        // Аудит действия менеджера над заявкой.
        RequestStateChange::query()->create([
            'request_id' => $r->id, 'from_status' => $r->status->value, 'to_status' => $r->status->value, 'by_user_id' => $by->id,
            'event' => 'price_collection_stopped',
            'comment' => "Сбор цен остановлен: позиций {$items}, писем поставщикам {$letters}".($failed ? '; не удалось: '.implode(', ', $failed) : ''),
            'payload' => ['quoteparts' => array_map(fn ($x) => ['tag' => $x['rfq']->tag, 'codes' => array_keys($x['items'])], $open['quoteparts']),
                'email' => array_map(fn ($x) => ['inquiry_id' => $x['inquiry']->id, 'supplier' => $x['inquiry']->supplier_email], $open['email'])],
        ]);

        return ['items' => $items, 'letters' => $letters, 'failed' => $failed];
    }
}
