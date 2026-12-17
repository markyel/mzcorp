<?php

namespace App\Services\Supplier;

use App\Models\RequestItem;
use App\Models\Supplier;
use App\Models\SupplierGroup;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Кого из подходящих поставщиков по позиции ещё не спрашивали: группы поставщиков («Китай 6 все», 24.11.2026) и
 * матрица «бренд × категория» (SupplierMatchService). Один расчёт для экранов «Предложения поставщиков» и для картины
 * заявки: шаг «Дозапросить поставщиков» — пока есть кого, иначе «не можем предложить» (решение заказчика 17.12.2026).
 */
class UnaskedSuppliers
{
    /** @var list<array{id: int, name: string, keys: array<string, int>}>|null */
    private ?array $groups = null;

    public function __construct(private readonly SupplierMatchService $match) {}

    /**
     * Группы поставщиков: ключ организации (как у QuoteParts) => кому слать — её представитель (первый контакт «Расценка»).
     *
     * @return list<array{id: int, name: string, keys: array<string, int>}>
     */
    public function groups(): array
    {
        return $this->groups ??= SupplierGroup::query()->orderBy('sort_order')->orderBy('name')
            ->with(['suppliers' => fn ($q) => $q->whereNotNull('email')->where('email', '!=', '')->notArchived()->with('organization:id,qp_key')])
            ->get()
            ->map(fn ($g) => [
                'id' => (int) $g->id,
                'name' => (string) $g->name,
                'keys' => $g->suppliers->groupBy(fn ($s) => $s->quotepartsKey())
                    ->map(fn ($rows) => (int) SupplierMatchService::representatives($rows)->first()->id)->all(),
            ])
            ->filter(fn ($g) => $g['keys'] !== [])->values()->all();
    }

    /**
     * Группы, из которых позицию спросили не у всех: поставщик группы спрошен, остальные — нет.
     *
     * @param  list<array{id: int, name: string, keys: array<string, int>}>  $groups
     * @param  list<string>  $askedKeys
     * @return list<array{id: int, name: string, asked: int, total: int, missing: list<int>}>
     */
    public static function gaps(array $groups, array $askedKeys): array
    {
        $out = [];
        foreach ($groups as $g) {
            $asked = array_intersect(array_keys($g['keys']), $askedKeys);
            $missing = array_diff_key($g['keys'], array_flip($askedKeys));
            if ($asked !== [] && $missing !== []) {
                $out[] = ['id' => $g['id'], 'name' => $g['name'], 'asked' => count($asked), 'total' => count($g['keys']), 'missing' => array_values($missing)];
            }
        }

        return $out;
    }

    /**
     * Сколько подходящих поставщиков позиции ещё не спросили. known=false — система не знает ни одного подходящего
     * (нет бренда и категории, матрицы не покрывают): это не «поставщики кончились».
     *
     * @param  list<string>  $askedKeys  ключи организаций (Supplier::quotepartsKey)
     * @param  list<string>  $askedEmails  адреса, куда писали письмом
     * @return array{known: bool, left: int}
     */
    public function forItem(RequestItem $item, array $askedKeys, array $askedEmails = []): array
    {
        $askedKeys = array_map('strval', $askedKeys);
        $emails = array_values(array_unique(array_filter(array_map(fn ($e) => mb_strtolower(trim((string) $e)), $askedEmails))));
        if ($emails !== []) {
            $byMail = Supplier::query()->with('organization:id,qp_key')
                ->whereRaw('lower(email) in ('.implode(',', array_fill(0, count($emails), '?')).')', $emails)->get();
            $askedKeys = array_merge($askedKeys, $byMail->map(fn (Supplier $s) => $s->quotepartsKey())->all());
        }
        $fit = (new EloquentCollection($this->match->relevantSuppliers($item)->all()))->load('organization:id,qp_key')
            ->map(fn (Supplier $s) => $s->quotepartsKey())->all();
        $group = [];
        foreach (self::gaps($this->groups(), $askedKeys) as $gap) {
            $keys = collect($this->groups())->firstWhere('id', $gap['id'])['keys'];
            $group = array_merge($group, array_map('strval', array_keys(array_diff_key($keys, array_flip($askedKeys)))));
        }
        $all = array_unique(array_merge(array_map('strval', $fit), $group));

        return ['known' => $all !== [], 'left' => count(array_diff($all, $askedKeys))];
    }
}
