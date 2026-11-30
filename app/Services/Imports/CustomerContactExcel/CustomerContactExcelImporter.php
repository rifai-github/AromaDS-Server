<?php

namespace App\Services\Imports\CustomerContactExcel;

use App\Services\Imports\Catalyst\CatalystSalutation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Pak Hengky 30 Nov 2026: kontak customer diganti total dari Contact-261130.xlsx, sheet
 * "ContactImport" (MsCustContact + MsContractSigning Catalyst). Keputusan:
 *  - kontak lama dihapus dulu (soft delete, bisa dipulihkan), semua kontak dari Excel;
 *  - Contact Title masuk master option baru "Contact Title" (terpisah dari Position karyawan),
 *    jabatan yang hanya beda huruf besar/kecil disatukan, yang beda spasi tidak;
 *  - TTD kontrak, kontak utama customer, dan kontak job advice disambung ulang ke kontak baru
 *    dengan nama yang sama di customer yang sama.
 */
class CustomerContactExcelImporter
{
    public const SHEET = 'ContactImport';

    public const MASTER_OPTION = 'Contact Title';

    private const EMPTY_VALUES = ['', '\\n', 'null', '-', '.', '#n/a', 'n/a'];

    /** Kolom kontak lain yang menunjuk customer_contacts dan perlu disambung ulang. */
    private const LINK_COLUMNS = [
        ['contracts', 'customer_signing_1_id', 'customer_id'],
        ['contracts', 'customer_signing_2_id', 'customer_id'],
        ['contracts', 'customer_signing_3_id', 'customer_id'],
        ['contracts', 'customer_signing_4_id', 'customer_id'],
        ['customers', 'assigned_to', 'id'],
        ['job_advices', 'customer_contact_id', 'customer_id'],
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public function readRows(string $path, string $sheet = self::SHEET): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("File tidak ditemukan: {$path}");
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$sheet]);
        $worksheet = $reader->load($path)->getSheetByName($sheet);
        if (! $worksheet) {
            throw new RuntimeException("Sheet \"{$sheet}\" tidak ada di file.");
        }

        return self::parseRows($worksheet->toArray(null, false, false, false));
    }

    /**
     * @param  list<list<mixed>>  $rows  baris pertama = judul kolom
     * @return list<array<string, mixed>>
     */
    public static function parseRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $header = array_map(fn ($h) => is_string($h) ? trim($h) : $h, array_values($rows[0]));
        $index = function (string $name) use ($header): ?int {
            $found = array_search($name, $header, true);

            return $found === false ? null : $found;
        };
        foreach (['CustCode', 'ContactName'] as $required) {
            if ($index($required) === null) {
                throw new RuntimeException("Kolom \"{$required}\" tidak ada di sheet.");
            }
        }
        // Kolom terakhir tanpa judul berisi tabel asal Catalyst (MsCustContact / MsContractSigning).
        $sourceIndex = array_search(null, $header, true);

        $parsed = [];
        foreach (array_slice($rows, 1) as $row) {
            $row = array_values($row);
            $get = fn (string $name) => ($i = $index($name)) === null ? null : self::clean($row[$i] ?? null);
            $customerCode = $get('CustCode');
            $name = $get('ContactName');
            if ($customerCode === null || $name === null) {
                continue;
            }

            $email = $get('Email');
            $parsed[] = [
                'customer_code' => $customerCode,
                'name' => $name,
                'salutation' => CatalystSalutation::normalize($get('ContactType')),
                'title' => self::cleanTitle($row[$index('ContactTitle') ?? -1] ?? null),
                'email' => $email !== null && str_contains($email, '@') ? $email : null,
                'phone' => $get('Handphone') ?? $get('Phone'),
                'is_active' => strtoupper((string) $get('FgActive')) !== 'N',
                'source' => $sourceIndex === false ? null : self::clean($row[$sourceIndex] ?? null),
            ];
        }

        return $parsed;
    }

    /**
     * Kunci penyatuan jabatan: hanya huruf besar/kecil yang diabaikan, spasi di tengah tidak.
     */
    public static function titleKey(string $title): string
    {
        return mb_strtolower($title);
    }

    public static function nameKey(?string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $name)));
    }

    /**
     * Ejaan yang dipakai untuk satu kelompok jabatan: yang paling sering muncul.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string> titleKey -> ejaan
     */
    public static function canonicalTitles(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            if ($row['title'] !== null) {
                $counts[self::titleKey($row['title'])][$row['title']] = ($counts[self::titleKey($row['title'])][$row['title']] ?? 0) + 1;
            }
        }

        $canonical = [];
        foreach ($counts as $key => $variants) {
            arsort($variants);
            $canonical[$key] = (string) array_key_first($variants);
        }

        return $canonical;
    }

    /**
     * Satu kontak per (customer, nama). Baris MsCustContact didahulukan; data yang kosong diisi
     * dari baris lain (mis. penandatangan kontrak).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $customerIds  customer_code -> id
     * @return array{contacts: list<array<string, mixed>>, missing_customers: array<string, int>}
     */
    public static function buildContacts(array $rows, array $customerIds): array
    {
        $canonical = self::canonicalTitles($rows);
        usort($rows, fn ($a, $b) => (int) ($a['source'] === 'MsContractSigning') <=> (int) ($b['source'] === 'MsContractSigning'));

        $contacts = [];
        $missing = [];
        foreach ($rows as $row) {
            $customerId = $customerIds[$row['customer_code']] ?? null;
            if (! $customerId) {
                $missing[$row['customer_code']] = ($missing[$row['customer_code']] ?? 0) + 1;

                continue;
            }

            $key = $customerId.'|'.self::nameKey($row['name']);
            $position = $row['title'] !== null ? $canonical[self::titleKey($row['title'])] : null;
            if (! isset($contacts[$key])) {
                $contacts[$key] = [
                    'customer_id' => $customerId,
                    'name' => $row['name'],
                    'salutation' => $row['salutation'],
                    'position' => $position,
                    'email' => $row['email'],
                    'phone' => $row['phone'],
                    'is_active' => $row['is_active'],
                ];

                continue;
            }

            foreach (['salutation' => $row['salutation'], 'position' => $position, 'email' => $row['email'], 'phone' => $row['phone']] as $field => $value) {
                $contacts[$key][$field] ??= $value;
            }
            $contacts[$key]['is_active'] = $contacts[$key]['is_active'] || $row['is_active'];
        }

        return ['contacts' => array_values($contacts), 'missing_customers' => $missing];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int|array>
     */
    public function run(array $rows, bool $apply, ?int $userId = null): array
    {
        $customerIds = DB::table('customers')->whereNull('deleted_at')->whereNotNull('customer_code')
            ->pluck('id', 'customer_code')->mapWithKeys(fn ($id, $code) => [trim((string) $code) => (int) $id])->all();
        $built = self::buildContacts($rows, $customerIds);
        $canonical = self::canonicalTitles($rows);

        $existing = DB::table('customer_contacts')->whereNull('deleted_at')->get(['id', 'customer_id', 'name']);
        $oldKeys = $existing->mapWithKeys(fn ($c) => [(int) $c->id => $c->customer_id.'|'.self::nameKey($c->name)])->all();
        $newKeys = array_flip(array_map(fn ($c) => $c['customer_id'].'|'.self::nameKey($c['name']), $built['contacts']));

        $links = [];
        $relinkable = 0;
        $lost = 0;
        foreach (self::LINK_COLUMNS as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull($column)->get(['id', $column]) as $row) {
                $key = $oldKeys[(int) $row->{$column}] ?? null;
                $links[] = [$table, $column, (int) $row->id, $key];
                $key !== null && isset($newKeys[$key]) ? $relinkable++ : $lost++;
            }
        }

        $existingTitles = $this->existingTitleKeys();
        $newTitles = array_values(array_filter($canonical, fn ($title, $key) => ! isset($existingTitles[$key]), ARRAY_FILTER_USE_BOTH));

        $stats = [
            'excel_rows' => count($rows),
            'contacts' => count($built['contacts']),
            'missing_customer_rows' => array_sum($built['missing_customers']),
            'missing_customer_codes' => count($built['missing_customers']),
            'old_contacts' => $existing->count(),
            'titles' => count($canonical),
            'new_titles' => count($newTitles),
            'links_relinked' => $relinkable,
            'links_cleared' => $lost,
            'missing_customers' => $built['missing_customers'],
        ];

        if (! $apply) {
            return $stats;
        }

        DB::transaction(function () use ($built, $newTitles, $links, $userId) {
            $optionId = $this->ensureMasterOption($userId);
            $now = now();
            foreach (array_chunk($newTitles, 500) as $chunk) {
                DB::table('option_details')->insert(array_map(fn ($title) => [
                    'master_option_id' => $optionId,
                    'option_name' => $title,
                    'is_active' => true,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            // Kontak lama: soft delete (bisa dipulihkan), keluar dari pivot dan peta import Catalyst.
            DB::table('customer_customer_contact')->delete();
            DB::table('source_import_maps')->where('target_table', 'customer_contacts')->delete();
            DB::table('customer_contacts')->whereNull('deleted_at')->update(['deleted_at' => $now, 'updated_by' => $userId, 'updated_at' => $now]);

            $newIds = [];
            foreach ($built['contacts'] as $contact) {
                $id = DB::table('customer_contacts')->insertGetId($contact + [
                    'created_by' => $userId,
                    'updated_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $newIds[$contact['customer_id'].'|'.self::nameKey($contact['name'])] = $id;
            }

            foreach ($links as [$table, $column, $rowId, $key]) {
                DB::table($table)->where('id', $rowId)->update([$column => $key !== null ? ($newIds[$key] ?? null) : null]);
            }

            $primary = DB::table('customers')->whereNotNull('assigned_to')->pluck('assigned_to', 'id');
            $pivot = [];
            foreach ($built['contacts'] as $contact) {
                $contactId = $newIds[$contact['customer_id'].'|'.self::nameKey($contact['name'])];
                $pivot[] = [
                    'customer_id' => $contact['customer_id'],
                    'customer_contact_id' => $contactId,
                    'is_primary' => (int) ($primary[$contact['customer_id']] ?? 0) === $contactId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($pivot, 1000) as $chunk) {
                DB::table('customer_customer_contact')->insert($chunk);
            }
        });

        return $stats;
    }

    private function ensureMasterOption(?int $userId): int
    {
        $id = DB::table('master_options')->where('name', self::MASTER_OPTION)->whereNull('deleted_at')->value('id');
        if ($id) {
            return (int) $id;
        }

        return (int) DB::table('master_options')->insertGetId([
            'name' => self::MASTER_OPTION,
            'description' => 'Jabatan kontak customer (dari Contact-261130.xlsx)',
            'is_active' => true,
            'created_by' => $userId,
            'updated_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, true> */
    private function existingTitleKeys(): array
    {
        $optionId = DB::table('master_options')->where('name', self::MASTER_OPTION)->whereNull('deleted_at')->value('id');
        if (! $optionId) {
            return [];
        }

        return DB::table('option_details')->where('master_option_id', $optionId)->whereNull('deleted_at')
            ->pluck('option_name')->mapWithKeys(fn ($name) => [self::titleKey((string) $name) => true])->all();
    }

    private static function clean($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return in_array(strtolower($value), self::EMPTY_VALUES, true) ? null : $value;
    }

    /**
     * Jabatan: ujung kiri/kanan di-trim, spasi di tengah dibiarkan (beda spasi = jabatan beda).
     */
    private static function cleanTitle($value): ?string
    {
        return self::clean($value);
    }
}
