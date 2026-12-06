<?php

namespace App\Services\Operational;

use App\Models\InventoryIssuing;
use App\Models\InventoryIssuingItem;
use App\Models\InventoryIssuingItemSerial;
use App\Models\InventoryReceiving;
use App\Models\InventoryReceivingItem;
use App\Models\JobSchedule;
use App\Models\MaterialIssue;
use App\Models\SerialNumber;
use App\Models\UnitOnWall;
use App\Models\Warehouse;
use App\Services\DocumentNumberService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Klien 6 Des 2026 (catatan #14 dan #13b): "Bedakan issuing dan Job detail."
 *
 * Inventory Issuing tetap mengikat SN ke job (+ruangan) dan Verifikasi Material APK tetap
 * memindahkan SN ke On Hand teknisi - proses itu TIDAK diubah. Yang berubah: saat mulai
 * kerja / menyelesaikan ruangan, teknisi MENDAFTARKAN unit yang benar-benar dipasang ke job
 * dan ruangan yang sedang dikerjakan. SN tidak ditolak hanya karena gudang menyiapkannya
 * untuk job lain (50 job, 50 unit: teknisi tak hafal SN mana untuk job mana), dan teknisi
 * pengganti satu tim boleh memasang unit dari Inventory Issuing manual.
 *
 * Kelas ini memegang aturan bersama untuk:
 *  - menerima unit On Hand teknisi tim yang ditugaskan ke job ini;
 *  - menolak satu unit didaftarkan ke dua job yang sama-sama belum selesai;
 *  - memindahkan tautan SN issuing ke slot job yang memasangnya (tukar dengan SN yang
 *    disiapkan untuk slot itu, supaya jumlah SN tiap dokumen issuing tetap);
 *  - saat job Done: SN unit yang disiapkan untuk job ini tetapi tidak terpasang (slotnya
 *    dipakai unit lain) TIDAK dipindah ke customer, melainkan diantre ke Inventory Receiving
 *    PENDING - gudang tetap yang mengonfirmasi (aturan #24: receiving selalu manual).
 */
class TechnicianUnitSerialService
{
    /** Jenis job yang memasang unit baru ke ruangan (slot unit install / ganti / complain). */
    public const TEAM_UNIT_JOB_TYPES = [
        'install',
        'ir',
        'install_free',
        'install free',
        'if',
        'change',
        'change_unit',
        'change unit',
        'change_rental',
        'change rental',
        'complain',
        'complaint',
        'extra',
    ];

    /** Job dengan status ini tidak lagi "memegang" SN yang di-scan di dalamnya. */
    public const RELEASED_JOB_STATUSES = ['done_job', 'completed', 'selesai', 'cancelled', 'suspend', 'dpf'];

    /** Status issuing yang barangnya sudah keluar gudang. */
    public const ISSUED_STATUSES = ['processed', 'sent', 'received'];

    /** Status SN yang boleh dipindah slotnya (belum terpasang). */
    private const MOVABLE_SERIAL_STATUSES = ['on_hand', 'ready', 'available'];

    public function acceptsTeamHeldUnits(?JobSchedule $job): bool
    {
        if (! $job) {
            return false;
        }

        $type = strtolower(trim(str_replace('-', '_', (string) $job->type)));

        return in_array($type, self::TEAM_UNIT_JOB_TYPES, true)
            || in_array(str_replace('_', ' ', $type), self::TEAM_UNIT_JOB_TYPES, true);
    }

    /**
     * Baris serial_numbers ber-produk UNIT untuk SN ini; null bila SN tak dikenal atau bukan unit
     * (refill/batch tetap mengikuti aturan issuing seperti dulu).
     */
    public function findUnitSerial(string $serial): ?SerialNumber
    {
        $serial = trim($serial);
        if ($serial === '') {
            return null;
        }

        // Tanpa eager load dulu: SN tanpa produk tak perlu menyentuh tabel produk sama sekali.
        $candidates = SerialNumber::whereRaw('TRIM(serial_number) = ?', [$serial])
            ->whereNotNull('master_product_id')
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $candidates->load(['masterProduct.productCategory', 'masterProduct.productType']);

        return $candidates->first(fn (SerialNumber $serialNumber) => $this->isUnitSerial($serialNumber));
    }

    public function isUnitSerial(?SerialNumber $serialNumber): bool
    {
        $product = $serialNumber?->masterProduct;

        return (bool) ($product?->productCategory?->is_unit ?? false)
            || (bool) ($product?->productType?->is_unit ?? false);
    }

    public function isOnActiveWall(SerialNumber $serialNumber): bool
    {
        return UnitOnWall::where('serial_number_id', $serialNumber->id)
            ->where('status', 'active')
            ->exists();
    }

    /**
     * User id teknisi tim yang ditugaskan ke job ini dan sama timnya dengan user yang login
     * (ketua + anggota), ditambah user itu sendiri.
     *
     * @return int[]
     */
    public function assignedTeamMemberIds(JobSchedule $job, int $userId): array
    {
        $assignedTeamIds = collect();

        if (Schema::hasTable('job_assign_schedules')) {
            $query = DB::table('job_assign_schedules')
                ->where('job_schedule_id', $job->id)
                ->whereNotNull('team_id');
            if (Schema::hasColumn('job_assign_schedules', 'status')) {
                $query->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'));
            }
            if (Schema::hasColumn('job_assign_schedules', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $assignedTeamIds = $assignedTeamIds->merge($query->pluck('team_id'));
        }

        if (Schema::hasTable('job_schedule_room_assignments') && Schema::hasTable('job_schedule_rooms')) {
            $query = DB::table('job_schedule_room_assignments as jsra')
                ->join('job_schedule_rooms as jsr', 'jsr.id', '=', 'jsra.job_schedule_room_id')
                ->where('jsr.job_schedule_id', $job->id)
                ->whereNotNull('jsra.team_id');
            if (Schema::hasColumn('job_schedule_room_assignments', 'status')) {
                $query->where(fn ($q) => $q->whereNull('jsra.status')->orWhere('jsra.status', '!=', 'cancelled'));
            }
            if (Schema::hasColumn('job_schedule_room_assignments', 'deleted_at')) {
                $query->whereNull('jsra.deleted_at');
            }
            $assignedTeamIds = $assignedTeamIds->merge($query->pluck('jsra.team_id'));
        }

        $assignedTeamIds = $assignedTeamIds->map(fn ($id) => (int) $id)->filter()->unique()->values();

        $userTeamIds = collect();
        if (Schema::hasTable('teams') && Schema::hasColumn('teams', 'team_head_id')) {
            $userTeamIds = $userTeamIds->merge(DB::table('teams')->where('team_head_id', $userId)->pluck('id'));
        }
        if (Schema::hasTable('team_members')) {
            $userTeamIds = $userTeamIds->merge(DB::table('team_members')->where('user_id', $userId)->pluck('team_id'));
        }
        $userTeamIds = $userTeamIds->map(fn ($id) => (int) $id)->filter()->unique();

        $teamIds = $assignedTeamIds->intersect($userTeamIds)->values();
        if ($teamIds->isEmpty()) {
            $teamIds = $assignedTeamIds;
        }

        $memberIds = collect([$userId]);
        if ($teamIds->isNotEmpty()) {
            if (Schema::hasTable('team_members')) {
                $memberIds = $memberIds->merge(DB::table('team_members')->whereIn('team_id', $teamIds)->pluck('user_id'));
            }
            if (Schema::hasTable('teams') && Schema::hasColumn('teams', 'team_head_id')) {
                $memberIds = $memberIds->merge(DB::table('teams')->whereIn('id', $teamIds)->pluck('team_head_id'));
            }
        }

        return $memberIds->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
    }

    /**
     * Alasan penolakan bila SN unit ini TIDAK sedang On Hand teknisi tim job ini; null = boleh.
     */
    public function teamHoldingRejection(SerialNumber $serialNumber, JobSchedule $job, int $userId): ?string
    {
        $sn = trim((string) $serialNumber->serial_number);
        $status = (string) $serialNumber->status;

        if (in_array($status, ['ready', 'available'], true)) {
            return "Serial Number {$sn} masih tercatat di gudang (belum dikeluarkan ke teknisi lewat Inventory Issuing).";
        }

        if ($status !== 'on_hand' || $serialNumber->location_type !== 'technician') {
            $label = SerialNumber::STATUS_LABELS[$status] ?? ($status !== '' ? $status : '-');

            return "Serial Number {$sn} berstatus {$label}, bukan On Hand teknisi tim job ini.";
        }

        if (! in_array((int) $serialNumber->location_id, $this->assignedTeamMemberIds($job, $userId), true)) {
            return "Serial Number {$sn} sedang dipegang teknisi di luar tim yang ditugaskan ke job ini.";
        }

        return null;
    }

    /**
     * Job LAIN yang belum selesai dan sudah mendaftarkan SN ini (job_schedule_units).
     *
     * Kunjungan yang sama (job advice + tanggal jadwal sama) tidak dihitung - penjagaan
     * room yang sudah ada menangani itu - begitu pula ruangan yang dibatalkan di job itu
     * (pekerjaan tidak selesai, dipindah ke job lanjutan).
     */
    public function otherOpenJobRegisteredWith(JobSchedule $job, string $serial): ?object
    {
        $serial = trim($serial);
        if ($serial === '') {
            return null;
        }

        $rows = DB::table('job_schedule_units as jsu')
            ->join('job_schedules as js', 'js.id', '=', 'jsu.job_schedule_id')
            ->whereRaw('TRIM(jsu.mac) = ?', [$serial])
            ->where('js.id', '!=', $job->id)
            ->where(fn ($q) => $q->whereNull('js.status')->orWhereNotIn('js.status', self::RELEASED_JOB_STATUSES))
            ->whereNull('js.deleted_at')
            ->select(['js.id', 'js.job_number', 'js.job_advice_id', 'js.schedule_date', 'jsu.job_advice_room_id'])
            ->get();

        $jobDate = $this->dateKey($job->schedule_date);
        $canCheckCancelledRoom = Schema::hasTable('job_schedule_rooms')
            && Schema::hasColumn('job_schedule_rooms', 'job_advice_room_id')
            && Schema::hasColumn('job_schedule_rooms', 'status');

        foreach ($rows as $row) {
            if ($job->job_advice_id && (int) $row->job_advice_id === (int) $job->job_advice_id
                && $this->dateKey($row->schedule_date) === $jobDate) {
                continue;
            }

            if ($canCheckCancelledRoom && $row->job_advice_room_id && DB::table('job_schedule_rooms')
                ->where('job_schedule_id', $row->id)
                ->where('job_advice_room_id', $row->job_advice_room_id)
                ->where('status', 'cancelled')
                ->exists()) {
                continue;
            }

            return $row;
        }

        return null;
    }

    /**
     * Id Inventory Issuing (dari Material Issue) milik job ini.
     *
     * @param  string[]|null  $statuses  null = semua status
     * @return int[]
     */
    public function jobIssuingIds(JobSchedule $job, ?array $statuses = self::ISSUED_STATUSES): array
    {
        $issueNumbers = MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function ($query) use ($job) {
            $query->where('job_schedule_id', $job->id);
        })->pluck('issue_number')->filter()->unique()->values()->all();

        if ($issueNumbers === []) {
            return [];
        }

        return InventoryIssuing::whereIn('reference_no', $issueNumbers)
            ->when($statuses !== null, fn ($query) => $query->whereIn('status', $statuses))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Baris issuing yang menautkan SN ini (tabel tautan, atau kolom serial_number_id lama).
     */
    public function itemsLinkedToSerial(int $serialNumberId): Collection
    {
        $itemIds = InventoryIssuingItem::where('serial_number_id', $serialNumberId)->pluck('id');

        if (Schema::hasTable('inventory_issuing_item_serials')) {
            $itemIds = $itemIds->merge(
                InventoryIssuingItemSerial::where('serial_number_id', $serialNumberId)->pluck('inventory_issuing_item_id')
            );
        }

        $itemIds = $itemIds->map(fn ($id) => (int) $id)->unique()->values();

        return $itemIds->isEmpty()
            ? collect()
            : InventoryIssuingItem::whereIn('id', $itemIds)->orderBy('id')->get();
    }

    public function isLinkedToIssuings(SerialNumber $serialNumber, array $issuingIds): bool
    {
        if ($issuingIds === []) {
            return false;
        }

        return $this->itemsLinkedToSerial($serialNumber->id)
            ->contains(fn ($item) => in_array((int) $item->inventory_issuing_id, $issuingIds, true));
    }

    /**
     * Pindahkan tautan issuing SN yang dipasang di job ini ke slot issuing job ini.
     *
     * SN X (disiapkan gudang untuk job A) didaftarkan di job B: tautan X di baris issuing A
     * ditukar dengan SN Y yang disiapkan untuk slot produk yang sama di job B dan belum
     * terpasang. Hasilnya B memegang X (yang benar-benar terpasang) dan slot A memegang Y
     * (unit yang masih dibawa teknisi), sehingga Material Assign, penyelesaian material dan
     * Unit On Wall kedua job tetap konsisten dan jumlah SN tiap dokumen tidak berubah.
     *
     * Tidak ada yang dipindah (null) bila: X sudah di issuing job ini; X dari Inventory
     * Issuing manual / tanpa tautan / job asalnya sudah selesai (tautan tetap di sana); atau
     * job ini tidak punya slot produk itu dengan SN yang belum terpasang.
     *
     * @param  callable|null  $slotFitsCard  fn(SerialNumber $prepared): bool - apakah slot yang
     *                                       disiapkan untuk SN itu memang slot kartu/rental ini
     */
    public function relinkToJobSlot(
        JobSchedule $job,
        SerialNumber $serialNumber,
        ?string $roomName = null,
        ?int $actorId = null,
        ?callable $slotFitsCard = null
    ): ?array {
        if (! $serialNumber->master_product_id) {
            return null;
        }

        $targetIssuingIds = $this->jobIssuingIds($job);
        if ($targetIssuingIds === []) {
            return null;
        }

        // SN yang sudah tertaut ke issuing job ini (status apa pun) tidak dipindah-pindah.
        $ownIssuingIds = $this->jobIssuingIds($job, null);
        $sourceItems = $this->itemsLinkedToSerial($serialNumber->id);
        if ($sourceItems->contains(fn ($item) => in_array((int) $item->inventory_issuing_id, $ownIssuingIds, true))) {
            return null;
        }

        $source = $sourceItems->first(fn ($item) => $this->issuingBelongsToOpenJob((int) $item->inventory_issuing_id));
        if (! $source) {
            return null;
        }

        $targets = InventoryIssuingItem::whereIn('inventory_issuing_id', $targetIssuingIds)
            ->where('product_id', $serialNumber->master_product_id)
            ->orderBy('id')
            ->get()
            ->sortBy(fn ($item) => $this->roomNamesMatch($item->room_name, $roomName) ? 0 : 1)
            ->values();

        foreach ($targets as $target) {
            foreach ($this->linkedSerialsOfItem($target) as $prepared) {
                if (! $this->isDisplaceable($prepared, $serialNumber)) {
                    continue;
                }

                if ($slotFitsCard === null || $slotFitsCard($prepared)) {
                    return $this->swapSlots($job, $target, $prepared, $source, $serialNumber, $actorId);
                }
            }
        }

        return null;
    }

    /**
     * Rencana penyelesaian SN unit saat job Done.
     *
     * - exclude: SN yang tertaut ke issuing job ini tetapi didaftarkan di job LAIN (dan tidak di
     *   job ini) - bukan milik job ini, jangan dipindah ke customer job ini;
     * - leftover: SN yang disiapkan untuk job ini, masih On Hand teknisi, tidak terpasang di mana
     *   pun, sementara slotnya terisi unit lain (unit dari stok tim / issuing manual). Jumlahnya
     *   dibatasi sebanyak unit "asing" sekategori yang terpasang di job ini, jadi job lama tanpa
     *   scan sama sekali berperilaku persis seperti dulu.
     *
     * @param  int[]  $jobIds
     * @return array{exclude: int[], leftover: Collection}
     */
    public function completionPlan(array $jobIds, Collection $items): array
    {
        $empty = ['exclude' => [], 'leftover' => collect()];
        if ($jobIds === [] || $items->isEmpty()) {
            return $empty;
        }

        $items->loadMissing(['product.productCategory', 'product.productType', 'serialNumber', 'inventoryIssuing']);
        if (Schema::hasTable('inventory_issuing_item_serials')) {
            $items->loadMissing('serialLinks.serialNumber');
        }

        $linked = [];
        foreach ($items as $item) {
            $product = $item->product;
            $isUnit = (bool) ($product?->productCategory?->is_unit ?? false) || (bool) ($product?->productType?->is_unit ?? false);
            if (! $isUnit) {
                continue;
            }

            foreach ($this->linkedSerialsOfItem($item) as $serialNumber) {
                $linked[(int) $serialNumber->id] = ['serial' => $serialNumber, 'item' => $item];
            }
        }

        if ($linked === []) {
            return $empty;
        }

        $scannedHere = DB::table('job_schedule_units')
            ->whereIn('job_schedule_id', $jobIds)
            ->pluck('mac')
            ->map(fn ($mac) => trim((string) $mac))
            ->filter()
            ->unique()
            ->values();
        $scannedHereSet = array_flip($scannedHere->all());

        $linkedStrings = collect($linked)
            ->map(fn ($entry) => trim((string) $entry['serial']->serial_number))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $scannedElsewhere = array_flip(DB::table('job_schedule_units as jsu')
            ->join('job_schedules as js', 'js.id', '=', 'jsu.job_schedule_id')
            ->whereNotIn('jsu.job_schedule_id', $jobIds)
            ->whereIn(DB::raw('TRIM(jsu.mac)'), $linkedStrings)
            ->where(fn ($q) => $q->whereNull('js.status')->orWhere('js.status', '!=', 'cancelled'))
            ->whereNull('js.deleted_at')
            ->pluck('jsu.mac')
            ->map(fn ($mac) => trim((string) $mac))
            ->unique()
            ->values()
            ->all());

        $exclude = [];
        $candidates = [];
        foreach ($linked as $id => $entry) {
            $serial = trim((string) $entry['serial']->serial_number);
            if (isset($scannedHereSet[$serial])) {
                continue;
            }
            if (isset($scannedElsewhere[$serial])) {
                $exclude[] = $id;

                continue;
            }

            $current = SerialNumber::find($id);
            if (! $current || $current->status !== 'on_hand' || $this->isOnActiveWall($current)) {
                continue;
            }

            $candidates[$this->categoryKey($entry['serial'])][] = ['serial' => $current, 'item' => $entry['item']];
        }

        $leftover = collect();
        if ($candidates !== [] && $scannedHere->isNotEmpty()) {
            $foreignCount = [];
            $foreign = SerialNumber::whereIn(DB::raw('TRIM(serial_number)'), $scannedHere->all())
                ->whereNotNull('master_product_id')
                ->get()
                ->load(['masterProduct.productCategory', 'masterProduct.productType'])
                ->filter(fn (SerialNumber $serialNumber) => ! isset($linked[(int) $serialNumber->id])
                    && $this->isUnitSerial($serialNumber)
                    && $this->installedByJobs($serialNumber, $jobIds))
                ->unique('id');

            foreach ($foreign as $serialNumber) {
                $key = $this->categoryKey($serialNumber);
                $foreignCount[$key] = ($foreignCount[$key] ?? 0) + 1;
            }

            foreach ($candidates as $key => $entries) {
                foreach (array_slice($entries, 0, $foreignCount[$key] ?? 0) as $entry) {
                    $leftover->push($entry);
                }
            }
        }

        return ['exclude' => array_values(array_unique($exclude)), 'leftover' => $leftover];
    }

    /**
     * Antrekan unit sisa (leftover dari completionPlan) ke Inventory Receiving PENDING. Gudang
     * yang mengonfirmasi (Finalize) saat teknisi mengembalikan unitnya - tidak pernah otomatis
     * masuk stok. Mengembalikan jumlah SN yang diantrekan.
     */
    public function queueLeftoverUnitsForReturn(JobSchedule $job, Collection $leftover, ?int $actorId = null): int
    {
        $actorId = $actorId ?? Auth::id();
        $jobLabel = $job->job_number ?: '#'.$job->id;
        $notePrefix = "Auto-return unit tidak terpasang dari Job {$jobLabel}";
        $queued = 0;

        $byWarehouse = $leftover->groupBy(function ($entry) {
            return (int) ($entry['item']?->inventoryIssuing?->warehouse_id ?: $entry['serial']->warehouse_id);
        });

        foreach ($byWarehouse as $warehouseId => $entries) {
            $warehouse = $warehouseId ? Warehouse::find($warehouseId) : null;
            if (! $warehouse || ! $warehouse->branch_id) {
                Log::warning("Job {$jobLabel}: unit sisa tidak bisa diantre ke Inventory Receiving - gudang/cabang tidak diketahui.", [
                    'warehouse_id' => $warehouseId,
                    'serial_numbers' => $entries->map(fn ($entry) => $entry['serial']->serial_number)->values()->all(),
                ]);

                continue;
            }

            $holderId = (int) ($entries->first()['serial']->location_id ?: $actorId);

            $receiving = InventoryReceiving::where('reference_no', $job->job_number)
                ->where('status', 'pending')
                ->where('branch_id', $warehouse->branch_id)
                ->where('notes', 'like', $notePrefix.'%')
                ->latest('id')
                ->first();

            if (! $receiving) {
                $receiving = InventoryReceiving::create([
                    'receiving_number' => app(DocumentNumberService::class)
                        ->generate('inventory_receiving', warehouseId: $warehouse->id),
                    'reference_no' => $job->job_number,
                    'branch_id' => $warehouse->branch_id,
                    'received_from' => $holderId ?: null,
                    'received_by_old' => null,
                    'schedule_date' => now()->toDateString(),
                    'status' => 'pending',
                    'notes' => $notePrefix.' (slot dipakai unit lain; unit dibawa kembali teknisi, menunggu konfirmasi gudang).',
                    'created_by' => $actorId,
                    'updated_by' => $actorId,
                ]);
            }

            $productIds = [];
            foreach ($entries as $entry) {
                $serialNumber = SerialNumber::find($entry['serial']->id);
                if (! $serialNumber || $serialNumber->status !== 'on_hand') {
                    continue;
                }

                $note = "Queued to RR {$receiving->receiving_number}: disiapkan untuk Job {$jobLabel} tetapi tidak terpasang (slot dipakai unit lain).";
                $serialNumber->update([
                    'status' => 'pending',
                    'location_type' => 'technician',
                    'warehouse_id' => $warehouse->id,
                    'inventory_receiving_id' => $receiving->id,
                    'notes' => trim((string) $serialNumber->notes) === '' ? $note : trim((string) $serialNumber->notes)."\n".$note,
                    'updated_by' => $actorId,
                ]);
                $productIds[(int) $serialNumber->master_product_id] = true;
                $queued++;
            }

            foreach (array_keys($productIds) as $productId) {
                $item = InventoryReceivingItem::firstOrCreate(
                    [
                        'inventory_receiving_id' => $receiving->id,
                        'master_product_id' => $productId,
                        'notes' => "{$notePrefix} (Product {$productId})",
                    ],
                    ['quantity' => 0, 'quantity_received' => 0]
                );

                // Sama seperti queueRemovedUnitReceiving (Item 22): Qty Received = jumlah SN yang
                // terpasang ke receiving ini. Stok baru bertambah saat gudang Finalize.
                $linkedCount = SerialNumber::where('inventory_receiving_id', $receiving->id)
                    ->where('master_product_id', $productId)
                    ->count();
                $item->update([
                    'quantity' => max(1, $linkedCount),
                    'quantity_received' => $linkedCount,
                ]);
            }
        }

        return $queued;
    }

    private function swapSlots(
        JobSchedule $job,
        InventoryIssuingItem $target,
        SerialNumber $prepared,
        InventoryIssuingItem $source,
        SerialNumber $installed,
        ?int $actorId
    ): array {
        if (Schema::hasTable('inventory_issuing_item_serials')) {
            $targetLink = InventoryIssuingItemSerial::where('inventory_issuing_item_id', $target->id)
                ->where('serial_number_id', $prepared->id)
                ->first();
            $sourceLink = InventoryIssuingItemSerial::where('inventory_issuing_item_id', $source->id)
                ->where('serial_number_id', $installed->id)
                ->first();

            $targetLink?->update(['serial_number_id' => $installed->id]);
            $sourceLink?->update(['serial_number_id' => $prepared->id]);
        }

        if ((int) $target->serial_number_id === (int) $prepared->id) {
            $target->update(['serial_number_id' => $installed->id, 'updated_by' => $actorId]);
        }
        if ((int) $source->serial_number_id === (int) $installed->id) {
            $source->update(['serial_number_id' => $prepared->id, 'updated_by' => $actorId]);
        }

        $jobLabel = $job->job_number ?: '#'.$job->id;
        $sourceNumber = $source->inventoryIssuing?->issuing_number ?? ('#'.$source->inventory_issuing_id);
        $targetNumber = $target->inventoryIssuing?->issuing_number ?? ('#'.$target->inventory_issuing_id);

        $this->appendNote($installed, "Didaftarkan teknisi di Job {$jobLabel}: tautan issuing dipindah dari {$sourceNumber} ke {$targetNumber} (tukar slot dengan SN {$prepared->serial_number}).");
        $this->appendNote($prepared, "Slot {$targetNumber} dipakai SN {$installed->serial_number} di Job {$jobLabel}; SN ini kini tertaut ke {$sourceNumber}.");

        Log::info('SN unit didaftarkan di job lain: tautan issuing ditukar', [
            'job_id' => $job->id,
            'installed_serial' => $installed->serial_number,
            'prepared_serial' => $prepared->serial_number,
            'from_item' => $source->id,
            'to_item' => $target->id,
        ]);

        return [
            'from_item_id' => (int) $source->id,
            'to_item_id' => (int) $target->id,
            'displaced_serial' => $prepared->serial_number,
        ];
    }

    private function appendNote(SerialNumber $serialNumber, string $note): void
    {
        $existing = trim((string) SerialNumber::whereKey($serialNumber->id)->value('notes'));
        SerialNumber::whereKey($serialNumber->id)->update([
            'notes' => $existing === '' ? $note : $existing."\n".$note,
        ]);
    }

    /** @return Collection<int, SerialNumber> */
    private function linkedSerialsOfItem(InventoryIssuingItem $item): Collection
    {
        $serials = collect();
        if (Schema::hasTable('inventory_issuing_item_serials')) {
            $links = $item->relationLoaded('serialLinks') ? $item->serialLinks : $item->serialLinks()->with('serialNumber')->get();
            $serials = $links->pluck('serialNumber')->filter();
        }

        if ($serials->isEmpty() && $item->serial_number_id) {
            $pointer = $item->relationLoaded('serialNumber') ? $item->serialNumber : SerialNumber::find($item->serial_number_id);
            if ($pointer) {
                $serials = collect([$pointer]);
            }
        }

        return $serials->unique('id')->values();
    }

    private function isDisplaceable(SerialNumber $prepared, SerialNumber $installed): bool
    {
        if ((int) $prepared->id === (int) $installed->id
            || ! in_array((string) $prepared->status, self::MOVABLE_SERIAL_STATUSES, true)
            || $this->isOnActiveWall($prepared)) {
            return false;
        }

        return ! DB::table('job_schedule_units as jsu')
            ->join('job_schedules as js', 'js.id', '=', 'jsu.job_schedule_id')
            ->whereRaw('TRIM(jsu.mac) = ?', [trim((string) $prepared->serial_number)])
            ->where(fn ($q) => $q->whereNull('js.status')->orWhere('js.status', '!=', 'cancelled'))
            ->whereNull('js.deleted_at')
            ->exists();
    }

    /** Issuing ini berasal dari Material Issue job yang masih berjalan (bukan issuing manual). */
    private function issuingBelongsToOpenJob(int $issuingId): bool
    {
        $referenceNo = InventoryIssuing::whereKey($issuingId)->value('reference_no');
        if (! $referenceNo) {
            return false;
        }

        $jobIds = DB::table('material_issues as mi')
            ->join('job_assign_material_issues as jami', 'jami.material_issue_id', '=', 'mi.id')
            ->join('job_assign_schedules as jas', 'jas.id', '=', 'jami.job_assign_schedule_id')
            ->where('mi.issue_number', $referenceNo)
            ->pluck('jas.job_schedule_id')
            ->filter()
            ->unique();

        if ($jobIds->isEmpty()) {
            return false;
        }

        return JobSchedule::whereIn('id', $jobIds)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::RELEASED_JOB_STATUSES))
            ->exists();
    }

    /** Unit ini memang dipasang oleh job-job ini (bukan unit lama yang sudah di dinding). */
    private function installedByJobs(SerialNumber $serialNumber, array $jobIds): bool
    {
        $activeUnits = UnitOnWall::where('serial_number_id', $serialNumber->id)->where('status', 'active');

        if ($serialNumber->status === 'on_hand') {
            return ! (clone $activeUnits)->exists();
        }

        if ($serialNumber->status !== 'in_use' || ! Schema::hasColumn('unit_on_walls', 'install_job_schedule_id')) {
            return false;
        }

        return (clone $activeUnits)->whereIn('install_job_schedule_id', $jobIds)->exists();
    }

    private function categoryKey(SerialNumber $serialNumber): string
    {
        $categoryId = $serialNumber->masterProduct?->product_category_id;

        return $categoryId ? 'c'.$categoryId : 'p'.$serialNumber->master_product_id;
    }

    private function roomNamesMatch(?string $a, ?string $b): bool
    {
        $a = strtolower(trim((string) $a));
        $b = strtolower(trim((string) $b));

        return $a !== '' && $b !== '' && $a === $b;
    }

    private function dateKey($value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return substr((string) $value, 0, 10);
        }
    }
}
