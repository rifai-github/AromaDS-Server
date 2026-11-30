<?php

namespace App\Services\Finance;

use App\Models\BankPayment;
use App\Models\CompanyVirtualAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pak Hengky 30 Nov 2026: setelah import customer, customer yang belum punya VA dibuatkan VA di
 * Bank Payment Default VA. Nomor = prefix VA + nomor urut dalam Range Start..Range End (lihat
 * CompanyVirtualAccount::generateAccountNumberForBank), tidak pernah menimpa VA yang sudah ada.
 */
class CustomerVirtualAccountProvisioner
{
    public function defaultBankPayment(): ?BankPayment
    {
        return BankPayment::query()
            ->where('is_default_va', true)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();
    }

    /**
     * Customer (belum dihapus) yang belum punya satu pun VA bernomor angka.
     *
     * @return Collection<int, object>
     */
    public function customersWithoutVirtualAccount(?int $limit = null): Collection
    {
        $withVa = DB::table('company_virtual_accounts')
            ->whereNull('deleted_at')
            ->whereNotNull('customer_id')
            ->whereNotNull('account_number')
            ->get(['customer_id', 'account_number'])
            ->filter(fn ($va) => ctype_digit(trim((string) $va->account_number)))
            ->pluck('customer_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->flip();

        // Produksi tidak punya customers.company_id (30 Nov 2026); company default 7 dipakai saat membuat VA.
        $columns = ['id', 'name', 'customer_code'];
        if (\Illuminate\Support\Facades\Schema::hasColumn('customers', 'company_id')) {
            $columns[] = 'company_id';
        }

        return DB::table('customers')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get($columns)
            ->reject(fn ($customer) => $withVa->has((int) $customer->id))
            ->when($limit, fn (Collection $rows) => $rows->take($limit))
            ->values();
    }

    /**
     * @return array{bank_payment: ?BankPayment, created: list<array{customer_id:int, customer:string, number:string}>, pending: int, error: ?string}
     */
    public function provision(bool $apply, ?int $userId = null, ?int $limit = null): array
    {
        $bankPayment = $this->defaultBankPayment();
        $customers = $this->customersWithoutVirtualAccount($limit);
        $result = ['bank_payment' => $bankPayment, 'created' => [], 'pending' => $customers->count(), 'error' => null];

        if (! $bankPayment) {
            $result['error'] = 'Belum ada Bank Payment aktif dengan Default VA = Yes.';

            return $result;
        }

        foreach ($customers as $customer) {
            try {
                $number = $apply
                    ? CompanyVirtualAccount::generateAccountNumberForBank($bankPayment, ($customer->company_id ?? null) ?: 7)
                    : $this->previewNumber($bankPayment, count($result['created']));
            } catch (\RuntimeException $e) {
                $result['error'] = $e->getMessage();
                break;
            }

            if ($apply) {
                CompanyVirtualAccount::create([
                    'company_id' => ($customer->company_id ?? null) ?: 7,
                    'customer_id' => $customer->id,
                    'bank_payment_id' => $bankPayment->id,
                    'account_number' => $number,
                    'account_name' => $customer->name,
                    'description' => "Auto-generated for customer: {$customer->name}",
                    'is_active' => true,
                    'notes' => 'Dibuat otomatis: customer belum punya VA (setelah import customer)',
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }

            $result['created'][] = ['customer_id' => (int) $customer->id, 'customer' => (string) $customer->name, 'number' => $number];
        }

        return $result;
    }

    /**
     * Dry-run: nomor yang akan dipakai tanpa menulis apa pun (nomor pertama + urutan).
     */
    private function previewNumber(BankPayment $bankPayment, int $offset): string
    {
        static $first = [];
        $key = $bankPayment->id.'|'.$bankPayment->updated_at;
        $first[$key] ??= CompanyVirtualAccount::generateAccountNumberForBank($bankPayment);

        $prefix = preg_replace('/\D/', '', (string) ($bankPayment->bank_va_number ?? ''));
        if ($prefix === '') {
            return $offset === 0 ? $first[$key] : $first[$key].' (+'.$offset.')';
        }

        $length = strlen($first[$key]) - strlen($prefix);
        $next = (int) substr($first[$key], strlen($prefix)) + $offset;

        return $prefix.str_pad((string) $next, $length, '0', STR_PAD_LEFT);
    }
}
