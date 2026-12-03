<?php

namespace App\Services\Request\Dialog;

use App\Models\EmailMessage;
use App\Prompts\Request\LetterEssencePrompt;
use App\Services\AI\OpenAIChatService;
use App\Services\Mail\EmailTextCleanerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Шаг 0 пошагового разбора — «суть письма»: решающая модель не должна видеть шум (решение владельца продукта
 * 02.12.2026). Свой текст письма (без цитат — очисткой системы) → подпись, контакты, наши шаблоны режет код → строки-шум
 * называет модель, текст собирает код дословно (два отбора; строку выбрасываем, только если выбросили оба, и никогда —
 * строку с вопросом, просьбой, количеством или делом после приветствия). Вложения: картинки модель видит сама, документы
 * — текстом, наши КП и счета — строками из системы (в том числе названные в тексте нашего письма без вложения).
 */
class LetterEssenceService
{
    public function __construct(
        private readonly OpenAIChatService $chat,
        private readonly EmailTextCleanerService $cleaner,
    ) {
    }

    /**
     * @param  array{key: string, email_id: ?int, at: string, who: string, text: string}  $letter
     * @return array{text: string, files: list<array{name: string, what: string}>, noise: list<string>, docs: list<string>, raw: string}
     */
    public function essence(array $letter, ?string $context): array
    {
        $m = $letter['email_id'] ? EmailMessage::query()->find($letter['email_id']) : null;
        $own = $m ? $this->cleaner->clientOwnText($m) : (string) $letter['text'];
        [$docs, $parts, $images] = $this->attachments($m, $letter);
        // Наше письмо называет КП / счёт в тексте («Предложение МЗ-373053 от …»), а вложения в базе нет — документ тот же.
        if ($docs === [] && in_array($letter['who'], ['we_client', 'we_supplier'], true)
            && preg_match_all('/(?:предложени\p{L}*|кп)\s*(?:мз-?)\s*№?\s*(\d{6})|сч[её]т\p{L}*\s*(?:на оплату\s*)?(?:мз-?)\s*№?\s*(\d{4,6})/iu', $own, $mt, PREG_SET_ORDER)) {
            foreach ($mt as $mm) {
                if (($d = $this->document(($mm[1] ?? '') ?: ($mm[2] ?? ''), $letter['at'])) !== null) {
                    $docs[] = $d;
                }
            }
            $docs = array_values(array_unique($docs));
        }

        $lines = self::lines($own, $this->cleaner);
        $whoLabel = DialogState::WHO[$letter['who']] ?? $letter['who'];
        $user = LetterEssencePrompt::user($whoLabel, $lines, $parts, $context);
        $first = $this->ask($images ? array_merge([['type' => 'text', 'text' => $user]], $images) : $user);
        // Второй отбор (только текст): строку выбрасываем, лишь если её выбросили оба — пропуск сути опаснее лишней строки.
        $second = count($lines) > 1 ? $this->ask($user) : null;
        $drop = self::dropped($first, $lines);
        if ($second !== null) {
            $drop = array_intersect($drop, self::dropped($second, $lines));
        }
        $text = self::assemble($lines, $drop);

        $files = (array) ($first['files'] ?? []);

        return [
            'text' => $text,
            'files' => array_values(array_map(fn ($f) => ['name' => (string) ($f['name'] ?? '?'), 'what' => DialogState::str($f['what'] ?? '')], array_filter($files, fn ($f) => is_array($f) && ! empty($f['relevant'])))),
            'noise' => array_values(array_map(fn ($f) => (string) ($f['name'] ?? '?'), array_filter($files, fn ($f) => is_array($f) && empty($f['relevant'])))),
            'docs' => $docs,
            'raw' => $user,
        ];
    }

    /**
     * Строки своего текста письма после очистки кодом: подпись (готовой очисткой и по «*С уважением*»), наши шаблоны,
     * заглушки картинок, контакты и ссылки подписи. Ссылка без <> остаётся — она бывает позицией.
     *
     * @return list<string>
     */
    public static function lines(string $own, EmailTextCleanerService $cleaner): array
    {
        $own = $cleaner->removeSignature(str_replace("\r", '', $own));
        $own = (string) preg_replace('/\n[^\p{L}\n]*(с\s+уважением|с\s+наилучшими|best\s+regards|kind\s+regards|regards)\b.*$/isu', '', $own);

        return array_values(array_filter(array_map('trim', preg_split('/\R/u', trim($own)) ?: []), fn ($x) => $x !== ''
            && ! preg_match('/^(\[cid:[^\]]*\]|—|-{1,3}|№ заявки:.*|ЭДО \(.*|Идентификатор участника ЭДО.*|Примечание: сравнить\/уточнить.*|Отправлено из .*)$/u', $x)
            && ! preg_match('/^[\s*_]*(тел|моб|tel|phone|e-?mail|сайт|web|www\.|©)\b|^[\s*_]*(<https?:\/\/[^>\s]+>\s*)+$/iu', $x)));
    }

    /**
     * Какие строки выбросить по ответу модели: только названные и номером (±1 — номера она сдвигает), и первыми словами.
     *
     * @param  list<string>  $lines
     * @return list<int>
     */
    public static function dropped(?array $answer, array $lines): array
    {
        $norm = fn ($x) => mb_strtolower((string) preg_replace('/[\s\p{P}]+/u', '', (string) $x));
        $out = [];
        foreach ((array) ($answer['drop'] ?? []) as $d) {
            $st = $norm(is_array($d) ? ($d['starts'] ?? '') : '');
            if ($st === '') {
                continue;
            }
            $n = (int) ($d['n'] ?? 0) - 1;
            foreach (array_unique([$n, $n - 1, $n + 1]) as $j) {
                if (isset($lines[$j]) && str_starts_with($norm($lines[$j]), mb_substr($st, 0, 12))) {
                    $out[] = $j;

                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Суть — дословно оставшиеся строки. Не выбрасываются никогда: строка с делом после приветствия («Добрый день! Есть
     * ли в наличии пульт…»), строка с вопросом, просьбой или количеством. Выброшено всё, а текст короткий — это короткий
     * ответ («220»): оставляем как есть.
     *
     * @param  list<string>  $lines
     * @param  list<int>  $drop
     */
    public static function assemble(array $lines, array $drop): string
    {
        $drop = array_filter($drop, fn ($j) => mb_strlen(trim((string) preg_replace('/^\s*(добрый\s+(день|вечер)|доброе\s+утро|здравствуйте|приветствую|привет|hello|hi|dear\s+\S+)[\s!,.:)]*(\p{Lu}\p{Ll}+[\s!,.:)]+)?/iu', '', $lines[$j]))) < 15);
        $drop = array_filter($drop, fn ($j) => ! preg_match('/\?|пожалуйста|прошу|просим|просьба|нужн|необходим|пришлите|прислать|направьте|вышлите|уточните|сообщите|подскажите|\d+\s*(шт|штук|компл|ед)\b/iu', $lines[$j]));
        $text = implode("\n", array_values(array_filter($lines, fn ($x, $i) => ! in_array($i, $drop, true), ARRAY_FILTER_USE_BOTH)));
        if ($text === '' && $lines !== [] && mb_strlen(implode(' ', $lines)) < 300) {
            $text = implode("\n", $lines);
        }

        return $text;
    }

    /** @return array{0: list<string>, 1: list<string>, 2: list<array>} наши документы, перечень вложений, картинки для модели */
    private function attachments(?EmailMessage $m, array $letter): array
    {
        $docs = [];
        $parts = [];
        $images = [];
        if ($m === null) {
            return [$docs, $parts, $images];
        }
        $max = (int) config('services.request_dialog.max_images', 6);
        foreach (DB::table('email_attachments')->where('email_message_id', $m->id)->orderBy('id')->get() as $a) {
            $name = (string) $a->filename;
            if (preg_match('/(?:предложени\p{L}*|кп)\s*(?:мз-?)?\s*№?\s*(\d{6})|сч[её]т\p{L}*\s*(?:мз-?)?\s*№?\s*(\d{4,6})/iu', $name, $mm)
                && ($d = $this->document(($mm[1] ?? '') ?: ($mm[2] ?? ''), $letter['at'])) !== null) {
                $docs[] = $d;

                continue;
            }
            try {
                $path = Storage::disk($a->disk)->path($a->file_path);
            } catch (\Throwable) {
                $path = '';
            }
            if ($path === '' || ! is_file($path)) {
                $parts[] = "Вложение «{$name}»: файла нет";

                continue;
            }
            if (str_starts_with((string) $a->mime_type, 'image/')) {
                if ((int) $a->size_bytes < 4000 || count($images) / 2 >= $max) {
                    continue;   // иконки подписи / лимит картинок
                }
                $parts[] = "Картинка «{$name}»".($a->is_inline ? ' (в теле письма)' : '').' — ниже';
                $images[] = ['type' => 'text', 'text' => "Картинка «{$name}»:"];
                $images[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$a->mime_type.';base64,'.base64_encode((string) file_get_contents($path)), 'detail' => 'high']];

                continue;
            }
            $t = trim(self::documentText($path, $name));
            $parts[] = "Документ «{$name}»: ".($t !== '' ? mb_substr($t, 0, 3000) : '(текст не извлечён)');
        }

        return [$docs, $parts, $images];
    }

    /** Наш КП / счёт строками из системы — версия на момент письма (у КП с тем же номером бывают новые версии). */
    private function document(string $no, string $at): ?string
    {
        if ($no === '') {
            return null;
        }
        $q = DB::table('outbound_quotes')->where('document_number', $no)->where('created_at', '<=', \Illuminate\Support\Carbon::parse($at)->addMinutes(5))
            ->orderByDesc('created_at')->first(['id', 'document_type'])
            ?? DB::table('outbound_quotes')->where('document_number', $no)->orderBy('id')->first(['id', 'document_type']);
        if ($q === null) {
            return null;
        }
        $lines = DB::table('outbound_quote_items')->where('outbound_quote_id', $q->id)->orderBy('position')->get(['position', 'raw_article', 'raw_name', 'quantity'])
            ->map(fn ($l) => $l->position.') '.trim(($l->raw_article ? $l->raw_article.' ' : '').$l->raw_name).' — '.rtrim(rtrim((string) $l->quantity, '0'), '.').' шт')->all();

        return (str_contains((string) $q->document_type, 'invoice') ? 'счёт' : 'КП').' '.$no.': '.implode('; ', $lines);
    }

    /** Текст документа: pdf, xlsx/xls, doc, docx. */
    public static function documentText(string $path, string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        try {
            if ($ext === 'pdf') {
                return (string) shell_exec('pdftotext -layout -l 3 '.escapeshellarg($path).' - 2>/dev/null');
            }
            if ($ext === 'doc') {
                return (string) shell_exec('catdoc -d utf-8 '.escapeshellarg($path).' 2>/dev/null');
            }
            if (in_array($ext, ['xlsx', 'xls'], true)) {
                $out = [];
                foreach (\PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet()->toArray() as $row) {
                    $row = array_filter(array_map(fn ($c) => trim((string) $c), $row), fn ($c) => $c !== '');
                    if ($row) {
                        $out[] = implode(' | ', $row);
                    }
                }

                return implode("\n", $out);
            }
            if ($ext === 'docx') {
                $z = new \ZipArchive();
                if ($z->open($path) === true) {
                    $x = (string) $z->getFromName('word/document.xml');
                    $z->close();

                    return trim((string) preg_replace('/[ \t]+/', ' ', strip_tags(str_replace(['</w:p>', '<w:tab/>'], ["\n", ' '], $x))));
                }
            }
        } catch (\Throwable $e) {
            return '(не прочитан: '.$e->getMessage().')';
        }

        return '';
    }

    private function ask(string|array $content): ?array
    {
        for ($t = 0; $t < 2; $t++) {
            try {
                $res = $this->chat->chat([['role' => 'system', 'content' => LetterEssencePrompt::system()], ['role' => 'user', 'content' => $content]],
                    (string) config('services.request_dialog.model', 'gpt-4o-mini'), ['response_format' => ['type' => 'json_object'], 'temperature' => 0, 'max_tokens' => 2500]);
                $a = json_decode((string) ($res['content'] ?? ''), true);
                if (is_array($a)) {
                    return $a;
                }
            } catch (\Throwable $e) {
                Log::warning('LetterEssence: model failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }

        return null;
    }
}
