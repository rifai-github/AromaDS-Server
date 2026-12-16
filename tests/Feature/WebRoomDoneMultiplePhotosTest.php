<?php

namespace Tests\Feature;

use App\Models\JobSchedule;
use App\Models\JobScheduleRoom;
use App\Services\Operational\JobWebCompletionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Topan 16 Des 2026: Selesaikan Ruangan (web) hanya menyimpan 1 foto Before/After walau
 * beberapa dipilih - tiap file menimpa baris foto yang sama.
 */
class WebRoomDoneMultiplePhotosTest extends TestCase
{
    private int $startedAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startedAt = time();

        Schema::dropIfExists('job_photos');
        Schema::create('job_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_schedule_id')->nullable();
            $table->foreignId('job_schedule_room_id')->nullable();
            $table->foreignId('job_schedule_unit_id')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('photo_type')->nullable();
            $table->text('description')->nullable();
            $table->foreignId('uploaded_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        // Foto uji tersimpan sungguhan di public/uploads/job-verifications; buang lagi.
        foreach (glob(public_path('uploads/job-verifications/*_{before,after}.jpg'), GLOB_BRACE) ?: [] as $file) {
            if (filemtime($file) >= $this->startedAt) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

    private function upload(int $before, int $after): void
    {
        $job = (new JobSchedule)->forceFill(['id' => 5]);
        $room = (new JobScheduleRoom)->forceFill(['id' => 8]);
        $photos = fn (int $n, string $kind) => array_map(fn ($i) => UploadedFile::fake()->image("{$kind}{$i}.jpg"), range(1, $n));

        app(JobWebCompletionService::class)->completeRoomWithPhotos($job, $room, $photos($before, 'b'), $photos($after, 'a'), 1);
    }

    public function test_every_selected_photo_is_kept(): void
    {
        $this->upload(3, 2);

        $this->assertSame(3, DB::table('job_photos')->where('photo_type', 'Before Work')->where('job_schedule_room_id', 8)->count());
        $this->assertSame(2, DB::table('job_photos')->where('photo_type', 'After Work')->count());
    }

    public function test_sending_again_replaces_instead_of_stacking(): void
    {
        $this->upload(3, 2);
        $this->upload(2, 1);

        $this->assertSame(2, DB::table('job_photos')->where('photo_type', 'Before Work')->count());
        $this->assertSame(1, DB::table('job_photos')->where('photo_type', 'After Work')->count());
    }
}
