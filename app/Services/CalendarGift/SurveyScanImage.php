<?php

namespace App\Services\CalendarGift;

use App\Models\CalendarGiftSurveyScan;
use App\Services\AI\VisionImageDownscaler;
use GdImage;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Страница скана анкеты картинкой, верхом вверх. Как лежит лист, модель сама определяет ненадёжно, а с перевёрнутого листа
 * путает оценки (замер 28.12.2026: 2 ошибки из 4 против 0 из 38 на обычных) — сравниваем с уменьшенным пустым бланком.
 */
class SurveyScanImage
{
    /** Пустой бланк 40×56, серый: поменялся public/myzipcalendar/anketa.pdf — переделать и его. */
    private const FORM = 'calendar-gift/survey-form.png';

    private const GRID_W = 40;

    private const GRID_H = 56;

    private const MAX_EDGE = 2200;

    private const JPEG_QUALITY = 85;

    /** Насколько другой поворот должен быть похож на бланк больше, чем лист как есть. */
    private const TURN_GAIN = 0.05;

    /** Сколько страниц в PDF; не определить — одна. */
    public static function pages(string $path, string $mime): int
    {
        if ($mime !== 'application/pdf') {
            return 1;
        }
        try {
            $out = Process::timeout(20)->run(['pdfinfo', $path])->output();
        } catch (\Throwable) {
            return 1;
        }

        return preg_match('/^Pages:\s+(\d+)/m', $out, $m) ? max(1, (int) $m[1]) : 1;
    }

    /** @return string JPEG страницы скана, повёрнутый как надо */
    public function page(CalendarGiftSurveyScan $scan): string
    {
        $path = Storage::disk(CalendarGiftSurveyScan::DISK)->path($scan->path);
        $bytes = $scan->mime === 'application/pdf' ? $this->fromPdf($path, $scan->page) : (string) @file_get_contents($path);
        $size = @getimagesizefromstring($bytes);
        if (! is_array($size) || $size[0] * $size[1] > VisionImageDownscaler::MAX_PIXELS || ($image = @imagecreatefromstring($bytes)) === false) {
            throw new RuntimeException('Не удалось открыть скан анкеты как картинку.');
        }

        return self::upright($image);
    }

    /** Повернуть по бланку, ужать и отдать JPEG. */
    public static function upright(GdImage $image): string
    {
        $image = self::fit($image);
        $form = self::grid(imagecreatefrompng(resource_path(self::FORM)));
        $sheet = self::sheet($image);
        $score = [];
        foreach ([0, 90, 180, 270] as $angle) {
            $score[$angle] = self::alike(self::grid($angle === 0 ? $sheet : imagerotate($sheet, $angle, 0xFFFFFF)), $form);
        }
        $best = (int) array_search(max($score), $score, true);
        if ($best !== 0 && $score[$best] > $score[0] + self::TURN_GAIN) {
            $image = imagerotate($image, $best, 0xFFFFFF);
        }
        ob_start();
        imagejpeg($image, null, self::JPEG_QUALITY);

        return (string) ob_get_clean();
    }

    private function fromPdf(string $path, int $page): string
    {
        $result = Process::timeout(60)->run(['pdftoppm', '-jpeg', '-r', '200', '-f', (string) $page, '-l', (string) $page, '-singlefile', $path]);
        if (! $result->successful() || $result->output() === '') {
            throw new RuntimeException('Не удалось открыть PDF анкеты: '.mb_substr($result->errorOutput(), 0, 200));
        }

        return $result->output();
    }

    /** На белом фоне, длинная сторона — не больше MAX_EDGE. */
    private static function fit(GdImage $image): GdImage
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        $ratio = min(1, self::MAX_EDGE / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio)));
        imagefill($out, 0, 0, 0xFFFFFF);
        imagecopyresampled($out, $image, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

        return $out;
    }

    /** Только лист: вокруг него на снимке с телефона стол. Границы — где больше половины строки или столбца светлые. */
    private static function sheet(GdImage $image): GdImage
    {
        $size = 100;
        $small = imagecreatetruecolor($size, $size);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $size, $size, imagesx($image), imagesy($image));
        $light = [];
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $c = imagecolorat($small, $x, $y);
                $light[$y][$x] = 0.3 * (($c >> 16) & 255) + 0.59 * (($c >> 8) & 255) + 0.11 * ($c & 255);
            }
        }
        $all = array_merge(...$light);
        sort($all);
        $limit = ($all[(int) (count($all) * 0.05)] + $all[(int) (count($all) * 0.95)]) / 2;
        $bright = fn (array $line) => count(array_filter($line, fn (float $v) => $v > $limit)) > $size / 2;
        $rows = array_keys(array_filter($light, $bright));
        $cols = array_keys(array_filter(array_map(fn (int $x) => array_column($light, $x), range(0, $size - 1)), $bright));
        if (count($rows) < $size / 3 || count($cols) < $size / 3) {
            return $image;
        }
        $kx = imagesx($image) / $size;
        $ky = imagesy($image) / $size;
        $box = ['x' => (int) ($cols[0] * $kx), 'y' => (int) ($rows[0] * $ky),
            'width' => (int) ((end($cols) - $cols[0] + 1) * $kx), 'height' => (int) ((end($rows) - $rows[0] + 1) * $ky)];

        return imagecrop($image, $box) ?: $image;
    }

    /** @return list<float> яркость по клеткам, без средней */
    private static function grid(GdImage $image): array
    {
        $small = imagecreatetruecolor(self::GRID_W, self::GRID_H);
        imagecopyresampled($small, $image, 0, 0, 0, 0, self::GRID_W, self::GRID_H, imagesx($image), imagesy($image));
        $out = [];
        for ($y = 0; $y < self::GRID_H; $y++) {
            for ($x = 0; $x < self::GRID_W; $x++) {
                $c = imagecolorat($small, $x, $y);
                $out[] = 0.3 * (($c >> 16) & 255) + 0.59 * (($c >> 8) & 255) + 0.11 * ($c & 255);
            }
        }
        $mean = array_sum($out) / count($out);

        return array_map(fn (float $v) => $v - $mean, $out);
    }

    /** Корреляция: 1 — одинаковые, 0 — ничего общего. @param list<float> $a @param list<float> $b */
    private static function alike(array $a, array $b): float
    {
        $ab = $aa = $bb = 0.0;
        foreach ($a as $i => $v) {
            $ab += $v * $b[$i];
            $aa += $v * $v;
            $bb += $b[$i] * $b[$i];
        }

        return $aa > 0 && $bb > 0 ? $ab / sqrt($aa * $bb) : 0.0;
    }
}
