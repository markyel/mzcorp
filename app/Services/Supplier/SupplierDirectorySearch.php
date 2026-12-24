<?php

namespace App\Services\Supplier;

use App\Models\Supplier;
use App\Models\SupplierOrganization;

/** Поиск поставщика в справочнике для окон «Актуализации цен»: внести цену, указать поставщика для 1С. */
class SupplierDirectorySearch
{
    public const MIN_LENGTH = 2;

    /**
     * Поставщики справочника по названию (нашему и из 1С), коду 1С или адресу; организация — один раз.
     *
     * @return list<array{key: string, name: string, hint: ?string}>
     */
    public function search(string $term): array
    {
        $term = trim($term);
        if (mb_strlen($term) < self::MIN_LENGTH) {
            return [];
        }
        $like = '%'.addcslashes($term, '%_\\').'%';
        $orgs = SupplierOrganization::query()->notArchived()
            ->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('onec_name', 'ilike', $like)->orWhere('onec_code', 'ilike', $like)
                ->orWhereHas('suppliers', fn ($s) => $s->where('email', 'ilike', $like)->orWhere('name', 'ilike', $like)))
            ->orderBy('name')->limit(10)->get(['id', 'name', 'qp_key', 'onec_code', 'onec_name'])
            ->map(fn (SupplierOrganization $o) => self::row($o));
        $single = Supplier::query()->whereNull('supplier_organization_id')
            ->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like))
            ->orderBy('name')->limit(5)->get(['id', 'name', 'email'])
            ->map(fn (Supplier $s) => ['key' => 'sup:'.$s->id, 'name' => (string) ($s->name ?: $s->email), 'hint' => $s->name ? $s->email : null]);

        return $orgs->toBase()->merge($single)->values()->all();
    }

    /** @return array{key: string, name: string, hint: string} */
    public static function row(SupplierOrganization $o): array
    {
        return ['key' => (string) ($o->qp_key ?: 'org:'.$o->id), 'name' => (string) $o->name,
            'hint' => $o->onec_code ? '1С '.$o->onec_code.($o->onec_name && $o->onec_name !== $o->name ? ' · '.$o->onec_name : '') : 'нет кода 1С'];
    }
}
