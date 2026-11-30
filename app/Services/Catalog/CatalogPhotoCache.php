<?php

namespace App\Services\Catalog;

use App\Models\CatalogItem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Кэш полноразмерных фото каталога на диске `public`
 * (`catalog-photos/{id}.bin` + `.meta` с content-type). Единый источник:
 *   - CatalogPhotoProxyController — отдаёт картинку в UI (route catalog.photo);
 *   - рассылка RFQ поставщику — прикрепляет фото позиции к письму.
 *
 * Фото — внешний URL (CatalogItem::photo_url, из 1С/источника каталога, импорт
 * до 6 раз в сутки). В .meta — ссылка и время скачивания: ссылка сменилась —
 * качаем заново, та же — перепроверяем раз в services.catalog_photo.max_age_days.
 * Адрес картинки для браузера — с меткой версии ссылки (CatalogItem::photoProxyUrl).
 */
class CatalogPhotoCache
{
    /** Поддиректория в storage/app/public/. */
    public const CACHE_DIR = 'catalog-photos';

    private const FETCH_TIMEOUT = 8;
    private const FETCH_CONNECT_TIMEOUT = 3;

    /**
     * Убедиться, что фото позиции закэшировано на public-диске. Возвращает
     * относительный путь .bin + content-type, либо null (нет photo_url /
     * внешний сервис недоступен). Идемпотентно.
     *
     * @return array{rel: string, mime: string}|null
     */
    public function ensure(int $catalogItemId): ?array
    {
        $rel = self::CACHE_DIR . '/' . $catalogItemId . '.bin';
        $relMeta = self::CACHE_DIR . '/' . $catalogItemId . '.meta';
        $disk = Storage::disk('public');

        $photoUrl = (string) CatalogItem::query()->whereKey($catalogItemId)->value('photo_url');
        $cached = $disk->exists($rel);
        $meta = $cached ? $this->meta($relMeta) : [];
        if ($photoUrl === '') {
            return null;
        }
        // Фото меняют в 1С: ссылка в каталоге сменилась — качаем заново; та же ссылка — перепроверяем раз в
        // max_age_days (картинку могли заменить под той же ссылкой). Раньше кэш жил вечно: в mzCorp и в запросах
        // поставщикам оставалось старое фото (30.11.2026). Старый формат .meta (без ссылки) — тоже заново.
        $fresh = $cached && ($meta['url'] ?? null) === $photoUrl
            && isset($meta['fetched_at']) && (time() - (int) $meta['fetched_at']) < self::maxAgeDays() * 86400;
        if ($fresh) {
            return ['rel' => $rel, 'mime' => $meta['mime'] ?? 'image/jpeg'];
        }
        $stale = $cached ? ['rel' => $rel, 'mime' => $meta['mime'] ?? 'image/jpeg'] : null;

        try {
            $response = Http::timeout(self::FETCH_TIMEOUT)
                ->connectTimeout(self::FETCH_CONNECT_TIMEOUT)
                ->withHeaders(['User-Agent' => 'MyLift-Image-Proxy/1.0'])
                ->get($photoUrl);

            if (! $response->successful() || $response->body() === '') {
                return $stale; // источник недоступен — лучше прежнее фото, чем пустое место
            }

            $contentType = $response->header('Content-Type') ?: 'image/jpeg';
            $disk->put($rel, $response->body());
            $disk->put($relMeta, json_encode(['mime' => $contentType, 'url' => $photoUrl, 'fetched_at' => time()]));

            return ['rel' => $rel, 'mime' => $contentType];
        } catch (\Throwable $e) {
            return $stale;
        }
    }

    /** Метка версии фото для адреса картинки: сменилась ссылка в каталоге — браузер берёт новое, а не своё на 30 дней. */
    public static function version(?string $photoUrl): string
    {
        return substr(md5((string) $photoUrl), 0, 8);
    }

    /** Адрес картинки через наш прокси с меткой версии (для строк поиска, не только моделей). */
    public static function proxyUrl(int $catalogItemId, ?string $photoUrl): string
    {
        return route('catalog.photo', ['id' => $catalogItemId, 'v' => self::version($photoUrl)]);
    }

    public static function maxAgeDays(): int
    {
        return max(1, (int) config('services.catalog_photo.max_age_days', 7));
    }

    /** @return array{mime?: string, url?: string, fetched_at?: int} — старый формат (одна строка content-type) без ссылки */
    private function meta(string $relMeta): array
    {
        $raw = Storage::disk('public')->exists($relMeta) ? trim((string) Storage::disk('public')->get($relMeta)) : '';
        $json = json_decode($raw, true);

        return is_array($json) ? $json : ($raw !== '' ? ['mime' => $raw] : []);
    }

    /** Content-type из .meta, дефолт image/jpeg. */
    public function mimeFromMeta(string $relMeta): string
    {
        return $this->meta($relMeta)['mime'] ?? 'image/jpeg';
    }
}
