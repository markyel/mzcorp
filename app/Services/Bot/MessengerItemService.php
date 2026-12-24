<?php

namespace App\Services\Bot;

use App\Models\CatalogItem;
use App\Models\MessengerMessage;
use App\Models\Request;
use App\Models\RequestItem;
use App\Services\Catalog\CatalogImportService;
use App\Services\Catalog\PositionDesignations;
use App\Services\RequestItemParsingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Позиции из сообщений клиента в мессенджере. Раньше позицией становились только сообщения из одних M-артикулов:
 * «Двигатель с энкодером PM10 для привода VF5», отправленное клиентом в заявку, осталось репликой (MZ2026-06574,
 * 24.12.2026). Сам бот добавляет позицию, только если текст называет деталь (looksLikePart): из 24 сообщений «к
 * заявке» за месяц такое одно, остальное — реквизиты, доставка, «здравствуйте». Прочее решает менеджер кнопкой.
 *
 * Созданные позиции записаны в meta.item_ids сообщения: повтор не задвоит, «Разъединить» унесёт их вместе с ним.
 */
class MessengerItemService
{
    /** Столько карточек каталога начинается с этого слова — значит, это деталь, а не «доставка» или «ширина». */
    private const MIN_PART_CARDS = 5;

    public function __construct(
        private readonly RequestItemParsingService $parser,
        private readonly BotRequestService $requests,
        private readonly BotIntakeStore $store,
    ) {}

    /** Текст называет деталь: первое существительное — из каталога, и сказано, какая она. Вопрос — менеджеру, не позиция. */
    public static function looksLikePart(string $text): bool
    {
        $text = trim($text);
        if (mb_strlen($text) < 8 || str_contains($text, '?') || BotNewNeed::aboutDeal($text)) {
            return false;
        }
        $asked = PositionDesignations::of($text);
        if ($asked->head === null || ($asked->codes === [] && count($asked->words) + count($asked->numbers) < 3)) {
            return false;
        }
        // Слово короче пяти букв — целиком: «фото паспорта» не «фотозавеса».
        $end = mb_strlen($asked->head) < 5 ? ' %' : '%';
        $upper = mb_strtoupper(mb_substr($asked->head, 0, 1)).mb_substr($asked->head, 1);

        // Каталог пишет и «Двигатель», и «ДВИГАТЕЛЬ»; ё в head уже е.
        return CatalogItem::query()->where('is_active', true)
            ->where(fn ($q) => $q->where('name', 'like', $upper.$end)->orWhere('name', 'like', mb_strtoupper($asked->head).$end))
            ->limit(self::MIN_PART_CARDS)->get(['id'])->count() >= self::MIN_PART_CARDS;
    }

    /** @return list<int> позиции, уже созданные из этого сообщения */
    public static function itemIds(MessengerMessage $message): array
    {
        return array_values(array_map('intval', (array) (($message->meta ?? [])['item_ids'] ?? [])));
    }

    /**
     * Разобрать сообщения в позиции заявки.
     *
     * @param  Collection<int, MessengerMessage>  $messages  сообщения клиента по этой заявке
     * @param  bool  $keepText  разборщик ничего не нашёл — позиция с текстом клиента (просил менеджер)
     * @return list<int> новые позиции
     */
    public function add(Request $request, Collection $messages, bool $keepText = false): array
    {
        $first = $messages->first();
        if ($first === null) {
            return [];
        }
        // Очередь переотдаёт задачу через 90 с, а фото читаются дольше: второй раз параллельно не разбираем.
        $lock = Cache::lock('messenger-items:'.$first->id, 600);
        if (! $lock->get()) {
            return [];
        }
        try {
            $messages = MessengerMessage::query()->whereIn('id', $messages->pluck('id'))->where('request_id', $request->id)
                ->where('direction', 'in')->orderBy('id')->get()->filter(fn ($m) => self::itemIds($m) === [])->values();
            if ($messages->isEmpty()) {
                return [];
            }
            $text = trim($messages->pluck('text')->filter()->implode("\n"));
            $files = $messages->flatMap(fn ($m) => (array) (($m->meta ?? [])['attachments'] ?? []))->values()->all();
            $ids = $files === [] && BotPriceService::onlySkus($text)
                ? $this->bySkus($request, $text)
                : $this->byParser($request, $messages->first(), $text, $files, $keepText);
            if ($ids !== []) {
                foreach ($messages as $m) {
                    $m->forceFill(['meta' => ['item_ids' => $ids] + (array) $m->meta])->save();
                }
                Log::info('MessengerItemService: items added from chat', ['request_id' => $request->id, 'message_ids' => $messages->pluck('id')->all(), 'item_ids' => $ids]);
            }

            return $ids;
        } finally {
            $lock->release();
        }
    }

    /** @return list<int> */
    private function bySkus(Request $request, string $text): array
    {
        $skus = $this->requests->addSkusToRequest($request, $text);

        return $skus === [] ? [] : RequestItem::query()->where('request_id', $request->id)->where('is_active', true)
            ->whereIn('parsed_article', $skus)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<array{path: string, name: string, mime: ?string, size: int}>  $files
     * @return list<int>
     */
    private function byParser(Request $request, MessengerMessage $message, string $text, array $files, bool $keepText): array
    {
        $carrier = null;
        $parsed = [];
        try {
            if ($files !== [] && $message->chat !== null) {
                // Фото и файлы читает разборщик писем — по «письму»-носителю, как у заявки из бота.
                $carrier = $this->store->carrier($request, $message->chat, $text, $files, 'm'.$message->id, $message->created_at);
                $parsed = $this->parser->parseItemsFromInboundMessage($carrier);
            } elseif ($text !== '') {
                $parsed = $this->parser->parseItemsWithGPT($text);
            }
        } catch (\Throwable $e) {
            Log::warning('MessengerItemService: message not parsed', ['request_id' => $request->id, 'message_id' => $message->id, 'error' => $e->getMessage()]);
        }
        $parsed = array_values(array_filter($parsed, fn ($p) => trim((string) ($p['name'] ?? '')) !== '' || trim((string) ($p['article'] ?? '')) !== ''));
        if ($parsed === [] && $keepText) {
            $parsed = [['name' => $text !== '' ? mb_substr($text, 0, 500) : 'Позиции — в файлах переписки ('.count($files).' файл.)']];
        }

        $have = RequestItem::query()->where('request_id', $request->id)->where('is_active', true)->get(['parsed_name', 'parsed_article'])
            ->flatMap(fn (RequestItem $i) => self::keys($i->parsed_name, $i->parsed_article))->all();
        $position = (int) RequestItem::query()->where('request_id', $request->id)->max('position');
        $ids = [];
        foreach ($parsed as $p) {
            $keys = self::keys($p['name'] ?? null, $p['article'] ?? null);
            if (array_intersect($keys, $have) !== []) {
                continue; // эта деталь в заявке уже есть
            }
            $have = [...$have, ...$keys];
            $sku = BotPriceService::skusIn((string) ($p['article'] ?? ''))[0] ?? null;
            $card = $sku !== null ? CatalogItem::query()->where('sku', $sku)->where('is_active', true)->first() : null;
            $ids[] = (int) RequestItem::create([
                'request_id' => $request->id,
                'position' => ++$position,
                'parsed_name' => (string) ($p['name'] ?? '') ?: ($card?->name ?: (string) $p['article']),
                'parsed_brand' => $p['brand'] ?? null,
                'parsed_article' => $p['article'] ?? null,
                'parsed_qty' => $p['qty'] ?? 1,
                'parsed_unit' => $p['unit'] ?? 'шт.',
                'parsed_length' => $p['length'] ?? null,
                'parsed_length_unit' => $p['length_unit'] ?? null,
                'category' => $p['category'] ?? null,
                'supplier_note' => $p['note'] ?? null,
                'catalog_item_id' => $card?->id,
                'data_source' => 'bot',
                'image_attachment_id' => $p['email_attachment_id'] ?? null,
                'source_email_message_id' => $carrier?->id,
                'status' => 'parsed',
                'is_active' => true,
            ])->id;
        }

        return $ids;
    }

    /** @return list<string> */
    private static function keys(?string $name, ?string $article): array
    {
        $article = CatalogImportService::normalizeArticle($article);
        $name = mb_strtolower(trim((string) $name));

        return $article !== null && mb_strlen($article) >= 4 ? ['a:'.$article] : ($name !== '' ? ['n:'.$name] : []);
    }
}
