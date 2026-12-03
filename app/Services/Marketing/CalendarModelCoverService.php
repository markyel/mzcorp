<?php

namespace App\Services\Marketing;

use App\Services\AI\OpenAIImageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Сцена обложки с моделью из нашего календаря: модель месяца на складе с деталями поста.
 *
 * Заказчик (03.12.2026): ассортиментные обложки — детали на однотонном фоне — однотипны. Модель месяца (декабрь 2026 —
 * обложка календаря) выкладывает на полку, пакует, принимает или везёт на тележке те самые детали, перерисованные по
 * каталожным фото (CatalogCoverSceneService). Пробы 03.12:
 *  - детали в руках без размеров модель рисует с кирпич — даём габариты из каталога (size_a…c, мм) сравнением с
 *    привычными предметами и порядком от меньшей к большей;
 *  - на фото календаря боди-арт — в кадре всегда закрытый комбинезон в цветах исходника;
 *  - «если есть второй человек» модель понимала как просьбу дорисовать двойника — число людей берём из перечня фото;
 *  - детали в нижней четверти кадра закрывает плашка заголовка — просим среднюю полосу кадра. Первая выкладка
 *    показала: в сцене упаковки детали ложились на край стола под плашку, ролик в совете рисовался второй раз на
 *    столе. Промптом детали выше не поднять — сцену поднимает MediaCoverService::liftScene; руки модели во всех сценах
 *    пустые (решение заказчика 03.12.2026): деталь в руке модель рисовала второй раз в сцене в 3 пробах из 5.
 *
 * Фото месяцев — на диске local в services.openai.media_cover.calendar_dir, перечень models.json:
 * {"2026-12": {"file": "2026-12.jpg", "people": 1}, …}. Нет фото на месяц, отказ или сбой модели — null, обложка
 * собирается по-старому.
 */
class CalendarModelCoverService
{
    /** Настройка в «Настройках»: модель календаря на обложках с деталями. */
    public const SETTING = 'media.cover.calendar_model';

    /** Деталь от этого размера (см) — только сцены, где крупное уместно: упаковка, приёмка, тележка. */
    private const BIG_CM = 30;

    /**
     * Сцены: текст для модели и годится ли для крупных деталей. {lead} — кто действует: «She» или «One of the women»,
     * всегда в начале предложения. Руки пустые — деталь в руке модель дублировала в сцене.
     * Порядок — контракт выбора по дню, новые сцены дописывать в конец.
     */
    private const SCENES = [
        'shelf' => [
            'big' => false,
            'text' => 'Camera: we look through an open metal warehouse shelving rack, between two shelves, from the near side of the rack. '
                .'The shelf boards and uprights frame the picture at the top and the sides, slightly out of focus. '
                .'On the shelf board across the middle of the frame, close to the camera and in sharp focus, lie the parts, spaced apart at slightly different depths. '
                .'On the far side of the rack, a little further away, {lead} leans in with a friendly smile, one hand resting on the shelf edge beside the parts; '
                .'faces clearly visible, softly lit. Behind, the bright warehouse aisle with plain closed cardboard boxes, gently blurred. '
                .'The lower quarter of the frame is only the blurred front edge of a lower shelf, with nothing on it.',
        ],
        'packing' => [
            'big' => true,
            // Стол модель ставит низко, детали на нём уходят под плашку: подняты на закрытую коробку (как верхний ярус тележки).
            'text' => 'At a packing table in a bright warehouse. On the table stand an open cardboard box with crinkle paper filling and, next to it, a second, closed '
                .'cardboard box used as a low stand; the parts stand on top of the closed box, raised to the height of her chest, spaced apart, sharp, '
                .'in the middle band of the frame. '
                .'{lead} stands behind the table, upper body visible, smiling, holding the flaps of the open box with both hands, ready to pack the parts; her hands hold no parts. '
                .'The camera is at chest height. The lower third of the frame is only the blurred table and the sides of the boxes, with no parts in it.',
        ],
        'receiving' => [
            'big' => true,
            'text' => 'At a goods receiving desk in a warehouse. The camera is at chest height on the near side of the desk, looking slightly down. '
                .'On the far half of the desk stands a low wide light-grey display riser; the parts stand on top of it, raised to the height of her lower chest, '
                .'spaced apart, in sharp focus, in the middle band of the frame. The near half of the desk is empty. '
                .'{lead} stands right behind the desk holding a tablet with its screen facing herself (screen not visible), checking the parts with a pleased smile, '
                .'face clearly visible. The lower quarter of the frame is only the empty blurred near edge of the desk, with nothing on it.',
        ],
        'bins' => [
            'big' => false,
            'text' => 'In a warehouse in front of a rack of open blue plastic storage bins. The camera is very close to the front row of bins: '
                .'each part lies in its own open bin, sharp, visible over the bin front lip; the other bins are empty or hold blurred plain bags. '
                .'{lead} stands beside the rack, one hand resting on the rack upright, pointing at the bins with the other, smiling at the camera, face clearly visible. '
                .'The lower quarter of the frame is a blurred lower row of blue bins without any labels.',
        ],
        'trolley' => [
            'big' => true,
            'text' => 'In a bright warehouse aisle between tall racks with plain closed cardboard boxes. '
                .'A tall grey two-tier warehouse shelf trolley, seen in three-quarter view from the front corner; its upper tray is high, at her chest height. '
                .'{lead} stands upright beside the trolley, both hands resting on its push handle, '
                .'smiling at the camera, face clearly visible. The camera is at chest height. The parts stand on the upper tray, spaced apart, sharp, '
                .'in the middle band of the frame. The lower tray is empty. The lower quarter of the frame is only the blurred empty lower tray, trolley wheels and floor.',
        ],
    ];

    public function __construct(private readonly OpenAIImageService $images)
    {
    }

    public static function enabled(): bool
    {
        return (bool) app_setting(self::SETTING, config('services.openai.media_cover.calendar_model', false));
    }

    /**
     * Сцена с моделью месяца (байты JPEG 1536×1024) или null — выключено, нет фото на месяц, сбой.
     *
     * @param  array<string, string>  $parts  sku => перерисованная деталь, в порядке поста
     */
    public function scene(array $parts, int $seed): ?string
    {
        if ($parts === [] || ! self::enabled() || ($model = $this->model()) === null) {
            return null;
        }

        [$cm, $names] = $this->sizes(array_keys($parts));
        // Размер хоть одной детали неизвестен (у новинок обычно так) — только сцены, где уместна и крупная.
        $maxCm = in_array(0.0, $cm, true) ? (float) self::BIG_CM : max($cm);
        try {
            return $this->images->edit(
                array_merge([$model['bytes']], array_values($parts)),
                self::prompt(self::pick($maxCm, $seed), $model['people'], $cm, $names),
            );
        } catch (\Throwable $e) {
            Log::warning('CalendarModelCover: scene failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Фото модели на текущий месяц.
     *
     * @return array{bytes: string, people: int}|null
     */
    private function model(): ?array
    {
        $disk = Storage::disk('local');
        $dir = trim((string) config('services.openai.media_cover.calendar_dir', 'media-covers/calendar'), '/');
        $entry = (array) ((json_decode((string) $disk->get($dir.'/models.json'), true) ?: [])[now()->format('Y-m')] ?? []);
        $file = basename((string) ($entry['file'] ?? ''));
        if ($file === '' || ! $disk->exists($dir.'/'.$file)) {
            return null;
        }

        return ['bytes' => (string) $disk->get($dir.'/'.$file), 'people' => max(1, (int) ($entry['people'] ?? 1))];
    }

    /**
     * Наибольший габарит каждой детали, см (0 — в каталоге нет размеров), и название — по нему модель оценит размер сама.
     *
     * @param  list<string>  $skus
     * @return array{array<int, float>, array<int, string>} номер образца (2, 3, … — первый образец модель) => см / название
     */
    private function sizes(array $skus): array
    {
        $rows = DB::table('catalog_items')->whereIn('sku', $skus)->get(['sku', 'name', 'size_a', 'size_b', 'size_c'])->keyBy('sku');
        $cm = [];
        $names = [];
        foreach ($skus as $i => $sku) {
            $r = $rows[$sku] ?? null;
            $cm[$i + 2] = $r === null ? 0.0 : max((float) $r->size_a, (float) $r->size_b, (float) $r->size_c) / 10;
            $names[$i + 2] = trim((string) ($r->name ?? ''));
        }

        return [$cm, $names];
    }

    /** Сцена по дню выпуска; крупная деталь — только из сцен, где она уместна. */
    public static function pick(float $maxCm, int $seed): string
    {
        $names = array_keys(array_filter(self::SCENES, fn (array $s) => $maxCm < self::BIG_CM || $s['big']));

        return $names[$seed % count($names)];
    }

    /**
     * @param  array<int, float>  $cm  номер образца => наибольший габарит, см
     * @param  array<int, string>  $names  номер образца => название из каталога (для деталей без размеров)
     */
    public static function prompt(string $scene, int $people, array $cm, array $names = []): string
    {
        $who = $people === 1
            ? 'exactly one woman — the one from the reference; no other people, no twins or clones'
            : "exactly {$people} people — the same ones as in the reference; no extra people, no clones";
        // {lead} всегда в начале предложения.
        $lead = $people === 1 ? 'She' : 'One of the women';
        $text = str_replace('{lead}', $lead, self::SCENES[$scene]['text'] ?? self::SCENES['shelf']['text']);
        $n = count($cm);

        $sizes = [];
        foreach ($cm as $ref => $v) {
            // Без размеров «с кулак» делало КВШ 400 мм и лебёдку игрушечными (предпросмотр новинок 03.12.2026) — даём название.
            $sizes[] = $v > 0
                ? "the part from reference {$ref} is ".self::scale($v).' ('.round($v, 1).' cm across)'
                : "the part from reference {$ref} is «".mb_substr($names[$ref] ?? 'elevator spare part', 0, 90).'» — draw it at the natural real-world size of such an elevator part';
        }
        $known = array_filter($cm, fn (float $v) => $v > 0);
        asort($known);
        $order = '';
        if (count($known) >= 2) {
            $order = ' From smallest to largest: '.implode(', ', array_map(fn (int $r) => "reference {$r}", array_keys($known))).'; the largest is about '
                .max(1, (int) round(end($known) / reset($known))).' times bigger than the smallest. Never draw the parts at the same size.';
        }

        return 'Photorealistic advertising photo for an elevator spare parts supplier. '
            .'The first reference image shows the person or people to use: keep exactly their faces, hair, skin tone and makeup. The picture shows '.$who.'. '
            .'If they wear body paint or revealing clothing, dress them in fully closed, opaque, long-sleeved fitted jumpsuits with high necklines, in the same '
            .'colours and pattern style as their outfit in the reference; nothing revealing. Ignore their poses and background in the reference. '
            .$text.' '
            .'The parts are exactly '.($n === 1 ? 'this elevator spare part from the other reference image' : "these {$n} elevator spare parts from the other reference images")
            .'; each part appears exactly once in the whole picture — no copies, no other parts. Her hands hold no parts. '
            .'Her face and all the parts are inside the upper 70% of the frame; the lower 30% is covered by a caption later and must contain no parts. '
            .'Keep every part exactly as in its reference: the same shape, proportions, colours, connectors and details. '
            .'Keep real-world sizes: '.implode('; ', $sizes).'.'.$order.' Their sizes relative to each other and to her hands must be realistic. '
            .'Soft studio light, shallow depth of field, background gently blurred. No text, letters, logos, labels or watermarks anywhere.';
    }

    /** Размер сравнением с привычным предметом: сантиметры модель не соотносит с рукой. */
    private static function scale(float $cm): string
    {
        return match (true) {
            $cm < 3 => 'tiny, about the size of a coin or a fingertip',
            $cm < 6 => 'small, about the size of a matchbox',
            $cm < 12 => 'about the size of a palm or a smartphone',
            $cm < 25 => 'about the size of a hardcover book',
            $cm < 50 => 'large, about the size of a car wheel rim',
            default => 'very large, bigger than a suitcase',
        };
    }
}
