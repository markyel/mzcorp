<?php

namespace App\Services\Request\Picture;

use App\Models\EmailAttachment;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\RequestPicture;
use App\Models\RequestReading;
use App\Services\RequestItemParsingService;
use Illuminate\Support\Collection;

/**
 * Лента разбора для куратора (решение заказчика 18.12.2026): переписка и действия менеджера по порядку, после каждого
 * перечитывания — что новая система увидела нового и какой шаг выбрала. Только до момента случая: что было потом, на
 * оценку не влияет. Данные заявки не меняет.
 */
class ReviewTimeline
{
    /** Действия менеджера без письма — по ним видно, что происходило между письмами. Письма с КП и счётом помечаются сами. */
    public const ACTIONS = ['onec' => 'завёл КП в 1С', 'items' => 'поправил позиции', 'match' => 'подобрал карточку', 'rfq' => 'запросил цены',
        'choose' => 'выбрал поставщика', 'ball_client' => 'отметил «ход за клиентом»', 'close' => 'закрыл заявку', 'payment' => 'клиент оплатил', 'auto_close' => 'закрыла система'];

    /** Как назвать нить в ленте — словами куратора. */
    public const KINDS = ['вопрос клиента' => 'клиент спросил', 'возражение' => 'клиент возразил', 'просьба о документе' => 'клиент просит документ',
        'наше обещание' => 'мы пообещали', 'наш вопрос' => 'мы спросили', 'обещание клиента' => 'клиент пообещал', 'вопрос поставщика' => 'поставщик спросил',
        'ожидание от поставщика' => 'ждём от поставщика', 'просьба к заказу' => 'просьба к заказу'];

    public function __construct(private readonly StepOutcomeService $outcomes) {}

    /** @return Collection<int, RequestReading> перечитывания заявки до момента случая — точки ленты */
    public static function readingsOf(ReviewCase $case): Collection
    {
        return RequestReading::query()->where('request_id', $case->request_id)->whereNotNull('answers')->whereNotNull('step')
            ->when($case->reading_id, fn ($q) => $q->where('id', '<=', $case->reading_id))->orderBy('id')->get();
    }

    /**
     * @return array{rows: list<array>, later: int, positions: list<array>}
     */
    public function build(ReviewCase $case): array
    {
        $readings = self::readingsOf($case);
        $until = RequestPictureBuilder::at($case->recommended_at ?? now());
        $picture = (array) (RequestPicture::query()->where('request_id', $case->request_id)->first(['picture'])?->picture ?? []);
        $letters = array_values(array_filter((array) ($picture['letters'] ?? []), fn ($l) => ($l['request'] ?? null) === null));
        $shown = array_values(array_filter($letters, fn ($l) => strcmp((string) ($l['at'] ?? ''), (string) $until) <= 0));
        $files = EmailAttachment::query()->whereIn('email_message_id', array_values(array_filter(array_column($shown, 'id'), 'is_int')))->orderBy('id')->get()
            ->reject(fn (EmailAttachment $a) => EmailAttachment::isSignatureImage($a) || RequestItemParsingService::isOwnEmbeddedImage($a))->groupBy('email_message_id');
        $from = ($case->request?->created_at ?? $readings->first()?->created_at ?? now())->copy()->subMinutes(5);
        $events = $case->recommended_at ? $this->outcomes->events($case->request_id, $from, $case->recommended_at) : [];

        return [
            'rows' => self::rows(
                array_map(fn ($l) => $l + ['attachments' => is_int($l['id'] ?? null) ? ($files[$l['id']] ?? collect()) : collect()], $shown),
                $events,
                $readings->map(fn (RequestReading $r) => ['id' => $r->id, 'at' => $r->created_at->format('Y-m-d H:i:s'), 'step' => (array) $r->step, 'answers' => (array) $r->answers, 'facts' => (array) $r->facts])->all(),
            ),
            'later' => count($letters) - count($shown),
            'positions' => array_values(array_filter((array) ($readings->last()?->facts['positions'] ?? []), fn ($p) => $p['active'] ?? true)),
        ];
    }

    /**
     * Лента по времени: письма, действия менеджера без письма, точки перечитывания. Точка стоит после писем той же минуты:
     * её читали уже с ними.
     *
     * @param  list<array<string, mixed>>  $letters  письма картины
     * @param  list<array{at: string, by: string, type: string}>  $events  StepOutcomeService::events()
     * @param  list<array{id: int, at: string, step: array, answers: array}>  $points
     * @return list<array<string, mixed>>
     */
    public static function rows(array $letters, array $events, array $points): array
    {
        $docs = [];
        foreach ($events as $e) {
            if (in_array($e['type'], ['kp', 'invoice'], true)) {
                $docs[substr($e['at'], 0, 16)] = $e['type'] === 'kp' ? 'КП' : 'счёт';
            }
        }
        $rows = [];
        foreach ($letters as $l) {
            $rows[] = ['type' => 'letter', 'key' => substr((string) $l['at'], 0, 16).' 0', 'at' => (string) $l['at'], 'letter' => $l, 'doc' => $docs[substr((string) $l['at'], 0, 16)] ?? null];
        }
        foreach ($events as $e) {
            if (isset(self::ACTIONS[$e['type']])) {
                $rows[] = ['type' => 'action', 'key' => substr($e['at'], 0, 16).' 1', 'at' => $e['at'], 'text' => self::ACTIONS[$e['type']], 'by' => $e['by']];
            }
        }
        $prev = null;
        foreach ($points as $p) {
            $rows[] = ['type' => 'point', 'key' => substr($p['at'], 0, 16).' 2', 'at' => $p['at'], 'id' => $p['id'], 'step' => $p['step'], 'answers' => $p['answers'], 'facts' => $p['facts'] ?? [],
                'changes' => self::changes($prev['answers'] ?? null, $p['answers']), 'same' => $prev !== null && ($prev['step']['verb'] ?? null) === ($p['step']['verb'] ?? null)];
            $prev = $p;
        }
        usort($rows, fn ($a, $b) => strcmp($a['key'], $b['key']));

        return $rows;
    }

    /** Текст письма для ленты: без подписи и служебных меток, не длиннее $limit знаков. */
    public static function text(string $snippet, int $limit = 420): string
    {
        $s = preg_replace('/ \[(?:client|manager|live|request|text)\]$/u', '', trim($snippet)) ?? '';
        $s = preg_replace('/\s*(?:^|\s)(?:--\s+(?=\p{Lu})|С уважением|С наилучшими пожеланиями|Best regards|With best regards|Kind regards|Отправлено из|Sent from).*$/isu', '', $s) ?? $s;

        return \Illuminate\Support\Str::limit(trim($s), $limit);
    }

    /**
     * Что система увидела нового с прошлого перечитывания. Модель каждый раз читает всю ленту и может назвать ту же нить
     * чуть иначе — поэтому нить узнаём по виду и письму, где она открылась, а уже закрытые к моменту появления не
     * показываем: это пересказ старого.
     *
     * @return list<array{mark: string, text: string, quote: ?string}>  mark: open / close / pos / decision
     */
    public static function changes(?array $prev, array $cur): array
    {
        $out = [];
        $key = fn (array $t) => ($t['kind'] ?? '').'|'.($t['opened'] ?? '');
        $kind = fn (array $t) => self::KINDS[$t['kind'] ?? ''] ?? (string) ($t['kind'] ?? '');

        $was = [];
        foreach ((array) ($prev['positions'] ?? []) as $p) {
            $was[(int) ($p['n'] ?? 0)] = $p;
        }
        foreach ((array) ($cur['positions'] ?? []) as $p) {
            $before = $was[(int) ($p['n'] ?? 0)] ?? null;
            if ($prev === null || ($before['asked'] ?? null) !== ($p['asked'] ?? null)) {
                $why = trim((string) ($p['why_not'] ?? '')).(! empty($p['dup_of']) ? ' поз. '.$p['dup_of'] : '');
                $out[] = ['mark' => 'pos', 'text' => 'позиция '.$p['n'].': '.match ($p['asked'] ?? null) {
                    'да' => 'клиент просит', 'нет' => 'не просит'.($why !== '' ? ' — '.$why : ''), default => 'не видно, просит ли',
                }, 'quote' => $p['quote'] ?? null];
            }
            if (! empty($p['ended']) && empty($before['ended'])) {
                $out[] = ['mark' => 'close', 'text' => 'позиция '.$p['n'].': просьба снята — '.($p['ended']['how'] ?? ''), 'quote' => $p['ended']['quote'] ?? null];
            }
        }
        foreach ((array) ($cur['missing'] ?? []) as $m) {
            $seen = array_filter((array) ($prev['missing'] ?? []), fn ($x) => ($x['what'] ?? null) === ($m['what'] ?? null));
            if ($seen === []) {
                $out[] = ['mark' => 'open', 'text' => 'просит то, чего нет в позициях: '.($m['what'] ?? ''), 'quote' => $m['quote'] ?? null];
            }
        }

        $open = [];
        foreach ((array) ($prev['threads'] ?? []) as $t) {
            if (empty($t['closed'])) {
                $open[$key($t)] = $t;
            }
        }
        $now = [];
        foreach ((array) ($cur['threads'] ?? []) as $t) {
            $now[$key($t)] = $t;
            if (empty($t['closed']) && ! isset($open[$key($t)])) {
                $out[] = ['mark' => 'open', 'text' => $kind($t).': '.($t['about'] ?? ''), 'quote' => $t['quote'] ?? null];
            }
        }
        foreach ($open as $k => $t) {
            $after = $now[$k] ?? null;
            if ($after === null || ! empty($after['closed'])) {
                $out[] = ['mark' => 'close', 'text' => $kind($t).': '.($t['about'] ?? '').' — '.($after['closed']['how'] ?? 'больше не видит'), 'quote' => $after['closed']['quote'] ?? null];
            }
        }

        $a = $prev['decision']['value'] ?? null;
        $b = $cur['decision']['value'] ?? null;
        if (($prev === null && $b !== null && $b !== 'нет') || ($prev !== null && $a !== $b)) {
            $out[] = ['mark' => 'decision', 'text' => 'решение клиента: '.($prev !== null ? ($a ?? '—').' → ' : '').$b, 'quote' => $cur['decision']['quote'] ?? null];
        }

        return $out;
    }
}
