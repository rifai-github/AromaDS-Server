<?php

namespace Tests\Feature;

use App\Models\BankPayment;
use App\Models\CompanyVirtualAccount;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 30 Nov 2026: customer tanpa VA dibuatkan VA di Bank Payment Default VA, prefix 00007
 * + nomor urut 6 digit mulai Range Start 300000, tidak bentrok dengan VA Catalyst lama.
 */
class GenerateMissingCustomerVirtualAccountsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['bank_payments', 'company_virtual_accounts', 'customers'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('bank_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('bank_id')->nullable();
            $t->string('account_name')->nullable();
            $t->string('payment_type_name')->nullable();
            $t->string('account_number')->nullable();
            $t->boolean('is_default_va')->default(false);
            $t->string('bank_va_number')->nullable();
            $t->string('start_number')->nullable();
            $t->string('end_number')->nullable();
            $t->integer('length')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('company_virtual_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('account_number')->nullable();
            $t->string('account_name')->nullable();
            $t->text('description')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('bank_payment_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('customer_code')->nullable();
            // Sama dengan produksi: customers TIDAK punya company_id.
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('bank_payments')->insert([
            'id' => 47, 'account_name' => 'PT PINK SERVICES INDONESIA', 'payment_type_name' => 'BCA VA 3727777116',
            'is_default_va' => true, 'bank_va_number' => '00007', 'length' => 11, 'start_number' => '300000', 'end_number' => '399999',
        ]);
        DB::table('customers')->insert([
            ['id' => 1, 'name' => 'Sudah punya VA Catalyst'],
            ['id' => 2, 'name' => 'Belum punya A'],
            ['id' => 3, 'name' => 'Belum punya B'],
            ['id' => 4, 'name' => 'Hanya teks rekening'],
        ]);
        DB::table('company_virtual_accounts')->insert([
            // VA Catalyst lama: hanya nomor urut 6 digit, satu di dalam range dan satu di ujung.
            ['account_number' => '000010', 'customer_id' => 1, 'bank_payment_id' => 47],
            ['account_number' => '300000', 'customer_id' => null, 'bank_payment_id' => 47],
            ['account_number' => '999998', 'customer_id' => null, 'bank_payment_id' => 47],
            ['account_number' => 'Bank Central Asia - PT Pink (119239109301293)', 'customer_id' => 4, 'bank_payment_id' => null],
        ]);
    }

    public function test_dry_run_writes_nothing_and_apply_creates_va_after_legacy_numbers(): void
    {
        $this->artisan('customers:generate-missing-virtual-accounts')->assertSuccessful();
        $this->assertSame(4, DB::table('company_virtual_accounts')->count());

        $this->artisan('customers:generate-missing-virtual-accounts', ['--apply' => true])->assertSuccessful();

        $created = DB::table('company_virtual_accounts')->where('notes', 'like', 'Dibuat otomatis%')->orderBy('customer_id')->pluck('account_number', 'customer_id')->all();
        $this->assertSame([2 => '00007300001', 3 => '00007300002', 4 => '00007300003'], $created, 'lewati 300000 lama; 999998 di luar range tidak membuat range dianggap habis; teks rekening bukan VA');
        $this->assertSame(1, DB::table('company_virtual_accounts')->where('customer_id', 1)->count(), 'customer yang sudah punya VA tidak dibuatkan lagi');

        $this->artisan('customers:generate-missing-virtual-accounts', ['--apply' => true])->assertSuccessful();
        $this->assertSame(7, DB::table('company_virtual_accounts')->count(), 'aman dijalankan ulang');
    }

    public function test_generator_fills_gap_when_top_of_range_is_taken(): void
    {
        DB::table('bank_payments')->where('id', 47)->update(['start_number' => '300000', 'end_number' => '300002']);
        DB::table('company_virtual_accounts')->insert(['account_number' => '00007300002', 'bank_payment_id' => 47]);

        $this->assertSame('00007300001', CompanyVirtualAccount::generateAccountNumberForBank(BankPayment::find(47)));
    }

    /**
     * Tim 30 Nov 2026: VA Length 11 sudah termasuk prefix 00007, jadi nomor urutnya 6 digit.
     */
    public function test_va_length_counts_the_prefix(): void
    {
        $this->assertSame(6, BankPayment::find(47)->va_suffix_length);
        $this->assertSame(6, (new BankPayment(['bank_va_number' => '', 'length' => 6]))->va_suffix_length, 'tanpa prefix = panjang penuh');
        $this->assertSame(5, (new BankPayment(['bank_va_number' => '88997', 'length' => 5]))->va_suffix_length, 'setting lama (<= prefix) tetap panjang nomor urut');
        $this->assertSame(0, (new BankPayment(['bank_va_number' => '00007', 'length' => null]))->va_suffix_length);

        $number = CompanyVirtualAccount::generateAccountNumberForBank(BankPayment::find(47));
        $this->assertSame(11, strlen($number));
        $this->assertStringStartsWith('00007', $number);
    }
}
