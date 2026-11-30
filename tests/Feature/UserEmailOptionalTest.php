<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 30 Nov 2026: email user boleh kosong; placeholder @pinkads.internal dikosongkan.
 */
class UserEmailOptionalTest extends TestCase
{
    public function test_placeholder_emails_are_cleared_and_real_ones_kept(): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('email')->nullable()->unique();
            $t->timestamps();
            $t->softDeletes();
        });
        DB::table('users')->insert([
            ['id' => 1, 'email' => 'empemp124@pinkads.internal'],
            ['id' => 2, 'email' => 'empemp200@pinkads.internal'],
            ['id' => 3, 'email' => 'dicky@adsscent.com'],
        ]);

        $this->artisan('users:clear-placeholder-emails')->assertSuccessful();
        $this->assertSame(2, DB::table('users')->where('email', 'like', '%@pinkads.internal')->count());

        $this->artisan('users:clear-placeholder-emails', ['--apply' => true])->assertSuccessful();
        $this->assertSame([null, null, 'dicky@adsscent.com'], DB::table('users')->orderBy('id')->pluck('email')->all());
    }

    public function test_user_form_and_imports_no_longer_require_or_invent_email(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/System/UserController.php'));
        $catalyst = file_get_contents(app_path('Services/Imports/Catalyst/CatalystMasterDataImporter.php'));
        $employee = file_get_contents(app_path('Services/Imports/EmployeeExcel/EmployeeExcelImporter.php'));

        $this->assertSame(2, substr_count($controller, "'nullable',\n                'email',") + substr_count($controller, "'nullable',\r\n                'email',"));
        $this->assertStringNotContainsString("\$email = 'emp' . strtolower(\$empNumb) . '@pinkads.internal';", $catalyst);
        $this->assertStringNotContainsString("\$changes['email'] = 'emp'", $employee);
    }
}
