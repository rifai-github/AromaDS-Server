<?php

namespace App\Services\Operational;

use App\Models\JobAssignMaterialIssue;
use App\Models\JobSchedule;
use App\Models\MasterProduct;
use App\Models\MasterRoom;
use App\Models\Quotation;
use App\Models\QuotationRoom;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Klien 24 Nov 2026 (implementasi, "SQ aroma kosong"): SQ hasil import Catalyst tidak punya
 * aroma per ruangan, sehingga dropdown aroma di Material Assign terkunci ke brand line produk
 * default BOM. Pilihan klien (opsi 4):
 *
 *  - aroma SQ ruangan itu KOSONG -> dropdown aroma Material Assign dilepas: semua aroma di
 *    kategori produk yang sama (lintas brand line), dan validasi brand line / daftar material
 *    rental detail tidak berlaku untuk baris itu;
 *  - setelah dipilih dan inventory issuing terbit, aroma SQ yang kosong otomatis diisi dari
 *    aroma yang dipilih (fillFromMaterialIssue), jadi berikutnya aturan normal berlaku;
 *  - aroma SQ SUDAH ada -> aturan brand line yang sekarang tetap
 *    ([[material-assign-brand-line-dropdown-scope]]).
 *
 * Bisa dimatikan lewat config material_assign.relax_empty_sq_aroma
 * (env MATERIAL_ASSIGN_RELAX_EMPTY_SQ_AROMA) bila Pak Hengky minta guard penuh kembali.
 *
 * 7 Des 2026 (MDN-CSR/26-12/0006): ruangan SQ dicocokkan per GEDUNG job, bukan nama ruangan
 * se-SQ. SQ Catalyst satu customer bisa memuat puluhan gedung dengan nama ruangan kembar
 * ("Store 1", "Store 2" — SQ ADS-SQ/26-01/0251 punya 264 ruangan). Pencocokan nama se-SQ
 * membuat (a) aroma ruangan gedung lain dianggap aroma ruangan ini -> dropdown terkunci ke
 * brand line produk default BOM, dan (b) fillFromMaterialIssue menulis aroma satu gedung ke
 * ruangan bernama sama di semua gedung lain. Urutan cocok: room_id ruangan job, lalu nama
 * ruangan di antara ruangan SQ milik gedung job (atau tanpa room_id).
 */
class QuotationAromaGapService
{
    /** @var array<string, Collection<int, QuotationRoom>> */
    private array $buildingRoomsMemo = [];

    public function enabled(): bool
    {
        return (bool) config('material_assign.relax_empty_sq_aroma', true);
    }

    /**
     * ID item material issue (di halaman ini) yang ruangan SQ-nya belum punya aroma.
     *
     * @param  iterable<JobAssignMaterialIssue>  $jobAssignMaterialIssues
     * @return array<int, true>
     */
    public function emptyAromaItemIds(iterable $jobAssignMaterialIssues): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $ids = [];
        foreach ($jobAssignMaterialIssues as $jami) {
            $quotation = $this->quotationFor($jami);
            $jobSchedule = $jami->jobAssignSchedule?->jobSchedule;
            foreach ($jami->materialIssue?->items ?? [] as $item) {
                if ($this->roomAromaIsEmpty($quotation, $item->room_name, $jobSchedule, $item->room_ref_id)) {
                    $ids[(int) $item->id] = true;
                }
            }
        }

        return $ids;
    }

    public function itemHasEmptyQuotationAroma($item): bool
    {
        if (! $this->enabled() || ! $item) {
            return false;
        }

        $jami = JobAssignMaterialIssue::where('material_issue_id', $item->material_issue_id)->first();

        return $jami && $this->roomAromaIsEmpty(
            $this->quotationFor($jami),
            $item->room_name,
            $jami->jobAssignSchedule?->jobSchedule,
            $item->room_ref_id
        );
    }

    /** Aroma bebas pilih untuk baris SQ kosong: masih harus kategori produk yang sama & bukan unit. */
    public function isAllowedFreeAromaSwap(?MasterProduct $current, ?MasterProduct $new): bool
    {
        if (! $current || ! $new || $this->isUnit($new)) {
            return false;
        }

        return ! $current->product_category_id || (int) $current->product_category_id === (int) $new->product_category_id;
    }

    /**
     * Isi aroma ruangan SQ yang masih kosong dari aroma yang dipilih di Material Assign.
     * Dipanggil saat inventory issuing dibuat dari material issue.
     */
    public function fillFromMaterialIssue(JobAssignMaterialIssue $jami): int
    {
        $quotation = $this->quotationFor($jami);
        if (! $quotation) {
            return 0;
        }

        $jobSchedule = $jami->jobAssignSchedule?->jobSchedule;
        $filled = 0;
        foreach ($jami->materialIssue?->items ?? [] as $item) {
            $product = $item->product;
            if (! $this->isAromaProduct($product)) {
                continue;
            }

            $rooms = $this->matchingRooms($quotation, $item->room_name, $jobSchedule, $item->room_ref_id);

            // Baris lama tanpa RoomID dengan nama ruangan kembar di lantai/jenis berbeda: tidak
            // jelas ruangan mana yang dipilih, jadi jangan tulis aroma yang sama ke semuanya.
            if (! $item->room_ref_id && $rooms->pluck('room_id')->filter()->unique()->count() > 1) {
                continue;
            }

            foreach ($rooms as $room) {
                if (! $this->aromaIsEmpty($room)) {
                    continue;
                }

                $room->update([
                    'aroma_product_id' => $product->id,
                    'aroma_variant' => $this->aromaLabel($product),
                ]);
                $filled++;

                Log::info('SQ aroma kosong diisi dari Material Assign', [
                    'quotation_id' => $quotation->id,
                    'quotation_room_id' => $room->id,
                    'product_id' => $product->id,
                    'material_issue_id' => $item->material_issue_id,
                ]);
            }
        }

        return $filled;
    }

    private function quotationFor(JobAssignMaterialIssue $jami): ?Quotation
    {
        $jobAdvice = $jami->jobAssignSchedule?->jobSchedule?->jobAdvice;
        $quotation = $jobAdvice?->quotation ?? $jobAdvice?->contract?->quotation;
        $quotation?->loadMissing('quotationRooms');

        return $quotation;
    }

    /**
     * Ruangan dianggap tanpa aroma bila: tak ada SQ sama sekali; ruangan SQ yang cocok
     * aromanya kosong; atau ruangan tak ketemu dan SQ itu tidak punya aroma di ruangan mana
     * pun di gedung job ini.
     */
    private function roomAromaIsEmpty(?Quotation $quotation, ?string $roomName, ?JobSchedule $jobSchedule = null, ?int $roomRefId = null): bool
    {
        if (! $quotation) {
            return true;
        }

        $rooms = $this->matchingRooms($quotation, $roomName, $jobSchedule, $roomRefId);
        if ($rooms->isNotEmpty()) {
            return $rooms->every(fn (QuotationRoom $room) => $this->aromaIsEmpty($room));
        }

        return $this->buildingRooms($quotation, $jobSchedule)
            ->every(fn (QuotationRoom $room) => $this->aromaIsEmpty($room));
    }

    /**
     * Ruangan SQ untuk ruangan material ini: master room baris material (RoomID di catatan,
     * Pak Hengky 7 Des 2026: aroma per kontrak-gedung-lantai-jenis ruang-nama ruang), lalu
     * room_id ruangan job (job_schedule_rooms) bernama sama, baru nama ruangan — semuanya
     * hanya di antara ruangan SQ milik gedung job.
     *
     * @return Collection<int, QuotationRoom>
     */
    private function matchingRooms(Quotation $quotation, ?string $roomName, ?JobSchedule $jobSchedule = null, ?int $roomRefId = null): Collection
    {
        $candidates = $this->buildingRooms($quotation, $jobSchedule);

        if ($roomRefId) {
            $exact = $candidates
                ->filter(fn (QuotationRoom $room) => (int) $room->room_id === $roomRefId)
                ->values();
            if ($exact->isNotEmpty()) {
                return $exact;
            }
        }

        $needle = strtolower(trim((string) $roomName));
        if ($needle === '') {
            return collect();
        }

        $roomIds = $this->jobRoomIds($jobSchedule, $needle);
        if (! empty($roomIds)) {
            $byRoomId = $candidates
                ->filter(fn (QuotationRoom $room) => $room->room_id && in_array((int) $room->room_id, $roomIds, true))
                ->values();
            if ($byRoomId->isNotEmpty()) {
                return $byRoomId;
            }
        }

        return $candidates
            ->filter(fn (QuotationRoom $room) => strtolower(trim((string) $room->room_name)) === $needle)
            ->values();
    }

    /**
     * Ruangan SQ milik gedung job (plus ruangan SQ tanpa master room). Tanpa gedung job,
     * semua ruangan SQ (perilaku lama).
     *
     * @return Collection<int, QuotationRoom>
     */
    private function buildingRooms(Quotation $quotation, ?JobSchedule $jobSchedule): Collection
    {
        $buildingId = (int) ($jobSchedule?->building_id ?? 0);
        $rooms = $quotation->quotationRooms;
        if ($buildingId <= 0) {
            return $rooms;
        }

        $key = $quotation->id.':'.$buildingId;
        if (isset($this->buildingRoomsMemo[$key])) {
            return $this->buildingRoomsMemo[$key];
        }

        $roomBuilding = MasterRoom::query()
            ->whereIn('id', $rooms->pluck('room_id')->filter()->unique()->values())
            ->pluck('building_id', 'id');

        return $this->buildingRoomsMemo[$key] = $rooms
            ->filter(function (QuotationRoom $room) use ($roomBuilding, $buildingId) {
                $roomBuildingId = $room->room_id ? ($roomBuilding[$room->room_id] ?? null) : null;

                return $roomBuildingId === null || (int) $roomBuildingId === $buildingId;
            })
            ->values();
    }

    /** @return array<int, int> room_id ruangan job yang namanya sama dengan baris material. */
    private function jobRoomIds(?JobSchedule $jobSchedule, string $needle): array
    {
        if (! $jobSchedule) {
            return [];
        }

        $jobSchedule->loadMissing('jobScheduleRooms');

        return $jobSchedule->jobScheduleRooms
            ->filter(fn ($room) => $room->room_id && strtolower(trim((string) $room->room_name)) === $needle)
            ->map(fn ($room) => (int) $room->room_id)
            ->unique()
            ->values()
            ->all();
    }

    private function aromaIsEmpty(QuotationRoom $room): bool
    {
        return ! $room->aroma_product_id && trim((string) $room->aroma_variant) === '';
    }

    private function isUnit(?MasterProduct $product): bool
    {
        return (bool) ($product?->productCategory?->is_unit ?? false) || (bool) ($product?->productType?->is_unit ?? false);
    }

    private function isAromaProduct(?MasterProduct $product): bool
    {
        if (! $product || $this->isUnit($product)) {
            return false;
        }

        $haystack = strtolower(implode(' ', array_filter([
            $product->name, $product->variant_name, $product->brand_line,
            $product->productCategory?->name, $product->productType?->name,
        ])));

        if (str_contains($haystack, 'sanitizer')) {
            return false;
        }

        return (bool) $product->brand_line
            || str_contains($haystack, 'aroma')
            || str_contains($haystack, 'fragrance');
    }

    /** "Fragrance Lavender 100 ml" + Luxo -> "Lavender Luxo" (format label SQ). */
    private function aromaLabel(MasterProduct $product): string
    {
        $base = trim(preg_replace(['/\b\d+(?:[\.,]\d+)?\s*ml\b/i', '/^\s*(fragrance|aroma)\s+/i', '/\s+/'], ['', '', ' '], (string) $product->name));
        $brand = trim((string) $product->brand_line);

        return trim($base.($brand !== '' && stripos($base, $brand) === false ? ' '.$brand : ''));
    }
}
