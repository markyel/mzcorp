<?php

namespace App\Services\QuoteParts;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Готовые сводки снимков (RfqSnapshotDigest) запросов окна — одним файлом: «Актуализация цен» пересчитывается на
 * каждый щелчок, и разбор ~2 900 снимков занимал около секунды из двух-трёх (24.12.2026).
 *
 * Перечитываются только изменившиеся запросы: синхронизация обновляет до 60 в минуту. Версия строки — xmin PostgreSQL:
 * меняется при любой записи, в том числе прямым SQL без updated_at (SupplierKeyService).
 */
class RfqDigestStore
{
    /** Меняется состав сводки — поднять номер, иначе страница прочитает прежние. */
    private const KEY = 'quoteparts-rfq-digests-v1';

    private const TTL_HOURS = 48;

    /** Выражение версии строки для выборки запросов. */
    public static function versionSql(): string
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'xmin::text' : 'updated_at';
    }

    /**
     * @param  array<int, string>  $versions  id запроса => версия строки (versionSql); весь состав окна
     * @return array<int, array{suppliers: list<array<string, mixed>>}> id запроса => сводка
     */
    public function forWindow(array $versions): array
    {
        $known = $this->load();
        $rows = array_filter(array_intersect_key($known, $versions), fn ($row, $id) => $row[0] === $versions[$id], ARRAY_FILTER_USE_BOTH);
        $changed = array_keys(array_diff_key($versions, $rows));
        foreach ($this->read($changed) as $id => $digest) {
            $rows[$id] = [$versions[$id], $digest];
        }
        if ($changed !== [] || count($rows) !== count($known)) {
            $this->save($rows);
        }

        return array_map(fn ($row) => $row[1], $rows);
    }

    /**
     * Сводки прямо из базы — для карточки заявки, где запросов единицы.
     *
     * @param  list<int>  $ids
     * @return array<int, array{suppliers: list<array<string, mixed>>}>
     */
    public function read(array $ids): array
    {
        $out = [];
        // Порциями: полные снимки всего окна разом не помещаются в память.
        foreach (array_chunk($ids, 300) as $part) {
            foreach (DB::table('quoteparts_rfqs')->whereIn('id', $part)->pluck('snapshot', 'id') as $id => $json) {
                $out[$id] = RfqSnapshotDigest::of(json_decode((string) $json, true));
            }
        }

        return $out;
    }

    /** @return array<int, array{0: string, 1: array<string, mixed>}> */
    private function load(): array
    {
        try {
            $rows = $this->store()->get(self::KEY);
        } catch (Throwable $e) {
            Log::warning('QuoteParts rfq digests: read failed', ['error' => $e->getMessage()]);
            $rows = null;
        }

        return is_array($rows) ? $rows : [];
    }

    /** @param  array<int, array{0: string, 1: array<string, mixed>}>  $rows */
    private function save(array $rows): void
    {
        try {
            $this->store()->put(self::KEY, $rows, now()->addHours(self::TTL_HOURS));
        } catch (Throwable $e) {
            // Без файла страница работает как раньше, только медленнее.
            Log::warning('QuoteParts rfq digests: write failed', ['error' => $e->getMessage()]);
        }
    }

    /** Файл, а не база: несколько мегабайт на каждое открытие страницы. */
    private function store(): Repository
    {
        return Cache::store(app()->runningUnitTests() ? 'array' : 'file');
    }
}
