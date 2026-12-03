<?php

namespace App\Services\Marketing;

use App\Services\AI\OpenAIChatService;
use App\Services\AI\OpenAIImageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Сцена для обложки ассортиментного поста — из НАШИХ деталей, а не выдуманных.
 *
 * Заказчик (13.10.2026): обложки, нарисованные по названиям позиций, вызывают
 * у специалистов сомнения, а коллаж из каталожных фото некрасив (разные фоны,
 * водяные знаки, снимки на объекте). Поэтому:
 *  1. фото позиций поста отбираются моделью: одна деталь целиком на
 *     однотонном фоне; снимки на оборудовании отсеиваются — по ним модель
 *     дорисовывает несуществующее (КВШ на лебёдке превратился в шкив с
 *     кронштейном);
 *  2. каждая деталь перерисовывается по своему фото в чистый студийный вид
 *     (gpt-image-1 edit, input_fidelity=high) — результат хранится по фото и
 *     переиспользуется в следующих постах;
 *  3. перерисованные детали — образцы для одной общей сцены: единые фон,
 *     ракурс и свет. Из сырых фото сразу сцена не выходит: модель обрезала
 *     плату и исказила КВШ; из очищенных деталей — держит форму.
 */
class CatalogCoverSceneService
{
    /** Деталей на обложке: больше — мелко. */
    public const MAX_PARTS = 4;

    /** Меньше — сцены нет, обложка без деталей. */
    public const MIN_PARTS = 2;

    /** Сколько фото показываем модели-отборщику: позиций в посте до 6–8. */
    private const MAX_CANDIDATES = 8;

    private const PARTS_DIR = 'media-covers/parts';

    private const SKU_RE = '/\bM\d{4,6}\b/u';

    private const KEEP = 'Keep every object exactly as in its reference photo: the same shape, proportions, number of parts, colours, materials, connectors, pins, spokes and details. '
        .'Do not add, remove, merge or invent components. No text, letters, digits, logos or watermarks anywhere.';

    public function __construct(
        private readonly OpenAIChatService $chat,
        private readonly OpenAIImageService $images,
        private readonly CalendarModelCoverService $calendar,
    ) {
    }

    /**
     * Сцена ассортиментного поста или null — годных деталей меньше двух. studio — детали на однотонном фоне
     * (обложка кадрирует по ним), иначе — сцена с моделью календаря, кадр целиком.
     *
     * @return array{image: string, studio: bool}|null
     */
    public function scene(string $body, ?array $style = null): ?array
    {
        if (! preg_match_all(self::SKU_RE, $body, $m)) {
            return null;
        }
        $skus = array_values(array_unique($m[0]));
        $urls = DB::table('catalog_items')
            ->whereIn('sku', $skus)
            ->whereNotNull('photo_url')->where('photo_url', '!=', '')
            ->orderByDesc('is_active')
            ->get(['sku', 'photo_url'])
            ->unique('sku')
            ->pluck('photo_url', 'sku');

        $ordered = [];
        foreach ($skus as $sku) {
            if (isset($urls[$sku])) {
                $ordered[$sku] = (string) $urls[$sku];
            }
        }

        return $this->sceneOf($ordered, self::MIN_PARTS, $style);
    }

    /**
     * Сцена из одной детали — к совету по категории («Как оформить заявку на
     * ролик»): самая спрашиваемая позиция категории, перерисованная по фото,
     * вместо выдуманной. null — фото не годится (снимок на объекте и т.п.).
     *
     * @return array{image: string, studio: bool}|null
     */
    public function sceneForPhoto(string $photoUrl, ?array $style = null): ?array
    {
        // Артикул — только для имени файла перерисовки: та же деталь в посте
        // каталога возьмёт её из хранилища.
        $sku = (string) (DB::table('catalog_items')->where('photo_url', $photoUrl)->value('sku') ?? 'part');

        return $this->sceneOf([$sku => $photoUrl], 1, $style);
    }

    /**
     * Фон сцены по типу поста — однотонный, без фактуры (детали на обложке находим по отличию от фона, см.
     * MediaCoverService::objectsFrame). До 03.12.2026 фон, свет и ряд деталей были одни на все посты — лента выглядела
     * одной и той же картинкой.
     */
    private const BACKDROPS = [
        'catalog_new' => [
            'one continuous pale mint green seamless paper backdrop and surface (#DDEFE6)',
            'one continuous pale sky blue seamless paper backdrop and surface (#DCEAF7)',
            'one continuous soft white seamless backdrop and surface with a very gentle cool blue tint (#EEF3F8)',
        ],
        'catalog_price' => [
            'one continuous warm off-white seamless paper backdrop and surface (#F4EEE6) with a soft coral glow on the wall behind the parts',
            'one continuous pale peach seamless paper backdrop and surface (#F6E3D6)',
            'one continuous light warm grey seamless backdrop and surface (#ECE7E2)',
        ],
        'stock_arrivals' => [
            'one continuous warm sand-coloured seamless paper backdrop and surface (#EFE4D2)',
            'one continuous light warm grey seamless backdrop and surface (#E9E6E1)',
            'one continuous pale butter yellow seamless paper backdrop and surface (#F5EDD3)',
        ],
        'default' => [
            'one continuous dark graphite matte seamless backdrop and surface (#2F343A) with a soft rim light outlining the parts',
            'one continuous light grey-blue seamless surface (#E3E9EF)',
            'one continuous warm light grey seamless backdrop and surface (#E9E6E1)',
        ],
    ];

    /**
     * Компоновка нескольких деталей — на разной удалённости, как в студийной съёмке (решение заказчика 03.12.2026: ряд
     * на одной линии смотрелся каталогом). Размытие дальних — лёгкое: специалист должен узнать каждую деталь.
     */
    private const LAYOUTS = [
        'staggered in depth: the first part in the foreground close to the camera, slightly left of centre, the others placed further back '
            .'at clearly different distances and offset to the sides, with a shallow depth of field — the farthest parts only slightly soft, still clearly recognisable',
        'receding along a diagonal from the front left into the depth on the right, each next part noticeably further from the camera, '
            .'with a shallow depth of field — the farthest parts only slightly soft, still clearly recognisable',
        'a studio still life on several depth planes: one part in the foreground slightly right of centre, the others in the middle ground and background '
            .'at different distances, gentle background blur, every part still clearly recognisable',
    ];

    /** Свет — с разных сторон. */
    private const LIGHTS = ['one soft key light from the upper left', 'one soft key light from the upper right', 'soft diffused overhead light'];

    /**
     * Стиль обложки: фон по типу поста, компоновка, свет. $seed — день года выпуска: еженедельная тема выходит через 7
     * дней, и при трёх вариантах (7 mod 3 = 1) каждый следующий выпуск получает другой фон и компоновку.
     *
     * @return array{backdrop: string, layout: string, light: string, seed: int}
     */
    public static function style(?string $source, int $seed): array
    {
        $backdrops = self::BACKDROPS[$source] ?? self::BACKDROPS['default'];

        return [
            'backdrop' => $backdrops[$seed % count($backdrops)],
            'layout' => self::LAYOUTS[intdiv($seed, 2) % count(self::LAYOUTS)],
            'light' => self::LIGHTS[intdiv($seed, 3) % count(self::LIGHTS)],
            'seed' => $seed,
        ];
    }

    /**
     * @param  array<string, string>  $urls  sku => фото, в нужном порядке
     * @param  array{backdrop: string, layout: string, light: string, seed?: int}|null  $style
     * @return array{image: string, studio: bool}|null
     */
    private function sceneOf(array $urls, int $min, ?array $style = null): ?array
    {
        $style ??= ['backdrop' => 'one continuous light grey-blue seamless surface (#E3E9EF)', 'layout' => self::LAYOUTS[0], 'light' => self::LIGHTS[0]];
        $photos = $this->studioPhotos($this->download($urls), $min);
        if (count($photos) < $min) {
            return null;
        }

        $parts = $this->redrawn($photos);
        if (count($parts) < $min) {
            return null;
        }

        // Модель месяца со складом и этими деталями (03.12.2026); выключено, нет фото, сбой — студийная сцена.
        if (($withModel = $this->calendar->scene($parts, (int) ($style['seed'] ?? 0))) !== null) {
            return ['image' => $withModel, 'studio' => false];
        }

        $n = count($parts);
        $layout = $n === 1
            ? 'One studio product photograph with exactly this elevator spare part from the reference image, '
                .'large, centered horizontally, entirely inside the upper 60% of the frame; '
            : 'One studio product photograph with exactly these '.$n.' elevator spare parts from the '.$n.' reference images, '
                .$style['layout'].', all of them entirely inside the upper 60% of the frame; ';

        return ['image' => $this->images->edit(
            array_values($parts),
            $layout.'the lower 40% of the frame is an empty continuous surface. '.ucfirst($style['backdrop']).', '
                .'all objects seen from the same slightly elevated three-quarter angle, '.$style['light'].', '
                .'consistent soft contact shadows, realistic relative sizes. '.self::KEEP,
        ), 'studio' => true];
    }

    /**
     * Скачать фото: [sku => [url, bytes]], не больше MAX_CANDIDATES.
     *
     * @param  array<string, string>  $urls
     * @return array<string, array{url: string, bytes: string}>
     */
    private function download(array $urls): array
    {
        $out = [];
        foreach ($urls as $sku => $url) {
            if (count($out) >= self::MAX_CANDIDATES) {
                break;
            }
            try {
                $r = Http::timeout(20)->get($url);
                $bytes = $r->successful() ? (string) $r->body() : '';
            } catch (\Throwable) {
                $bytes = '';
            }
            if ($bytes !== '' && @getimagesizefromstring($bytes) !== false) {
                $out[$sku] = ['url' => $url, 'bytes' => $bytes];
            }
        }

        return $out;
    }

    /**
     * Только снимки одной детали целиком на однотонном фоне — по ним модель
     * перерисовывает без выдумок.
     *
     * @param  array<string, array{url: string, bytes: string}>  $photos
     * @return array<string, array{url: string, bytes: string}>
     */
    private function studioPhotos(array $photos, int $min): array
    {
        if (count($photos) < $min) {
            return [];
        }
        $skus = array_keys($photos);

        try {
            $res = $this->chat->analyzeMultipleImages(
                // Решение по каждому фото с причиной: форма «список годных
                // номеров» давала пустой список даже на студийном снимке
                // (13.10, ролик в трёх ракурсах с линейкой).
                'These are catalog photos of elevator spare parts, numbered from 1 in the order given. '
                    .'For each photo decide whether a designer can redraw the part from it: one kind of spare part is the subject, visible entirely, '
                    .'on a plain or studio background. Fine: a watermark, the same part shown several times from different angles, '
                    .'a ruler or scale next to it. Not suitable: the part installed on equipment, a close-up where the part is cut off, '
                    .'different kinds of objects together, drawings, documents or packaging. '
                    .'Answer JSON {"photos": [{"n": number, "why": "short reason", "suitable": true|false}]} with one entry per photo.',
                array_map(fn ($p) => 'data:'.self::mime($p['bytes']).';base64,'.base64_encode($p['bytes']), array_values($photos)),
                (string) config('services.openai.media_cover.scene_model', 'gpt-4o-mini'),
                ['response_format' => ['type' => 'json_object'], 'temperature' => 0],
            );
        } catch (\Throwable $e) {
            Log::warning('CatalogCoverScene: photo check failed', ['error' => $e->getMessage()]);

            return [];
        }

        $ok = [];
        foreach ((array) (json_decode((string) ($res['content'] ?? ''), true)['photos'] ?? []) as $verdict) {
            $sku = $skus[(int) ($verdict['n'] ?? 0) - 1] ?? null;
            if ($sku !== null && ($verdict['suitable'] ?? false) === true) {
                $ok[$sku] = $photos[$sku];
            }
        }
        // Порядок — как в тексте поста.
        $ok = array_intersect_key($photos, $ok);

        return array_slice($ok, 0, self::MAX_PARTS, true);
    }

    /**
     * Перерисованные детали [sku => байты]: готовые — из хранилища, новые —
     * параллельно. Ключ хранения — фото, а не артикул: сменилось фото —
     * перерисуем заново.
     *
     * @param  array<string, array{url: string, bytes: string}>  $photos
     * @return array<string, string>
     */
    private function redrawn(array $photos): array
    {
        $disk = Storage::disk('public');
        $out = [];
        $todo = [];
        foreach ($photos as $sku => $p) {
            $path = self::PARTS_DIR.'/'.$sku.'-'.substr(sha1($p['url']), 0, 12).'.jpg';
            if ($disk->exists($path)) {
                $out[$sku] = (string) $disk->get($path);
            } else {
                $todo[$sku] = $p['bytes'];
            }
        }

        $fresh = $this->images->editMany(
            $todo,
            'Clean studio product photograph of exactly this elevator spare part from the reference photo, the whole part visible, centered, '
                .'on a plain light grey-blue background (#E3E9EF), soft diffused light, soft contact shadow. '
                .'If the reference shows the same part several times or a ruler next to it, draw exactly ONE such part and no ruler. '.self::KEEP,
        );
        foreach ($fresh as $sku => $bytes) {
            if ($bytes === null) {
                Log::warning('CatalogCoverScene: part redraw failed', ['sku' => $sku]);

                continue;
            }
            $disk->put(self::PARTS_DIR.'/'.$sku.'-'.substr(sha1($photos[$sku]['url']), 0, 12).'.jpg', $bytes);
            $out[$sku] = $bytes;
        }

        // Порядок — как в тексте поста.
        return array_intersect_key(array_replace($photos, $out), $out);
    }

    private static function mime(string $bytes): string
    {
        return str_starts_with($bytes, "\x89PNG") ? 'image/png' : 'image/jpeg';
    }
}
