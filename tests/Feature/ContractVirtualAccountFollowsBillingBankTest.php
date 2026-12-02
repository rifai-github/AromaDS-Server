<?php

namespace Tests\Feature;

use App\Http\Controllers\Finance\BillingGroupController;
use App\Models\Contract;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tim 2 Des 2026 (MARS-CA/26-12/0001): customer punya VA BII dan VA BCA. Kontrak dibuat dengan
 * BII lalu bank Billing Group diganti ke BCA; Basic Info menampilkan dua VA dan VA kontrak
 * (dipakai cetak invoice) tetap BII. Harusnya hanya VA BCA.
 */
class ContractVirtualAccountFollowsBillingBankTest extends TestCase
{
    private const TABLES = ['audit_logs', 'company_virtual_accounts', 'bank_payments', 'banks', 'billing_groups', 'contracts', 'customers', 'users'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('data_restriction')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('virtual_account')->nullable();
            $t->string('status')->nullable();
            $t->string('contract_status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('marketing_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('billing_groups', function (Blueprint $t) {
            $t->id();
            $t->string('billing_group_name')->nullable();
            $t->string('transaction_number')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('contract_id')->nullable();
            foreach (['pic_name', 'pic_phone', 'pic_email', 'pic_address', 'npwp', 'nitku', 'nik', 'tax_type', 'tax_number',
                'npwp_address', 'invoice_type', 'payment_method', 'virtual_account_number', 'bank_name'] as $column) {
                $t->string($column)->nullable();
            }
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('banks', function (Blueprint $t) {
            $t->id();
            $t->string('bank_name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('bank_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('bank_id');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('company_virtual_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('account_number');
            $t->string('account_name')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('bank_payment_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('model_type')->nullable();
            $t->unsignedBigInteger('model_id')->nullable();
            $t->string('action')->nullable();
            $t->text('old_values')->nullable();
            $t->text('new_values')->nullable();
            $t->text('changed_fields')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('ip_address')->nullable();
            $t->text('user_agent')->nullable();
            $t->string('page_name')->nullable();
            $t->string('module_name')->nullable();
            $t->timestamps();
        });

        DB::table('users')->insert(['id' => 1, 'name' => 'Marketing', 'data_restriction' => 'none']);
        DB::table('customers')->insert(['id' => 15554, 'name' => 'AT Indonesia']);
        DB::table('banks')->insert([['id' => 1, 'bank_name' => 'Bank BCA'], ['id' => 2, 'bank_name' => 'Bank BII']]);
        DB::table('bank_payments')->insert([['id' => 47, 'bank_id' => 1], ['id' => 5, 'bank_id' => 2]]);
        DB::table('company_virtual_accounts')->insert([
            ['id' => 8332, 'account_number' => '00007300000', 'customer_id' => 15554, 'bank_payment_id' => 47, 'is_active' => 1],
            ['id' => 8333, 'account_number' => '1234567000000011', 'customer_id' => 15554, 'bank_payment_id' => 5, 'is_active' => 1],
        ]);
        DB::table('contracts')->insert([
            'id' => 13445, 'contract_number' => 'MARS-CA/26-12/0001', 'customer_id' => 15554,
            'virtual_account' => '1234567000000011', 'status' => 'draft',
        ]);
        DB::table('billing_groups')->insert([
            'id' => 13719, 'billing_group_name' => 'Billing Group 1', 'customer_id' => 15554, 'contract_id' => 13445,
            'payment_method' => 'va_bii', 'bank_name' => 'Bank BII', 'invoice_type' => 'hard_copy',
            'virtual_account_number' => 'Bank BII - PT PINK SERVICES INDONESIA (123)',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function vaNumbers(): array
    {
        return Contract::find(13445)->virtual_account_entries->pluck('number')->all();
    }

    public function test_basic_info_shows_only_the_va_of_the_billing_group_bank(): void
    {
        $this->assertSame(['1234567000000011'], $this->vaNumbers(), 'VA BCA customer bukan untuk kontrak ber-bank BII');
    }

    public function test_changing_the_billing_group_bank_moves_the_contract_va(): void
    {
        $user = User::findOrFail(1);
        (function () {
            $this->resolvedRoleNamesCache = ['Marketing'];
            $this->resolvedPermissionLookupCache = [];
        })->call($user);
        $this->actingAs($user);

        $request = Request::create('/finance/billing-groups/13719', 'PUT', [
            'payment_method' => 'va_bca',
            'bank_name' => 'Bank BCA',
            'virtual_account_number' => 'Bank BCA - PT PINK SERVICES INDONESIA (372.7777.116)',
            'contract_id' => 13445,
        ]);
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);

        $response = app(BillingGroupController::class)->update($request, 13719);
        $this->assertTrue($response->isRedirect());
        $this->assertFalse(session()->has('errors'), json_encode(session('errors')?->all()));

        $this->assertSame('00007300000', DB::table('contracts')->where('id', 13445)->value('virtual_account'));
        $this->assertSame(['00007300000'], $this->vaNumbers());
    }

    public function test_repair_command_fixes_existing_contracts(): void
    {
        DB::table('billing_groups')->where('id', 13719)->update(['bank_name' => 'Bank BCA']);

        Artisan::call('contracts:sync-virtual-account-bank');
        $this->assertSame('1234567000000011', DB::table('contracts')->where('id', 13445)->value('virtual_account'));

        Artisan::call('contracts:sync-virtual-account-bank', ['--apply' => true]);
        $this->assertSame('00007300000', DB::table('contracts')->where('id', 13445)->value('virtual_account'));
    }
}
