<?php

namespace Tests\Feature;

use App\Services\Imports\Catalyst\CatalystMasterDataImporter;
use App\Services\Imports\CustomerContactExcel\CustomerContactExcelImporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 30 Nov 2026: kontak customer diganti dari Contact-261130.xlsx (sheet ContactImport).
 */
class ImportCustomerContactsExcelTest extends TestCase
{
    private function sheet(): array
    {
        $header = ['CustCode', 'ItemNo', 'ContactType', 'ContactName', 'ContactTitle', 'BirthDay', 'Religion', 'Address1', 'Address2', 'City', 'ZipCode', 'Phone', 'Fax', 'Email', 'UserID', 'UserDate', 'FgSend', 'FgActive', 'Type', 'Handphone', 'BirthDate', null];
        $row = fn ($code, $item, $type, $name, $title, $email, $phone, $source, $active = 'Y') => [$code, $item, $type, $name, $title, '\\N', '\\N', null, null, null, null, $phone, null, $email, 'admin', '2025-01-01', 0, $active, 'Finance', null, '\\N', $source];

        return [
            $header,
            $row('00003', 1, 'Mr', 'Angga', 'Owner', 'angga@example.test', '0811', 'MsCustContact'),
            $row('00003', 2, 'Mrs', 'Ida', 'OWNER', '.', 'NULL', 'MsCustContact'),
            $row('00003', 1, 'Mr', ' Angga ', 'General  Manager', null, '0899', 'MsContractSigning'),
            $row('00004', 1, 'Bapak', 'Budi', 'owner', null, null, 'MsCustContact'),
            $row('00004', 2, 'Ibu', 'Citra', 'General Manager', null, null, 'MsContractSigning'),
            $row('99999', 1, 'Mr', 'Tanpa Customer', 'Owner', null, null, 'MsCustContact'),
        ];
    }

    public function test_titles_merge_only_on_letter_case_and_contacts_dedupe_per_customer_name(): void
    {
        $rows = CustomerContactExcelImporter::parseRows($this->sheet());
        $canonical = CustomerContactExcelImporter::canonicalTitles($rows);

        $this->assertSame('Owner', $canonical['owner'], 'Owner/OWNER/owner disatukan ke ejaan terbanyak');
        $this->assertSame('General  Manager', $canonical['general  manager'], 'beda spasi tidak disatukan');
        $this->assertSame('General Manager', $canonical['general manager']);

        $built = CustomerContactExcelImporter::buildContacts($rows, ['00003' => 3, '00004' => 4]);
        $byName = collect($built['contacts'])->keyBy('name');

        $this->assertCount(4, $built['contacts'], 'Angga (kontak + penandatangan) jadi satu');
        $this->assertSame(['99999' => 1], $built['missing_customers']);
        $this->assertSame('Bapak', $byName['Angga']['salutation']);
        $this->assertSame('Owner', $byName['Angga']['position'], 'baris MsCustContact didahulukan');
        $this->assertSame('0811', $byName['Angga']['phone']);
        $this->assertNull($byName['Ida']['email'], 'email "." dibuang');
        $this->assertNull($byName['Ida']['phone'], '"NULL" dibuang');
        $this->assertSame('Owner', $byName['Budi']['position']);
    }

    public function test_apply_replaces_contacts_and_relinks_signers_and_main_contact(): void
    {
        foreach (['customers', 'customer_contacts', 'customer_customer_contact', 'contracts', 'job_advices', 'source_import_maps', 'master_options', 'option_details'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('customer_code')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('customer_contacts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('salutation')->nullable();
            $t->string('position')->nullable();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('customer_customer_contact', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('customer_contact_id');
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
        });
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            foreach ([1, 2, 3, 4] as $i) {
                $t->unsignedBigInteger("customer_signing_{$i}_id")->nullable();
            }
            $t->timestamps();
        });
        Schema::create('job_advices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('customer_contact_id')->nullable();
            $t->timestamps();
        });
        Schema::create('source_import_maps', function (Blueprint $t) {
            $t->id();
            $t->string('source_table')->nullable();
            $t->string('source_key')->nullable();
            $t->string('target_table')->nullable();
            $t->unsignedBigInteger('target_id')->nullable();
            $t->timestamps();
        });
        Schema::create('master_options', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('description')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('option_details', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('master_option_id');
            $t->string('option_name');
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('customers')->insert([['id' => 3, 'customer_code' => '00003', 'assigned_to' => 10], ['id' => 4, 'customer_code' => '00004', 'assigned_to' => 12]]);
        DB::table('customer_contacts')->insert([
            ['id' => 10, 'customer_id' => 3, 'name' => 'ANGGA', 'position' => 'lama'],
            ['id' => 11, 'customer_id' => 3, 'name' => 'Orang Lama', 'position' => 'lama'],
            ['id' => 12, 'customer_id' => 4, 'name' => 'Budi', 'position' => 'lama'],
        ]);
        DB::table('customer_customer_contact')->insert(['customer_id' => 3, 'customer_contact_id' => 10, 'is_primary' => true]);
        DB::table('contracts')->insert(['id' => 1, 'customer_id' => 3, 'customer_signing_1_id' => 10, 'customer_signing_2_id' => 11]);
        DB::table('source_import_maps')->insert(['source_table' => 'MsCustContact', 'source_key' => 'x', 'target_table' => 'customer_contacts', 'target_id' => 10]);

        $importer = app(CustomerContactExcelImporter::class);
        $rows = CustomerContactExcelImporter::parseRows($this->sheet());

        $dry = $importer->run($rows, false);
        $this->assertSame([4, 3, 3, 1], [$dry['contacts'], $dry['old_contacts'], $dry['links_relinked'], $dry['links_cleared']]);
        $this->assertSame(3, DB::table('customer_contacts')->whereNull('deleted_at')->count(), 'dry-run tidak menulis');

        $importer->run($rows, true);

        $this->assertSame(3, DB::table('customer_contacts')->whereNotNull('deleted_at')->count(), 'kontak lama soft delete');
        $new = DB::table('customer_contacts')->whereNull('deleted_at')->pluck('id', 'name');
        $this->assertCount(4, $new);
        $contract = DB::table('contracts')->find(1);
        $this->assertSame((int) $new['Angga'], (int) $contract->customer_signing_1_id, 'TTD tersambung ke kontak baru bernama sama');
        $this->assertNull($contract->customer_signing_2_id, 'nama tidak ada di Excel: dikosongkan');
        $this->assertSame((int) $new['Budi'], (int) DB::table('customers')->where('id', 4)->value('assigned_to'));
        $this->assertSame(0, DB::table('source_import_maps')->where('target_table', 'customer_contacts')->count());
        $this->assertSame(4, DB::table('customer_customer_contact')->count());
        $this->assertTrue((bool) DB::table('customer_customer_contact')->where('customer_contact_id', $new['Budi'])->value('is_primary'));

        $optionId = DB::table('master_options')->where('name', 'Contact Title')->value('id');
        $this->assertEqualsCanonicalizing(['Owner', 'General  Manager', 'General Manager'], DB::table('option_details')->where('master_option_id', $optionId)->pluck('option_name')->all());
    }

    public function test_catalyst_no_longer_imports_customer_contacts(): void
    {
        $this->assertContains('customer_contacts', CatalystMasterDataImporter::DISABLED_STEPS);
        $this->assertNotContains('contract_signings', CatalystMasterDataImporter::DISABLED_STEPS);
        $this->assertContains('catalyst:import-customer-completeness-export', \App\Services\System\CatalystImportConsoleService::DISABLED_COMMANDS);
    }
}
