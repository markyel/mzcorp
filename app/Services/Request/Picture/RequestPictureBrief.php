<?php

namespace App\Services\Request\Picture;

use App\Enums\MailDirection;
use App\Models\EmailMessage;
use App\Models\Request;
use App\Models\RequestPicture;
use App\Services\Mail\EmailTextCleanerService;
use Illuminate\Support\Carbon;

/**
 * Картина заявки кратко — для разбора ответа клиента (RequestItemParsingService::decideClarifications): состояние
 * заявки ДО письма. Без неё разбор читал ответ сам по себе: «у нас нет пульта, поэтому мы его и заказываем» (ответ на
 * «пришлите фото пульта») стал новой позицией «Пульт управления лифтом» (MZ2026-03621, 30.11.2026).
 *
 * Состав: на что отвечает клиент (наше последнее письмо ему), наши вопросы без ответа, суть последних писем, этап
 * каждой позиции. Картины нет (заявка до 09.11) — наше последнее письмо из базы.
 */
class RequestPictureBrief
{
    private const LETTERS = 4;

    private const QUESTIONS = 5;

    private const TEXT_LIMIT = 600;

    public function __construct(private readonly EmailTextCleanerService $cleaner) {}

    /**
     * @param  string|null  $replyType  как понял письмо классификатор (InboundIntentClassifier: clarification_response,
     *                                  additional_items, …)
     * @return array{reply_type: ?string, answering: ?array{at: string, text: string}, open_questions: list<array{q: string, at: string}>,
     *               recent_letters: list<array{at: string, who: string, text: string}>, states: array<int, string>}
     */
    public function forLetter(Request $request, EmailMessage $letter, ?string $replyType = null): array
    {
        $at = ($letter->sent_at ?? $letter->created_at ?? now())->format('Y-m-d H:i');
        $raw = RequestPicture::query()->where('request_id', $request->id)->value('picture');
        $picture = is_string($raw) ? (array) json_decode($raw, true) : (array) $raw;
        $before = fn (array $x) => (string) ($x['at'] ?? '') !== '' && (string) $x['at'] <= $at && (int) ($x['id'] ?? $x['letter_id'] ?? 0) !== (int) $letter->id;

        $gists = (array) ($picture['dialog']['gists'] ?? []);
        $letters = collect((array) ($picture['letters'] ?? []))->filter($before)
            ->reject(fn ($l) => ($l['who'] ?? null) === 'auto')->values();
        $recent = $letters->take(-self::LETTERS)->map(fn ($l) => [
            'at' => (string) $l['at'],
            'who' => self::who((string) ($l['who'] ?? '')),
            'text' => self::cut((string) ($gists[$l['id']] ?? self::ownText((string) ($l['snippet'] ?? ''))), 200),
        ])->values()->all();

        $ours = $letters->last(fn ($l) => ($l['who'] ?? null) === 'we_client');
        $answering = $ours !== null
            ? ['at' => (string) $ours['at'], 'text' => self::cut(self::ownText((string) ($ours['snippet'] ?? '')), self::TEXT_LIMIT)]
            : $this->lastOursFromMail($request, $letter);

        $questions = collect((array) ($picture['dialog']['questions'] ?? []))
            ->filter(fn ($q) => ($q['from'] ?? null) === 'мы' && $before($q))
            ->reject(fn ($q) => ($q['answered_at'] ?? null) && (string) $q['answered_at'] <= $at && (int) ($q['answer_letter_id'] ?? 0) !== (int) $letter->id)
            ->take(-self::QUESTIONS)
            ->map(fn ($q) => ['q' => self::cut((string) $q['q'], 200), 'at' => (string) $q['at']])->values()->all();

        $states = collect((array) ($picture['positions'] ?? []))
            ->filter(fn ($p) => ! empty($p['active']) && isset($p['n']))
            ->mapWithKeys(fn ($p) => [(int) $p['n'] => (string) ($p['state_label'] ?? '')])->all();

        return [
            'reply_type' => $replyType,
            'answering' => $answering,
            'open_questions' => $questions,
            'recent_letters' => $recent,
            'states' => $states,
        ];
    }

    /** Картины нет — наше последнее письмо клиенту по заявке до этого письма (без автописем и запросов поставщикам). */
    private function lastOursFromMail(Request $request, EmailMessage $letter): ?array
    {
        $at = $letter->sent_at ?? $letter->created_at ?? now();
        $ours = EmailMessage::query()->where('related_request_id', $request->id)
            ->where('direction', MailDirection::Outbound->value)->whereNull('supplier_inquiry_id')
            ->where('sent_at', '<=', $at)->where('id', '!=', $letter->id)
            ->orderByDesc('sent_at')->limit(3)->get(['id', 'sent_at', 'body_plain', 'body_html']);
        foreach ($ours as $m) {
            $text = trim($this->cleaner->removeSignature($this->cleaner->cutQuotedReplyTail((string) ($m->body_plain ?: strip_tags((string) $m->body_html)))));
            // Автоуведомление «Ваше письмо получено, номер заявки…» — не то, на что отвечают.
            if ($text === '' || preg_match('/принято в работу|номер вашей заявки/iu', $text) === 1) {
                continue;
            }

            return ['at' => Carbon::parse($m->sent_at)->format('Y-m-d H:i'), 'text' => self::cut($text, self::TEXT_LIMIT)];
        }

        return null;
    }

    private static function who(string $who): string
    {
        return match ($who) {
            'client' => 'клиент',
            'we_client' => 'мы → клиенту',
            'we_supplier' => 'мы → поставщику',
            'supplier' => 'поставщик',
            default => $who,
        };
    }

    /** Отрывок письма из картины без подписи («-- С уважением …»). */
    private static function ownText(string $snippet): string
    {
        $snippet = preg_split('/\s--\s|\*?С уважением/u', $snippet, 2)[0] ?? $snippet;

        return trim((string) preg_replace('/\s+/u', ' ', $snippet));
    }

    private static function cut(string $s, int $limit): string
    {
        $s = trim($s);

        return mb_strlen($s) > $limit ? rtrim(mb_substr($s, 0, $limit - 1)).'…' : $s;
    }

}
