<?php

namespace App\Console\Commands;

use App\Services\Accurate\AccurateClient;
use Illuminate\Console\Command;

/**
 * Read-only connection check. Prints the database host and the FIELD NAMES
 * (never the values) of one sales invoice and one sales receipt, so the
 * receipt parser can be confirmed against the real response shape.
 */
class AccurateCheck extends Command
{
    protected $signature = 'accurate:check';

    protected $description = 'Cek koneksi Accurate Online (read-only): host database + struktur field invoice & receipt';

    public function handle(AccurateClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->error('ACCURATE_API_TOKEN / ACCURATE_SIGNATURE_SECRET belum diisi di .env.');

            return self::FAILURE;
        }

        try {
            $client->forgetHost();
            $this->info('Host database: '.$client->host());

            foreach (['sales-invoice' => 'Sales invoice', 'sales-receipt' => 'Sales receipt'] as $path => $label) {
                $list = $client->get("{$path}/list.do", ['fields' => 'id', 'sp.pageSize' => 1, 'sp.sort' => 'id|desc']);
                $id = $list['d'][0]['id'] ?? null;
                $this->line("{$label}: total ".($list['sp']['rowCount'] ?? '?').' data');

                if (! $id) {
                    continue;
                }

                $detail = $client->get("{$path}/detail.do", ['id' => $id]);
                $this->line("  Field {$label} (detail): ".implode(', ', $this->keys($detail['d'] ?? [])));
            }
        } catch (\Throwable $e) {
            $this->error('Gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Nested key paths, values omitted. */
    private function keys(mixed $data, string $prefix = '', int $depth = 0): array
    {
        if (! is_array($data) || $depth > 2) {
            return [];
        }

        if (array_is_list($data)) {
            return isset($data[0]) ? $this->keys($data[0], $prefix.'[]', $depth + 1) : [];
        }

        $keys = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $keys[] = $path;
            if (in_array($key, ['detailInvoice', 'invoice', 'customer', 'detailItem'], true)) {
                $keys = array_merge($keys, $this->keys($value, $path, $depth + 1));
            }
        }

        return $keys;
    }
}
