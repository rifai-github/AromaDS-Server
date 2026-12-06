<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan klien #3 (Des 2026): Inventory Request punya status baru `processing` yang dimulai
 * saat gudang di-assign. Alur: draft → pending → approved → processing → issued → shipped → completed.
 *
 * Daftar enum dibaca dari kolom yang ada sekarang lalu `processing` disisipkan setelah
 * `approved`, supaya nilai lain yang mungkin sudah ada di server (beda dengan lokal) tidak hilang.
 * Hanya MySQL; SQLite (test) memakai kolom string sehingga tidak perlu diubah.
 */
return new class extends Migration
{
    private const TABLE = 'inventory_requests';

    private const VALUE = 'processing';

    public function up(): void
    {
        if (! $this->isMysqlWithStatusColumn()) {
            return;
        }

        $values = $this->currentEnumValues();
        if ($values === null || in_array(self::VALUE, $values, true)) {
            return;
        }

        $position = array_search('approved', $values, true);
        if ($position === false) {
            $values[] = self::VALUE;
        } else {
            array_splice($values, $position + 1, 0, [self::VALUE]);
        }

        $this->modifyEnum($values);
    }

    public function down(): void
    {
        if (! $this->isMysqlWithStatusColumn()) {
            return;
        }

        $values = $this->currentEnumValues();
        if ($values === null || ! in_array(self::VALUE, $values, true)) {
            return;
        }

        // Processing = approved yang sudah punya gudang, jadi aman dikembalikan ke approved.
        DB::table(self::TABLE)->where('status', self::VALUE)->update(['status' => 'approved']);

        $this->modifyEnum(array_values(array_filter($values, fn ($value) => $value !== self::VALUE)));
    }

    private function isMysqlWithStatusColumn(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)
            && Schema::hasTable(self::TABLE)
            && Schema::hasColumn(self::TABLE, 'status');
    }

    /**
     * @return array<int, string>|null null bila kolom status bukan ENUM.
     */
    private function currentEnumValues(): ?array
    {
        $column = DB::selectOne('SHOW COLUMNS FROM `'.self::TABLE."` WHERE Field = 'status'");
        $type = $column->Type ?? $column->type ?? '';

        if (! preg_match('/^enum\((.*)\)$/i', $type, $matches)) {
            return null;
        }

        preg_match_all("/'((?:[^'\\\\]|''|\\\\.)*)'/", $matches[1], $values);

        return array_map(fn ($value) => str_replace("''", "'", $value), $values[1]);
    }

    /**
     * @param  array<int, string>  $values
     */
    private function modifyEnum(array $values): void
    {
        $column = DB::selectOne('SHOW COLUMNS FROM `'.self::TABLE."` WHERE Field = 'status'");
        $nullable = strtoupper((string) ($column->Null ?? 'YES')) === 'YES';
        $default = $column->Default ?? null;

        $enum = implode(',', array_map(fn ($value) => DB::getPdo()->quote($value), $values));
        $sql = 'ALTER TABLE `'.self::TABLE.'` MODIFY `status` ENUM('.$enum.')'
            .($nullable ? ' NULL' : ' NOT NULL')
            .($default !== null ? ' DEFAULT '.DB::getPdo()->quote($default) : ($nullable ? ' DEFAULT NULL' : ''));

        DB::statement($sql);
    }
};
