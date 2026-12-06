<?php

namespace Tests\Feature;

use App\Http\Controllers\Marketing\ContractSwitchingController;
use App\Models\ContractSwitching;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Klien 6 Des 2026 (#32): Contract Switching hanya mengganti nama customer. NPWP di Customer
 * Tax customer baru wajib ada dan sama dengan customer lama; kalau tidak, switching ditolak
 * dengan pesan "Data customer baru belum sama dengan customer lama, harap lengkapi".
 */
class ContractSwitchingNpwpGuardTest extends TestCase
{
    private const OLD = 1;

    private const NEW = 2;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['customer_tax_settings', 'contract_switchings', 'contracts', 'customers'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_number')->nullable();
            $table->foreignId('customer_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contract_switchings', function (Blueprint $table) {
            $table->id();
            $table->string('switching_number')->nullable();
            $table->foreignId('old_contract_id')->nullable();
            $table->foreignId('old_customer_id')->nullable();
            $table->foreignId('new_customer_id')->nullable();
            $table->foreignId('new_contract_id')->nullable();
            $table->string('switching_reason')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('customer_tax_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable();
            $table->string('tax_number')->nullable();
            $table->string('status')->nullable();
            $table->boolean('is_active')->default(true);
            $table->date('expiry_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('customers')->insert([
            ['id' => self::OLD, 'name' => 'PT Lama'],
            ['id' => self::NEW, 'name' => 'PT Baru'],
            ['id' => 3, 'name' => 'PT Lain'],
        ]);
        DB::table('contracts')->insert(['id' => 10, 'contract_number' => 'JKT-CA/26-12/0001', 'customer_id' => self::OLD]);
    }

    protected function tearDown(): void
    {
        foreach (['customer_tax_settings', 'contract_switchings', 'contracts', 'customers'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function tax(int $customerId, ?string $npwp, array $extra = []): void
    {
        DB::table('customer_tax_settings')->insert(array_merge([
            'customer_id' => $customerId,
            'tax_number' => $npwp,
            'status' => 'active',
            'is_active' => true,
        ], $extra));
    }

    public function test_npwp_is_normalised_to_digits_and_16_digit_zero_prefix_equals_15_digit(): void
    {
        $this->assertSame('012345678901000', ContractSwitching::normalizeNpwp('01.234.567.8-901.000'));
        $this->assertSame('012345678901000', ContractSwitching::normalizeNpwp('0012345678901000'));
        $this->assertSame('3171234567890001', ContractSwitching::normalizeNpwp('3171 2345 6789 0001'), 'NPWP 16 digit (NIK) tetap utuh');
        $this->assertNull(ContractSwitching::normalizeNpwp(null));
        $this->assertNull(ContractSwitching::normalizeNpwp(' - '));
        $this->assertNull(ContractSwitching::normalizeNpwp('00.000.000.0-000.000'), 'NPWP nol = placeholder tanpa NPWP');
    }

    public function test_same_npwp_in_15_and_16_digit_form_is_allowed(): void
    {
        $this->tax(self::OLD, '01.234.567.8-901.000');
        $this->tax(self::NEW, '0012345678901000');

        $this->assertNull(ContractSwitching::customerNpwpBlockReason(self::OLD, self::NEW));
    }

    public function test_new_customer_without_npwp_is_refused(): void
    {
        $this->tax(self::OLD, '01.234.567.8-901.000');
        $this->tax(self::NEW, '');

        $this->assertSame(ContractSwitching::NPWP_MISMATCH_MESSAGE, ContractSwitching::customerNpwpBlockReason(self::OLD, self::NEW));
        $this->assertSame(ContractSwitching::NPWP_MISMATCH_MESSAGE, ContractSwitching::customerNpwpBlockReason(self::OLD, 3), 'Tanpa baris Customer Tax sama sekali');
    }

    public function test_different_npwp_is_refused(): void
    {
        $this->tax(self::OLD, '01.234.567.8-901.000');
        $this->tax(self::NEW, '02.222.222.2-222.000');

        $this->assertSame(ContractSwitching::NPWP_MISMATCH_MESSAGE, ContractSwitching::customerNpwpBlockReason(self::OLD, self::NEW));
    }

    public function test_old_customer_without_npwp_is_refused_too(): void
    {
        $this->tax(self::NEW, '01.234.567.8-901.000');

        $this->assertSame(ContractSwitching::NPWP_MISMATCH_MESSAGE, ContractSwitching::customerNpwpBlockReason(self::OLD, self::NEW));
    }

    public function test_one_common_active_npwp_among_several_rows_is_enough(): void
    {
        $this->tax(self::OLD, '01.234.567.8-901.000');
        $this->tax(self::OLD, '09.999.999.9-999.000');
        $this->tax(self::NEW, '05.555.555.5-555.000');
        $this->tax(self::NEW, '012345678901000');

        $this->assertNull(ContractSwitching::customerNpwpBlockReason(self::OLD, self::NEW));
    }

    public function test_inactive_deleted_or_expired_tax_rows_do_not_count(): void
    {
        $this->tax(self::OLD, '01.234.567.8-901.000');
        $this->tax(self::NEW, '01.234.567.8-901.000', ['status' => 'inactive', 'is_active' => false]);
        $this->tax(self::NEW, '01.234.567.8-901.000', ['deleted_at' => now()]);
        $this->tax(self::NEW, '01.234.567.8-901.000', ['expiry_date' => now()->subDay()->toDateString()]);

        $this->assertSame(ContractSwitching::NPWP_MISMATCH_MESSAGE, ContractSwitching::customerNpwpBlockReason(self::OLD, self::NEW));

        $this->tax(self::NEW, '01.234.567.8-901.000', ['expiry_date' => now()->addMonth()->toDateString()]);
        $this->assertNull(ContractSwitching::customerNpwpBlockReason(self::OLD, self::NEW));
    }

    public function test_store_and_update_refuse_with_npwp_mismatch_code(): void
    {
        $this->tax(self::OLD, '01.234.567.8-901.000');
        $this->tax(self::NEW, '02.222.222.2-222.000');

        $payload = ['old_contract_id' => 10, 'new_customer_id' => self::NEW, 'switching_reason' => 'Company Name Change'];
        $controller = app(ContractSwitchingController::class);

        $response = $controller->store(Request::create('/marketing/contract-switchings', 'POST', $payload));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('npwp_mismatch', $response->getData(true)['code']);
        $this->assertSame(ContractSwitching::NPWP_MISMATCH_MESSAGE, $response->getData(true)['message']);
        $this->assertSame(0, DB::table('contract_switchings')->count());

        DB::table('contract_switchings')->insert([
            'id' => 7, 'old_contract_id' => 10, 'old_customer_id' => self::OLD, 'new_customer_id' => 3, 'status' => 'draft',
        ]);
        $response = $controller->update(
            Request::create('/marketing/contract-switchings/7', 'PUT', $payload),
            ContractSwitching::findOrFail(7)
        );
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('npwp_mismatch', $response->getData(true)['code']);
        $this->assertSame(3, (int) DB::table('contract_switchings')->where('id', 7)->value('new_customer_id'));
    }

    public function test_execute_is_refused_when_npwp_changed_after_approval(): void
    {
        $this->tax(self::OLD, '01.234.567.8-901.000');
        $this->tax(self::NEW, '');
        DB::table('contract_switchings')->insert([
            'id' => 8, 'old_contract_id' => 10, 'old_customer_id' => self::OLD, 'new_customer_id' => self::NEW, 'status' => 'approved',
        ]);
        $switching = ContractSwitching::findOrFail(8);

        $response = app(ContractSwitchingController::class)->execute($switching);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(ContractSwitching::NPWP_MISMATCH_MESSAGE, $response->getData(true)['message']);

        try {
            $switching->execute(1);
            $this->fail('execute() harus menolak NPWP yang tidak sama');
        } catch (\DomainException $e) {
            $this->assertSame(ContractSwitching::NPWP_MISMATCH_MESSAGE, $e->getMessage());
        }

        $this->assertSame('approved', DB::table('contract_switchings')->where('id', 8)->value('status'));
        $this->assertSame(1, DB::table('contracts')->count(), 'Tidak ada kontrak baru');
    }
}
