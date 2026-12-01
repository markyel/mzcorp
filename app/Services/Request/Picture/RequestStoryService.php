<?php

namespace App\Services\Request\Picture;

use App\Models\RequestPicture;
use App\Prompts\Request\RequestStoryPrompt;
use App\Services\AI\OpenAIChatService;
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
        $positions = array_map(fn ($x) => $x['n'].'. '.$x['name'].' — '.$x['state_label'].' ('.($x['origin']['text'] ?? '').')', $p['positions'] ?? []);
        $owed = array_map(fn ($o) => implode(': ', RequestPictureWords::owed($o, $p)), $p['owed'] ?? []);
        $s = (array) $row->next_step;
        $step = ($s['verb'] ?? '—').(($s['object'] ?? '') !== '' ? ': '.$s['object'] : '');
        $prompt = RequestStoryPrompt::user(self::opening($p), $events, $positions, $owed, $step);

        return ['prompt' => $prompt, 'fingerprint' => hash('sha256', $prompt)];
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
