<?php

namespace Tests\Unit;

use App\Models\BranchPic;
use App\Models\User;
use Tests\TestCase;

/** Pak Hengky 22 Des 2026: detail PIC di View Branch kosong karena form PIC hanya menyimpan user. */
class BranchPicContactFallbackTest extends TestCase
{
    private function pic(array $pic, array $user): BranchPic
    {
        $model = (new BranchPic)->forceFill($pic);
        $model->setRelation('user', (new User)->forceFill($user));

        return $model;
    }

    public function test_empty_contact_comes_from_master_user(): void
    {
        $data = $this->pic(
            ['phone' => null, 'email' => null, 'position' => null, 'department' => null],
            ['phone' => null, 'handphone_1' => '0812', 'email' => 'v@x.id', 'position_name' => 'Admin', 'department_name' => 'OPS-Bali']
        )->toArray();

        $this->assertSame(['0812', 'v@x.id', 'Admin', 'OPS-Bali'], [$data['phone'], $data['email'], $data['position'], $data['department']]);
    }

    public function test_contact_stored_on_the_pic_wins(): void
    {
        $this->assertSame('0361', $this->pic(['phone' => '0361'], ['phone' => '0812'])->phone);
    }
}
