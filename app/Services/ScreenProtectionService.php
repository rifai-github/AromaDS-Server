<?php

namespace App\Services;

use App\Models\SystemSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tim 6 Des 2026: saklar global proteksi layar (blokir screenshot, klik kanan, copy).
 *
 * Saat dilepas, SEMUA user bebas screenshot/klik kanan/copy, tetapi izin per user
 * (users.screenshot_allowed) tidak diubah. Begitu diaktifkan lagi, proteksi kembali persis
 * seperti sebelumnya untuk user yang terproteksi. Disimpan di system_settings (bukan cache)
 * supaya tidak ikut hilang saat cache dibersihkan.
 */
class ScreenProtectionService
{
    public const KEY = 'screen_protection_released';

    private static ?array $memo = null;

    public static function flushMemo(): void
    {
        self::$memo = null;
    }

    /**
     * @return array{released: bool, note: ?string, updated_at: ?string}
     */
    public function state(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        try {
            $row = DB::table('system_settings')
                ->where(SystemSetting::keyColumn(), self::KEY)
                ->first();
        } catch (\Throwable $e) {
            $row = null;
        }

        $value = $row ? (string) ($row->{SystemSetting::valueColumn()} ?? '') : '';

        return self::$memo = [
            'released' => $value === '1',
            'note' => $row->description ?? null,
            'updated_at' => $row->updated_at ?? null,
        ];
    }

    public function isReleased(): bool
    {
        return $this->state()['released'];
    }

    public function setReleased(bool $released, ?string $actorName = null): void
    {
        $now = Carbon::now();
        $note = ($released ? 'Proteksi dilepas untuk semua user' : 'Proteksi diaktifkan lagi')
            .($actorName ? ' oleh '.$actorName : '')
            .' pada '.$now->locale('id')->translatedFormat('j F Y H:i');

        $values = [SystemSetting::valueColumn() => $released ? '1' : '0', 'updated_at' => $now];
        if (Schema::hasColumn('system_settings', 'description')) {
            $values['description'] = $note;
        }

        $exists = DB::table('system_settings')->where(SystemSetting::keyColumn(), self::KEY)->exists();
        if ($exists) {
            DB::table('system_settings')->where(SystemSetting::keyColumn(), self::KEY)->update($values);
        } else {
            $insert = $values + [SystemSetting::keyColumn() => self::KEY, 'created_at' => $now];
            if (Schema::hasColumn('system_settings', SystemSetting::typeColumn())) {
                $insert[SystemSetting::typeColumn()] = 'boolean';
            }
            if (Schema::hasColumn('system_settings', 'is_active')) {
                $insert['is_active'] = true;
            }
            DB::table('system_settings')->insert($insert);
        }

        self::flushMemo();
    }
}
