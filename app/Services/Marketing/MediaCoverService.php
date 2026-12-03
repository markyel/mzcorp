<?php

namespace App\Services\Marketing;

use App\Services\AI\OpenAIChatService;
use App\Services\AI\OpenAIImageService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Анонсовая обложка поста — одна сгенерированная картинка, своя для каждого
 * поста и по его содержанию.
 *
 * Заказчик (12.10.2026): к постам — обложка, сначала к ассортиментным, затем ко
 * всем типам. 13.10: детали, нарисованные по названиям позиций, вызывали у
 * специалистов сомнения — ассортиментный пост теперь получает сцену из НАШИХ
 * деталей, перерисованных по каталожным фото (CatalogCoverSceneService). Нет
 * хотя бы двух годных фото — сцена без деталей крупным планом (склад, лифты),
 * чтобы не выдумывать конкретную деталь. Совет по категории — та же сцена из
 * одной детали: самой спрашиваемой позиции категории. Новость, дайджест и
 * совет без годного фото — сцена по смыслу текста, только архитектура.
 * С 03.12.2026 те же детали может держать модель месяца из нашего календаря
 * (CalendarModelCoverService, включается в «Настройках»).
 * Текст на картинку модель не пишет (кириллицу она путает) — заголовок
 * накладываем сами шрифтом PT Sans.
 */
class MediaCoverService
{
    /** Ассортиментные подборки: обложка из деталей поста. */
    public const SOURCES = ['catalog_new', 'catalog_price', 'stock_arrivals', 'weekly_roundup'];

    private const DIR = 'media-covers';

    /** Сцена с моделью календаря: доля высоты картинки над плашкой — детали модель ставит на 72–80% высоты. */
    private const KEEP_ABOVE = 0.85;

    public function __construct(
        private readonly OpenAIChatService $openai,
        private readonly OpenAIImageService $images,
        private readonly CatalogCoverSceneService $catalogScene,
        private readonly MediaDataService $data,
    ) {
    }

    /** Обложки включены: ко всем постам площадок, куда публикуем сами. */
    public static function enabled(): bool
    {
        return (bool) config('services.openai.media_cover.enabled', true);
    }

    /**
     * @return array{ok: bool, url: ?string, message: string}
     */
    public function make(string $title, string $body, ?string $source, ?string $subjectKey = null): array
    {
        if (trim($title.$body) === '') {
            return ['ok' => false, 'url' => null, 'message' => 'пустой пост — не из чего собрать обложку'];
        }

        try {
            $catalog = in_array($source, self::SOURCES, true);
            $scene = null;
            // Фон, компоновка и свет — по типу поста и дню выпуска: соседние посты не одной картинкой (03.12.2026).
            $style = CatalogCoverSceneService::style($source, (int) now()->format('z'));
            if ($catalog) {
                $scene = $this->catalogScene->scene($body, $style);
            } elseif ($source === 'request_tips' && ($photo = $this->data->tipPhotoUrl($subjectKey)) !== null) {
                $scene = $this->catalogScene->sceneForPhoto($photo, $style);
            }
            // День выпуска + заголовок: еженедельная тема меняет сюжет от выпуска к выпуску, два поста одного дня — разные.
            $seed = (int) now()->format('z') + (int) (crc32($title) % 97);
            $jpeg = $scene !== null
                ? $this->compose($scene['image'], $title, fitObjects: $scene['studio'], keepAbove: $scene['studio'] ? null : self::KEEP_ABOVE)
                : $this->compose($this->images->generate($this->scenePrompt($catalog
                    ? self::motif($source, $seed).' '.self::LIGHTING[$seed % count(self::LIGHTING)]
                    : $this->scene($title, $body, $source, self::motif($source, $seed), self::LIGHTING[$seed % count(self::LIGHTING)]))), $title);
        } catch (\Throwable $e) {
            Log::warning('MediaCoverService: cover failed', ['error' => $e->getMessage()]);

            return ['ok' => false, 'url' => null, 'message' => $e->getMessage()];
        }

        $name = Str::uuid()->toString().'.jpg';
        Storage::disk('public')->put(self::DIR.'/'.$name, $jpeg);

        return ['ok' => true, 'url' => route('media.cover', ['name' => $name]), 'message' => ''];
    }

    /** Удалить файл нашей обложки (при замене в черновике). Чужие адреса не трогаем. */
    public function forget(string $url): void
    {
        $prefix = rtrim(route('media.cover', ['name' => 'x']), 'x');
        if (str_starts_with($url, $prefix)) {
            $name = basename(substr($url, strlen($prefix)));
            if (self::validName($name)) {
                Storage::disk('public')->delete(self::DIR.'/'.$name);
            }
        }
    }

    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[a-f0-9-]{36}\.jpg$/', $name);
    }

    public static function path(string $name): string
    {
        return Storage::disk('public')->path(self::DIR.'/'.$name);
    }

    /**
     * Сюжеты запасной обложки — пост без годных фото деталей (новые позиции, как правило, без фото), новость, дайджест.
     * Только то, где нечего додумать: здания, холлы, склад, отгрузка; лифты и эскалаторы — целиком и издали (13.10
     * машинное помещение дало выдуманную лебёдку). До 03.12.2026 сюжетов было три на все посты, а модель сцен сводила
     * всё к атриуму с эскалатором и коробками — лента повторялась. Теперь сюжет и время суток сменяются по дню выпуска.
     */
    private const MOTIFS = [
        'A modern residential tower with a panoramic glass elevator shaft running up its facade, seen from the street, the whole building in the frame.',
        'A skyline of modern high-rise office buildings seen from a wide avenue, the towers in full height.',
        'A long tidy warehouse aisle between tall metal racks of plain closed cardboard boxes, seen along the aisle, one person seen from behind pushing a hand truck far away.',
        'A bright packing table in a warehouse: a few plain cardboard boxes being sealed with tape, only hands visible, no labels.',
        'A plain white delivery van with open rear doors being loaded with plain cardboard boxes in a quiet courtyard, seen from behind, no markings on the van.',
        'A calm modern office lobby with a row of closed brushed steel elevator doors seen from a distance across a polished stone floor.',
        'A multi-level shopping centre atrium seen from an upper floor, escalators crossing between the levels in a wide shot.',
        'A modern business centre facade of glass curtain walls reflecting the sky, low angle from the plaza in front of it.',
        'A long underground metro escalator tunnel seen from the top landing, the escalators running far down in perspective.',
    ];

    /** Время суток и свет — тоже по очереди. */
    private const LIGHTING = [
        'Morning sun with long soft shadows.',
        'Soft overcast daylight.',
        'Warm golden hour light.',
        'Blue hour at dusk with warm lights glowing in the windows.',
    ];

    /** Сюжет запасной обложки: по дню выпуска, у разных типов постов — со сдвигом, чтобы соседние дни не совпадали. */
    private static function motif(?string $source, int $seed): string
    {
        $shift = ['stock_arrivals' => 2, 'catalog_price' => 5, 'catalog_new' => 7, 'weekly_roundup' => 3, 'industry_digest' => 1, 'news' => 4][$source] ?? 0;

        return self::MOTIFS[($seed + $shift) % count(self::MOTIFS)];
    }

    private function scenePrompt(string $scene): string
    {
        return 'Editorial illustration for a social media post of an elevator and escalator spare parts supplier. '
            .'Scene: '.$scene.' '
            .'Photorealistic, natural soft light, clean modern look, calm colours, shallow depth of field. '
            .'People only if the scene needs them: seen from behind or at a distance, no identifiable faces. '
            .self::RESTRICTIONS;
    }

    // Запреты на технику здесь не перечисляем: список «no winches, sheaves…»
    // модель картинок прочла как подсказку и поставила на склад шестерни
    // (13.10). Описываем, ЧТО в кадре, — запреты только в промпте сцены (чат).
    private const RESTRICTIONS = 'Strictly no text, letters, digits, logos, brand names, labels, stickers, signs, QR codes or markings anywhere in the image. '
        .'The frame contains only architecture, interiors, city views, shelves and plain closed boxes, unmarked vehicles, hands and people seen from behind; '
        .'elevators and escalators appear only as part of the building, seen whole from a distance. '
        .'Keep the bottom third of the frame calm and uncluttered for a caption.';

    /**
     * Сцена по смыслу поста без артикулов — только архитектура: здания, холлы
     * с закрытыми дверями лифтов издали, атриумы, эскалаторы общим планом,
     * склад. Технику крупным планом модель додумывает (13.10: панель вызова с
     * выдуманными символами, ролик с рулеткой) — её нет. Модель описывает
     * картинку по-английски, без брендов и надписей.
     */
    private function scene(string $title, string $body, ?string $source, string $motif, string $lighting): string
    {
        $kind = match ($source) {
            'request_tips' => 'a practical tip for customers on how to request a spare part',
            'industry_digest' => 'a digest of elevator industry news',
            'weekly_roundup' => 'a weekly review of new catalog items, price drops and stock arrivals',
            'news' => 'company news',
            default => 'a post',
        };

        $res = $this->openai->chat([
            ['role' => 'system', 'content' => 'You design a cover picture for a Russian social media post of an elevator and escalator spare parts supplier. '
                .'Read the post and describe ONE concrete photorealistic scene that matches its mood and subject (2 sentences, English). '
                .'Use architecture and logistics only: modern buildings and city views, lobbies with closed elevator doors seen from a distance, atriums and escalators in a wide shot, '
                .'warehouses with plain boxes, packing and loading of plain boxes. '
                .'Use exactly the given motif as the subject of the picture — do not replace it with a lobby or an atrium; adapt only details, mood and season to the post. '
                .'Do not put shelves with boxes, an atrium and escalators into one frame — one clear subject per picture. '
                .'Never show close-ups of spare parts, machinery, machine rooms, control panels, call buttons, displays, tools or measuring tapes: '
                .'an invented technical detail makes specialists distrust the post. '
                .'No text, signs, logos, brands, screens with text, documents with text, recognisable landmarks or identifiable faces. '
                .'Answer JSON {"scene": "..."}.'],
            ['role' => 'user', 'content' => 'Type: '.$kind."\nMotif: ".$motif."\nLight: ".$lighting."\nTitle: ".$title."\n\n".mb_substr($body, 0, 3000)],
        ], (string) config('services.openai.media_cover.scene_model', 'gpt-4o-mini'), ['response_format' => ['type' => 'json_object'], 'temperature' => 0.4]);

        $scene = trim((string) (json_decode((string) ($res['content'] ?? ''), true)['scene'] ?? ''));
        if ($scene === '') {
            throw new \RuntimeException('не удалось придумать сцену для обложки');
        }

        return $scene;
    }

    /**
     * Обложка: иллюстрация на весь кадр, внизу полупрозрачная плашка «матовое
     * стекло» с заголовком (PT Sans Bold, красный акцент) и подписью myzip.ru.
     * Градиентов нет — решение заказчика 13.10.2026 (вариант «A»).
     *
     * $fitObjects — сцена из деталей на однотонном фоне: детали находим по
     * отличию от фона и кадрируем крупно — сверху небольшой отступ, низ чуть
     * заходит под плашку, крайние детали могут быть слегка подрезаны.
     *
     * $keepAbove — сцена с моделью календаря: доля высоты картинки, которая должна остаться над плашкой (см. liftScene).
     */
    public function compose(string $image, string $title, bool $fitObjects = false, ?float $keepAbove = null): string
    {
        $src = @imagecreatefromstring($image);
        if ($src === false) {
            throw new \RuntimeException('картинка не читается');
        }
        $w = self::W;
        $h = self::H;
        // Эмодзи в PT Sans нет — вместо них были бы квадраты.
        $title = trim((string) preg_replace(['/[\p{So}\p{Sk}\p{Cs}\x{FE0F}\x{200D}]+/u', '/\s+/u'], ['', ' '], $title));

        $bold = resource_path('fonts/PTSans-Bold.ttf');
        $regular = resource_path('fonts/PTSans-Regular.ttf');
        $margin = (int) round($w * 0.06);
        $size = $h * 0.07;
        $lines = $this->wrap($title, $bold, $size, $w - 2 * $margin - 24);
        while (count($lines) > 2 && $size > $h * 0.045) {
            $size *= 0.9;
            $lines = $this->wrap($title, $bold, $size, $w - 2 * $margin - 24);
        }
        $lines = array_slice($lines, 0, 2);
        $lineH = (int) round($size * 1.25);
        $subSize = $h * 0.028;
        // Верх букв первой строки и низ подписи — от верха строки: плашка
        // охватывает текст с равными полями сверху и снизу.
        $capOff = (int) round($lineH - $size * 0.25 + imagettfbbox($size, 0, $bold, 'СН')[7]);
        $subBase = $lineH * count($lines) + (int) round($subSize * 1.9);
        $subBottom = $subBase + (int) imagettfbbox($subSize, 0, $regular, 'зу')[1];
        $pad = (int) round($h * 0.05);
        $plateH = $subBottom - $capOff + 2 * $pad;
        $plateTop = $h - $plateH;

        $img = imagecreatetruecolor($w, $h);
        if ($keepAbove !== null) {
            self::liftScene($img, $src, $plateTop, $keepAbove);
        } else {
            [$sx, $sy, $sw, $sh] = $fitObjects
                ? $this->objectsFrame($src, $plateTop)
                : self::coverFrame(imagesx($src), imagesy($src), $w, $h);
            imagecopyresampled($img, $src, 0, 0, $sx, $sy, $w, $h, $sw, $sh);
        }
        imagedestroy($src);

        // Матовое стекло: размытая подложка + полупрозрачный тёмный слой.
        $glass = imagecreatetruecolor($w, $plateH);
        imagecopy($glass, $img, 0, 0, 0, $plateTop, $w, $plateH);
        for ($i = 0; $i < 25; $i++) {
            imagefilter($glass, IMG_FILTER_GAUSSIAN_BLUR);
        }
        imagecopy($img, $glass, 0, $plateTop, 0, 0, $w, $plateH);
        imagedestroy($glass);
        imagefilledrectangle($img, 0, $plateTop, $w, $h, imagecolorallocatealpha($img, 14, 17, 22, 62));

        $white = imagecolorallocate($img, 255, 255, 255);
        $soft = imagecolorallocatealpha($img, 255, 255, 255, 25);
        $red = imagecolorallocate($img, 0xD3, 0x20, 0x27);
        $top = $plateTop + $pad - $capOff;
        $bottom = $top + $lineH * count($lines);
        imagefilledrectangle($img, $margin, $top + (int) round($size * 0.15), $margin + 9, $bottom - (int) round($size * 0.2), $red);
        foreach ($lines as $i => $line) {
            imagettftext($img, $size, 0, $margin + 24, $top + $lineH * ($i + 1) - (int) round($size * 0.25), $white, $bold, $line);
        }
        imagettftext($img, $subSize, 0, $margin + 24, $top + $subBase, $soft, $regular, 'myzip.ru · запчасти для лифтов и эскалаторов');

        ob_start();
        imagejpeg($img, null, 88);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    /** Размер обложки. */
    private const W = 1536;

    private const H = 1024;

    /**
     * Кадр сцены с деталями [x, y, ширина, высота] в координатах исходника.
     * Детали — пиксели, заметно отличные от фона той же строки у левого края.
     *
     * @return array{int, int, int, int}
     */
    private function objectsFrame(\GdImage $src, int $plateTop): array
    {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $x0 = $sw;
        $y0 = $sh;
        $x1 = 0;
        $y1 = 0;
        for ($y = 0; $y < $sh; $y += 2) {
            $ref = imagecolorat($src, 4, $y);
            for ($x = 0; $x < $sw; $x += 2) {
                $c = imagecolorat($src, $x, $y);
                $d = abs((($c >> 16) & 255) - (($ref >> 16) & 255)) + abs((($c >> 8) & 255) - (($ref >> 8) & 255)) + abs(($c & 255) - ($ref & 255));
                if ($d > 60) {
                    $x0 = min($x0, $x);
                    $x1 = max($x1, $x);
                    $y0 = min($y0, $y);
                    $y1 = max($y1, $y);
                }
            }
        }
        if ($x1 - $x0 < $sw * 0.2 || $y1 - $y0 < $sh * 0.1) {
            return self::coverFrame($sw, $sh, self::W, self::H);
        }

        $bw = $x1 - $x0;
        $bh = $y1 - $y0;
        $topGap = (int) round(self::H * 0.05);
        $under = (int) round((self::H - $plateTop) * 0.12);
        // Крупно, но по ширине подрезаем не больше ~4% с каждой стороны.
        $s = min(($plateTop + $under - $topGap) / $bh, (self::W * 1.08) / $bw);
        $topGap = (int) max($topGap, ($plateTop + $under) - $bh * $s);

        $cw = (int) round(self::W / $s);
        $ch = (int) round(self::H / $s);
        $cx = (int) round(($x0 + $x1) / 2 - $cw / 2);
        $cy = (int) round($y0 - $topGap / $s);
        // Кадр не выходит за исходник — сдвигаем внутрь.
        $cx = max(0, min($cx, $sw - $cw));
        $cy = max(0, min($cy, $sh - $ch));

        return [$cx, $cy, min($cw, $sw), min($ch, $sh)];
    }

    /**
     * Сцена с моделью календаря: детали модель ставит на 72–80% высоты кадра — ровно на плашку (пробы 03.12.2026,
     * промптом не сдвигается). Картинку уменьшаем и прижимаем к верху так, чтобы над плашкой осталась доля $keep её
     * высоты; поля по бокам — та же картинка, сильно размытая и чуть притушенная.
     */
    private static function liftScene(\GdImage $img, \GdImage $src, int $plateTop, float $keep): void
    {
        [$sx, $sy, $sw, $sh] = self::coverFrame(imagesx($src), imagesy($src), self::W, self::H);
        $s = min(1.0, $plateTop / ($keep * self::H));

        // Размытие уменьшением: в 8 раз меньше, несколько проходов, обратно через промежуточный размер — без «квадратиков».
        $small = imagecreatetruecolor(intdiv(self::W, 8), intdiv(self::H, 8));
        imagecopyresampled($small, $src, 0, 0, $sx, $sy, imagesx($small), imagesy($small), $sw, $sh);
        for ($i = 0; $i < 6; $i++) {
            imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
        }
        $mid = imagescale($small, intdiv(self::W, 2), intdiv(self::H, 2), IMG_BICUBIC);
        imagedestroy($small);
        for ($i = 0; $i < 4; $i++) {
            imagefilter($mid, IMG_FILTER_GAUSSIAN_BLUR);
        }
        imagecopyresampled($img, $mid, 0, 0, 0, 0, self::W, self::H, imagesx($mid), imagesy($mid));
        imagedestroy($mid);
        imagefilledrectangle($img, 0, 0, self::W, self::H, imagecolorallocatealpha($img, 0, 0, 0, 90));

        $dw = (int) round(self::W * $s);
        $dh = (int) round(self::H * $s);
        $x0 = intdiv(self::W - $dw, 2);
        imagecopyresampled($img, $src, $x0, 0, $sx, $sy, $dw, $dh, $sw, $sh);

        // Под плашкой — низ самой картинки, растянутый на всю ширину: иначе сквозь стекло виден край поднятой картинки
        // (предпросмотр новинок 03.12.2026). Граница полей и картинки остаётся только над плашкой.
        if ($dh > $plateTop) {
            $band = imagecreatetruecolor($dw, $dh - $plateTop);
            imagecopy($band, $img, 0, 0, $x0, $plateTop, $dw, $dh - $plateTop);
            imagecopyresampled($img, $band, 0, $plateTop, 0, 0, self::W, self::H - $plateTop, $dw, $dh - $plateTop);
            imagedestroy($band);
        }
    }

    /**
     * Заполнить кадр целиком с сохранением пропорций (лишнее по краям режем).
     *
     * @return array{int, int, int, int}
     */
    private static function coverFrame(int $sw, int $sh, int $w, int $h): array
    {
        $s = max($w / $sw, $h / $sh);
        $cw = (int) round($w / $s);
        $ch = (int) round($h / $s);

        return [(int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), $cw, $ch];
    }

    /** @return list<string> */
    private function wrap(string $text, string $font, float $size, int $maxWidth): array
    {
        $lines = [];
        $line = '';
        // Короткое слово («на», «за», «и») не оставляем в конце строки — клеим
        // к следующему, как неразрывный пробел в вёрстке.
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $glued = [];
        foreach ($words as $word) {
            $prev = end($glued);
            if ($prev !== false && mb_strlen($prev) <= 2 && preg_match('/^\p{L}+$/u', $prev) && ! str_contains($prev, ' ')) {
                $glued[count($glued) - 1] = $prev.' '.$word;
            } else {
                $glued[] = $word;
            }
        }
        foreach ($glued as $word) {
            $try = $line === '' ? $word : $line.' '.$word;
            $box = imagettfbbox($size, 0, $font, $try);
            if ($line !== '' && ($box[2] - $box[0]) > $maxWidth) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }
}
