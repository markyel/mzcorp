<?php

namespace App\Services\Request\Picture;

use App\Models\EmailMessage;
use App\Models\RequestPicture;
use App\Services\Mail\CitedOutboundQuoteRouter;

/**
 * Экзамен разбора переписки заявки (requests:dialog-replay): корпус открытых заявок с замороженным входом модели
 * (картина без разбора) и эталон, размеченный по полным текстам писем: вопросы сторон (кто, кому, к каким позициям,
 * каким письмом ответили) и слова клиента о фактах.
 *
 * Сравнение «на уровне писем» — то, от чего зависят долги картины: по направлению и письму — остался ли открытый вопрос
 * и к каким позициям. Просьбы клиента о КП / цене и вопросы из писем связанной заявки не считаются — их не берёт и
 * RequestPictureDialog::apply. Корпус 01.12.2026: 150 заявок; два разметчика независимо совпали в 18 из 20 открытых
 * наших вопросов клиенту.
 */
class PictureDialogReplay
{

    public function __construct(
        private readonly RequestPictureDialog $dialog,
        private readonly CitedOutboundQuoteRouter $router,
        private readonly RequestPictureDialogSteps $steps,
    ) {}

    /** Запись корпуса: вход модели (картина без разбора) и полные тексты писем для разметки. */
    public function record(RequestPicture $row): ?array
    {
        $p = (array) $row->picture;
        $human = RequestPictureDialog::humanLetters($p);
        if (count($human) < 3) {
            return null;
        }
        $letters = [];
        foreach ($human as $i => $l) {
            $text = $l['snippet'];
            if (is_int($l['id']) && ($m = EmailMessage::query()->find($l['id']))) {
                $text = trim((string) preg_replace('/[ \t]+/u', ' ', $this->router->ownBodyText($m)));
            }
            $letters[] = ['i' => $i, 'id' => $l['id'], 'at' => $l['at'], 'who' => $l['who'], 'from' => $l['from'], 'to' => $l['to'], 'request' => $l['request'],
                'channel' => $l['channel'], 'subject' => $l['subject'], 'files' => $l['files'], 'text' => mb_substr($text, 0, 3000)];
        }

        return [
            'code' => $p['request']['code'], 'request_id' => $p['request']['id'],
            'picture' => array_diff_key($p, ['dialog' => 1, 'chronicle' => 1]),
            'letters' => $letters,
            'positions' => array_map(fn ($q) => ['n' => $q['n'], 'name' => $q['name'], 'article' => $q['article'], 'active' => $q['active'], 'state' => $q['state_label']], $p['positions']),
            'documents' => array_map(fn ($d) => ['type' => $d['type'], 'number' => $d['number'] ?? null, 'at' => $d['at'] ?? null, 'payment' => $d['payment']['state'] ?? null], $p['documents'] ?? []),
        ];
    }

    /** Разбор моделью по замороженному входу; вопросы — с номерами писем, как в эталоне. */
    public function run(array $r): ?array
    {
        return self::format($r, $this->dialog->analyze($r['picture'], null));
    }

    /** Пошаговый разбор (RequestPictureDialogSteps) по тому же входу: письма по одному, с самого первого. */
    public function runSteps(array $r): ?array
    {
        return self::format($r, $this->steps->advance($r['picture'], null));
    }

    /** Разбор — в вид эталона: номера писем вместо id. */
    private static function format(array $r, ?array $d): ?array
    {
        if ($d === null) {
            return null;
        }
        $idx = [];
        foreach (RequestPictureDialog::humanLetters($r['picture']) as $i => $l) {
            $idx[(string) $l['id']] = $i;
        }

        return [
            'questions' => array_map(fn ($q) => ['i' => $idx[(string) $q['letter_id']] ?? null, 'from' => $q['from'], 'to' => $q['to'], 'q' => $q['q'],
                'positions' => $q['positions'] ?? [], 'answer_i' => $q['answer_letter_id'] !== null ? ($idx[(string) $q['answer_letter_id']] ?? null) : null], $d['questions']),
            'claims' => array_map(fn ($c) => ['i' => $idx[(string) $c['letter_id']] ?? null, 'who' => $c['who'], 'kind' => $c['kind'], 'text' => $c['text']], $d['claims']),
        ];
    }

    /**
     * Открытые вопросы по письмам: «мы>клиент#3» => позиции.
     *
     * @param  array<int, bool>  $linkedLetters  номера писем связанной заявки
     * @param  array<int, bool>|null  $skipLetters  письма клиента, где по эталону только просьба о КП / цене — пропускаются
     *                                                 у обеих сторон (одно письмо разные формулировки иначе режут по-разному)
     * @return array<string, list<int>>
     */
    public static function openByLetter(array $questions, array $linkedLetters, ?array $skipLetters = null): array
    {
        $out = [];
        foreach ($questions as $q) {
            if (! empty($q['linked']) || isset($linkedLetters[$q['i'] ?? -1]) || ($q['answer_i'] ?? null) !== null
                || isset($skipLetters[$q['i'] ?? -1])
                || ($skipLetters === null && ($q['from'] ?? '') === 'клиент' && RequestPictureDialog::isQuoteAsk((string) ($q['q'] ?? '')))) {
                continue;
            }
            $k = ($q['from'] ?? '?').'>'.($q['to'] ?? '?').'#'.($q['i'] ?? '?');
            $out[$k] = array_values(array_unique(array_merge($out[$k] ?? [], array_map('intval', (array) ($q['positions'] ?? [])))));
        }

        return $out;
    }

    /**
     * Сравнение с эталоном по корпусу.
     *
     * @param  array<string, array>  $gold  код => {questions, claims}
     * @param  array<string, array>  $test  код => {questions, claims}
     * @param  array<string, array>  $corpus  код => запись корпуса
     * @return array{dirs: array<string, array{tp: int, fn: int, fp: int}>, positions: array<string, int>, misses: list<string>}
     */
    public static function compare(array $gold, array $test, array $corpus): array
    {
        $dirs = [];
        $pos = ['same' => 0, 'part' => 0, 'empty' => 0, 'diff' => 0];
        $misses = [];
        foreach ($gold as $code => $g) {
            if (! isset($test[$code])) {
                continue;
            }
            $linked = [];
            foreach ($corpus[$code]['letters'] ?? [] as $l) {
                if ($l['request']) {
                    $linked[$l['i']] = true;
                }
            }
            // Письма клиента, где по эталону только просьбы о КП / цене, — мимо для обеих сторон; в остальных письмах
            // формулировка модели решает сама (так же, как в RequestPictureDialog::apply).
            $byLetter = collect($g['questions'] ?? [])->filter(fn ($q) => ($q['from'] ?? '') === 'клиент')->groupBy('i');
            $quoteLetters = $byLetter->filter(fn ($qs) => $qs->every(fn ($q) => RequestPictureDialog::isQuoteAsk((string) $q['q'])))->map(fn () => true)->all();
            $go = self::openByLetter($g['questions'] ?? [], $linked, $quoteLetters);
            $to = array_filter(self::openByLetter($test[$code]['questions'] ?? [], $linked, $quoteLetters),
                fn ($k) => ! str_starts_with($k, 'клиент>') || $byLetter->has((int) explode('#', $k)[1])
                    || ! RequestPictureDialog::isQuoteAsk(implode(' ', array_column(array_filter($test[$code]['questions'] ?? [], fn ($q) => ($q['i'] ?? null) === (int) explode('#', $k)[1] && ($q['from'] ?? '') === 'клиент'), 'q'))),
                ARRAY_FILTER_USE_KEY);
            foreach (array_unique(array_merge(array_keys($go), array_keys($to))) as $k) {
                $d = explode('#', $k)[0];
                $r = isset($go[$k], $to[$k]) ? 'tp' : (isset($go[$k]) ? 'fn' : 'fp');
                $dirs[$d] ??= ['tp' => 0, 'fn' => 0, 'fp' => 0];
                $dirs[$d][$r]++;
                if ($r === 'tp' && $d === 'мы>клиент') {
                    $a = $go[$k];
                    $b = $to[$k];
                    sort($a);
                    sort($b);
                    $pos[$a === $b ? 'same' : ($b === [] ? 'empty' : (array_intersect($a, $b) ? 'part' : 'diff'))]++;
                }
                if ($r !== 'tp' && $d === 'мы>клиент') {
                    $misses[] = $code.' · '.($r === 'fn' ? 'потерян или «отвечен» зря' : 'лишний или «открыт» зря').' · письмо '.explode('#', $k)[1];
                }
            }
        }

        return ['dirs' => $dirs, 'positions' => $pos, 'misses' => $misses];
    }
}
