<?php

namespace App\Services\Accurate;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Makes sure the invoice's customer exists in Accurate before the invoice is
 * sent (ACCURATE_AUTO_CREATE_CUSTOMER, default off).
 *
 * The customer is looked up by number (= ERP customer_code). When it is not
 * found it is created with the ERP number and basic data. A customer that
 * already exists in Accurate is never changed. Known customers are remembered
 * in accurate_sync_states so the lookup runs once per customer.
 */
class AccurateCustomerService
{
    private const STATE_PREFIX = 'customer:';

    public function __construct(private readonly AccurateClient $client) {}

    public static function autoCreateActive(): bool
    {
        return (bool) config('accurate.auto_create_customer');
    }

    /**
     * @return bool true when the customer was created in Accurate by this call
     */
    public function ensure(Customer $customer): bool
    {
        $customerNo = trim((string) $customer->customer_code);
        if ($customerNo === '') {
            throw AccurateException::mapping('Customer invoice ini belum punya kode customer (customer_code) untuk Accurate.');
        }

        if ($this->known($customerNo)) {
            return false;
        }

        $existingId = $this->findId($customerNo);
        if ($existingId !== null) {
            $this->remember($customerNo, $existingId);

            return false;
        }

        $response = $this->client->post('customer/save.do', $this->payload($customer, $customerNo));
        $saved = is_array($response['r'] ?? null) ? $response['r'] : [];
        $this->remember($customerNo, isset($saved['id']) ? (int) $saved['id'] : null);

        Log::info('Accurate customer created', ['customer_id' => $customer->id, 'customer_no' => $customerNo]);

        return true;
    }

    private function findId(string $customerNo): ?int
    {
        $response = $this->client->get('customer/list.do', [
            'fields' => 'id,customerNo,name',
            'filter.no.op' => 'EQUAL',
            'filter.no.val' => $customerNo,
        ]);

        $rows = array_values(array_filter((array) ($response['d'] ?? []), fn ($row) => is_array($row) && ! empty($row['id'])));

        foreach ($rows as $row) {
            // Compare ourselves: if Accurate ignored the filter we must not
            // take some other customer from the first page.
            $no = (string) ($row['customerNo'] ?? $row['no'] ?? '');
            if ($no !== '' && strcasecmp($no, $customerNo) === 0) {
                return (int) $row['id'];
            }
        }

        // filter.no is documented as an exact-number filter: a single row
        // that came back without a number field is the match.
        if (count($rows) === 1 && ! isset($rows[0]['customerNo']) && ! isset($rows[0]['no'])) {
            return (int) $rows[0]['id'];
        }

        return null;
    }

    private function payload(Customer $customer, string $customerNo): array
    {
        $payload = [
            'customerNo' => $customerNo,
            'name' => Str::limit(trim((string) ($customer->name ?: $customerNo)), 100, ''),
            // Opening-balance date Accurate requires for a new customer.
            'transDate' => now('Asia/Jakarta')->format('d/m/Y'),
        ];

        $optional = [
            'email' => $customer->getAttribute('email'),
            'workPhone' => $customer->getAttribute('phone'),
            'billStreet' => $customer->getAttribute('address'),
            'billCity' => $customer->getAttribute('city'),
            'billZipCode' => $customer->getAttribute('postal_code'),
            'npwpNo' => $customer->getAttribute('npwp'),
        ];

        foreach ($optional as $key => $value) {
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value !== '') {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }

    private function known(string $customerNo): bool
    {
        if (! Schema::hasTable('accurate_sync_states')) {
            return false;
        }

        return DB::table('accurate_sync_states')->where('key', self::STATE_PREFIX.$customerNo)->exists();
    }

    private function remember(string $customerNo, ?int $accurateId): void
    {
        if (! Schema::hasTable('accurate_sync_states')) {
            return;
        }

        DB::table('accurate_sync_states')->updateOrInsert(
            ['key' => self::STATE_PREFIX.$customerNo],
            ['value' => (string) ($accurateId ?? ''), 'updated_at' => now(), 'created_at' => now()]
        );
    }
}
