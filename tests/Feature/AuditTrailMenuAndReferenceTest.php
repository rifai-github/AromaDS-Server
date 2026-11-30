<?php

namespace Tests\Feature;

use App\Models\AromaChange;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QA 30 Nov 2026: audit trail Aroma Switching / Contract Assign "created" tampil dengan menu
 * "Store" dan Transaction No. kosong.
 */
class AuditTrailMenuAndReferenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['audit_logs', 'users', 'contracts', 'aroma_changes'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('action')->nullable();
            $t->string('model_type')->nullable();
            $t->unsignedBigInteger('model_id')->nullable();
            $t->string('reference_number')->nullable();
            $t->longText('old_values')->nullable();
            $t->longText('new_values')->nullable();
            $t->longText('changed_fields')->nullable();
            $t->string('ip_address')->nullable();
            $t->text('user_agent')->nullable();
            $t->string('page_name')->nullable();
            $t->string('module_name')->nullable();
            $t->timestamps();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->string('contract_number')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('aroma_changes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function test_old_store_rows_get_a_menu_label_from_their_model(): void
    {
        $log = new AuditLog(['model_type' => AromaChange::class, 'page_name' => 'store', 'action' => 'created']);
        $this->assertSame('Aroma Switching', $log->menu_label);

        $log = new AuditLog(['model_type' => 'App\\Models\\ContractAssigned', 'page_name' => 'store', 'action' => 'created']);
        $this->assertSame('Contract Assign', $log->menu_label);

        $log = new AuditLog(['model_type' => AromaChange::class, 'page_name' => 'aroma-changes', 'action' => 'created']);
        $this->assertSame('Aroma Switching', $log->menu_label);
    }

    public function test_created_log_takes_the_parent_contract_number_as_transaction_no(): void
    {
        $user = User::query()->findOrFail(DB::table('users')->insertGetId(['name' => 'Admin']));
        Auth::login($user);
        $contractId = DB::table('contracts')->insertGetId(['contract_number' => 'JKT-AG/26-11/0007']);
        $changeId = DB::table('aroma_changes')->insertGetId(['contract_id' => $contractId]);
        $change = AromaChange::withoutGlobalScopes()->findOrFail($changeId);

        $method = new \ReflectionMethod($change, 'logAuditTrail');
        $method->setAccessible(true);
        $method->invoke($change, 'created', null, ['contract_id' => $contractId]);

        $this->assertSame('JKT-AG/26-11/0007', DB::table('audit_logs')->value('reference_number'));
    }
}
