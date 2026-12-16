<?php

namespace Tests\Feature;

use App\Http\Controllers\AccessControlController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 16 Des 2026: Hirarki Data - semua Access Level dihapus lalu Save ditolak
 * "The access type field is required." Harus tersimpan sebagai tanpa Access Level.
 */
class AccessLevelClearAllTest extends TestCase
{
    public function test_saving_with_every_access_level_removed_clears_them(): void
    {
        Schema::create('user_access_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('access_type')->nullable();
            $table->json('access_config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        DB::table('user_access_levels')->insert(['user_id' => 7, 'access_type' => 'hierarchical', 'access_config' => '{"subordinates":[5]}']);
        $user = (new User)->forceFill(['id' => 7]);

        $response = app(AccessControlController::class)->setAccessLevel(Request::create('/', 'POST', ['access_levels_submitted' => '1']), $user);

        $this->assertTrue($response->getData(true)['success']);
        $this->assertSame(0, DB::table('user_access_levels')->where('user_id', 7)->count());
    }
}
