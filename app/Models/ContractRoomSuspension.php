<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * MOM 19 Nov 2026 p6: log suspend/unsuspend room kontrak. Baris aktif = belum di-unsuspend.
 * Suspend berlaku mulai suspend_date (bisa dijadwalkan ke depan).
 *
 * 3 Des 2026 (Pak Hengky & Pak Roy): suspend adalah PERIODE [suspend_date, unsuspend_date).
 * Job dengan tanggal di dalam periode tetap terkunci walau room sudah di-unsuspend; job mulai
 * unsuspend_date jalan lagi. Baris lama yang di-unsuspend tanpa unsuspend_date tidak mengunci
 * apa pun (perilaku lama).
 */
class ContractRoomSuspension extends Model
{
    protected $fillable = [
        'contract_id',
        'contract_room_id',
        'room_id',
        'suspend_date',
        'unsuspend_date',
        'suspended_by',
        'suspended_at',
        'unsuspended_by',
        'unsuspended_at',
        'notes',
    ];

    protected $casts = [
        'suspend_date' => 'date',
        'unsuspend_date' => 'date',
        'suspended_at' => 'datetime',
        'unsuspended_at' => 'datetime',
    ];

    public function contract()
    {
        return $this->belongsTo(Contract::class);
    }

    public function contractRoom()
    {
        return $this->belongsTo(ContractRoom::class);
    }

    public function suspendedBy()
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }

    public function unsuspendedBy()
    {
        return $this->belongsTo(User::class, 'unsuspended_by');
    }

    /**
     * Masih berpengaruh hari ini atau ke depan: belum di-unsuspend, atau tanggal unsuspend-nya
     * masih di depan. Termasuk suspend yang dijadwalkan mulai nanti.
     */
    public function scopeOpen($query)
    {
        $today = now()->toDateString();

        return $query->where(function ($q) use ($today) {
            $q->where(function ($q) {
                $q->whereNull('unsuspended_at')->whereNull('unsuspend_date');
            })->orWhereDate('unsuspend_date', '>', $today);
        });
    }

    /** Belum di-unsuspend sama sekali (tanpa tanggal akhir). */
    public function scopeOpenEnded($query)
    {
        return $query->whereNull('unsuspended_at')->whereNull('unsuspend_date');
    }

    /** Baris yang bisa mengunci job di tanggal mana pun (periodenya tidak kosong). */
    public function scopeLocksAnyJob($query)
    {
        return $query->where(function ($q) {
            $q->where(function ($q) {
                $q->whereNull('unsuspended_at')->whereNull('unsuspend_date');
            })->orWhereColumn('unsuspend_date', '>', 'suspend_date');
        });
    }

    /** Sedang berlaku pada tanggal tertentu (default hari ini): suspend_date <= tgl < unsuspend_date. */
    public function scopeInEffect($query, $date = null)
    {
        $date = ($date ? \Illuminate\Support\Carbon::parse($date) : now())->toDateString();

        return $query->whereDate('suspend_date', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->where(function ($q) {
                    $q->whereNull('unsuspended_at')->whereNull('unsuspend_date');
                })->orWhereDate('unsuspend_date', '>', $date);
            });
    }

    /** Periode suspend untuk tampilan, mis. "15/12/2026 - 24/03/2027" atau "sejak 15/12/2026". */
    public function periodLabel(): string
    {
        $from = \App\Services\Operational\ContractRoomSuspensionService::formatDate($this->suspend_date);
        if (! $this->unsuspend_date) {
            return $this->unsuspended_at ? $from.' (dicabut)' : 'sejak '.$from;
        }

        if ($this->suspend_date && $this->unsuspend_date->lte($this->suspend_date)) {
            return 'dibatalkan';
        }

        return $from.' - '.\App\Services\Operational\ContractRoomSuspensionService::formatDate($this->unsuspend_date->copy()->subDay());
    }
}
