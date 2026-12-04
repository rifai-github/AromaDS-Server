<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\ContractRoomSuspension;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tim 4 Des 2026: hapus data UJI COBA suspend/unsuspend room satu kontrak, seolah tidak pernah
 * terjadi (baris contract_room_suspensions + audit log suspend/unsuspend-nya). Suspend room
 * hanya mengunci job dan tidak mengubah status job, jadi tidak ada data lain yang perlu
 * dikembalikan. Default hanya laporan; --apply untuk menghapus.
 */
class PurgeContractRoomSuspensions extends Command
{
    protected $signature = 'contract-rooms:purge-test-suspensions
        {contract : Nomor kontrak, mis. ADS-AG/26-08/0145}
        {--apply : Hapus data (default hanya laporan)}';

    protected $description = 'Hapus data uji coba suspend/unsuspend room satu kontrak (suspension + audit log)';

    public function handle(): int
    {
        $contract = Contract::where('contract_number', $this->argument('contract'))->first();
        if (! $contract) {
            $this->error('Kontrak tidak ditemukan: '.$this->argument('contract'));

            return self::FAILURE;
        }

        $suspensions = ContractRoomSuspension::with('contractRoom.room')
            ->where('contract_id', $contract->id)
            ->orderBy('id')
            ->get();

        if ($suspensions->isEmpty()) {
            $this->info("Kontrak {$contract->contract_number} tidak punya data suspend room. Tidak ada yang dihapus.");

            return self::SUCCESS;
        }

        $auditLogIds = AuditLog::query()
            ->where('model_type', ContractRoomSuspension::class)
            ->whereIn('model_id', $suspensions->pluck('id'))
            ->whereIn('action', [
                'contract_room_suspended',
                'contract_room_suspend_date_changed',
                'contract_room_unsuspended',
            ])
            ->pluck('id');

        $this->table(
            ['ID', 'Room', 'Tgl Suspend', 'Tgl Unsuspend', 'Dibuat', 'Catatan'],
            $suspensions->map(fn ($row) => [
                $row->id,
                $row->contractRoom?->room?->room_name ?? 'Room #'.$row->contract_room_id,
                $row->suspend_date?->toDateString() ?? '-',
                $row->unsuspend_date?->toDateString() ?? '-',
                $row->created_at?->toDateTimeString() ?? '-',
                $row->notes ?? '-',
            ])->all()
        );
        $this->line("Audit log suspend/unsuspend: {$auditLogIds->count()} baris.");

        if (! $this->option('apply')) {
            $this->warn('DRY-RUN: belum ada yang dihapus. Jalankan ulang dengan --apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($suspensions, $auditLogIds) {
            AuditLog::whereIn('id', $auditLogIds)->delete();
            ContractRoomSuspension::whereIn('id', $suspensions->pluck('id'))->delete();
        });

        $this->info("Dihapus: {$suspensions->count()} suspend room dan {$auditLogIds->count()} audit log dari kontrak {$contract->contract_number}.");

        return self::SUCCESS;
    }
}
