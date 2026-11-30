<?php

namespace App\Services\Supplier;

use App\Models\Supplier;
use App\Models\SupplierOrganization;
use Illuminate\Support\Collection;

/**
 * Ключ поставщика в QuoteParts → наш поставщик. Ключ — supplier_organizations.qp_key (код 1С или
 * временный «mz:{id}»); прежние «org:{id}» / «sup:{id}» понимаются, пока где-то лежат.
 */
class SupplierKeys
{
    /** @var array<string, ?SupplierOrganization> организации по ключу, уже найденные в этом запросе / задаче (scoped, AppServiceProvider) */
    private array $orgs = [];

    public function organization(string $key): ?SupplierOrganization
    {
        // Страница «Актуализация цен» спрашивала одни и те же ключи по 180 раз за открытие (30.11.2026).
        return array_key_exists($key, $this->orgs) ? $this->orgs[$key] : ($this->orgs[$key] = $this->findOrganization($key));
    }

    private function findOrganization(string $key): ?SupplierOrganization
    {
        $org = SupplierOrganization::query()->where('qp_key', $key)->first();
        if ($org !== null) {
            return $org;
        }
        if (str_starts_with($key, 'org:')) {
            return SupplierOrganization::query()->find((int) substr($key, 4));
        }
        if (str_starts_with($key, 'sup:')) {
            return Supplier::query()->find((int) substr($key, 4))?->organization;
        }

        return null;
    }

    /**
     * Адреса поставщика по ключу (контакты организации, по порядку).
     *
     * @return Collection<int, Supplier>
     */
    public function suppliers(string $key): Collection
    {
        if (str_starts_with($key, 'sup:') && SupplierOrganization::query()->where('qp_key', $key)->doesntExist()) {
            $one = Supplier::query()->find((int) substr($key, 4));
            if ($one !== null && $one->supplier_organization_id === null) {
                return collect([$one]);
            }
        }
        $org = $this->organization($key);

        return $org === null ? collect() : Supplier::query()->where('supplier_organization_id', $org->id)
            ->orderByRaw('contact_position nulls last')->orderBy('id')->get();
    }

    /**
     * Названия поставщиков по ключам: организация, иначе название или адрес единственного адреса.
     *
     * @param  iterable<string>  $keys
     * @return Collection<string, string>
     */
    public function names(iterable $keys): Collection
    {
        $keys = collect($keys)->map(fn ($k) => (string) $k)->unique()->values();
        $this->preload($keys);
        $out = collect();
        foreach ($keys as $key) {
            $org = $this->organization((string) $key);
            if ($org !== null) {
                $out[$key] = $org->name;

                continue;
            }
            $one = $this->suppliers((string) $key)->first();
            if ($one !== null) {
                $out[$key] = $one->name ?: (string) $one->email;
            }
        }

        return $out;
    }

    /**
     * Организации по ключам — одним запросом (страница QuoteParts: 90 запросов по одному на ключ, 30.11.2026).
     * Не найденные по qp_key не запоминаем — их разберёт organization() по прежней схеме ключей.
     *
     * @param  Collection<int, string>  $keys
     */
    private function preload(Collection $keys): void
    {
        $missing = $keys->reject(fn ($k) => array_key_exists($k, $this->orgs))->values();
        if ($missing->isEmpty()) {
            return;
        }
        foreach (SupplierOrganization::query()->whereIn('qp_key', $missing)->orderBy('id')->get() as $org) {
            $this->orgs[$org->qp_key] ??= $org;
        }
    }
}
