<?php

namespace App\Services\Operational;

use App\Models\Branch;
use App\Models\Building;
use App\Models\Finance\BillingGroup;
use App\Models\OperationalArea;

/**
 * Tim 30 Nov 2026 (jawaban 1 Des): cabang sebuah gedung.
 *
 * - Default: cabang dari Area Operasional lokasi gedung (kelurahan → kecamatan → kota → provinsi
 *   bila areanya memang seprovinsi); tidak tercakup = null, form menampilkan peringatan.
 * - Bisa diganti manual di detail gedung (buildings.branch_id), mis. gedung Jakarta dilayani Bali.
 *
 * Yang ikut cabang gedung: nomor job yang BARU dibuat. Nomor job yang sudah terbit tidak diubah.
 */
class BuildingBranchResolver
{
    /** Cabang yang dipakai: pilihan manual bila ada (dan aktif), selain itu dari area operasional. */
    public function effectiveBranch(?Building $building): ?Branch
    {
        if (! $building) {
            return null;
        }

        return $this->manualBranch($building) ?? $this->operationalAreaBranch($building);
    }

    public function manualBranch(?Building $building): ?Branch
    {
        if (! $building || ! $building->branch_id) {
            return null;
        }

        return Branch::where('id', $building->branch_id)->where('is_active', true)->first();
    }

    /** Juga dipakai untuk wilayah alamat penagihan Billing Group (kolom wilayahnya sama). */
    public function operationalAreaBranch(Building|BillingGroup|null $building): ?Branch
    {
        if (! $building) {
            return null;
        }

        $locationFields = [
            'subdistrict_id' => $building->subdistrict_id,
            'district_id' => $building->district_id,
            'city_id' => $building->city_id,
            'province_id' => $building->province_id,
        ];

        foreach ($locationFields as $column => $value) {
            if (! $value) {
                continue;
            }

            $area = OperationalArea::with('branch')
                ->where($column, $value)
                // Area per kota hanya mencakup kota itu, bukan seluruh provinsinya (Bolaang Mongondow dulu
                // ikut MANADO karena area Manado satu provinsi - Pak Hengky 17 Des 2026 18.10).
                ->when($column === 'province_id', fn ($q) => $q->whereNull('city_id'))
                ->where('is_active', true)
                ->whereHas('branch', fn ($q) => $q->where('is_active', true))
                ->first();

            if ($area && $area->branch) {
                return $area->branch;
            }
        }

        return null;
    }
}
