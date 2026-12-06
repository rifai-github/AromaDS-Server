<?php

namespace App\Services\Warehouse;

use App\Models\RentalDetail;
use Illuminate\Support\Facades\DB;

/**
 * Penulis tunggal pivot rental_detail_materials (catatan klien #2, 6 Des 2026).
 *
 * Satu pivot memegang dua hal:
 * - keanggotaan Material List (baris ada / tidak) - modal "Daftar Material", auto-expand, import
 *   Allow-Default, produk baru;
 * - penyempitan "komponen yang diijinkan" (is_selected = 1) - modal pensil.
 *
 * Aturannya ada di RentalDetail::resolveMaterialSelection(). Kelas ini menjaga supaya menulis
 * keanggotaan tidak pernah menghapus atau melebarkan penyempitan, dan menyimpan "semua dipilih"
 * sebagai "tidak ada yang dipilih" (setara, dan kotak di modal pensil jadi kosong).
 */
class RentalDetailMaterialSelection
{
    /**
     * Ganti keanggotaan Material List (urutan array = sort_order). Pilihan penyempitan untuk
     * produk yang tetap ada dipertahankan; produk baru masuk sebagai tidak dipilih.
     *
     * @param  array<int, int|string>  $orderedProductIds
     */
    public function replaceMembership(int $rentalDetailId, array $orderedProductIds, $defaultProductId = null): void
    {
        $defaultProductId = $this->defaultProductId($rentalDetailId, $defaultProductId);
        // Data lama "semua dipilih" dinormalkan dulu; kalau tidak, produk baru akan ikut
        // terkunci di luar daftar karena baris lama dianggap pilihan penyempitan.
        $this->normalize($rentalDetailId, $defaultProductId);

        $productIds = collect($orderedProductIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $existing = DB::table('rental_detail_materials')
            ->where('rental_detail_id', $rentalDetailId)
            ->pluck('id', 'master_product_id');

        $now = now();
        DB::table('rental_detail_materials')
            ->where('rental_detail_id', $rentalDetailId)
            ->when($productIds->isNotEmpty(), fn ($query) => $query->whereNotIn('master_product_id', $productIds->all()))
            ->delete();

        foreach ($productIds as $index => $productId) {
            if (isset($existing[$productId])) {
                DB::table('rental_detail_materials')->where('id', $existing[$productId])->update([
                    'sort_order' => $index,
                    'updated_at' => $now,
                ]);

                continue;
            }

            DB::table('rental_detail_materials')->insert([
                'rental_detail_id' => $rentalDetailId,
                'master_product_id' => $productId,
                'is_selected' => false,
                'sort_order' => $index,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Baris yang tetap ada mempertahankan is_selected-nya; pilihan untuk produk yang dibuang
        // ikut hilang bersama barisnya. Bila sisa pilihan + default kini menutup seluruh daftar,
        // simpan sebagai "semua".
        $this->normalize($rentalDetailId, $defaultProductId);
    }

    /** Tambah satu produk ke Material List (tidak dipilih) tanpa menyentuh baris lain. */
    public function addMember(int $rentalDetailId, int $productId): bool
    {
        $exists = DB::table('rental_detail_materials')
            ->where('rental_detail_id', $rentalDetailId)
            ->where('master_product_id', $productId)
            ->exists();
        if ($exists) {
            return false;
        }

        $this->normalize($rentalDetailId);

        $now = now();
        DB::table('rental_detail_materials')->insert([
            'rental_detail_id' => $rentalDetailId,
            'master_product_id' => $productId,
            'is_selected' => false,
            'sort_order' => (int) DB::table('rental_detail_materials')->where('rental_detail_id', $rentalDetailId)->max('sort_order') + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    /**
     * Simpan penyempitan "komponen yang diijinkan". Hanya produk yang ada di Material List yang
     * dipakai; [] = semua produk Material List diijinkan.
     *
     * @param  array<int, int|string>  $productIds
     * @return array<int, int> pilihan yang tersimpan ([] bila setara "semua")
     */
    public function setNarrowing(int $rentalDetailId, array $productIds, $defaultProductId = null): array
    {
        $defaultProductId = $this->defaultProductId($rentalDetailId, $defaultProductId);
        $wanted = collect($productIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        $members = DB::table('rental_detail_materials')
            ->where('rental_detail_id', $rentalDetailId)
            ->pluck('master_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $selected = array_values(array_intersect($members, $wanted));

        $now = now();
        DB::table('rental_detail_materials')
            ->where('rental_detail_id', $rentalDetailId)
            ->update(['is_selected' => false, 'updated_at' => $now]);
        if ($selected) {
            DB::table('rental_detail_materials')
                ->where('rental_detail_id', $rentalDetailId)
                ->whereIn('master_product_id', $selected)
                ->update(['is_selected' => true, 'updated_at' => $now]);
        }

        $this->normalize($rentalDetailId, $defaultProductId);

        return RentalDetail::resolveMaterialSelection($members, $selected, $defaultProductId)['selected'];
    }

    /**
     * Pilihan yang tidak membatasi apa pun (semua baris dipilih, atau pilihan + default menutup
     * seluruh Material List) disimpan sebagai "tidak ada yang dipilih". Idempoten.
     *
     * @return bool true bila ada baris yang diubah
     */
    public function normalize(int $rentalDetailId, $defaultProductId = null): bool
    {
        $rows = DB::table('rental_detail_materials')
            ->where('rental_detail_id', $rentalDetailId)
            ->get(['master_product_id', 'is_selected']);
        $selected = $rows->filter(fn ($row) => (bool) $row->is_selected)->pluck('master_product_id')->all();
        if (empty($selected)) {
            return false;
        }

        $selection = RentalDetail::resolveMaterialSelection(
            $rows->pluck('master_product_id')->all(),
            $selected,
            $this->defaultProductId($rentalDetailId, $defaultProductId)
        );
        if ($selection['narrowed']) {
            return false;
        }

        DB::table('rental_detail_materials')
            ->where('rental_detail_id', $rentalDetailId)
            ->where('is_selected', true)
            ->update(['is_selected' => false, 'updated_at' => now()]);

        return true;
    }

    /**
     * Ringkasan seluruh data untuk command normalisasi.
     *
     * @return array{to_normalize: array<int, int>, narrowed: array<int, array{detail_id:int, members:int, selected:int}>, untouched: int}
     */
    public function scan(): array
    {
        $defaults = DB::table('rental_details')->pluck('master_product_id', 'id');
        $result = ['to_normalize' => [], 'narrowed' => [], 'untouched' => 0];

        DB::table('rental_detail_materials')
            ->select('rental_detail_id', 'master_product_id', 'is_selected')
            ->orderBy('rental_detail_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('rental_detail_id')
            ->each(function ($rows, $detailId) use ($defaults, &$result) {
                $selected = $rows->filter(fn ($row) => (bool) $row->is_selected)->pluck('master_product_id')->all();
                if (empty($selected)) {
                    $result['untouched']++;

                    return;
                }

                $selection = RentalDetail::resolveMaterialSelection(
                    $rows->pluck('master_product_id')->all(),
                    $selected,
                    $defaults[$detailId] ?? null
                );

                if ($selection['narrowed']) {
                    $result['narrowed'][] = [
                        'detail_id' => (int) $detailId,
                        'members' => $rows->count(),
                        'selected' => count($selection['selected']),
                    ];
                } else {
                    $result['to_normalize'][] = (int) $detailId;
                }
            });

        return $result;
    }

    private function defaultProductId(int $rentalDetailId, $defaultProductId = null): ?int
    {
        if ($defaultProductId) {
            return (int) $defaultProductId;
        }

        $value = DB::table('rental_details')->where('id', $rentalDetailId)->value('master_product_id');

        return $value ? (int) $value : null;
    }
}
