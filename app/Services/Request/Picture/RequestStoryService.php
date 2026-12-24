<?php

namespace App\Services\Request\Picture;

use App\Jobs\Request\WriteRequestStoryJob;
use App\Models\RequestPicture;
use App\Prompts\Request\RequestStoryPrompt;
use App\Services\AI\OpenAIChatService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Рассказ о заявке для руководителя — блок «Коротко о заявке» над «Сводкой». Как пришёл запрос — правилами (откуда,
 * чем, сколько позиций, есть ли артикулы), остальное пишет модель по событиям картины: письма с сутью, КП и счета,
 * позиции, кто кому должен, следующий шаг. Служебные записи о долгах ей не даём — из «опознать позицию» она придумывала
 * «спросили у клиента» (прототип 01.12.2026).
 *
 * Пишется, когда открывают карточку и вход изменился (отпечаток story_fingerprint), — платим только за просмотренные.
 */
class RequestStoryService
{
    private const EVENT_KINDS = ['letter', 'document', 'position', 'price', 'supplier'];

    private const EVENTS_LIMIT = 40;

    public function __construct(private readonly OpenAIChatService $chat) {}

    /** @return array{prompt: string, fingerprint: string} вход модели и его отпечаток */
    public function input(RequestPicture $row): array
    {
        $p = (array) $row->picture;
        $dm = fn (?string $at) => $at ? date('d.m', strtotime($at)) : '';
        $events = collect($p['chronicle'] ?? [])
            ->filter(fn ($c) => in_array($c['kind'] ?? null, self::EVENT_KINDS, true) && ! str_starts_with((string) $c['text'], 'автописьмо'))
            ->sortBy('at')
            ->map(fn ($c) => $dm($c['at']).' '.preg_replace('/^\[(\S+)\] /u', '[связанная заявка $1] ', (string) $c['text']))
            ->take(-self::EVENTS_LIMIT)->values()->all();
        // Откуда позиция — чтобы модель не выдала добавленную менеджером за просьбу клиента (MZ2026-03680, 01.12.2026).
        $replaced = self::replacements($p);
        $positions = array_map(fn ($x) => $x['n'].'. '.$x['name'].' — '.$x['state_label'].' ('.($x['origin']['text'] ?? '')
            .(isset($replaced[$x['n']]) ? '; '.$replaced[$x['n']] : '').')', $p['positions'] ?? []);
        $owed = array_map(fn ($o) => implode(': ', RequestPictureWords::owed($o, $p)), $p['owed'] ?? []);
        $s = (array) $row->next_step;
        $step = ($s['verb'] ?? '—').(($s['object'] ?? '') !== '' ? ': '.$s['object'] : '');
        $prompt = RequestStoryPrompt::user(self::opening($p), $events, $positions, $owed, $step);

        return ['prompt' => $prompt, 'fingerprint' => hash('sha256', $prompt)];
    }

    /**
     * Рассказ для показа (карточка заявки, «Мой план»): изменилась заявка — ставим новый. Ключ попытки по входу:
     * заявка изменилась — пишем сразу (MZ2026-03728: КП ушло в 12:17, рассказ «КП не отправляли» висел до 12:20);
     * тот же вход — не чаще раза в 5 минут (сбой модели не крутит её на каждом опросе).
     *
     * @return array{text: ?string, stale: bool}|null
     */
    public function forView(int $requestId): ?array
    {
        $row = RequestPicture::query()->where('request_id', $requestId)->first(['id', 'request_id', 'picture', 'next_step', 'story', 'story_fingerprint']);
        if ($row === null) {
            return null;
        }
        $fingerprint = $this->input($row)['fingerprint'];
        $stale = $row->story === null || $row->story_fingerprint !== $fingerprint;
        if ($stale && Cache::add('request-story-try:'.$requestId.':'.substr($fingerprint, 0, 16), 1, 300)) {
            WriteRequestStoryJob::dispatchFor($requestId);
        }

        return ['text' => $row->story, 'stale' => $stale];
    }

    public function isStale(RequestPicture $row): bool
    {
        return $row->story === null || $row->story_fingerprint !== $this->input($row)['fingerprint'];
    }

    /** Написать рассказ, если вход изменился. Сбой модели — прежний рассказ остаётся. */
    public function refresh(RequestPicture $row): void
    {
        $in = $this->input($row);
        if ($row->story !== null && $row->story_fingerprint === $in['fingerprint']) {
            return;
        }
        try {
            $res = $this->chat->chat([
                ['role' => 'system', 'content' => RequestStoryPrompt::system()],
                ['role' => 'user', 'content' => $in['prompt']],
            ], 'gpt-4o-mini', ['temperature' => 0.3, 'max_tokens' => 900]);
            $text = trim((string) ($res['content'] ?? ''));
        } catch (\Throwable $e) {
            Log::warning('RequestStoryService: model failed', ['request_id' => $row->request_id, 'error' => $e->getMessage()]);

            return;
        }
        if ($text === '') {
            return;
        }
        $row->forceFill(['story' => mb_substr($text, 0, 4000), 'story_fingerprint' => $in['fingerprint'], 'story_at' => now()])->save();
    }

    /**
     * Замены по каталогу: клиент назвал артикул снятой карточки («(ЗАМЕНЕНО НА M17280) Плата LCECPU561 SRAM REV 1.3»,
     * KM773390G03), а в заявке её замена — без этого рассказ звал замену «ещё одной платой» (MZ2026-03680, 01.12.2026).
     *
     * @return array<int, string> номер позиции => пометка
     */
    private static function replacements(array $p): array
    {
        $text = collect($p['letters'] ?? [])->filter(fn ($l) => ($l['who'] ?? null) === 'client' && ($l['request'] ?? null) === null)->pluck('snippet')->implode(' ');
        $codes = array_slice(\App\Services\Request\OwnQuoteRequestItemSeeder::codes($text), 0, 30);
        $bySku = collect($p['positions'] ?? [])->filter(fn ($x) => ($x['active'] ?? false) && ! empty($x['catalog']['sku']))
            ->mapWithKeys(fn ($x) => [(string) $x['catalog']['sku'] => (int) $x['n']]);
        if ($codes === [] || $bySku->isEmpty()) {
            return [];
        }
        // Снятые карточки — одним запросом на все артикулы: по запросу на артикул карточка заявки с 25 артикулами
        // открывалась на 1,7 с дольше (24.12.2026). В кодах только буквы и цифры — подстановочных знаков ilike нет.
        $retiredAll = \App\Models\CatalogItem::query()->where('name', 'ilike', '%ЗАМЕН%')
            ->where(function ($q) use ($codes) {
                $q->whereIn('sku', $codes);
                foreach ($codes as $code) {
                    $q->orWhereRaw('articles::text ilike ?', ['%'.$code.'%']);
                }
            })
            ->orderBy('id')->get(['id', 'sku', 'name', 'articles']);
        $notes = [];
        foreach ($codes as $code) {
            $retired = $retiredAll->filter(fn ($c) => $c->sku === $code
                || mb_stripos((string) json_encode($c->articles, JSON_UNESCAPED_UNICODE), $code) !== false)->take(3);
            foreach ($retired as $c) {
                $to = \App\Services\Catalog\CatalogResolutionService::followReplacement($c)->sku;
                if ($to !== $c->sku && isset($bySku[$to])) {
                    $notes[$bySku[$to]] = 'замена: клиент назвал '.$code.', по каталогу эта деталь ('.$c->sku.') снята и заменена на '.$to;
                }
            }
        }

        return $notes;
    }

    /** Как пришёл запрос — правилами: откуда, чем, сколько позиций (какие), есть ли артикулы. */
    public static function opening(array $p): string
    {
        $letters = collect($p['letters'] ?? []);
        $origin = $letters->first(fn ($l) => $l['origin'] ?? false) ?? $letters->first(fn ($l) => ($l['who'] ?? null) === 'client');
        $files = (array) ($origin['files'] ?? []);
        $photos = count(array_filter($files, fn ($f) => preg_match('/\.(jpe?g|png|heic|webp|gif|bmp)$/i', (string) $f)));
        $docs = count($files) - $photos;
        $how = array_filter([
            trim((string) ($origin['snippet'] ?? '')) !== '' ? 'текстом' : null,
            $photos ? $photos.' фото' : null,
            $docs ? ($docs === 1 ? 'файл' : $docs.' файла') : null,
        ]);
        // Только позиции из письма клиента: «все активные» подставляли ручную позицию менеджера как просьбу клиента
        // (MZ2026-03680: клиент просил LCECPU375, а в первой строке стояла LCECPU561, добавленная менеджером).
        $first = array_values(array_filter($p['positions'] ?? [], fn ($x) => ($x['origin']['kind'] ?? null) === 'first_letter'));
        $arts = count(array_filter($first, fn ($x) => trim((string) ($x['article'] ?? '')) !== ''));
        $name = fn ($x) => Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $x['name'])), 40, '…', true);
        $names = implode(', ', array_map($name, array_slice($first, 0, 3))).(count($first) > 3 ? ' и ещё '.(count($first) - 3) : '');
        $channel = (string) ($p['request']['channel'] ?? 'почта');
        $via = ['почта' => 'по почте', 'сайт' => 'с сайта'][$channel] ?? 'через '.$channel;
        $cont = collect($p['request']['related'] ?? [])->first(fn ($x) => str_contains((string) $x['relation'], 'родител') || str_contains((string) $x['relation'], 'продолж'));
        $date = isset($p['request']['created_at']) ? date('d.m', strtotime((string) $p['request']['created_at'])) : '';

        $words = Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) ($origin['snippet'] ?? ''))), 300, '…', true);

        return trim($date.' '.($cont ? 'продолжение заявки '.$cont['code'].', ' : '').'запрос '.$via.($how ? ' — '.implode(' и ', $how) : '')
            .': '.($first === [] ? 'позиции из письма в заявку не заведены' : count($first).' поз.'.($names !== '' ? ' ('.$names.')' : '')
                .($arts === count($first) ? ', все с артикулами' : ($arts > 0 ? ', с артикулами '.$arts : ', без артикулов')))
            .($words !== '' ? '. Клиент написал: «'.$words.'»' : ''));
    }
}
