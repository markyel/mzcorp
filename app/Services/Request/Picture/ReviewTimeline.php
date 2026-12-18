<?php

namespace App\Services\Request\Picture;

use App\Models\EmailAttachment;
use App\Models\EmailMessage;
use App\Models\PictureReviewCase as ReviewCase;
use App\Models\RequestPicture;
use App\Models\RequestReading;
use App\Services\Mail\EmailTextCleanerService;
use App\Services\Request\Reading\RequestFacts;
use App\Services\RequestItemParsingService;
use Illuminate\Support\Collection;

/**
 * Лента разбора для куратора (решение заказчика 18.12.2026): вся переписка и действия менеджера по порядку, под письмом,
 * после которого система перечитала заявку, — что она поняла нового и какой шаг выбрала. Данные заявки не меняет.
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

    /** После чего система перечитала заявку — словами куратора. */
    public const AFTER = ['client' => 'письма клиента', 'other' => 'письма клиента (другой адрес)', 'we_client' => 'нашего письма клиенту',
        'we_supplier' => 'нашего запроса поставщику', 'supplier' => 'ответа поставщика'];

    /** Чем закрыта нить. */
    public const BY = ['client' => 'письмом клиента', 'other' => 'письмом клиента', 'we_client' => 'нашим письмом', 'we_supplier' => 'нашим запросом поставщику',
        'supplier' => 'письмом поставщика', 'auto' => 'автоответом'];

    /** Почему клиент не просит позицию (LetterReadingPrompt, why_not); {dup} — название основной позиции. */
    public const WHY_NOT = ['дубль' => 'не отдельная просьба: повтор «{dup}»', 'часть комплекта' => 'отдельно не считаем: входит в комплект с «{dup}»',
        'вариант клиента' => 'вариант той же детали, основная — «{dup}»', 'подбор системы' => 'клиент не называл — подобрала система',
        'образец' => 'клиент назвал как образец', 'контекст' => 'названо к слову, не просьба', 'наша строка' => 'наша строка (аналог, доставка)',
        'из ответа поставщика' => 'из ответа поставщика, клиент не просил', 'строка прайса' => 'строка прайса, клиент не просил', 'не товар' => 'не товар',
        'разобрано ошибочно' => 'в письмах такой детали нет', 'из другой заявки' => 'из другой заявки'];

    public function __construct(private readonly StepOutcomeService $outcomes, private readonly EmailTextCleanerService $cleaner) {}

    /** @return Collection<int, RequestReading> все прочтения заявки — точки ленты */
    public static function readingsOf(ReviewCase $case): Collection
    {
        return RequestReading::query()->where('request_id', $case->request_id)->whereNotNull('answers')->whereNotNull('step')->orderBy('id')->get();
    }

    /**
     * @return array{rows: list<array>, positions: list<array>}
     */
    public function build(ReviewCase $case): array
    {
        $readings = self::readingsOf($case);
        $picture = (array) (RequestPicture::query()->where('request_id', $case->request_id)->first(['picture'])?->picture ?? []);
        $letters = array_values(array_filter((array) ($picture['letters'] ?? []), fn ($l) => ($l['request'] ?? null) === null));
        $ids = array_values(array_filter(array_column($letters, 'id'), 'is_int'));
        $files = EmailAttachment::query()->whereIn('email_message_id', $ids)->orderBy('id')->get()
            ->reject(fn (EmailAttachment $a) => EmailAttachment::isSignatureImage($a) || RequestItemParsingService::isOwnEmbeddedImage($a))->groupBy('email_message_id');
        // Текст письма — тот же, что читает система (RequestFacts): без цитат и без подписи; подпись — отдельно, свёрнутой.
        $texts = EmailMessage::withHistory()->withoutRawSource()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (EmailMessage $m) => [$m->id => RequestFacts::splitSignatures($this->cleaner->clientOwnText($m))])->all();
        $from = ($case->request?->created_at ?? $readings->first()?->created_at ?? now())->copy()->subMinutes(5);

        return [
            'rows' => self::rows(
                array_map(fn ($l) => $l + ['attachments' => is_int($l['id'] ?? null) ? ($files[$l['id']] ?? collect()) : collect(),
                    'own' => $texts[$l['id'] ?? ''] ?? null], $letters),
                $this->outcomes->events($case->request_id, $from, now()),
                $readings->map(fn (RequestReading $r) => ['id' => $r->id, 'at' => $r->created_at->format('Y-m-d H:i:s'), 'step' => (array) $r->step, 'answers' => (array) $r->answers, 'facts' => (array) $r->facts])->all(),
            ),
            'positions' => array_values(array_filter((array) ($readings->last()?->facts['positions'] ?? []), fn ($p) => $p['active'] ?? true)),
        ];
    }

    /**
     * Лента по времени: письма, действия менеджера без письма, точки перечитывания. Точка стоит сразу под письмом или
     * действием, после которого система перечитала заявку (последнее до неё, кроме автописьма): перечитывание ждёт
     * описаний вложений, и автоответ успевает лечь между письмом клиента и точкой — сам он перечитывания не вызывает.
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
        $rows = $causes = $sent = [];
        foreach ($letters as $l) {
            $sent[$l['id'] ?? ''] = ['at' => (string) $l['at'], 'who' => $l['who'] ?? null];
            $rows[] = $row = ['type' => 'letter', 'key' => substr((string) $l['at'], 0, 16).' 0', 'at' => (string) $l['at'], 'letter' => $l, 'doc' => $docs[substr((string) $l['at'], 0, 16)] ?? null];
            ($l['who'] ?? null) !== 'auto' && $causes[] = $row + ['after' => (self::AFTER[$l['who'] ?? ''] ?? 'письма').' '.substr((string) $l['at'], 11, 5)];
        }
        foreach ($events as $e) {
            if (isset(self::ACTIONS[$e['type']])) {
                $rows[] = $row = ['type' => 'action', 'key' => substr($e['at'], 0, 16).' 1', 'at' => $e['at'], 'text' => self::ACTIONS[$e['type']], 'by' => $e['by']];
                $causes[] = $row + ['after' => '«'.($e['by'] === 'manager' ? 'менеджер ' : '').self::ACTIONS[$e['type']].'» '.substr($e['at'], 11, 5)];
            }
        }
        usort($causes, fn ($a, $b) => strcmp($a['key'], $b['key']));
        $prev = null;
        foreach ($points as $p) {
            $cause = null;
            foreach ($causes as $c) {
                if (strcmp(substr($c['at'], 0, 16), substr($p['at'], 0, 16)) <= 0) {
                    $cause = $c;
                }
            }
            $names = array_column((array) ($p['facts']['positions'] ?? []), 'name', 'n');
            $rows[] = ['type' => 'point', 'key' => $cause !== null ? $cause['key'].'~' : substr($p['at'], 0, 16).' 2', 'at' => $p['at'], 'after' => $cause['after'] ?? null,
                'id' => $p['id'], 'step' => $p['step'], 'answers' => $p['answers'], 'facts' => $p['facts'] ?? [],
                'changes' => self::changes($prev['answers'] ?? null, $p['answers'], $names, $sent), 'same' => $prev !== null && ($prev['step']['verb'] ?? null) === ($p['step']['verb'] ?? null)];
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
     * Нить, пропавшая из ответа без отметки «закрыта», — не «закрыто»: модель её потеряла или молча сочла отвеченной.
     * Такую показываем отдельно (lost), чтобы куратор проверил.
     *
     * @param  array<int|string, string>  $names  номер позиции => название (facts.positions)
     * @param  array<int|string, array{at: string, who: ?string}>  $letters  письмо => когда и чьё: чем закрыта нить
     * @return list<array{mark: string, text: string, quote: ?string}>  mark: open / close / lost / pos / decision
     */
    public static function changes(?array $prev, array $cur, array $names = [], array $letters = []): array
    {
        $out = [];
        $key = fn (array $t) => ($t['kind'] ?? '').'|'.($t['opened'] ?? '');
        $kind = fn (array $t) => self::KINDS[$t['kind'] ?? ''] ?? (string) ($t['kind'] ?? '');
        $name = fn ($n) => isset($names[$n]) && trim((string) $names[$n]) !== '' ? \Illuminate\Support\Str::limit(trim((string) $names[$n]), 70) : 'позиция '.$n;

        $was = [];
        foreach ((array) ($prev['positions'] ?? []) as $p) {
            $was[(int) ($p['n'] ?? 0)] = $p;
        }
        foreach ((array) ($cur['positions'] ?? []) as $p) {
            $before = $was[(int) ($p['n'] ?? 0)] ?? null;
            if ($prev === null || ($before['asked'] ?? null) !== ($p['asked'] ?? null)) {
                $why = trim((string) ($p['why_not'] ?? ''));
                $dup = ! empty($p['dup_of']) ? $name($p['dup_of']) : null;
                $no = isset(self::WHY_NOT[$why]) && ($dup !== null || ! str_contains(self::WHY_NOT[$why], '{dup}'))
                    ? str_replace('{dup}', (string) $dup, self::WHY_NOT[$why])
                    : 'клиент не просит'.($why !== '' ? ': '.$why : '').($dup !== null ? ' («'.$dup.'»)' : '');
                $out[] = ['mark' => 'pos', 'text' => $name($p['n'] ?? 0).' — '.match ($p['asked'] ?? null) {
                    'да' => 'клиент просит', 'нет' => $no, default => 'не видно, просит ли клиент',
                }, 'quote' => $p['quote'] ?? null];
            }
            if (! empty($p['ended']) && empty($before['ended'])) {
                $out[] = ['mark' => 'close', 'text' => $name($p['n'] ?? 0).' — просьба снята: '.($p['ended']['how'] ?? ''), 'quote' => $p['ended']['quote'] ?? null];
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
            if ($after === null) {
                $out[] = ['mark' => 'lost', 'text' => $kind($t).': '.($t['about'] ?? '').' — пропал без объяснения: система больше его не упоминает, проверьте', 'quote' => null];
            } elseif (! empty($after['closed'])) {
                $by = $letters[$after['closed']['by'] ?? ''] ?? null;
                $out[] = ['mark' => 'close', 'text' => $kind($t).': '.($t['about'] ?? '').' — закрыто: '.(trim((string) ($after['closed']['how'] ?? '')) ?: 'да')
                    .($by !== null ? ' ('.(self::BY[$by['who'] ?? ''] ?? 'письмом').' '.substr($by['at'], 11, 5).')' : ''), 'quote' => $after['closed']['quote'] ?? null];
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
