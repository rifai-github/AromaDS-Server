<?php

namespace Tests\Feature;

use App\Http\Controllers\Company\CustomerController;
use App\Models\Customer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CustomerControllerNibUpdateValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('customer_code')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->text('address')->nullable();
            $table->string('company_type')->nullable();
            $table->string('tax_code')->nullable();
            $table->string('customer_group')->nullable();
            $table->unsignedBigInteger('default_bank_payment_id')->nullable();
            $table->string('nib')->nullable();
            $table->string('nib_number')->nullable();
            $table->boolean('is_pkp')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('grace_period_days')->nullable();
            $table->string('default_payment')->nullable();
            $table->date('member_since')->nullable();
            $table->decimal('balance', 15, 2)->nullable();
            $table->string('city')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('customer_type')->nullable();
            $table->unsignedBigInteger('province_id')->nullable();
            $table->unsignedBigInteger('city_id')->nullable();
            $table->unsignedBigInteger('district_id')->nullable();
            $table->unsignedBigInteger('subdistrict_id')->nullable();
            $table->string('website')->nullable();
            $table->string('industry')->nullable();
            $table->integer('employee_count')->nullable();
            $table->decimal('annual_revenue', 15, 2)->nullable();
            $table->text('description')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('customer_category_id')->nullable();
            $table->unsignedBigInteger('classification_id')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('customers');

        parent::tearDown();
    }

    public function test_update_rejects_duplicate_nib_from_another_customer(): void
    {
        Customer::create([
            'customer_code' => 'ADS-A',
            'name' => 'Customer A',
            'nib' => '02 010 0100 0877',
        ]);

        $customerB = Customer::create([
            'customer_code' => 'ADS-B',
            'name' => 'Customer B',
        ]);

        $request = Request::create('/company/customers/'.$customerB->id, 'PUT', [
            'customer_code' => 'ADS-B',
            'name' => 'Customer B',
            'nib' => '0201001000877',
        ]);

        $controller = app(CustomerController::class);

        $this->expectException(ValidationException::class);

        $controller->update($request, $customerB);
    }

    /** Tim 9 Des 2026 (customer 12804): edit tidak menghapus field yang tidak ada di form. */
    public function test_update_keeps_fields_the_edit_form_does_not_send(): void
    {
        $customer = Customer::create([
            'customer_code' => 'ADS-C', 'name' => 'PT. Jasamarga', 'phone' => '021', 'company_type' => 'other',
            'member_since' => '2026-10-22', 'city' => 'Jakarta Timur', 'customer_type' => 'company',
            'default_payment' => 'credit', 'description' => 'CustGroup: 008', 'balance' => 5,
        ]);

        // Payload seperti form Edit Customer: company_type kosong karena 'other' tak ada di dropdown.
        $request = Request::create('/company/customers/'.$customer->id, 'PUT', [
            'customer_code' => 'ADS-C', 'name' => 'PT. Jasamarga Baru', 'phone' => '021', 'company_type' => '',
            'status' => 'active', 'is_pkp' => 1, 'is_active' => 1,
        ]);
        app(CustomerController::class)->update($request, $customer);

        $customer->refresh();
        $this->assertSame('PT. Jasamarga Baru', $customer->name);
        $this->assertSame('other', $customer->company_type);
        $this->assertSame('Jakarta Timur', $customer->city);
        $this->assertSame('company', $customer->customer_type);
        $this->assertSame('credit', $customer->default_payment);
        $this->assertSame('CustGroup: 008', $customer->description);
        $this->assertStringStartsWith('2026-10-22', (string) $customer->member_since);
        $this->assertEquals(5, $customer->balance);
        $this->assertTrue((bool) $customer->is_pkp);
    }
}
