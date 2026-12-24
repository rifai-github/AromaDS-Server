<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pak Hengky 24 Des 2026 16.22: cari "250" di Master Product, SA250 muncul di halaman 2, 3 dan 4.
 */
class PaginateStdStableOrderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('paginate_rows');
        Schema::create('paginate_rows', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        foreach (range(1, 60) as $i) {
            DB::table('paginate_rows')->insert(['name' => "Produk {$i}", 'created_at' => '2026-08-24 07:00:00']);
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('paginate_rows');
        parent::tearDown();
    }

    public function test_rows_with_the_same_date_show_exactly_once_across_pages(): void
    {
        $ids = collect([1, 2, 3])->flatMap(fn ($page) => $this->rows()->orderBy('created_at', 'desc')
            ->paginateStd(25, ['*'], 'page', $page)->pluck('id'));

        $this->assertSame(range(60, 1), $ids->all());
    }

    public function test_primary_key_follows_the_last_sort_direction(): void
    {
        DB::enableQueryLog();
        $this->rows()->orderBy('created_at', 'asc')->paginateStd(25);
        $this->rows()->orderByRaw('LOWER(name) asc')->paginateStd(25);
        $sql = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'order by'))->values();

        $this->assertStringContainsString('order by "created_at" asc, "paginate_rows"."id" asc', $sql[0]);
        $this->assertStringContainsString('order by LOWER(name) asc, "paginate_rows"."id" desc', $sql[1]);
    }

    public function test_grouped_and_distinct_queries_are_left_alone(): void
    {
        DB::enableQueryLog();
        $this->rows()->select('name')->groupBy('name')->orderBy('name')->paginateStd(25);
        $this->rows()->select('name')->distinct()->orderBy('name')->paginateStd(25);

        $this->assertStringNotContainsString('"paginate_rows"."id"', collect(DB::getQueryLog())->pluck('query')->implode(' '));
    }

    private function rows()
    {
        return (new class extends Model
        {
            protected $table = 'paginate_rows';
        })->newQuery();
    }
}
