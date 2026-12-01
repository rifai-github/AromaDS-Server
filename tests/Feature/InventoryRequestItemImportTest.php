<?php

namespace Tests\Feature;

use App\Http\Controllers\Warehouse\InventoryRequestImportController;
use App\Models\InventoryRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Pak Hengky 1 Des 2026: file Excel tanpa baris judul (kolom A = SKU/nama produk, kolom B = qty)
 * ditolak "File tidak berisi item." karena baris pertama dianggap header.
 */
class InventoryRequestItemImportTest extends TestCase
{
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['inventory_request_items', 'inventory_requests', 'master_products', 'product_types'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('inventory_requests', function (Blueprint $t) {
            $t->id();
            $t->string('request_number')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('inventory_request_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('inventory_request_id');
            $t->unsignedBigInteger('master_product_id')->nullable();
            $t->decimal('quantity', 12, 2)->nullable();
            $t->integer('approved_qty')->nullable();
            $t->integer('issued_qty')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('product_types', function (Blueprint $t) {
            $t->id();
            $t->string('sku_prefix')->nullable();
            $t->string('source_category')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('master_products', function (Blueprint $t) {
            $t->id();
            $t->string('sku')->nullable();
            $t->string('name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('product_type_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('inventory_requests')->insert(['id' => 1, 'request_number' => 'MARS-IRQ/26-12/0005', 'status' => 'draft']);
        DB::table('master_products')->insert([
            ['id' => 1335, 'sku' => 'GREENATS250', 'name' => 'Fragrance Green Atmosphere 250ml'],
            ['id' => 1337, 'sku' => 'GREENATS50', 'name' => 'Fragrance Green Atmosphere 50ml'],
            ['id' => 1339, 'sku' => 'MAISONCHOC1000', 'name' => 'Fragrance Maison Du Chocolat 1000 ml'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['inventory_request_items', 'inventory_requests', 'master_products', 'product_types'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_headerless_excel_file_from_pak_hengky_is_imported(): void
    {
        // Persis isi "Test IRQ-261201-1900.xlsx": campuran SKU dan nama produk, tanpa judul kolom.
        $response = $this->import($this->xlsx([
            ['MAISONCHOC1000', 1],
            ['Fragrance Green Atmosphere 250ml', 2],
            ['GREENATS50', 3],
            ['Fragrance Maison Du Chocolat 1000 ml', 4],
            ['GREENATS250', 5],
        ]));

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $qty = DB::table('inventory_request_items')->where('inventory_request_id', 1)
            ->pluck('quantity', 'master_product_id')->map(fn ($q) => (float) $q)->all();
        $this->assertEquals([1339 => 5.0, 1335 => 7.0, 1337 => 3.0], $qty);
    }

    public function test_file_with_template_header_still_works(): void
    {
        $response = $this->import($this->xlsx([
            ['product_sku', 'product_name', 'quantity'],
            ['GREENATS50', '', 2],
            ['', 'Fragrance Maison Du Chocolat 1000 ml', 1],
        ]));

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(2, DB::table('inventory_request_items')->where('inventory_request_id', 1)->count());
    }

    public function test_headerless_unknown_product_reports_the_real_excel_row(): void
    {
        $response = $this->import($this->xlsx([
            ['GREENATS50', 1],
            ['TIDAKADA', 2],
        ]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Baris 2', json_encode(json_decode($response->getContent(), true)['errors']));
        $this->assertSame(0, DB::table('inventory_request_items')->count());
    }

    public function test_other_header_names_are_skipped_instead_of_failing(): void
    {
        $response = $this->import($this->xlsx([
            ['SKU', 'Qty'],
            ['GREENATS50', 4],
        ]));

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertEquals(4, DB::table('inventory_request_items')->value('quantity'));
    }

    private function import(UploadedFile $file)
    {
        $request = Request::create('/x', 'POST', [], [], ['file' => $file]);

        return app(InventoryRequestImportController::class)->importItems($request, InventoryRequest::find(1));
    }

    private function xlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'irq').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $this->tmpFiles[] = $path;

        return new UploadedFile($path, 'Test IRQ-261201-1900.xlsx', null, null, true);
    }
}
