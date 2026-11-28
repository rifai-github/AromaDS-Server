<?php

namespace App\Services\Imports\MasterProductExcel;

use App\Models\MasterProduct;
use App\Models\RentalDetail;
use App\Services\Warehouse\RentalDetailMaterialSync;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Terapkan Excel Master Product klien di atas tabel master yang SUDAH ADA (upsert/diff).
 *
 * Aturan yang dijaga (CLAUDE.md "Product / Rental Master Data Source" + memori seed 24 Agu):
 * - id lama tidak pernah berubah dan tidak ada baris yang dihapus: rental_detail_materials,
 *   contract_rentals, dsb. menunjuk id itu. Baris yang hilang dari Excel hanya DILAPORKAN.
 * - Kunci: produk = ProductCode (sku), rental = ProductCode sheet Rental (rental_code), baris BOM =
 *   (rental, kategori hasil Material kolom D). Kolom C (MaterialType) masuk ke
 *   rental_components.component_name, bukan kunci.
 * - Nilai BOM: quantity = floor(Qty + 0.5); bom_rental_qty = Qty x 100 (ml) bila kategorinya punya
 *   minimal satu produk ber-packaging size, selain itu Qty apa adanya (pcs);
 *   service_frequency_multiplier = xFS (0 = hanya saat install). Aturan ini cocok 1040/1040 dengan
 *   data prod 29 Nov 2026 terhadap Excel lama.
 * - Produk: packaging dari "(\d+)\s*ml" di ProductName (BUKAN Qty Bom), unit dari tipe produk,
 *   kategori dicocokkan persis lalu "squash" (DIFFUSER = Difusser), brand line = option_details
 *   master option 42, variant = product_brand_variants. "x" / "#N/A" / "N/A" / "NA" = kosong.
 * - Tiga arah per kolom (Excel baru vs Excel lama vs DB): nilai Excel menang hanya bila klien
 *   mengubahnya antara Excel lama dan baru (atau barisnya baru di Excel). Selain itu editan manual
 *   di DB dipertahankan dan dilaporkan. Tanpa Excel lama, baris yang sudah ada tidak diubah.
 */
class MasterProductExcelSync
{
    public const BRAND_LINE_OPTION_ID = 42;

    private const PLACEHOLDERS = ['#n/a', 'n/a', 'na'];

    private const PRODUCT_FIELDS = [
        'name', 'product_category_id', 'product_type_id', 'unit', 'packaging_size_id',
        'brand_line', 'brand_variant_id', 'variant_name', 'part_no',
    ];

    private const DETAIL_FIELDS = ['quantity', 'bom_rental_qty', 'service_frequency_multiplier'];

    private const COMPONENT_FIELDS = ['component_name', 'description', 'quantity', 'replacement_frequency_months'];

    /** @var array<string, string> lower(material) atau lower(rental:material) => nama kategori */
    private array $materialAliases = [];

    /** @var array<string, string> lower(variant) => nama brand line */
    private array $variantBrands = [];

    private ?string $serviceFrequencyCode = null;

    private ?int $userId = null;

    private bool $linkMaterials = true;

    // --- state DB ---
    private Collection $categories;

    private Collection $types;

    private Collection $brandLines;

    private Collection $variants;

    private Collection $packaging;

    private Collection $products;

    private Collection $rentals;

    private Collection $detailsByRental;

    private Collection $components;

    private Collection $componentsByRental;

    /** @var array<string, array> token => spesifikasi baris baru (kategori/packaging/variant) */
    private array $pending = [];

    /** @var string[] token yang benar-benar akan dibuat, urut pembuatan */
    private array $committed = [];

    /** @var array<int, true> */
    private array $mlCategories = [];

    private array $claimedComponents = [];

    private ?MasterProductWorkbook $old = null;

    /** Rencana tulis. */
    private array $plan = [];

    /** @var array<int, array{section:string, action:string, key:string, detail:string}> */
    private array $report = [];

    private array $reportHashes = [];

    public function __construct(private ?RentalDetailMaterialSync $materialSync = null) {}

    public function configure(array $options): self
    {
        foreach ($options['material_aliases'] ?? [] as $from => $to) {
            $this->materialAliases[strtolower(trim((string) $from))] = trim((string) $to);
        }
        foreach ($options['variant_brands'] ?? [] as $variant => $brand) {
            $this->variantBrands[strtolower(trim((string) $variant))] = trim((string) $brand);
        }
        $this->serviceFrequencyCode = $options['service_frequency'] ?? null;
        $this->userId = isset($options['user_id']) ? (int) $options['user_id'] : null;
        $this->linkMaterials = (bool) ($options['link_materials'] ?? true);

        return $this;
    }

    // =====================================================================================
    // PLAN
    // =====================================================================================

    public function plan(MasterProductWorkbook $new, ?MasterProductWorkbook $old = null): array
    {
        $this->old = $old;
        $this->report = [];
        $this->reportHashes = [];
        $this->pending = [];
        $this->committed = [];
        $this->claimedComponents = [];
        $this->plan = [
            'products_create' => [], 'products_update' => [],
            'rentals_create' => [], 'rentals_update' => [],
            'details_create' => [], 'details_update' => [],
            'components_create' => [], 'components_update' => [],
            'material_links' => [],
        ];
        $this->loadState();

        foreach (array_merge($new->warnings, $old?->warnings ?? []) as $warning) {
            $this->add('warning', 'info', '-', $warning);
        }
        if (! $old) {
            $this->add('warning', 'info', '-', 'Tanpa --old: baris yang sudah ada di DB tidak diubah (hanya baris baru yang ditambahkan); perbedaan dilaporkan sebagai keep-db.');
        }

        if ($old) {
            $this->diffWorkbooks($old, $new);
        }
        $this->planStructure($new, $old);
        $this->planProducts($new, $old);
        $this->computeMlCategories();
        $this->planRentals($new, $old);
        $this->planMaterialLinks();

        return $this->summary();
    }

    private function loadState(): void
    {
        $this->categories = DB::table('product_categories')->whereNull('deleted_at')->orderBy('id')->get()->keyBy('id');
        $this->types = DB::table('product_types')->whereNull('deleted_at')->orderBy('id')->get()
            ->keyBy(fn ($t) => strtolower(trim((string) $t->sku_prefix)));
        $this->brandLines = DB::table('option_details')->where('master_option_id', self::BRAND_LINE_OPTION_ID)
            ->whereNull('deleted_at')->orderBy('id')->get()->keyBy('id');
        $this->variants = DB::table('product_brand_variants')->whereNull('deleted_at')->orderBy('id')->get()->keyBy('id');
        $this->packaging = DB::table('packaging_sizes')->whereNull('deleted_at')->orderBy('id')->get()->keyBy('id');
        $this->products = DB::table('master_products')->orderBy('id')->get()
            ->keyBy(fn ($p) => strtolower(trim((string) $p->sku)));
        $this->rentals = DB::table('master_rentals')->orderBy('id')->get()
            ->keyBy(fn ($r) => strtolower(trim((string) $r->rental_code)));
        $this->detailsByRental = DB::table('rental_details')->whereNull('deleted_at')->orderBy('id')->get()
            ->groupBy('master_rental_id');
        $this->components = DB::table('rental_components')->whereNull('deleted_at')->orderBy('id')->get()->keyBy('id');
        $this->componentsByRental = $this->components->groupBy('master_rental_id');
    }

    // ------------------------------------------------------------------ structure

    private function planStructure(MasterProductWorkbook $new, ?MasterProductWorkbook $old): void
    {
        $oldPaths = [];
        foreach ($old?->structure ?? [] as $node) {
            $oldPaths[$this->pathKey($node['path'])] = true;
        }

        $refs = [];       // pathKey => category ref
        $skipBelow = null; // depth of a brand-line node whose subtree is skipped
        foreach ($new->structure as $node) {
            $depth = $node['depth'];
            if ($skipBelow !== null && $depth > $skipBelow) {
                continue;
            }
            $skipBelow = null;
            $ref = $this->categoryRef($node['name']);
            if (! is_int($ref) && $depth > 0 && $this->brandLineByName($node['name'])) {
                // Subtree brand line (Signature/Artisan/Luxo + variant) hidup di option_details 42 +
                // product_brand_variants, bukan product_categories.
                $skipBelow = $depth;

                continue;
            }

            $key = $this->pathKey($node['path']);
            $parentRef = $depth > 0 ? ($refs[$this->pathKey(array_slice($node['path'], 0, $depth))] ?? null) : null;
            if ($depth > 0 && $parentRef === null) {
                $this->add('category', 'conflict', $node['name'], 'Induk di Product Structure tidak dikenali; node dilewati.');

                continue;
            }

            if (is_int($ref)) {
                $refs[$key] = $ref;
                $currentParent = $this->categories[$ref]->parent_id ?? null;
                if (is_int($parentRef) && (int) $currentParent !== $parentRef) {
                    $this->add('category', 'keep-db', $node['name'], sprintf(
                        'Induk di DB "%s", di Product Structure "%s" - tidak dipindah.',
                        $this->categoryName($currentParent), $this->categoryName($parentRef)
                    ));
                }

                continue;
            }

            if ($old && isset($oldPaths[$key])) {
                // Ada di Excel lama tetapi tidak ada di DB: sengaja dihapus/diganti nama di DB.
                $this->add('category', 'keep-db', $node['name'], 'Ada di Excel lama & baru tetapi tidak ada di DB (dihapus/diganti nama manual?) - tidak dibuat ulang.');

                continue;
            }

            $refs[$key] = $this->newCategoryToken($node['name'], $parentRef, 'Product Structure baris '.$node['row']);
            $this->commit($refs[$key]);
        }
    }

    private function pathKey(array $path): string
    {
        return implode('/', array_map(fn ($p) => $this->squash($p), $path));
    }

    // ------------------------------------------------------------------ products

    private function planProducts(MasterProductWorkbook $new, ?MasterProductWorkbook $old): void
    {
        foreach ($new->products as $key => $row) {
            $derived = $this->deriveProduct($row);
            $existing = $this->products[$key] ?? null;

            if (! $existing) {
                $this->commitValues($derived);
                $this->plan['products_create'][] = ['sku' => $row['sku']] + $derived;
                $this->add('product', 'create', $row['sku'], $this->describeProduct($derived));

                continue;
            }
            if ($existing->deleted_at) {
                $this->add('product', 'conflict', $row['sku'], 'Ada di Excel tetapi soft-deleted di DB - tidak dipulihkan.');

                continue;
            }

            $oldRow = $old?->products[$key] ?? null;
            $oldDerived = $oldRow ? $this->deriveProduct($oldRow) : null;
            $changes = [];
            foreach (self::PRODUCT_FIELDS as $field) {
                $decision = $this->decide($existing->{$field}, $derived[$field], $oldDerived[$field] ?? null, $oldRow !== null);
                if ($decision === 'update') {
                    $changes[$field] = $derived[$field];
                    $overwrites = $oldRow && ! $this->same($existing->{$field}, $oldDerived[$field]);
                    $this->add('product', 'update', $row['sku'], sprintf('%s: %s -> %s%s', $field,
                        $this->show($field, $existing->{$field}), $this->show($field, $derived[$field]),
                        $overwrites ? ' (menimpa editan manual DB)' : ''));
                } elseif ($decision === 'keep') {
                    $this->add('product', 'keep-db', $row['sku'], sprintf('%s: DB %s, Excel %s', $field,
                        $this->show($field, $existing->{$field}), $this->show($field, $derived[$field])));
                }
            }
            if (array_key_exists('packaging_size_id', $changes)) {
                $changes['packaging_size'] = $derived['packaging_size'];
            }
            if ($changes) {
                $this->commitValues($changes);
                $this->plan['products_update'][] = ['id' => (int) $existing->id, 'sku' => $row['sku'], 'changes' => $changes];
            }
        }

        foreach ($this->products as $key => $product) {
            if ($product->deleted_at || isset($new->products[$key])) {
                continue;
            }
            $this->add('product', 'db-only', $product->sku, $product->name
                .($old && isset($old->products[$key]) ? ' - klien menghapusnya dari Excel (tidak dihapus, putuskan manual)' : ' - tidak ada di Excel (dibuat manual di DB?)'));
        }
    }

    private function deriveProduct(array $row): array
    {
        [$brandLineId, $brandLineName] = $this->brandLineRef($row['brand_line'], $row['sku']);
        [$variantRef, $brandLineId, $brandLineName] = $this->variantRef($row['variant'], $brandLineId, $brandLineName);

        $typeKey = strtolower($row['type']);
        $type = ($typeKey !== '' && ! $this->isPlaceholder($typeKey)) ? ($this->types[$typeKey] ?? null) : null;
        if (! $type && $typeKey !== '' && ! $this->isPlaceholder($typeKey)) {
            $this->add('warning', 'info', $row['sku'], "ProductType '{$row['type']}' tidak ada di product_types - product_type_id kosong.");
        }

        [$packagingRef, $packagingName] = $this->packagingRef($row['name']);

        $categoryRef = $this->categoryRef($row['category']);
        if ($categoryRef === null && ! $this->isEmptyCategory($row['category'])) {
            $categoryRef = $this->newCategoryToken($row['category'], null, 'kategori produk '.$row['sku']);
        }

        return [
            'name' => $row['name'],
            'product_category_id' => $categoryRef,
            'product_type_id' => $type ? (int) $type->id : null,
            'unit' => $type->unit ?? null,
            'packaging_size_id' => $packagingRef,
            'packaging_size' => $packagingName,
            'brand_line' => $brandLineName,
            'brand_variant_id' => $variantRef,
            'variant_name' => $this->nullIfBlank($row['variant']),
            'part_no' => $this->cleanPartNo($row['part_no']),
        ];
    }

    private function describeProduct(array $d): string
    {
        return sprintf('%s | kategori %s | tipe %s | packaging %s | brand %s / %s',
            $d['name'], $this->show('product_category_id', $d['product_category_id']),
            $this->show('product_type_id', $d['product_type_id']), $d['packaging_size'] ?? '-',
            $d['brand_line'] ?? '-', $this->show('brand_variant_id', $d['brand_variant_id']));
    }

    // ------------------------------------------------------------------ rentals + BOM

    private function planRentals(MasterProductWorkbook $new, ?MasterProductWorkbook $old): void
    {
        $serviceFrequencyId = $this->defaultServiceFrequencyId($new);

        foreach ($new->rentals as $key => $rental) {
            $bom = $this->resolveBom($rental, true);
            $existing = $this->rentals[$key] ?? null;

            if (! $existing) {
                $type = $this->deriveRentalType($bom);
                $this->plan['rentals_create'][] = [
                    'key' => $key, 'rental_code' => $rental['code'], 'rental_name' => $rental['name'],
                    'rental_type' => $type, 'service_frequency_id' => $serviceFrequencyId,
                ];
                $this->add('rental', 'create', $rental['code'], sprintf('%s | %s | %d baris BOM | frekuensi id %s',
                    $rental['name'], $type, count($bom), $serviceFrequencyId ?? '-'));
                foreach ($bom as $line) {
                    $this->planDetailCreate($key, $rental['code'], $line);
                }

                continue;
            }
            if ($existing->deleted_at) {
                $this->add('rental', 'conflict', $rental['code'], 'Ada di Excel tetapi soft-deleted di DB - dilewati.');

                continue;
            }

            $oldRental = $old?->rentals[$key] ?? null;
            $decision = $this->decide($existing->rental_name, $rental['name'], $oldRental['name'] ?? null, $oldRental !== null);
            if ($decision === 'update') {
                $this->plan['rentals_update'][] = ['id' => (int) $existing->id, 'changes' => ['rental_name' => $rental['name']]];
                $this->add('rental', 'update', $rental['code'], "rental_name: {$existing->rental_name} -> {$rental['name']}");
            } elseif ($decision === 'keep') {
                $this->add('rental', 'keep-db', $rental['code'], "rental_name: DB '{$existing->rental_name}', Excel '{$rental['name']}'");
            }

            $oldBom = [];
            if ($oldRental) {
                foreach ($this->resolveBom($oldRental, false) as $line) {
                    $oldBom[(string) $line['category']] = $line;
                }
            }
            $this->planRentalBom($existing, $rental['code'], $bom, $oldBom, $oldRental !== null);
        }

        foreach ($this->rentals as $key => $rental) {
            if ($rental->deleted_at || isset($new->rentals[$key])) {
                continue;
            }
            $this->add('rental', 'db-only', $rental->rental_code, $rental->rental_name
                .($old && isset($old->rentals[$key]) ? ' - klien menghapusnya dari Excel (tidak dihapus)' : ' - tidak ada di Excel (dibuat manual di DB?)'));
        }
    }

    /** Baris sheet Rental satu rental -> baris BOM berkategori (baris yang tidak bisa dipetakan dilaporkan). */
    private function resolveBom(array $rental, bool $report): array
    {
        $lines = [];
        foreach ($rental['rows'] as $row) {
            $material = $row['material'];
            if ($material === '' || $this->isPlaceholder($material)) {
                if ($report) {
                    $this->add('bom', 'skip', $rental['code'], "Baris {$row['row']}: Material kosong/placeholder '{$material}' - dilewati.");
                }

                continue;
            }
            [$category, $via] = $this->materialCategory($rental['code'], $material, $row['hint']);
            if ($category === null) {
                if ($report) {
                    $this->add('bom', 'conflict', $rental['code'], "Baris {$row['row']}: Material '{$material}' tidak cocok dengan kategori mana pun - dilewati (pakai --material-alias).");
                }

                continue;
            }
            if ($via !== null && $report) {
                $this->add('bom', 'alias', $rental['code'], "Material '{$material}' -> {$this->categoryName($category)} ({$via})");
            }
            $catKey = (string) $category;
            if (isset($lines[$catKey])) {
                if ($report) {
                    $this->add('bom', 'conflict', $rental['code'], "Baris {$row['row']}: kategori {$this->categoryName($category)} dobel di rental ini - baris kedua dilewati.");
                }

                continue;
            }
            $lines[$catKey] = [
                'category' => $category,
                'component' => $row['component'],
                'material' => $material,
                'quantity' => (int) floor($row['qty'] + 0.5),
                'bom_rental_qty' => round($this->isMl($category) ? $row['qty'] * 100 : $row['qty'], 2),
                'service_frequency_multiplier' => $row['xfs'],
                'row' => $row['row'],
            ];
        }

        return array_values($lines);
    }

    private function planRentalBom(object $rental, string $code, array $bom, array $oldBom, bool $hasOldRental): void
    {
        $prodRows = collect($this->detailsByRental[$rental->id] ?? [])->values();
        $matched = [];

        foreach ($bom as $line) {
            $match = null;
            $refined = false;
            foreach ($prodRows as $detail) {
                if (! isset($matched[$detail->id]) && is_int($line['category']) && (int) $detail->product_category_id === $line['category']) {
                    $match = $detail;
                    break;
                }
            }
            if (! $match && is_int($line['category'])) {
                $related = $prodRows->filter(fn ($d) => ! isset($matched[$d->id]) && $d->product_category_id
                    && $this->categoriesRelated((int) $d->product_category_id, $line['category']))->values();
                if ($related->count() === 1) {
                    $match = $related->first();
                    $refined = true;
                }
            }

            if (! $match) {
                $this->planDetailCreate($rental->id, $code, $line);

                continue;
            }
            $matched[$match->id] = true;
            if ($refined) {
                $this->add('bom', 'keep-db', $code, sprintf('Kategori Excel %s, DB memakai %s (induk/turunan) - kategori DB dipertahankan.',
                    $this->categoryName($line['category']), $this->categoryName($match->product_category_id)));
            }

            $oldLine = $oldBom[(string) $line['category']] ?? null;
            $changes = [];
            foreach (self::DETAIL_FIELDS as $field) {
                $decision = $this->decide($match->{$field}, $line[$field], $oldLine[$field] ?? null, $oldLine !== null);
                $label = $this->categoryName($line['category']).' '.$field;
                if ($decision === 'update') {
                    $changes[$field] = $line[$field];
                    $overwrites = $oldLine && ! $this->same($match->{$field}, $oldLine[$field]);
                    $this->add('bom', 'update', $code, "#{$match->id} {$label}: {$this->num($match->{$field})} -> {$this->num($line[$field])}"
                        .($overwrites ? ' (menimpa editan manual DB)' : ''));
                } elseif ($decision === 'keep') {
                    $this->add('bom', 'keep-db', $code, "#{$match->id} {$label}: DB {$this->num($match->{$field})}, Excel {$this->num($line[$field])}");
                }
            }
            if ($changes) {
                $this->plan['details_update'][] = ['id' => (int) $match->id, 'changes' => $changes];
            }

            $this->planComponentFor($match, $code, $line, $oldLine);
        }

        foreach ($prodRows as $detail) {
            if (isset($matched[$detail->id])) {
                continue;
            }
            $inOld = $hasOldRental && $detail->product_category_id && isset($oldBom[(string) (int) $detail->product_category_id]);
            $this->add('bom', 'db-only', $code, sprintf('#%d %s qty %s / bom %s / %sx - tidak ada di Excel baru%s; TIDAK dihapus.',
                $detail->id, $this->categoryName($detail->product_category_id), $this->num($detail->quantity),
                $this->num($detail->bom_rental_qty), $detail->service_frequency_multiplier,
                $inOld ? ' (klien menghapusnya)' : ' (dibuat manual di DB)'));
        }
    }

    private function planDetailCreate(int|string $rentalRef, string $code, array $line): void
    {
        $this->commit($line['category']);
        $this->plan['details_create'][] = ['rental' => $rentalRef, 'code' => $code] + $line;
        $this->add('bom', 'create', $code, sprintf('%s / %s: qty %d, bom %s, %dx',
            $line['component'], $this->categoryName($line['category']), $line['quantity'],
            $this->num($line['bom_rental_qty']), $line['service_frequency_multiplier']));
    }

    private function planComponentFor(object $detail, string $code, array $line, ?array $oldLine): void
    {
        $desired = [
            'component_name' => $line['component'],
            'description' => 'Material: '.$line['material'],
            'quantity' => $line['quantity'],
            'replacement_frequency_months' => $line['service_frequency_multiplier'],
        ];
        $oldDesired = $oldLine ? [
            'component_name' => $oldLine['component'],
            'description' => 'Material: '.$oldLine['material'],
            'quantity' => $oldLine['quantity'],
            'replacement_frequency_months' => $oldLine['service_frequency_multiplier'],
        ] : null;

        $component = $this->findComponent($detail, $line['material']);
        if (! $component) {
            $this->plan['components_create'][] = ['detail_id' => (int) $detail->id, 'master_rental_id' => (int) $detail->master_rental_id] + $desired;
            $this->add('component', 'create', $code, "untuk detail #{$detail->id}: {$desired['component_name']} / {$line['material']}");

            return;
        }

        $changes = [];
        foreach (self::COMPONENT_FIELDS as $field) {
            $decision = $this->decide($component->{$field}, $desired[$field], $oldDesired[$field] ?? null, $oldDesired !== null);
            if ($decision === 'update') {
                $changes[$field] = $desired[$field];
                $this->add('component', 'update', $code, "#{$component->id} {$field}: {$component->{$field}} -> {$desired[$field]}");
            } elseif ($decision === 'keep') {
                $this->add('component', 'keep-db', $code, "#{$component->id} {$field}: DB {$component->{$field}}, Excel {$desired[$field]}");
            }
        }
        if ($changes) {
            $this->plan['components_update'][] = ['id' => (int) $component->id, 'changes' => $changes];
        }
    }

    /** Pasangan komponen: id sama + rental sama (konvensi seed), lalu deskripsi "Material: X" unik. */
    private function findComponent(object $detail, string $material): ?object
    {
        $byId = $this->components[$detail->id] ?? null;
        if ($byId && (int) $byId->master_rental_id === (int) $detail->master_rental_id && ! isset($this->claimedComponents[$byId->id])) {
            $this->claimedComponents[$byId->id] = true;

            return $byId;
        }
        $want = strtolower('material: '.$material);
        $candidates = collect($this->componentsByRental[$detail->master_rental_id] ?? [])
            ->filter(fn ($c) => ! isset($this->claimedComponents[$c->id]) && strtolower(trim((string) $c->description)) === $want)
            ->values();
        if ($candidates->count() === 1) {
            $this->claimedComponents[$candidates[0]->id] = true;

            return $candidates[0];
        }

        return null;
    }

    private function deriveRentalType(array $bom): string
    {
        $hasUnit = false;
        $hasConsumable = false;
        foreach ($bom as $line) {
            if ($this->categoryIsUnit($line['category'])) {
                $hasUnit = true;
            } elseif ($line['service_frequency_multiplier'] > 0) {
                $hasConsumable = true;
            }
        }

        return match (true) {
            $hasUnit && $hasConsumable => 'unit_refill',
            $hasUnit => 'unit_only',
            default => 'refill_only',
        };
    }

    private function defaultServiceFrequencyId(MasterProductWorkbook $new): ?int
    {
        if ($this->serviceFrequencyCode !== null && $this->serviceFrequencyCode !== '') {
            $id = DB::table('rental_service_frequencies')->whereNull('deleted_at')
                ->where('code', $this->serviceFrequencyCode)->value('id');
            if (! $id) {
                $this->add('warning', 'info', '-', "Kode frekuensi '{$this->serviceFrequencyCode}' tidak ditemukan; rental baru tanpa frekuensi.");
            }

            return $id ? (int) $id : null;
        }

        // Default = frekuensi yang paling banyak dipakai rental Excel yang sudah ada (prod: 1M1X).
        $counts = [];
        foreach ($new->rentals as $key => $rental) {
            $existing = $this->rentals[$key] ?? null;
            if ($existing && ! $existing->deleted_at && $existing->service_frequency_id) {
                $counts[(int) $existing->service_frequency_id] = ($counts[(int) $existing->service_frequency_id] ?? 0) + 1;
            }
        }
        if (! $counts) {
            return null;
        }
        arsort($counts);

        return (int) array_key_first($counts);
    }

    // ------------------------------------------------------------------ material lists

    /**
     * Produk baru masuk ke material list (rental_detail_materials) dengan aturan aplikasi sendiri:
     * MasterProduct::syncAutoExpandedRentalDetails() - dijalankan juga saat produk dibuat lewat UI -
     * menambahkan produk ke SEMUA baris BOM kategori itu (tipe kosong atau sama). Insert lewat query
     * builder tidak memicu event saved, jadi apply() memanggilnya langsung.
     */
    private function planMaterialLinks(): void
    {
        if (! $this->linkMaterials) {
            return;
        }
        $byScope = [];
        foreach ($this->plan['products_create'] as $product) {
            if (is_int($product['product_category_id'])) {
                $byScope[$product['product_category_id'].':'.($product['product_type_id'] ?? '')][] = $product['sku'];
            }
        }
        foreach ($byScope as $scope => $skus) {
            [$categoryId, $typeId] = explode(':', $scope);
            $details = DB::table('rental_details')->whereNull('deleted_at')->where('product_category_id', (int) $categoryId)
                ->where(fn ($q) => $typeId === '' ? $q->whereNull('product_type_id') : $q->whereNull('product_type_id')->orWhere('product_type_id', (int) $typeId))
                ->count();
            $this->plan['material_links'][] = ['skus' => $skus, 'rows' => $details * count($skus)];
            $this->add('material-link', $details ? 'create' : 'info', $this->categoryName((int) $categoryId), sprintf(
                '%d produk baru x %d baris BOM kategori ini = %d baris material list (%s).',
                count($skus), $details, $details * count($skus), implode(', ', $skus)));
        }
    }

    // ------------------------------------------------------------------ Excel lama vs baru

    private function diffWorkbooks(MasterProductWorkbook $old, MasterProductWorkbook $new): void
    {
        $fields = ['name' => 'ProductName', 'category' => 'Product Category', 'brand_line' => 'Brand Line',
            'variant' => 'Variant', 'part_no' => 'PartNo', 'type' => 'ProductType', 'qty_bom' => 'Qty Bom'];
        foreach ($new->products as $key => $row) {
            if (! isset($old->products[$key])) {
                $this->add('excel:product', 'added', $row['sku'], "{$row['name']} | {$row['category']} | {$row['brand_line']} / {$row['variant']} | {$row['type']}");

                continue;
            }
            foreach ($fields as $field => $label) {
                $before = $old->products[$key][$field];
                if ($before === $row[$field]) {
                    continue;
                }
                $note = match (true) {
                    $field === 'qty_bom' => ' (kolom tidak dipakai)',
                    $field === 'category' && $this->squash($before) === $this->squash($row[$field]) => ' (ejaan saja, kategori sama)',
                    default => '',
                };
                $this->add('excel:product', 'changed', $row['sku'], "{$label}: '{$before}' -> '{$row[$field]}'{$note}");
            }
        }
        foreach ($old->products as $key => $row) {
            if (! isset($new->products[$key])) {
                $this->add('excel:product', 'removed', $row['sku'], $row['name']);
            }
        }

        foreach ($new->rentals as $key => $rental) {
            $before = $old->rentals[$key] ?? null;
            if (! $before) {
                $this->add('excel:rental', 'added', $rental['code'], $rental['name'].' | '.implode('; ', array_map(
                    fn ($r) => "{$r['component']}/{$r['material']} {$this->num($r['qty'])} {$r['xfs']}x", $rental['rows'])));

                continue;
            }
            if ($before['name'] !== $rental['name']) {
                $this->add('excel:rental', 'renamed', $rental['code'], "'{$before['name']}' -> '{$rental['name']}'");
            }
            $oldRows = [];
            foreach ($before['rows'] as $r) {
                $oldRows[$this->squash($r['material'])] = $r;
            }
            foreach ($rental['rows'] as $r) {
                $k = $this->squash($r['material']);
                $o = $oldRows[$k] ?? null;
                unset($oldRows[$k]);
                if (! $o) {
                    $this->add('excel:bom', 'added', $rental['code'], "{$r['component']}/{$r['material']} {$this->num($r['qty'])} {$r['xfs']}x");

                    continue;
                }
                $diff = [];
                if ($o['component'] !== $r['component']) {
                    $diff[] = "MaterialType '{$o['component']}' -> '{$r['component']}'";
                }
                if (abs($o['qty'] - $r['qty']) > 0.0001) {
                    $diff[] = "Qty {$this->num($o['qty'])} -> {$this->num($r['qty'])}";
                }
                if ($o['xfs'] !== $r['xfs']) {
                    $diff[] = "xFS {$o['xfs']} -> {$r['xfs']}";
                }
                if ($diff) {
                    $this->add('excel:bom', 'changed', $rental['code'], $r['material'].': '.implode(', ', $diff));
                }
            }
            foreach ($oldRows as $o) {
                $this->add('excel:bom', 'removed', $rental['code'], "{$o['component']}/{$o['material']} {$this->num($o['qty'])} {$o['xfs']}x");
            }
        }
        foreach ($old->rentals as $key => $rental) {
            if (! isset($new->rentals[$key])) {
                $this->add('excel:rental', 'removed', $rental['code'], $rental['name']);
            }
        }

        $oldNodes = [];
        foreach ($old->structure as $node) {
            $oldNodes[$this->pathKey($node['path'])] = $node;
        }
        foreach ($new->structure as $node) {
            $k = $this->pathKey($node['path']);
            if (! isset($oldNodes[$k])) {
                $this->add('excel:structure', 'added', implode(' > ', $node['path']), '');
            }
            unset($oldNodes[$k]);
        }
        foreach ($oldNodes as $node) {
            $this->add('excel:structure', 'removed', implode(' > ', $node['path']), '');
        }
    }

    // =====================================================================================
    // APPLY
    // =====================================================================================

    /** Tulis rencana terakhir dalam satu transaksi. */
    public function apply(): array
    {
        $stats = [];

        DB::transaction(function () use (&$stats) {
            $now = now();
            $audit = ['created_by' => $this->userId, 'updated_by' => $this->userId, 'created_at' => $now, 'updated_at' => $now];
            $ids = [];

            foreach ($this->committed as $token) {
                $spec = $this->pending[$token];
                $row = match ($spec['kind']) {
                    'category' => [
                        'code' => $spec['code'], 'name' => $spec['name'],
                        'parent_id' => $spec['parent'] === null ? null : $this->resolveRef($spec['parent'], $ids),
                        'sort_order' => $spec['sort_order'], 'is_unit' => $spec['is_unit'],
                        'has_serial_number' => $spec['is_unit'], 'is_active' => true,
                    ],
                    'packaging' => ['name' => $spec['name'], 'code' => $spec['code'], 'sort_order' => $spec['sort_order'], 'is_active' => true],
                    'variant' => ['brand_line_id' => $spec['brand_line_id'], 'name' => $spec['name'], 'is_active' => true],
                };
                $table = ['category' => 'product_categories', 'packaging' => 'packaging_sizes', 'variant' => 'product_brand_variants'][$spec['kind']];
                $ids[$token] = (int) DB::table($table)->insertGetId($row + $audit);
                $stats[$table.' created'] = ($stats[$table.' created'] ?? 0) + 1;
            }

            $productIds = [];
            foreach ($this->plan['products_create'] as $product) {
                $row = [
                    'sku' => $product['sku'], 'name' => $product['name'], 'part_no' => $product['part_no'],
                    'product_type_id' => $product['product_type_id'],
                    'product_category_id' => $this->resolveRef($product['product_category_id'], $ids),
                    'variant_name' => $product['variant_name'], 'packaging_size' => $product['packaging_size'],
                    'packaging_size_id' => $this->resolveRef($product['packaging_size_id'], $ids),
                    'brand_line' => $product['brand_line'],
                    'brand_variant_id' => $this->resolveRef($product['brand_variant_id'], $ids),
                    'unit' => $product['unit'], 'minimum_stock' => 0, 'maximum_stock' => 0, 'bom_quantity' => 1,
                    'is_active' => true, 'is_trading' => false, 'is_stock_substitute' => false,
                ];
                $productIds[strtolower($product['sku'])] = (int) DB::table('master_products')->insertGetId($row + $audit);
            }
            $stats['master_products created'] = count($productIds);

            foreach ($this->plan['products_update'] as $update) {
                $changes = array_map(fn ($v) => $this->resolveRef($v, $ids), $update['changes']);
                DB::table('master_products')->where('id', $update['id'])->update($changes + ['updated_by' => $this->userId, 'updated_at' => $now]);
            }
            $stats['master_products updated'] = count($this->plan['products_update']);

            $rentalIds = [];
            foreach ($this->plan['rentals_create'] as $rental) {
                $rentalIds[$rental['key']] = (int) DB::table('master_rentals')->insertGetId([
                    'rental_code' => $rental['rental_code'], 'rental_name' => $rental['rental_name'],
                    'category' => 'Rental', 'rental_type' => $rental['rental_type'],
                    'service_frequency_id' => $rental['service_frequency_id'],
                    'daily_price' => 0, 'monthly_price' => 0, 'lost_unit_price' => 0,
                    'unit' => 'UNIT', 'is_active' => true, 'has_activation_component' => false,
                ] + $audit);
            }
            $stats['master_rentals created'] = count($rentalIds);

            foreach ($this->plan['rentals_update'] as $update) {
                DB::table('master_rentals')->where('id', $update['id'])->update($update['changes'] + ['updated_by' => $this->userId, 'updated_at' => $now]);
            }
            $stats['master_rentals updated'] = count($this->plan['rentals_update']);

            $newDetailIds = [];
            foreach ($this->plan['details_create'] as $line) {
                $rentalId = is_int($line['rental']) ? $line['rental'] : $rentalIds[$line['rental']];
                $detailId = (int) DB::table('rental_details')->insertGetId([
                    'item_type' => 'product_type', 'item_id' => null, 'master_rental_id' => $rentalId,
                    'product_type_id' => null, 'product_category_id' => $this->resolveRef($line['category'], $ids),
                    'master_product_id' => null,
                    'service_frequency_multiplier' => $line['service_frequency_multiplier'],
                    'quantity' => $line['quantity'], 'bom_rental_qty' => $line['bom_rental_qty'],
                    'auto_expand' => true, 'unit' => 'UNIT',
                ] + $audit);
                $newDetailIds[] = $detailId;
                $this->insertComponent($detailId, $rentalId, [
                    'component_name' => $line['component'], 'description' => 'Material: '.$line['material'],
                    'quantity' => $line['quantity'], 'replacement_frequency_months' => $line['service_frequency_multiplier'],
                ], $audit);
            }
            $stats['rental_details created'] = count($newDetailIds);

            foreach ($this->plan['details_update'] as $update) {
                DB::table('rental_details')->where('id', $update['id'])->update($update['changes'] + ['updated_by' => $this->userId, 'updated_at' => $now]);
            }
            $stats['rental_details updated'] = count($this->plan['details_update']);

            foreach ($this->plan['components_create'] as $component) {
                $this->insertComponent($component['detail_id'], $component['master_rental_id'],
                    array_intersect_key($component, array_flip(self::COMPONENT_FIELDS)), $audit);
            }
            $stats['rental_components created'] = count($this->plan['components_create']) + count($newDetailIds);

            foreach ($this->plan['components_update'] as $update) {
                DB::table('rental_components')->where('id', $update['id'])->update($update['changes'] + ['updated_by' => $this->userId, 'updated_at' => $now]);
            }
            $stats['rental_components updated'] = count($this->plan['components_update']);

            // Produk baru -> material list baris BOM lama (aturan yang sama dengan pembuatan produk
            // lewat UI: semua baris BOM kategori/tipe itu, termasuk baris BOM yang baru dibuat).
            $before = DB::table('rental_detail_materials')->count();
            if ($this->linkMaterials) {
                foreach (MasterProduct::query()->whereIn('id', array_values($productIds))->get() as $product) {
                    $product->syncAutoExpandedRentalDetails();
                }
            }
            $stats['rental_detail_materials added (new products)'] = DB::table('rental_detail_materials')->count() - $before;

            $synced = 0;
            if ($this->linkMaterials && $newDetailIds) {
                $sync = $this->materialSync ?? app(RentalDetailMaterialSync::class);
                foreach (RentalDetail::query()->whereIn('id', $newDetailIds)->get() as $detail) {
                    $synced += $sync->syncAutoExpanded($detail) > 0 ? 1 : 0;
                }
            }
            $stats['rental_details material list filled'] = $synced;
        });

        return $stats;
    }

    /** Komponen memakai id yang sama dengan detail BOM-nya bila id itu masih kosong (konvensi seed). */
    private function insertComponent(int $detailId, int $rentalId, array $fields, array $audit): void
    {
        $row = $fields + [
            'master_rental_id' => $rentalId, 'unit' => 'UNIT', 'replacement_price' => 0,
            'is_activation_component' => false, 'is_active' => true, 'sort_order' => 0,
        ] + $audit;
        if (! DB::table('rental_components')->where('id', $detailId)->exists()) {
            $row['id'] = $detailId;
        }
        DB::table('rental_components')->insert($row);
    }

    private function resolveRef(mixed $value, array $ids): mixed
    {
        if (is_string($value) && str_starts_with($value, '+')) {
            return $ids[$value] ?? throw new \RuntimeException("Referensi {$value} belum dibuat.");
        }

        return $value;
    }

    // =====================================================================================
    // RESOLVERS
    // =====================================================================================

    private function categoryRef(string $name): int|string|null
    {
        $name = trim($name);
        if ($this->isEmptyCategory($name)) {
            return null;
        }
        foreach ($this->categories as $category) {
            if ($category->name === $name) {
                return (int) $category->id;
            }
        }
        $lower = $this->categories->filter(fn ($c) => strtolower($c->name) === strtolower($name));
        if ($lower->count() === 1) {
            return (int) $lower->first()->id;
        }
        $squashed = $this->categories->filter(fn ($c) => $this->squash($c->name) === $this->squash($name));
        if ($squashed->count() === 1) {
            return (int) $squashed->first()->id;
        }
        $token = '+category:'.$this->squash($name);

        return isset($this->pending[$token]) ? $token : null;
    }

    private function newCategoryToken(string $name, int|string|null $parent, string $origin): string
    {
        $token = '+category:'.$this->squash($name);
        if (isset($this->pending[$token])) {
            return $token;
        }
        $siblings = $this->categories->filter(fn ($c) => (string) $c->parent_id === (string) ($parent ?? ''));
        $plannedSiblings = collect($this->pending)->filter(fn ($s) => $s['kind'] === 'category' && $s['parent'] === $parent);
        $parentRow = is_int($parent) ? ($this->categories[$parent] ?? null) : null;
        $parentSpec = is_string($parent) ? ($this->pending[$parent] ?? null) : null;
        // Seed: is_unit/has_serial_number hanya subtree unit (Difusser, Dispenser, Thermal, Air
        // Purifier). Anak dari kategori non-root mewarisi induknya; kategori root/anak root = 0.
        $isUnit = ($parentRow && $parentRow->parent_id && $parentRow->is_unit)
            || ($parentSpec && $parentSpec['parent'] !== null && $parentSpec['is_unit']);

        $this->pending[$token] = [
            'kind' => 'category', 'name' => $name, 'parent' => $parent,
            'code' => $this->categoryCode($name),
            'sort_order' => (int) max($siblings->max('sort_order') ?? 0, $plannedSiblings->max('sort_order') ?? 0) + 1,
            'is_unit' => (bool) $isUnit, 'origin' => $origin,
        ];

        return $token;
    }

    /** Kode kategori ikut konvensi seed: 1 kata = 5 huruf pertama, banyak kata = inisial (kata berangka utuh). */
    private function categoryCode(string $name): string
    {
        $words = preg_split('/[^A-Z0-9]+/', strtoupper($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['CAT'];
        $taken = $this->categories->pluck('code')->map(fn ($c) => strtoupper((string) $c))
            ->merge(collect($this->pending)->where('kind', 'category')->pluck('code'))->flip();

        if (count($words) === 1) {
            $base = substr($words[0], 0, 5);
            $candidates = [$base];
        } else {
            $initials = array_map(fn ($w) => preg_match('/\d/', $w) ? $w : $w[0], $words);
            $last = array_pop($initials);
            $lastWord = end($words);
            $candidates = [];
            for ($len = strlen($last); $len <= strlen($lastWord); $len++) {
                $candidates[] = implode('', $initials).substr($lastWord, 0, max($len, 1));
            }
            $base = $candidates[0];
        }
        foreach ($candidates as $candidate) {
            if (! isset($taken[$candidate])) {
                return $candidate;
            }
        }
        for ($i = 2; ; $i++) {
            if (! isset($taken[$base.$i])) {
                return $base.$i;
            }
        }
    }

    private function categoryName(int|string|null $ref): string
    {
        if ($ref === null || $ref === '') {
            return '-';
        }
        if (is_string($ref) && str_starts_with($ref, '+')) {
            return ($this->pending[$ref]['name'] ?? $ref).' (baru)';
        }

        return $this->categories[(int) $ref]->name ?? "#{$ref}";
    }

    private function categoriesRelated(int $a, int $b): bool
    {
        return $this->isAncestor($a, $b) || $this->isAncestor($b, $a);
    }

    private function isAncestor(int $ancestor, int $id): bool
    {
        $seen = [];
        $current = $this->categories[$id]->parent_id ?? null;
        while ($current && ! isset($seen[$current])) {
            if ((int) $current === $ancestor) {
                return true;
            }
            $seen[$current] = true;
            $current = $this->categories[$current]->parent_id ?? null;
        }

        return false;
    }

    private function categoryIsUnit(int|string $ref): bool
    {
        if (is_string($ref)) {
            return (bool) ($this->pending[$ref]['is_unit'] ?? false);
        }

        return (bool) ($this->categories[$ref]->is_unit ?? false);
    }

    private function isEmptyCategory(string $name): bool
    {
        $name = strtolower(trim($name));

        return $name === '' || $name === 'x' || $this->isPlaceholder($name);
    }

    /** @return array{0:int|string|null, 1:?string} kategori + keterangan alias/petunjuk */
    private function materialCategory(string $code, string $material, string $hint): array
    {
        $alias = $this->materialAliases[strtolower($code.':'.$material)] ?? $this->materialAliases[strtolower($material)] ?? null;
        if ($alias !== null) {
            $ref = $this->categoryRef($alias);

            return [$ref, "alias '{$alias}'"];
        }
        $ref = $this->categoryRef($material);
        if ($ref !== null) {
            return [$ref, null];
        }
        // File 28 Nov: 18 baris rental baru menulis Material generik "REFILL". Kolom I (Category)
        // membedakan rental enzyme dari rental aroma.
        if (strtolower($material) === 'refill' && $hint !== '') {
            $target = match (true) {
                str_contains(strtolower($hint), 'enzyme') => 'Refill Enzyme',
                str_contains(strtolower($hint), 'aroma delivery') => 'Fragrance',
                default => null,
            };
            if ($target && ($ref = $this->categoryRef($target)) !== null) {
                return [$ref, "petunjuk kolom Category '{$hint}'"];
            }
        }

        return [null, null];
    }

    private function brandLineByName(string $name): ?object
    {
        $lower = strtolower(trim($name));
        if ($lower === '') {
            return null;
        }

        return $this->brandLines->first(fn ($b) => strtolower(trim((string) $b->option_name)) === $lower)
            ?? $this->brandLines->first(fn ($b) => strtolower(trim((string) ($b->label ?? ''))) === $lower);
    }

    /** @return array{0:?int, 1:?string} */
    private function brandLineRef(string $name, string $sku): array
    {
        if ($name === '' || $this->isPlaceholder($name)) {
            return [null, null];
        }
        $line = $this->brandLineByName($name);
        if (! $line) {
            $this->add('warning', 'info', $sku, "Brand line '{$name}' tidak ada di master option 42 - dikosongkan.");

            return [null, null];
        }

        return [(int) $line->id, $line->option_name];
    }

    /** @return array{0:int|string|null, 1:?int, 2:?string} variant ref, brand line id, nama brand line */
    private function variantRef(string $variant, ?int $brandLineId, ?string $brandLineName): array
    {
        if ($variant === '' || $this->isPlaceholder($variant)) {
            return [null, $brandLineId, $brandLineName];
        }
        if (! $brandLineId && isset($this->variantBrands[strtolower($variant)])) {
            $line = $this->brandLineByName($this->variantBrands[strtolower($variant)]);
            if ($line) {
                [$brandLineId, $brandLineName] = [(int) $line->id, $line->option_name];
            }
        }
        $candidates = $this->variants->filter(fn ($v) => strtolower(trim((string) $v->name)) === strtolower($variant));
        if ($brandLineId) {
            $same = $candidates->first(fn ($v) => (int) $v->brand_line_id === $brandLineId);
            if ($same) {
                return [(int) $same->id, $brandLineId, $brandLineName];
            }
            $token = '+variant:'.$brandLineId.':'.strtolower($variant);
            $this->pending[$token] ??= ['kind' => 'variant', 'brand_line_id' => $brandLineId, 'name' => $variant];

            return [$token, $brandLineId, $brandLineName];
        }
        if ($candidates->count() === 1) {
            $only = $candidates->first();
            $line = $this->brandLines[$only->brand_line_id] ?? null;

            return [(int) $only->id, $line ? (int) $line->id : null, $line->option_name ?? null];
        }

        return [null, null, null];
    }

    /** @return array{0:int|string|null, 1:?string} */
    private function packagingRef(string $productName): array
    {
        if (! preg_match('/(\d+)\s*ml/i', $productName, $m)) {
            return [null, null];
        }
        $ml = (int) $m[1];
        $name = "{$ml} ml";
        $code = "{$ml}ML";
        $existing = $this->packaging->first(fn ($p) => strtoupper(trim((string) $p->code)) === $code)
            ?? $this->packaging->first(fn ($p) => strtolower(trim((string) $p->name)) === $name);
        if ($existing) {
            return [(int) $existing->id, $existing->name];
        }
        $token = '+packaging:'.$code;
        $this->pending[$token] ??= [
            'kind' => 'packaging', 'name' => $name, 'code' => $code,
            'sort_order' => (int) ($this->packaging->max('sort_order') ?? 0) + 1 + count(array_filter($this->pending, fn ($s) => $s['kind'] === 'packaging')),
        ];

        return [$token, $name];
    }

    private function computeMlCategories(): void
    {
        $this->mlCategories = [];
        foreach ($this->products as $product) {
            if (! $product->deleted_at && $product->packaging_size_id && $product->product_category_id) {
                $this->mlCategories[(int) $product->product_category_id] = true;
            }
        }
        foreach ($this->plan['products_create'] as $product) {
            if ($product['packaging_size_id'] !== null && is_int($product['product_category_id'])) {
                $this->mlCategories[$product['product_category_id']] = true;
            }
        }
    }

    private function isMl(int|string $category): bool
    {
        return is_int($category) && isset($this->mlCategories[$category]);
    }

    // =====================================================================================
    // HELPERS
    // =====================================================================================

    /** Daftarkan token baru (kategori/packaging/variant) yang benar-benar dipakai sebuah tulis. */
    private function commit(mixed $value): void
    {
        if (! is_string($value) || ! str_starts_with($value, '+') || in_array($value, $this->committed, true)) {
            return;
        }
        $spec = $this->pending[$value] ?? null;
        if ($spec && $spec['kind'] === 'category' && is_string($spec['parent'])) {
            $this->commit($spec['parent']);
        }
        $this->committed[] = $value;
        if ($spec) {
            $label = match ($spec['kind']) {
                'category' => "{$spec['name']} | kode {$spec['code']} | induk {$this->categoryName($spec['parent'])} | is_unit ".($spec['is_unit'] ? 1 : 0)." | {$spec['origin']}",
                'packaging' => "{$spec['name']} ({$spec['code']})",
                'variant' => "{$spec['name']} | brand line ".($this->brandLines[$spec['brand_line_id']]->option_name ?? $spec['brand_line_id']),
            };
            $this->add($spec['kind'], 'create', $spec['name'], $label);
        }
    }

    private function commitValues(array $values): void
    {
        foreach ($values as $value) {
            $this->commit($value);
        }
    }

    /**
     * same = sudah sama; update = Excel menang (klien mengubahnya / baris baru di Excel);
     * keep = editan DB dipertahankan (Excel lama = Excel baru, atau tanpa Excel lama).
     */
    private function decide(mixed $db, mixed $new, mixed $old, bool $oldPresent): string
    {
        if ($this->same($db, $new)) {
            return 'same';
        }
        if (! $this->old) {
            return 'keep';
        }
        if (! $oldPresent || ! $this->same($old, $new)) {
            return 'update';
        }

        return 'keep';
    }

    private function same(mixed $a, mixed $b): bool
    {
        $a = $a === null ? '' : $a;
        $b = $b === null ? '' : $b;
        if (is_numeric($a) && is_numeric($b) && ! (is_string($a) && str_starts_with($a, '+'))) {
            return abs((float) $a - (float) $b) < 0.005;
        }

        return trim((string) $a) === trim((string) $b);
    }

    private function show(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return match ($field) {
            'product_category_id' => $this->categoryName($value),
            'product_type_id' => (string) ($this->types->first(fn ($t) => (int) $t->id === (int) $value)->sku_prefix ?? "#{$value}"),
            'packaging_size_id' => is_string($value) ? ($this->pending[$value]['name'] ?? $value).' (baru)' : ($this->packaging[(int) $value]->name ?? "#{$value}"),
            'brand_variant_id' => is_string($value) ? ($this->pending[$value]['name'] ?? $value).' (baru)' : ($this->variants[(int) $value]->name ?? "#{$value}"),
            default => (string) $value,
        };
    }

    private function num(mixed $value): string
    {
        if (! is_numeric($value)) {
            return (string) $value;
        }

        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    private function isPlaceholder(string $value): bool
    {
        return in_array(strtolower(trim($value)), self::PLACEHOLDERS, true);
    }

    private function nullIfBlank(string $value): ?string
    {
        return ($value === '' || $this->isPlaceholder($value)) ? null : $value;
    }

    private function cleanPartNo(string $value): ?string
    {
        return in_array(strtolower($value), ['', '\\n', 'null', '#n/a', 'n/a', 'na'], true) ? null : $value;
    }

    /** lowercase, buang non-alnum, rapatkan huruf kembar: DIFFUSER = Difusser. */
    public function squash(string $value): string
    {
        $value = preg_replace('/[^a-z0-9]/', '', strtolower($value));

        return preg_replace('/(.)\1+/', '$1', $value);
    }

    private function add(string $section, string $action, string $key, string $detail): void
    {
        $hash = md5($section."\0".$action."\0".$key."\0".$detail);
        if ($section === 'warning' && isset($this->reportHashes[$hash])) {
            return;
        }
        $this->reportHashes[$hash] = true;
        $this->report[] = compact('section', 'action', 'key', 'detail');
    }

    public function report(): array
    {
        return $this->report;
    }

    public function summary(): array
    {
        $counts = [];
        foreach ($this->report as $entry) {
            $counts[$entry['section']][$entry['action']] = ($counts[$entry['section']][$entry['action']] ?? 0) + 1;
        }

        return $counts;
    }

    public function writes(): array
    {
        return [
            'kategori/packaging/variant baru' => count($this->committed),
            'produk baru' => count($this->plan['products_create']),
            'produk diubah' => count($this->plan['products_update']),
            'rental baru' => count($this->plan['rentals_create']),
            'rental diubah' => count($this->plan['rentals_update']),
            'baris BOM baru' => count($this->plan['details_create']),
            'baris BOM diubah' => count($this->plan['details_update']),
            'komponen baru (untuk BOM lama)' => count($this->plan['components_create']),
            'komponen diubah' => count($this->plan['components_update']),
            'material list: produk baru x baris BOM lama' => array_sum(array_column($this->plan['material_links'], 'rows')),
        ];
    }
}
