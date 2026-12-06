@extends('layouts.app')

@section('title', 'Master Rental Details')
@section('breadcrumb', 'Home / Warehouse / Master Rentals / ' . $masterRental->rental_name)

@section('content')
<style>
    /* Global styles */
    .btn {
        padding: 8px 16px;
        border-radius: 6px;
        font-size: 14px;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.2s ease;
        border: none;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        text-decoration: none;
    }

    .btn-primary {
        background-color: #214589;
        color: white;
    }

    .btn-primary:hover {
        background-color: #1e3a8a;
        color: white;
    }

    .btn-secondary {
        background-color: #f3f4f6;
        color: #6b7280;
        border: 1px solid #d1d5db;
    }

    .btn-secondary:hover {
        background-color: #214589;
        color: white;
        border-color: #214589;
    }

    .btn-sm {
        padding: 6px 12px;
        font-size: 12px;
    }

    .btn-danger {
        background-color: #ef4444;
        color: white;
    }

    .btn-danger:hover {
        background-color: #dc2626;
    }

    /* Tabs */
    .tabs-container {
        margin-bottom: 20px;
        border-bottom: 2px solid #e5e7eb;
    }

    .tabs {
        display: flex;
        gap: 10px;
        list-style: none;
        padding: 0;
        margin: 0;
    }

    .tab-item {
        padding: 12px 24px;
        cursor: pointer;
        border-bottom: 3px solid transparent;
        font-weight: 500;
        color: #6b7280;
        transition: all 0.2s ease;
        margin-bottom: -2px;
    }

    .tab-item:hover {
        color: #214589;
        background-color: #f9fafb;
    }

    .tab-item.active {
        color: #214589;
        border-bottom-color: #214589;
        background-color: #eff6ff;
    }

    .tab-content {
        display: none;
        animation: fadeIn 0.3s ease-in;
    }

    .tab-content.active {
        display: block;
    }

    @keyframes fadeIn {
        from { opacity: 0; }
        to { opacity: 1; }
    }

    /* Table */
    .table-container {
        background: white;
        border-radius: 8px;
        overflow: visible;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
        margin-top: 20px;
    }

    .table-scroll-shell {
        overflow-x: auto;
        overflow-y: auto;
        max-height: min(68vh, 820px);
        border-radius: 8px;
    }

    .table-scroll-shell .responsive-table {
        min-width: 960px;
    }

    /* Header row sticky */
    .table-scroll-shell thead tr:first-child th {
        position: sticky;
        top: 0;
        z-index: 3;
    }

    /* Filter row sticky — tepat di bawah header (44px = tinggi header) */
    .table-scroll-shell thead tr.filter-row th {
        position: sticky;
        top: 44px !important; /* override JS-calculated top */
        z-index: 2 !important;
        background-color: white !important;
        padding: 4px !important;
    }

    #detailsTable thead th,
    #pricesTable thead th,
    #lostUnitPricesTable thead th {
        position: static !important;
        top: auto !important;
        z-index: auto !important;
    }

    .responsive-table {
        width: 100%;
        border-collapse: collapse;
    }

    .responsive-table th,
    .responsive-table td {
        padding: 12px;
        text-align: left;
        border-bottom: 1px solid #e5e7eb;
    }

    .responsive-table th {
        background-color: #214589;
        color: white;
        font-weight: 600;
        font-size: 13px;
        vertical-align: top;
    }

    .responsive-table tbody tr:hover {
        background-color: #eff6ff;
    }

    /* Modal */
    .modal-overlay {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background-color: rgba(0, 0, 0, 0.5);
        z-index: 1000;
        backdrop-filter: blur(2px);
        align-items: center;
        justify-content: center;
    }

    .modal-overlay.show {
        display: flex;
    }

    .modal-container {
        position: relative;
        background: white;
        border-radius: 12px;
        box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
        max-width: 90vw;
        max-height: 90vh;
        width: 600px;
        overflow: visible; /* Changed from hidden to avoid clipping body scroll */
    }

    .modal-loading-overlay {
        display: none;
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(255, 255, 255, 0.85);
        border-radius: 12px;
        z-index: 10;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 10px;
        color: #214589;
        font-size: 14px;
    }

    .modal-loading-overlay.show {
        display: flex;
    }

    .modal-loading-overlay i {
        font-size: 28px;
    }

    /* Material picker lists both grow with the catalog, so each scrolls on its own
       instead of pushing the modal past the viewport. */
    .material-category-list {
        max-height: 190px;
        overflow-y: auto;
        border: 1px solid #e5e7eb;
        border-radius: 8px;
        padding: 8px;
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .material-product-scroll {
        max-height: 320px;
        overflow-y: auto;
    }

    .material-category-row {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 8px 10px;
        background: #f9fafb;
        border: 1px solid #e5e7eb;
        border-radius: 6px;
    }

    .material-category-row.is-own-category {
        background: #eef4ff;
        border-color: #214589;
    }

    .badge-own-category {
        background: #214589;
        color: #fff;
        font-size: 10px;
        padding: 2px 6px;
        border-radius: 4px;
        white-space: nowrap;
    }

    .modal-header {
        background: #214589;
        color: white;
        padding: 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    .modal-title {
        font-size: 18px;
        font-weight: 600;
        margin: 0;
    }

    .modal-close {
        background: none;
        border: none;
        color: white;
        font-size: 24px;
        cursor: pointer;
        padding: 0;
        width: 30px;
        height: 30px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 50%;
        transition: background-color 0.2s ease;
    }

    .modal-close:hover {
        background-color: rgba(255, 255, 255, 0.1);
    }

    .modal-body {
        padding: 20px;
        overflow-y: auto;
        max-height: calc(90vh - 140px);
    }

    .modal-footer {
        padding: 20px;
        background: #f9fafb;
        border-top: 1px solid #e5e7eb;
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }

    /* Form */
    .form-group {
        margin-bottom: 16px;
    }

    .form-label {
        display: block;
        margin-bottom: 8px;
        font-weight: 600;
        color: #1f2937;
        font-size: 14px;
    }

    .form-input,
    .form-select {
        width: 100%;
        padding: 10px 12px;
        border: 1px solid #d1d5db;
        border-radius: 6px;
        font-size: 14px;
        transition: border-color 0.2s ease;
    }

    .form-input:focus,
    .form-select:focus {
        outline: none;
        border-color: #214589;
        box-shadow: 0 0 0 3px rgba(33, 69, 137, 0.1);
    }

    /* Card */
    .info-card {
        background: white;
        border-radius: 8px;
        padding: 20px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
        margin-bottom: 20px;
        overflow: hidden;
    }

    .info-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
        gap: 20px;
    }

    .info-item {
        padding: 12px 0;
        border-bottom: 1px solid #f3f4f6;
    }

    .info-item:last-child {
        border-bottom: none;
    }

    .info-label {
        font-size: 12px;
        color: #6b7280;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 4px;
    }

    .info-value {
        font-size: 16px;
        color: #1f2937;
        font-weight: 500;
    }

    /* Badge */
    .badge {
        display: inline-block;
        padding: 4px 12px;
        border-radius: 12px;
        font-size: 12px;
        font-weight: 500;
    }

    .badge-success {
        background-color: #d1fae5;
        color: #065f46;
    }

    .badge-danger {
        background-color: #fee2e2;
        color: #991b1b;
    }

    .badge-info {
        background-color: #dbeafe;
        color: #1e40af;
    }

    /* Empty State */
    .empty-state {
        text-align: center;
        padding: 60px 20px;
        color: #6b7280;
    }

    .empty-state i {
        font-size: 48px;
        margin-bottom: 16px;
        opacity: 0.5;
    }

    .empty-state p {
        font-size: 16px;
        margin-bottom: 20px;
    }

    .product-stack {
        display: flex;
        flex-direction: column;
        gap: 4px;
    }

    .product-stack small {
        color: #6b7280;
        font-size: 12px;
    }
</style>

<div class="flex flex-col w-full min-h-screen">
    <div class="flex flex-col justify-center items-start w-full max-w-[96%] mx-auto mb-[20px] md:mb-[30px] lg:mb-[40px]">
        
        <!-- Header Section -->
        <div class="info-card" style="width: 100%;">
            <div class="flex justify-between items-center mb-4">
                <div class="flex items-center gap-6">
                    <a href="{{ route('warehouse.master-rentals.index') }}" class="btn btn-secondary mr-2">
                        <i class="fas fa-arrow-left"></i> Back to List
                    </a>
                    <h1 class="text-2xl font-bold text-[#214589]">
                        {{ $masterRental->rental_code }} - {{ $masterRental->rental_name }}
                    </h1>
                </div>
                <div class="flex gap-2">
                    <a href="{{ route('warehouse.rental-management.bottom-prices', $masterRental->id) }}" class="btn btn-secondary">
                        <i class="fas fa-tags"></i> Bottom Prices
                    </a>
                    <button class="btn btn-primary" onclick="openEditModal()">
                        <i class="fas fa-edit"></i> Edit
                    </button>
                </div>
            </div>

            <!-- Basic Info Grid -->
            <div class="info-grid">
                <div class="info-item">
                    <div class="info-label">Rental Type</div>
                    <div class="info-value">
                        {{ $masterRental->rental_type_text }}
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Rental Alias</div>
                    <div class="info-value">
                        @if(filled($masterRental->alias))
                            <span class="badge badge-info">{{ $masterRental->alias }}</span>
                        @else
                            -
                        @endif
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Service Frequency</div>
                    <div class="info-value">
                        {{ $masterRental->serviceFrequency ? $masterRental->serviceFrequency->name . ' (' . $masterRental->serviceFrequency->frequency_months . ' months)' : '-' }}
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Daily Price</div>
                    <div class="info-value">
                        {{ $masterRental->daily_price ? currency_symbol().' ' . number_format($masterRental->daily_price, 0, ',', '.') : '-' }}
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Monthly Price</div>
                    <div class="info-value">
                        {{ $masterRental->monthly_price ? currency_symbol().' ' . number_format($masterRental->monthly_price, 0, ',', '.') : '-' }}
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Lost Unit Price</div>
                    <div class="info-value">
                        {{ $masterRental->lost_unit_price ? currency_symbol().' ' . number_format($masterRental->lost_unit_price, 0, ',', '.') : '-' }}
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Durasi Install</div>
                    <div class="info-value">
                        {{ $masterRental->install_duration ? $masterRental->install_duration . ' menit' : '-' }}
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Durasi Service</div>
                    <div class="info-value">
                        {{ $masterRental->service_duration ? $masterRental->service_duration . ' menit' : '-' }}
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Status</div>
                    <div class="info-value">
                        <span class="badge {{ $masterRental->is_active ? 'badge-success' : 'badge-danger' }}">
                            {{ $masterRental->is_active ? 'Active' : 'Inactive' }}
                        </span>
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label">Last Updated</div>
                    <div class="info-value">
                        {{ $masterRental->updated_at ? $masterRental->updated_at->format('d/M/Y H:i') : '-' }}
                        <small class="text-gray-500">by {{ $masterRental->updatedBy->name ?? $masterRental->createdBy->name ?? '-' }}</small>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tabs Section -->
        <div class="info-card" style="width: 100%;">
            <div class="tabs-container">
                <ul class="tabs">
                    <li class="tab-item active" onclick="switchTab(event, 'basicInfo')">
                        <i class="fas fa-info-circle"></i> Basic Info
                    </li>
                    <li class="tab-item" onclick="switchTab(event, 'rentalPrice')">
                        <i class="fas fa-dollar-sign"></i> Rental Price
                    </li>
                    <li class="tab-item" onclick="switchTab(event, 'lostUnitPrice')">
                        <i class="fas fa-exclamation-triangle"></i> Lost Unit Price
                    </li>
                </ul>
            </div>

            <!-- Basic Info Tab Content -->
            <div id="basicInfo" class="tab-content active">
                <div class="flex justify-between items-center mb-3">
                    <h3 class="text-lg font-semibold">Rental Details</h3>
                    <button class="btn btn-primary btn-sm" onclick="openAddDetailModal()">
                        <i class="fas fa-plus"></i> Add New Product
                    </button>
                </div>

                <div class="table-container">
                    <div class="table-scroll-shell">
                        <table class="responsive-table" id="detailsTable">
                            <thead>
                                <tr>
                                    <th data-column="productCategory.name">Material Type</th>
                                    <th data-column="service_frequency_multiplier" data-type="numeric" title="Interval penggantian material dalam jumlah service (bukan bulan). Contoh: 6 = diganti tiap 6 kali service. 0 = unit permanen, tidak pernah diganti.">Frequency <i class="fas fa-info-circle text-gray-400" style="font-size: 11px;"></i></th>
                                    <!-- <th data-column="quantity" data-type="numeric">Quantity</th> -->
                                    <th data-column="masterProduct.name">Product</th>
                                    <!-- <th>Package Size</th> -->
                                    <th data-column="bom_rental_qty" data-type="numeric">BOM Rental Qty</th>
                                    <th data-column="updated_at" data-type="date">Last Updated</th>
                                    <th data-column="updater.name">Updated By</th>
                                    <th data-no-filter>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($masterRental->rentalDetails as $detail)
                                @php
                                    $allowedProducts = $detail->allowedProducts
                                        ->map(function ($product) {
                                            return [
                                                'name' => $product->name,
                                                'sku' => $product->sku,
                                            ];
                                        })
                                        ->filter(fn ($product) => filled($product['name']))
                                        ->unique(fn ($product) => strtolower(trim($product['name'] . '|' . ($product['sku'] ?? ''))))
                                        ->values();
                                    $visibleAllowedProducts = $allowedProducts->take(3);
                                    $remainingAllowedProducts = max(0, $allowedProducts->count() - $visibleAllowedProducts->count());
                                    // Klien 6 Des 2026: penyempitan "komponen yang diijinkan" (0 = semua Material List).
                                    $narrowedAllowedCount = $detail->hasNarrowedMaterialSelection()
                                        ? count($detail->effectiveAllowedProductIds())
                                        : 0;
                                @endphp
                                <tr onclick="editDetail({{ $detail->id }})" style="cursor: pointer;" title="Click to edit">
                                    <td>{{ $detail->productCategory->name ?? '-' }}</td>
                                    <td>{{ $detail->service_frequency_multiplier }}x</td>
                                    <!-- <td>{{ $detail->quantity }}</td> -->
                                    <td>
                                        @if($detail->masterProduct)
                                            <div class="product-stack">
                                                <span>{{ $detail->masterProduct->name }}</span>
                                                @if($detail->masterProduct->sku)
                                                    <small>{{ $detail->masterProduct->sku }}</small>
                                                @endif
                                                @if($allowedProducts->count() > 1)
                                                    <small style="color:#9ca3af;">+{{ $allowedProducts->count() - 1 }} opsi material lain</small>
                                                @endif
                                                @if($narrowedAllowedCount > 0)
                                                    <small style="color:#b45309;">Diijinkan: {{ $narrowedAllowedCount }} dari {{ $detail->allowedProducts->count() }} produk Material List</small>
                                                @endif
                                            </div>
                                        @elseif($allowedProducts->isNotEmpty())
                                            <div class="product-stack">
                                                @foreach($visibleAllowedProducts as $product)
                                                    <span>{{ $product['name'] }}</span>
                                                    @if(!empty($product['sku']))
                                                        <small>{{ $product['sku'] }}</small>
                                                    @endif
                                                @endforeach
                                                @if($remainingAllowedProducts > 0)
                                                    <small style="color:#9ca3af;">+{{ $remainingAllowedProducts }} product lain</small>
                                                @endif
                                                <small style="color:#9ca3af;">Material list aktif untuk category ini. Klik untuk lihat &amp; edit.</small>
                                            </div>
                                        @elseif($detail->productType)
                                            <div class="product-stack">
                                                <span>{{ $detail->productType->name }}</span>
                                                <small>Belum ada product tunggal, masih by product type</small>
                                            </div>
                                        @elseif($detail->productCategory)
                                            <div class="product-stack">
                                                <span>{{ $detail->productCategory->name }}</span>
                                                <small>Belum ada material list yang terhubung</small>
                                            </div>
                                        @else
                                            <span class="text-gray-400 italic">-</span>
                                        @endif
                                    </td>
                                    <!-- <td>
                                        @if($detail->masterProduct && $detail->masterProduct->packagingSize)
                                            {{ $detail->masterProduct->packagingSize->name }}
                                        @else
                                            -
                                        @endif
                                    </td> -->
                                    <td>
                                        {{ number_format($detail->bom_rental_qty ?? 0, 0) }}
                                    </td>
                                    <td>{{ $detail->updated_at ? $detail->updated_at->format('d/M/Y H:i') : '-' }}</td>
                                    <td>{{ $detail->updater->name ?? $detail->creator->name ?? '-' }}</td>
                                    <td onclick="event.stopPropagation()">
                                        <div class="flex gap-4">
                                            <button class="btn btn-secondary btn-sm" onclick="editDetail({{ $detail->id }})" title="Edit">
                                                <i class="fas fa-pen"></i>
                                            </button>
                                            <button class="btn btn-secondary btn-sm" onclick="openMaterialList({{ $detail->id }})" title="Daftar Material">
                                                <i class="fas fa-book"></i>
                                            </button>
                                            <button class="btn btn-danger btn-sm" onclick="deleteDetail({{ $detail->id }})" title="Hapus">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="7">
                                        <div class="empty-state">
                                            <i class="fas fa-box-open"></i>
                                            <p>No rental details found</p>
                                            <button class="btn btn-primary btn-sm" onclick="openAddDetailModal()">
                                                <i class="fas fa-plus"></i> Add First Detail
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Rental Price Tab Content -->
            <div id="rentalPrice" class="tab-content">
                <div class="flex justify-between items-center mb-3">
                    <h3 class="text-lg font-semibold">Branch Pricing</h3>
                </div>

                <div class="table-container">
                    <div class="table-scroll-shell">
                    <table class="responsive-table" id="pricesTable">
                        <thead>
                            <tr>
                                <th data-column="branch.code">Branch Code</th>
                                <th data-column="branch.name">Branch Name</th>
                                <th data-column="daily_price" data-type="numeric">Daily Price</th>
                                <th data-column="monthly_price" data-type="numeric">Monthly Price</th>
                                <th data-column="updated_at" data-type="date">Last Updated</th>
                                <th data-column="updater.name">Updated By</th>
                                <th data-no-filter>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($branches as $branch)
                            @php
                                $price = $masterRental->rentalPrices->firstWhere('branch_id', $branch->id);
                            @endphp
                            <tr>
                                <td>{{ $branch->code }}</td>
                                <td>{{ $branch->name }}</td>
                                <td>
                                    <input type="number" 
                                           class="form-input" 
                                           id="daily_price_{{ $branch->id }}" 
                                           value="{{ $price ? $price->daily_price : $masterRental->daily_price }}" 
                                           placeholder="0" 
                                           step="0.01"
                                           style="width: 150px;">
                                </td>
                                <td>
                                    <input type="number" 
                                           class="form-input" 
                                           id="monthly_price_{{ $branch->id }}" 
                                           value="{{ $price ? $price->monthly_price : $masterRental->monthly_price }}" 
                                           placeholder="0" 
                                           step="0.01"
                                           style="width: 150px;">
                                </td>
                                <td>{{ $price && $price->updated_at ? $price->updated_at->format('d/M/Y H:i') : '-' }}</td>
                                <td>{{ $price && $price->updater ? $price->updater->name : ($price && $price->creator ? $price->creator->name : '-') }}</td>
                                <td>
                                    @if($price)
                                        <button class="btn btn-primary btn-sm" onclick="updatePrice({{ $branch->id }}, {{ $price->id }})">
                                            <i class="fas fa-save"></i> Perbarui
                                        </button>
                                    @else
                                        <button class="btn btn-primary btn-sm" onclick="savePrice({{ $branch->id }})">
                                            <i class="fas fa-save"></i> Simpan
                                        </button>
                                    @endif
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>

            <!-- Lost Unit Price Tab Content -->
            <div id="lostUnitPrice" class="tab-content">
                <div class="flex justify-between items-center mb-3">
                    <h3 class="text-lg font-semibold">Lost Unit Pricing per Branch</h3>
                </div>

                <div class="table-container">
                    <div class="table-scroll-shell">
                    <table class="responsive-table" id="lostUnitPricesTable">
                        <thead>
                            <tr>
                                <th data-column="branch.code">Branch Code</th>
                                <th data-column="branch.name">Branch Name</th>
                                <th data-column="lost_unit_price" data-type="numeric">Lost Unit Price</th>
                                <th data-column="updated_at" data-type="date">Last Updated</th>
                                <th data-column="updater.name">Updated By</th>
                                <th data-no-filter>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($branches as $branch)
                            @php
                                $price = $masterRental->rentalPrices->firstWhere('branch_id', $branch->id);
                            @endphp
                            <tr>
                                <td>{{ $branch->code }}</td>
                                <td>{{ $branch->name }}</td>
                                <td>
                                    <input type="number" 
                                           class="form-input" 
                                           id="lost_unit_price_{{ $branch->id }}" 
                                           value="{{ $price ? $price->lost_unit_price : $masterRental->lost_unit_price }}" 
                                           placeholder="0" 
                                           step="0.01"
                                           style="width: 200px;">
                                </td>
                                <td>{{ $price && $price->updated_at ? $price->updated_at->format('d/M/Y H:i') : '-' }}</td>
                                <td>{{ $price && $price->updater ? $price->updater->name : ($price && $price->creator ? $price->creator->name : '-') }}</td>
                                <td>
                                    @if($price)
                                        <button class="btn btn-primary btn-sm" onclick="updateLostUnitPrice({{ $branch->id }}, {{ $price->id }})">
                                            <i class="fas fa-save"></i> Perbarui
                                        </button>
                                    @else
                                        <button class="btn btn-primary btn-sm" onclick="saveLostUnitPrice({{ $branch->id }})">
                                            <i class="fas fa-save"></i> Simpan
                                        </button>
                                    @endif
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Add/Edit Detail Modal -->
<div id="detailModal" class="modal-overlay">
    <div class="modal-container">
        <div id="detailModalLoading" class="modal-loading-overlay">
            <i class="fas fa-spinner fa-spin"></i>
            <span>Memuat data...</span>
        </div>
        <div class="modal-header">
            <h2 class="modal-title" id="detailModalTitle">Tambah Detail Rental</h2>
            <button class="modal-close" onclick="closeDetailModal()">
                <i class="fas fa-times"></i>
            </button>
                </div>
        <form id="detailForm" onsubmit="submitDetail(event)" novalidate>
            <div class="modal-body">
                <input type="hidden" id="detail_id" name="detail_id">
                
                <div class="form-group">
                    <label class="form-label">Material Type <span class="text-red-500">*</span></label>
                    <select class="form-select" id="product_category_id" name="product_category_id" required>
                        <option value="">Select Material Type</option>
                        @foreach($productCategories as $category)
                            <option value="{{ $category->id }}" data-is-unit="{{ $category->is_unit ? 'true' : 'false' }}">{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Frequency (tiap N service) <span class="text-red-500">*</span></label>
                    <input type="number" class="form-input" id="service_frequency_multiplier" name="service_frequency_multiplier" value="1" required>
                    <small class="text-gray-500">Material diganti tiap N kali service (bukan bulan). 0 = unit permanen (tidak pernah diganti).</small>
                </div>

                <!-- Quantity hidden field, default to 1 -->
                <input type="hidden" id="quantity" name="quantity" value="1">
                <input type="hidden" id="auto_expand" name="auto_expand" value="0">

                <div class="form-group">
                    <label class="form-label">BOM Rental Qty <span class="text-red-500">*</span></label>
                    <input type="number" class="form-input" id="bom_rental_qty" name="bom_rental_qty" step="0.01" min="0" value="0" required>
                    <small class="text-gray-500">Manual input for BOM Qty requirement</small>
                </div>

                <div class="form-group" id="product_selection_group">
                    <label class="form-label">Product(s)</label>
                    <div id="single_product_container" style="display: none;">
                        <select class="form-select select2-basic" id="master_product_id" name="master_product_id">
                            <option value="">Select Product (Optional)</option>
                        </select>
                    </div>
                    <div id="multi_product_container">
                        <select class="form-select select2-multiple" id="master_product_ids" name="master_product_ids[]" multiple="multiple" style="width: 100%;">
                            <!-- Will be populated dynamically -->
                        </select>
                        <div class="mt-2 flex gap-2">
                            <button type="button" class="btn btn-secondary btn-sm" onclick="selectAllFromCategory()">
                                <i class="fas fa-check-double"></i> Select All in Category
                            </button>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="clearProductSelection()">
                                <i class="fas fa-times"></i> Clear
                            </button>
                        </div>
                    </div>
                </div>

                {{-- Klien 6 Des 2026 (catatan #2): penyempitan di dalam Material List, hanya saat edit. --}}
                <div class="form-group" id="allowed_selection_group" style="display: none;">
                    <label class="form-label">Komponen yang diijinkan</label>
                    <select class="form-select" id="allowed_selection_ids" multiple="multiple" style="width: 100%;"></select>
                    <div class="mt-2 flex gap-2">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="clearAllowedSelection()">
                            <i class="fas fa-times"></i> Kosongkan
                        </button>
                    </div>
                    <small class="text-gray-500" style="display: block; margin-top: 4px;">
                        Ketik nama / SKU untuk mencari produk dari Material List baris ini, lalu klik untuk menambahkan.
                        <strong>Kosongkan = semua produk di Material List diijinkan.</strong>
                    </small>
                    <small class="text-gray-500" id="allowed_selection_info" style="display: block; margin-top: 2px;"></small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeDetailModal()">Batal</button>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save"></i> Simpan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Master Rental Modal -->
<div id="editMasterRentalModal" class="modal-overlay">
    <div class="modal-container">
        <div class="modal-header">
            <h2 class="modal-title">Edit Master Rental</h2>
            <button class="modal-close" onclick="closeEditModal()">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form id="editMasterRentalForm" onsubmit="submitEditMasterRental(event)">
            <div class="modal-body">
                <input type="hidden" id="edit_rental_code" name="rental_code">
                
                <div class="form-group">
                    <label class="form-label">Rental Name <span class="text-red-500">*</span></label>
                    <input type="text" class="form-input" id="edit_rental_name" name="rental_name" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Rental Type (Spesifikasi) <span class="text-red-500">*</span></label>
                    <select class="form-select" id="edit_rental_type" name="rental_type" required>
                        <option value="unit_refill">Unit + Refill</option>
                        <option value="unit_only">Unit Only</option>
                        <option value="refill_only">Refill Only</option>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Service Frequency <span class="text-red-500">*</span></label>
                    <select class="form-select" id="edit_service_frequency_id" name="service_frequency_id" required>
                        <option value="">Select Service Frequency</option>
                        @foreach($serviceFrequencies as $freq)
                            <option value="{{ $freq->id }}">{{ $freq->name }} ({{ $freq->frequency_months }} months)</option>
                        @endforeach
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Rental Alias</label>
                    <select class="form-select" id="edit_alias" name="alias">
                        <option value="">- Tanpa alias (pakai nama rental) -</option>
                        @foreach($rentalAliasOptions as $aliasOption)
                            <option value="{{ $aliasOption }}">{{ $aliasOption }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Daily Price</label>
                    <input type="number" class="form-input" id="edit_daily_price" name="daily_price" step="0.01" min="0" value="0">
                </div>

                <div class="form-group">
                    <label class="form-label">Monthly Price</label>
                    <input type="number" class="form-input" id="edit_monthly_price" name="monthly_price" step="0.01" min="0" value="0">
                </div>

                <div class="form-group">
                    <label class="form-label">Lost Unit Price</label>
                    <input type="number" class="form-input" id="edit_lost_unit_price" name="lost_unit_price" step="0.01" min="0" value="0">
                </div>

                <div class="form-group">
                    <label class="form-label">Durasi Install (menit)</label>
                    <input type="number" class="form-input" id="edit_install_duration" name="install_duration" step="1" min="0" placeholder="Masukkan durasi instalasi">
                </div>

                <div class="form-group">
                    <label class="form-label">Durasi Service (menit)</label>
                    <input type="number" class="form-input" id="edit_service_duration" name="service_duration" step="1" min="0" placeholder="Masukkan durasi service">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeEditModal()">Batal</button>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save"></i> Perbarui
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Material List Modal -->
<div id="materialListModal" class="modal-overlay">
    <div class="modal-container" style="width: 900px;">
        <div class="modal-header">
            <h2 class="modal-title">Daftar Material</h2>
            <button class="modal-close" onclick="closeMaterialListModal()">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="selected_detail_id">

            <div class="mb-3">
                <input type="text" class="form-input" id="materialSearch" placeholder="Cari produk atau kategori..." onkeyup="filterMaterials()" oninput="filterMaterials()" onpaste="filterMaterials()">
            </div>

            <!-- Product Type Grouping per report-mom5.md -->
            <div class="mb-4">
                <h4 class="text-md font-semibold mb-2">1. Pilih Kategori Produk (Opsional)</h4>
                <p class="text-sm text-gray-600 mb-3">Centang kategori untuk langsung memilih semua produk di dalamnya. Material Type baris ini ditandai dan tampil paling atas.</p>
                <div id="productTypeList" class="material-category-list">
                    <!-- Will be populated dynamically -->
                </div>
            </div>

            <hr class="my-4">

            <div>
                <div class="flex items-center justify-between mb-2">
                    <h4 class="text-md font-semibold">2. Pilih Produk Satuan (semua Master Product)</h4>
                    <span id="materialSelectedCount" class="text-sm text-gray-600"></span>
                </div>
                <p class="text-sm text-gray-600 mb-3">Daftar ini berisi semua Master Product. Saring per kategori atau cari bila perlu; pilihan yang tersaring tetap tersimpan.</p>

                <div class="mb-3">
                    <select class="form-select" id="materialCategoryFilter" onchange="handleMaterialCategoryFilterChange()">
                        <option value="">Semua Kategori</option>
                    </select>
                </div>

                <div class="table-container material-product-scroll">
                    <table class="responsive-table">
                        <thead>
                            <tr>
                                <th data-no-filter style="width: 50px;">
                                    <input type="checkbox" id="selectAllMaterials" onchange="toggleAllMaterials(this)">
                                </th>
                                <th>Product Code</th>
                                <th>Product Name</th>
                                <th>Kategori</th>
                                <th>Package Size</th>
                            </tr>
                        </thead>
                        <tbody id="materialListBody">
                            <!-- Will be populated dynamically -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeMaterialListModal()">Tutup</button>
            <button type="button" class="btn btn-primary" onclick="applyMaterialList()">
                <i class="fas fa-check"></i> Terapkan Pilihan
            </button>
        </div>
    </div>
</div>

<script>
// Fix filter row sticky position after DOM renders
document.addEventListener('DOMContentLoaded', function() {
    setTimeout(function() {
        document.querySelectorAll('.table-scroll-shell table').forEach(function(table) {
            const thead = table.tHead;
            if (!thead || thead.rows.length < 2) return;
            const headerRow = thead.rows[0];
            const filterRow = thead.querySelector('tr.filter-row');
            if (!filterRow) return;
            const headerHeight = headerRow.getBoundingClientRect().height || 44;
            filterRow.querySelectorAll('th').forEach(function(th) {
                th.style.top = headerHeight + 'px';
            });
        });
    }, 200);
});

// Tab switching
function switchTab(event, tabName) {
    // Remove active class from all tabs
    document.querySelectorAll('.tab-item').forEach(tab => {
        tab.classList.remove('active');
    });
    
    // Remove active class from all tab contents
    document.querySelectorAll('.tab-content').forEach(content => {
        content.classList.remove('active');
    });
    
    // Add active class to clicked tab
    event.currentTarget.classList.add('active');
    
    // Show corresponding tab content
    document.getElementById(tabName).classList.add('active');
}

// Detail Modal Functions
let currentDetailId = null;
const masterProductsCatalog = {{ \Illuminate\Support\Js::from(
    $masterProducts->map(function ($product) {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'product_category_id' => $product->product_category_id,
            'product_type_id' => $product->product_type_id,
            'packaging_size' => optional($product->packagingSize)->name,
            'is_unit' => optional($product->productCategory)->is_unit ?? optional($product->productType)->is_unit ?? false,
            'bom_quantity' => $product->bom_quantity ?? 0,
        ];
    })->values()
) }};

function getSelectedMultiProductIds() {
    const multiSelect = document.getElementById('master_product_ids');
    if (!multiSelect) return [];

    return Array.from(multiSelect.selectedOptions || [])
        .map(option => parseInt(option.value, 10))
        .filter(id => !Number.isNaN(id));
}

function getAllCurrentCategoryProductIds() {
    // Must come from the selected category, not from the dropdown options: the dropdown also lists
    // products of other categories, so counting its options would never match a single category.
    return getProductsForSelectedCategory()
        .map(product => parseInt(product.id, 10))
        .filter(id => !Number.isNaN(id));
}

function selectionCoversWholeCategory(selectedProductIds, categoryProductIds) {
    if (!categoryProductIds.length) return false;
    const selected = new Set(selectedProductIds);
    return categoryProductIds.every(id => selected.has(id));
}

function setAutoExpandMode(enabled) {
    const autoExpandInput = document.getElementById('auto_expand');
    if (autoExpandInput) {
        autoExpandInput.value = enabled ? '1' : '0';
    }
}

function syncAutoExpandModeFromProductSelection() {
    setAutoExpandMode(selectionCoversWholeCategory(
        getSelectedMultiProductIds(),
        getAllCurrentCategoryProductIds()
    ));
}

function populateProductSelections(products, selectedIds = [], primaryProductId = null) {
    const normalizedSelectedIds = (selectedIds || []).map(id => String(id));
    const normalizedPrimaryId = primaryProductId != null ? String(primaryProductId) : (normalizedSelectedIds[0] || '');
    const productSelect = document.getElementById('master_product_id');
    const productSelectMulti = document.getElementById('master_product_ids');

    if (!productSelect || !productSelectMulti) {
        return;
    }

    productSelect.innerHTML = '<option value="">Select Product</option>';
    productSelectMulti.innerHTML = '';

    // Jawaban klien 26 Nov 2026: komponen boleh kategori + produk satuan dari kategori lain
    // (mis. kategori coklat + 1 strawberry). Produk Material Type baris ini tampil paling atas,
    // lalu SEMUA Master Product lainnya di grup terpisah supaya tetap bisa dicari dan dipilih.
    const categorySelect = document.getElementById('product_category_id');
    const categoryId = categorySelect?.value ? String(categorySelect.value) : '';
    const categoryName = categoryId && categorySelect.selectedIndex >= 0
        ? (categorySelect.options[categorySelect.selectedIndex]?.text || '').trim()
        : '';
    const list = products || [];
    const groups = categoryId
        ? [
            ['Material Type ini' + (categoryName ? ': ' + categoryName : ''), list.filter(product => String(product.product_category_id ?? '') === categoryId)],
            ['Produk lain (semua Master Product)', list.filter(product => String(product.product_category_id ?? '') !== categoryId)],
        ]
        : [[null, list]];

    groups.forEach(([label, groupProducts]) => {
        if (!groupProducts.length) return;

        const singleParent = label ? document.createElement('optgroup') : productSelect;
        const multiParent = label ? document.createElement('optgroup') : productSelectMulti;
        if (label) {
            singleParent.label = label;
            multiParent.label = label;
            productSelect.appendChild(singleParent);
            productSelectMulti.appendChild(multiParent);
        }

        groupProducts.forEach(product => {
            const displayText = (product.name || '-') + (product.packaging_size ? ` (${product.packaging_size})` : '');

            const option = document.createElement('option');
            option.value = product.id;
            option.text = displayText;
            option.setAttribute('data-text', displayText);
            option.setAttribute('data-is-unit', product.is_unit ? 'true' : 'false');
            option.setAttribute('data-bom-quantity', product.bom_quantity || 0);
            if (String(product.id) === normalizedPrimaryId) {
                option.selected = true;
            }
            singleParent.appendChild(option);

            const multiOption = option.cloneNode(true);
            multiOption.selected = normalizedSelectedIds.includes(String(product.id));
            multiParent.appendChild(multiOption);
        });
    });
}

function getProductsForSelectedCategory() {
    const categorySelect = document.getElementById('product_category_id');
    const categoryId = categorySelect?.value;

    if (!categoryId) {
        return [];
    }

    return masterProductsCatalog.filter(product => String(product.product_category_id) === String(categoryId));
}

function refreshProductsForSelectedCategory(preservedSelectedIds = []) {
    const products = getProductsForSelectedCategory();

    // Produk Material Type baris ini dulu, lalu SEMUA Master Product lain (jawaban klien 26 Nov:
    // "per produk" = semua produk dari master product), jadi produk satuan dari kategori lain bisa
    // ditambahkan di samping kategori. Produk yang sudah dipilih otomatis ikut terdaftar.
    const listedIds = new Set(products.map(product => String(product.id)));
    const others = masterProductsCatalog.filter(product => !listedIds.has(String(product.id)));

    populateProductSelections(products.concat(others), preservedSelectedIds);

    if (typeof $ !== 'undefined' && $.fn.select2) {
        const $single = $('#master_product_id');
        const $multi = $('#master_product_ids');

        if ($single.data('select2')) {
            $single.trigger('change.select2');
        }

        if ($multi.data('select2')) {
            $multi.trigger('change.select2');
        }
    }
}

function initializeDetailProductSelect2() {
    if (typeof $ === 'undefined' || !$.fn.select2) {
        return;
    }

    const setupSelect2 = (id, isMulti) => {
        const $el = $('#' + id);
        if (!$el.length) {
            return;
        }

        if ($el.data('select2')) {
            $el.select2('destroy');
        }

        $el.select2({
            dropdownParent: $('#detailModal'),
            placeholder: isMulti ? 'Select Multiple Products (Optional)' : 'Select Product (Optional)',
            allowClear: true,
            width: '100%',
            templateResult: function(data) {
                if (!data.id) return data.text;
                var $option = $(data.element);
                var displayText = $option.data('text') || $option.text();
                var isUnit = $option.data('is-unit') === true || $option.attr('data-is-unit') === 'true';
                if (isUnit) {
                    return $('<span>' + displayText + ' <span class="badge badge-info" style="font-size: 10px; padding: 2px 6px;">Unit</span></span>');
                }
                return $('<span>' + displayText + '</span>');
            }
        }).on('change', function() {
            if (window.handleFrequencyValidation) window.handleFrequencyValidation();
            if (!isMulti) {
                const selectedOption = $(this).find('option:selected');
                if (selectedOption.length) {
                    const bomQty = parseFloat(selectedOption.attr('data-bom-quantity') || 0);
                    if (bomQty > 0) $('#bom_rental_qty').val(bomQty);
                }
            }
        });
    };

    setupSelect2('master_product_id', false);
    setupSelect2('master_product_ids', true);
}

function openAddDetailModal() {
    currentDetailId = null;
    document.getElementById('detailModalTitle').textContent = 'Add Rental Detail';
    setDetailModalMode(false);
    destroyAllowedSelectionSelect2();

    // Destroy Select2 before resetting/repopulating native options.
    if (typeof $ !== 'undefined' && $.fn.select2) {
        const $productSelect = $('#master_product_id');
        if ($productSelect.length && $productSelect.data('select2')) {
            $productSelect.select2('destroy');
        }
        const $productSelectMulti = $('#master_product_ids');
        if ($productSelectMulti.length && $productSelectMulti.data('select2')) {
            $productSelectMulti.select2('destroy');
        }
    }

    document.getElementById('detailForm').reset();
    document.getElementById('detail_id').value = '';
    document.getElementById('product_category_id').dataset.previousCategoryId = '';
    setAutoExpandMode(false);
    document.getElementById('bom_rental_qty').value = 1;
    
    // Clear product dropdowns
    const productSelect = document.getElementById('master_product_id');
    productSelect.innerHTML = '<option value="">Select Product (Optional)</option>';
    const productSelectsMulti = document.getElementById('master_product_ids');
    productSelectsMulti.innerHTML = '';
    
    // Reset selection UI
    updateProductSelectionUI();
    refreshProductsForSelectedCategory();
    initializeDetailProductSelect2();
    
    document.getElementById('detailModal').classList.add('show');
    
    // Explicitly call validation and trigger change
    if (window.handleFrequencyValidation) {
        window.handleFrequencyValidation();
    }
    if (typeof $ !== 'undefined') {
        $('#product_category_id').trigger('change');
    }
}

function editDetail(detailId) {
    currentDetailId = detailId;
    document.getElementById('detailModalTitle').textContent = 'Edit Rental Detail';
    setDetailModalMode(true);
    populateAllowedSelection([], [], null);

    // Open immediately with a loading state so the click feels responsive while data fetches
    document.getElementById('detailModal').classList.add('show');
    document.getElementById('detailModalLoading').classList.add('show');

    // Fetch detail data and allowed products
    Promise.all([
        fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/details/${detailId}`, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(res => res.json()),
        fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/details/${detailId}/materials`, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(res => res.json())
    ])
    .then(([detailResponse, materialsResponse]) => {
        if (detailResponse.status === 'success') {
            const detail = detailResponse.data;
            console.log('📦 Loading Detail:', detail);
            
            document.getElementById('detail_id').value = detail.id;
            setAutoExpandMode(Boolean(detail.auto_expand));
            
            // Logic to determine BOM Rental Qty
            let bomQty = parseFloat(detail.bom_rental_qty || 0);
            
            // If saved value is 0, try to find Master Product's BOM
            if (bomQty === 0 && detail.master_product_id && materialsResponse.status === 'success' && materialsResponse.data.allowed_products) {
                const product = materialsResponse.data.allowed_products.find(p => p.id == detail.master_product_id);
                if (product) {
                    const productBom = parseFloat(product.bom_quantity || 0);
                    if (productBom > 0) {
                        bomQty = productBom;
                    }
                }
            }
            
            document.getElementById('bom_rental_qty').value = bomQty;
            
            // Set Product Category ID with Select2 support
            const productCategorySelect = document.getElementById('product_category_id');
            if (productCategorySelect) {
                // Memuat data, bukan user mengganti kategori.
                productCategorySelect.dataset.previousCategoryId = String(detail.product_category_id || '');
                productCategorySelect.value = detail.product_category_id;
                if (typeof $ !== 'undefined') {
                    $(productCategorySelect).val(detail.product_category_id).trigger('change');
                }
                if (window.handleFrequencyValidation) {
                    window.handleFrequencyValidation();
                }
            }
            document.getElementById('service_frequency_multiplier').value = detail.service_frequency_multiplier;
            document.getElementById('quantity').value = detail.quantity;
            
            // Sync UI based on category
            updateProductSelectionUI();

            // Populate product dropdowns
            if (materialsResponse.status === 'success') {
                const allowedProducts = materialsResponse.data.all_products || materialsResponse.data.allowed_products || [];
                const allowedIds = materialsResponse.data.allowed_product_ids || [];
                populateProductSelections(allowedProducts, allowedIds, detail.master_product_id);
                setAutoExpandMode(Boolean(materialsResponse.data.auto_expand || detail.auto_expand));
                populateAllowedSelection(
                    materialsResponse.data.allowed_products || [],
                    materialsResponse.data.narrowed_product_ids || [],
                    materialsResponse.data.default_product_id ?? detail.master_product_id
                );
            }
            
            // Initialize Select2
            if (typeof $ !== 'undefined' && $.fn.select2) {
                const setupSelect2 = (id, isMulti) => {
                    const $el = $('#' + id);
                    if ($el.data('select2')) $el.select2('destroy');
                    $el.select2({
                        dropdownParent: $('#detailModal'),
                        placeholder: isMulti ? 'Select Multiple Products' : 'Select Product (Optional)',
                        allowClear: true,
                        templateResult: function(data) {
                            if (!data.id) return data.text;
                            var $option = $(data.element);
                            var displayText = $option.data('text') || $option.text();
                            var isUnit = $option.data('is-unit') === true;
                            if (isUnit) {
                                return $('<span>' + displayText + ' <span class="badge badge-info" style="font-size: 10px; padding: 2px 6px;">Unit</span></span>');
                            }
                            return $('<span>' + displayText + '</span>');
                        }
                    }).on('change', function() {
                        if (window.handleFrequencyValidation) window.handleFrequencyValidation();
                        const selectedOption = $(this).find('option:selected');
                        if (!isMulti && selectedOption.length) {
                            const bomQty = parseFloat(selectedOption.attr('data-bom-quantity') || 0);
                            if (bomQty > 0) $('#bom_rental_qty').val(bomQty);
                        }
                    });
                };

                setupSelect2('master_product_id', false);
                setupSelect2('master_product_ids', true);
            }

            document.getElementById('detailModalLoading').classList.remove('show');
        } else {
            document.getElementById('detailModalLoading').classList.remove('show');
            closeDetailModal();
            showErrorDialog('Gagal', detailResponse.message || 'Data rental detail tidak berhasil dimuat.');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        document.getElementById('detailModalLoading').classList.remove('show');
        closeDetailModal();
        showErrorDialog('Gagal', 'Data rental detail tidak berhasil dimuat.');
    });
}

function closeDetailModal() {
    document.getElementById('detailModal').classList.remove('show');
    
    // Destroy Select2 if initialized (check if Select2 is attached to element)
    if (typeof $ !== 'undefined' && $.fn.select2) {
        const $productSelect = $('#master_product_id');
        const $productSelectMulti = $('#master_product_ids');
        if ($productSelect.length && $productSelect.data('select2')) {
            $productSelect.select2('destroy');
        }
        if ($productSelectMulti.length && $productSelectMulti.data('select2')) {
            $productSelectMulti.select2('destroy');
        }
    }
    destroyAllowedSelectionSelect2();
}

function submitDetail(event) {
    event.preventDefault();
    
    const form = event.target;
    const formData = new FormData(form);
    const detailId = formData.get('detail_id');
    
    const selectedProductIds = getSelectedMultiProductIds();
    const autoExpandInput = document.getElementById('auto_expand');
    const shouldAutoExpand = autoExpandInput?.value === '1'
        || selectionCoversWholeCategory(selectedProductIds, getAllCurrentCategoryProductIds());

    formData.delete('master_product_id');
    formData.delete('master_product_ids[]');
    formData.set('auto_expand', shouldAutoExpand ? '1' : '0');

    if (selectedProductIds.length > 0) {
        formData.append('master_product_id', String(selectedProductIds[0]));
    }

    selectedProductIds.forEach(productId => {
        formData.append('master_product_ids[]', String(productId));
    });

    // Edit: Material List dikirim apa adanya (salinan tersembunyi), penyempitan dikirim terpisah.
    if (detailId && allowedSelectionActive) {
        formData.set('allowed_selection_submitted', '1');
        getAllowedSelectionIds().forEach(productId => {
            formData.append('allowed_product_ids[]', String(productId));
        });
    }

    let url = `/warehouse/master-rentals/{{ $masterRental->id }}/details`;
    let method = 'POST';
    
    if (detailId) {
        url += `/${detailId}`;
        formData.append('_method', 'PUT');
    }
    
    fetch(url, {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json'
        },
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            closeDetailModal();
            location.reload();
        } else {
            showErrorDialog('Gagal', data.message || 'Terjadi kesalahan.');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showErrorDialog('Gagal', 'Terjadi kesalahan.');
    });
}

function updateProductSelectionUI() {
    const singleContainer = document.getElementById('single_product_container');
    const multiContainer = document.getElementById('multi_product_container');

    if (singleContainer) singleContainer.style.display = 'none';
    if (multiContainer) multiContainer.style.display = 'block';
}

function selectAllFromCategory() {
    // Dropdown kini juga berisi produk kategori lain, jadi hanya centang produk Material Type
    // baris ini; produk satuan lain yang sudah dipilih tetap dipertahankan.
    const categoryIds = new Set(getAllCurrentCategoryProductIds().map(id => String(id)));
    document.querySelectorAll('#master_product_ids option').forEach(option => {
        if (categoryIds.has(String(option.value))) {
            option.selected = true;
        }
    });
    if (typeof $ !== 'undefined') {
        $('#master_product_ids').trigger('change');
    }
    setAutoExpandMode(categoryIds.size > 0);
}

function clearProductSelection() {
    if (typeof $ !== 'undefined') {
        $('#master_product_ids').val(null).trigger('change');
    }
    setAutoExpandMode(false);
}

// Klien 6 Des 2026 (catatan #2): modal pensil tidak lagi meminta seluruh Material List (568+ produk).
// Saat edit, kotak "Komponen yang diijinkan" hanya menyempitkan di dalam Material List baris ini;
// kosong = semua produk Material List diijinkan. Material List sendiri diatur lewat Daftar Material.
// Saat tambah baris baru, pilihan produk tetap menjadi Material List awal seperti sebelumnya.
let allowedSelectionActive = false;

function setDetailModalMode(isEdit) {
    allowedSelectionActive = isEdit;
    const membershipGroup = document.getElementById('product_selection_group');
    const allowedGroup = document.getElementById('allowed_selection_group');
    if (membershipGroup) membershipGroup.style.display = isEdit ? 'none' : '';
    if (allowedGroup) allowedGroup.style.display = isEdit ? '' : 'none';
}

function destroyAllowedSelectionSelect2() {
    if (typeof $ === 'undefined' || !$.fn.select2) return;
    const $el = $('#allowed_selection_ids');
    if ($el.length && $el.data('select2')) {
        $el.select2('destroy');
    }
}

function populateAllowedSelection(members, narrowedIds, defaultProductId) {
    const select = document.getElementById('allowed_selection_ids');
    if (!select) return;

    destroyAllowedSelectionSelect2();
    select.innerHTML = '';

    const narrowed = new Set((narrowedIds || []).map(id => String(id)));
    let defaultText = null;
    (members || []).forEach(product => {
        const text = (product.name || '-')
            + (product.packaging_size ? ` (${product.packaging_size})` : '')
            + (product.sku ? ` - ${product.sku}` : '');
        select.appendChild(new Option(text, product.id, false, narrowed.has(String(product.id))));
        if (defaultProductId != null && String(product.id) === String(defaultProductId)) {
            defaultText = text;
        }
    });

    const info = document.getElementById('allowed_selection_info');
    if (info) {
        const count = (members || []).length;
        info.textContent = count
            ? `Material List: ${count} produk (ubah lewat tombol Daftar Material).`
                + (defaultText ? ` Produk default "${defaultText}" selalu diijinkan.` : '')
            : 'Material List baris ini masih kosong. Isi dulu lewat tombol Daftar Material.';
    }

    if (typeof $ !== 'undefined' && $.fn.select2) {
        $(select).select2({
            dropdownParent: $('#detailModal'),
            width: '100%',
            placeholder: 'Semua produk Material List diijinkan',
            allowClear: true,
            minimumInputLength: 1,
            language: {
                inputTooShort: () => 'Ketik nama / SKU produk...',
                noResults: () => 'Tidak ada di Material List baris ini',
                searching: () => 'Mencari...',
            },
        });
    }
}

function getAllowedSelectionIds() {
    const select = document.getElementById('allowed_selection_ids');
    if (!select) return [];

    return Array.from(select.selectedOptions || [])
        .map(option => parseInt(option.value, 10))
        .filter(id => !Number.isNaN(id));
}

function clearAllowedSelection() {
    if (typeof $ !== 'undefined') {
        $('#allowed_selection_ids').val(null).trigger('change');
    } else {
        Array.from(document.getElementById('allowed_selection_ids')?.options || []).forEach(option => { option.selected = false; });
    }
}

// Add event listener for category change
document.addEventListener('DOMContentLoaded', function() {
    const categorySelect = document.getElementById('product_category_id');
    if (categorySelect) {
        categorySelect.addEventListener('change', updateProductSelectionUI);
        // Also handle Select2 change if jQuery is present
        if (typeof $ !== 'undefined') {
            $(categorySelect).on('select2:select', updateProductSelectionUI);
        }
    }
});

function deleteDetail(detailId) {
    showConfirmDialog(
        'Hapus Detail',
        'Apakah Anda yakin ingin menghapus detail ini?',
        'Ya, Hapus',
        'Batal'
    ).then((confirmed) => {
        if (!confirmed) return;
    
        fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/details/${detailId}`, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json',
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ _method: 'DELETE' })
        })
        .then(response => response.json())
        .then(data => {
            if (data.status === 'success') {
                location.reload();
            } else {
                showErrorDialog('Gagal', data.message || 'Terjadi kesalahan.');
            }
        })
        .catch(error => {
            console.error('Error:', error);
            showErrorDialog('Gagal', 'Terjadi kesalahan.');
        });
    });
}

// Material List Functions
let globalProductTypes = [];
let globalAllProducts = [];
let globalSelectedProductIds = [];
let globalOwnCategoryId = null;

function openMaterialList(detailId) {
    document.getElementById('selected_detail_id').value = detailId;

    // Clear search input
    const searchInput = document.getElementById('materialSearch');
    if (searchInput) {
        searchInput.value = '';
    }

    // Show loading state
    const tbody = document.getElementById('materialListBody');
    tbody.innerHTML = '<tr><td colspan="5" class="text-center">Loading products...</td></tr>';
    
    // Load material list data from API (includes product types and products)
    fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/details/${detailId}/materials`, {
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        }
    })
    .then(response => {
        if (!response.ok) {
            throw new Error('Network response was not ok: ' + response.status);
        }
        return response.json();
    })
    .then(data => {
        if (data.status === 'success') {
            globalProductTypes = data.data.product_types || [];
            globalAllProducts = data.data.all_products || [];
            globalOwnCategoryId = data.data.scope ? data.data.scope.product_category_id : null;
            setAutoExpandMode(Boolean(data.data.auto_expand));
            // Normalize selected product IDs to numbers for consistent comparison
            const allowedIds = data.data.allowed_product_ids || [];
            globalSelectedProductIds = allowedIds.map(id => parseInt(id));

            // Render Product Types Section
            renderProductTypes();

            // Jawaban klien 26 Nov 2026: bagian "per produk" = SEMUA Master Product, tidak dibatasi
            // Material Type baris ini. Kategori dipilih di bagian 1; dropdown di bagian 2 hanya
            // penyaring opsional, jadi mulai dari "Semua Kategori".
            populateMaterialCategoryFilter('');

            // Render Individual Products Section
            renderIndividualProducts();

            filterMaterials();
        } else {
            throw new Error(data.message || 'Failed to load material list');
        }
    })
    .catch(error => {
        console.error('Error loading material list:', error);
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-danger">Error loading products: ${error.message}</td></tr>`;
        showErrorDialog('Material list tidak berhasil dimuat: ' + error.message, 'Gagal');
    });
    
    document.getElementById('materialListModal').classList.add('show');
}

// This row's own Material Type first, then the rest alphabetically: with ~30 categories the one
// the user almost always wants would otherwise be buried in the middle of the list.
function getOrderedProductTypes() {
    const ownId = globalOwnCategoryId != null ? String(globalOwnCategoryId) : null;

    return globalProductTypes.slice().sort((a, b) => {
        if (ownId) {
            if (String(a.id) === ownId) return -1;
            if (String(b.id) === ownId) return 1;
        }
        return (a.name || '').localeCompare(b.name || '');
    });
}

function renderProductTypes() {
    const container = document.getElementById('productTypeList');
    container.innerHTML = '';

    const selectedIdSet = new Set(globalSelectedProductIds.map(id => parseInt(id)));
    const ownId = globalOwnCategoryId != null ? String(globalOwnCategoryId) : null;
    const fragment = document.createDocumentFragment();

    getOrderedProductTypes().forEach(productType => {
        const productIdsInType = (productType.product_ids || []).map(id => parseInt(id));
        const productCount = productType.product_count ?? productIdsInType.length;

        // Check if all products in this type are selected
        const allProductsSelected = productIdsInType.length > 0 &&
            productIdsInType.every(productId => selectedIdSet.has(productId));

        const isOwnCategory = ownId !== null && String(productType.id) === ownId;
        const label = [productType.code, productType.name].filter(Boolean).join(' - ');

        const div = document.createElement('div');
        div.className = 'material-category-row' + (isOwnCategory ? ' is-own-category' : '');
        div.innerHTML = `
            <input type="checkbox"
                class="product-type-checkbox"
                value="${productType.id}"
                data-products='${JSON.stringify(productIdsInType)}'
                ${allProductsSelected ? 'checked' : ''}
                onchange="handleProductTypeCheck(this)">
            <div class="flex-1">
                <strong>${label}</strong>
                <small class="text-gray-600 ml-2">(${productCount} produk)</small>
            </div>
            ${isOwnCategory ? '<span class="badge-own-category">Material Type baris ini</span>' : ''}
        `;
        fragment.appendChild(div);
    });

    container.appendChild(fragment);
}

function populateMaterialCategoryFilter(preferredCategoryId = null) {
    const select = document.getElementById('materialCategoryFilter');
    if (!select) return;

    const previousValue = select.value;
    select.innerHTML = '<option value="">Semua Kategori</option>';

    getOrderedProductTypes().forEach(productType => {
        const option = document.createElement('option');
        option.value = productType.id;
        const count = productType.product_count ?? (productType.product_ids || []).length;
        option.text = `${productType.name} (${count} produk)`;
        select.appendChild(option);
    });

    const desired = preferredCategoryId != null ? String(preferredCategoryId) : previousValue;
    // Fall back to "Semua Kategori" when the wanted category is not offered, so the list is never
    // filtered by a value the dropdown cannot show.
    select.value = Array.from(select.options).some(option => option.value === desired) ? desired : '';
}

function handleMaterialCategoryFilterChange() {
    const searchInput = document.getElementById('materialSearch');
    // A category pick and a leftover search term fight each other and usually show nothing;
    // the category choice is the more explicit intent, so clear the search.
    if (searchInput && searchInput.value) {
        searchInput.value = '';
    }
    filterMaterials();
}

function renderIndividualProducts() {
    const tbody = document.getElementById('materialListBody');
    tbody.innerHTML = '';

    if (!globalAllProducts || globalAllProducts.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted">No products found. Please ensure products are active in the system.</td></tr>';
        return;
    }

    const selectedIdSet = new Set(globalSelectedProductIds.map(id => parseInt(id)));
    const fragment = document.createDocumentFragment();

    globalAllProducts.forEach(product => {
        const tr = document.createElement('tr');
        tr.className = 'material-row';
        const productId = product.id || product.product_id;
        const isChecked = selectedIdSet.has(parseInt(productId));

        // Filtering reads this instead of the visible text, so a category whose name happens to
        // appear in a product name cannot leak into the wrong filter.
        tr.setAttribute('data-category-id', product.product_category_id ?? '');

        tr.innerHTML = `
            <td>
                <input type="checkbox"
                    class="material-checkbox"
                    value="${productId}"
                    ${isChecked ? 'checked' : ''}>
            </td>
            <td>${product.sku || '-'}</td>
            <td>${product.name || '-'}</td>
            <td>${product.product_category || '-'}</td>
            <td>${product.packaging_size || '-'}</td>
        `;
        fragment.appendChild(tr);
    });

    tbody.appendChild(fragment);
    updateMaterialSelectedCount();
}

function updateMaterialSelectedCount() {
    const label = document.getElementById('materialSelectedCount');
    if (!label) return;

    // Counts every ticked box, including ones currently filtered out of view, because that is
    // exactly what gets saved.
    const total = document.querySelectorAll('.material-checkbox:checked').length;
    label.textContent = total > 0 ? `${total} produk dipilih` : 'Belum ada produk dipilih';
}

function handleProductTypeCheck(checkbox) {
    const productIds = JSON.parse(checkbox.getAttribute('data-products'));
    const isChecked = checkbox.checked;

    // Auto-expand: Check/uncheck all products in this type
    productIds.forEach(productId => {
        const productCheckbox = document.querySelector(`.material-checkbox[value="${productId}"]`);
        if (productCheckbox) {
            productCheckbox.checked = isChecked;
        }
    });

    // Tim 6 Des 2026: mencentang kategori TIDAK lagi memindah filter daftar produk di bawah.
    // Daftar tetap semua Master Product (filter bawaan "Semua Kategori"), supaya kategori dan
    // produk satuan dari kategori mana pun bisa dicentang bersamaan. Re-run filter yang sedang
    // aktif saja: baris yang baru dicentang tetap tampil (lihat filterMaterials()).
    filterMaterials();
    updateMaterialSelectedCount();
}

// Delegated so it keeps working after the rows are re-rendered.
document.addEventListener('DOMContentLoaded', function () {
    const tbody = document.getElementById('materialListBody');
    if (!tbody) return;

    tbody.addEventListener('change', function (event) {
        if (!event.target.classList.contains('material-checkbox')) return;
        updateMaterialSelectedCount();
        syncSelectAllMaterialsCheckbox();
    });
});

function closeMaterialListModal() {
    // Clear search input when closing
    const searchInput = document.getElementById('materialSearch');
    if (searchInput) {
        searchInput.value = '';
    }

    document.getElementById('materialListModal').classList.remove('show');
}

function filterMaterials() {
    const searchTerm = document.getElementById('materialSearch').value.toLowerCase().trim();
    const categoryFilter = document.getElementById('materialCategoryFilter')?.value || '';

    // Rows are hidden, never removed: the category checkboxes in step 1 tick rows by id, and
    // applyMaterialList() saves every ticked box, so a filtered-out row must still exist.
    const productRows = document.querySelectorAll('.material-row');
    let visibleCount = 0;

    productRows.forEach(row => {
        const sku = row.querySelector('td:nth-child(2)')?.textContent?.toLowerCase() || '';
        const name = row.querySelector('td:nth-child(3)')?.textContent?.toLowerCase() || '';
        const category = row.querySelector('td:nth-child(4)')?.textContent?.toLowerCase() || '';
        const rowText = `${sku} ${name} ${category}`;

        const matchesSearch = searchTerm === '' || rowText.includes(searchTerm);
        const matchesCategory = categoryFilter === ''
            || (row.getAttribute('data-category-id') || '') === categoryFilter;
        // QA 25 Nov 2026: produk yang sudah diizinkan dari kategori LAIN (mis. kategori coklat +
        // 1 strawberry) tersembunyi oleh filter kategori bawaan, sehingga tampak tidak tersimpan.
        // Baris yang sudah dicentang selalu tampil kecuali sedang mencari.
        const isChecked = !!row.querySelector('input[type="checkbox"]')?.checked;

        if (matchesSearch && (matchesCategory || (searchTerm === '' && isChecked))) {
            row.style.display = '';
            visibleCount++;
        } else {
            row.style.display = 'none';
        }
    });

    // Step 1 follows the search box only. Narrowing it by the category dropdown too would hide
    // the very checkboxes used to switch categories.
    const productTypeDivs = document.querySelectorAll('#productTypeList > div');
    productTypeDivs.forEach(div => {
        const typeName = div.textContent?.toLowerCase() || '';
        div.style.display = (searchTerm === '' || typeName.includes(searchTerm)) ? '' : 'none';
    });

    const tbody = document.getElementById('materialListBody');
    const existingNoResults = tbody.querySelector('.no-results-row');
    if (visibleCount === 0 && (searchTerm !== '' || categoryFilter !== '')) {
        if (!existingNoResults) {
            const tr = document.createElement('tr');
            tr.className = 'no-results-row';
            tr.innerHTML = '<td colspan="5" class="text-center text-muted">Tidak ada produk yang cocok dengan pencarian/filter ini.</td>';
            tbody.appendChild(tr);
        }
    } else if (existingNoResults) {
        existingNoResults.remove();
    }

    syncSelectAllMaterialsCheckbox();
}

// Header checkbox reflects only the rows on screen, since that is all it acts on.
function syncSelectAllMaterialsCheckbox() {
    const selectAll = document.getElementById('selectAllMaterials');
    if (!selectAll) return;

    const visible = Array.from(document.querySelectorAll('.material-row'))
        .filter(row => row.style.display !== 'none')
        .map(row => row.querySelector('.material-checkbox'))
        .filter(Boolean);

    const checkedCount = visible.filter(cb => cb.checked).length;
    selectAll.checked = visible.length > 0 && checkedCount === visible.length;
    selectAll.indeterminate = checkedCount > 0 && checkedCount < visible.length;
}

function toggleAllMaterials(checkbox) {
    // Only the visible rows, so it never silently changes products hidden by the current filter.
    document.querySelectorAll('.material-row').forEach(row => {
        if (row.style.display === 'none') return;
        const cb = row.querySelector('.material-checkbox');
        if (cb) cb.checked = checkbox.checked;
    });

    updateMaterialSelectedCount();
}

function applyMaterialList() {
    const selectedCheckboxes = document.querySelectorAll('.material-checkbox:checked');
    const detailId = document.getElementById('selected_detail_id').value;
    
    if (selectedCheckboxes.length === 0) {
        showConfirmDialog(
            'Kosongkan Material List',
            'Tidak ada produk yang dipilih. Material list akan dikosongkan. Lanjutkan?',
            'Ya, Lanjutkan',
            'Batal'
        ).then((confirmed) => {
            if (!confirmed) {
                return;
            }
            applyMaterialListConfirmed(detailId, []);
        });
        return;
    }
    
    // Get all selected product IDs
    const productIds = Array.from(selectedCheckboxes).map(cb => parseInt(cb.value));

    applyMaterialListConfirmed(detailId, productIds);
}

function applyMaterialListConfirmed(detailId, productIds) {
    const allProductIds = (globalAllProducts || []).map(product => parseInt(product.id || product.product_id, 10)).filter(id => !Number.isNaN(id));
    const selectedAll = allProductIds.length > 0 && productIds.length === allProductIds.length;

    fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/details/${detailId}/materials`, {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json',
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            product_ids: productIds,
            auto_expand: selectedAll ? 1 : 0
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            showSuccessDialog('Berhasil', 'Material list berhasil disimpan.');
            closeMaterialListModal();
            // Optionally reload to see changes
            // location.reload();
        } else {
            showErrorDialog('Gagal', data.message || 'Material list tidak berhasil disimpan.');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showErrorDialog('Material list tidak berhasil disimpan.', 'Gagal');
    });
}

// Price Functions
function savePrice(branchId) {
    const dailyPrice = document.getElementById(`daily_price_${branchId}`).value;
    const monthlyPrice = document.getElementById(`monthly_price_${branchId}`).value;
    
    fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/prices`, {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json',
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            branch_id: branchId,
            daily_price: dailyPrice || 0,
            monthly_price: monthlyPrice || 0
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            showSuccessDialog('Berhasil', 'Harga berhasil disimpan.');
            location.reload();
        } else {
            showErrorDialog('Gagal', data.message || 'Terjadi kesalahan.');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showErrorDialog('Gagal', 'Terjadi kesalahan.');
    });
}

function updatePrice(branchId, priceId) {
    const dailyPrice = document.getElementById(`daily_price_${branchId}`).value;
    const monthlyPrice = document.getElementById(`monthly_price_${branchId}`).value;
    
    fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/prices/${priceId}`, {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json',
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            _method: 'PUT',
            branch_id: branchId,
            daily_price: dailyPrice || 0,
            monthly_price: monthlyPrice || 0
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            showSuccessDialog('Berhasil', 'Harga berhasil diperbarui.');
            location.reload();
        } else {
            showErrorDialog('Gagal', data.message || 'Terjadi kesalahan.');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showErrorDialog('Gagal', 'Terjadi kesalahan.');
    });
}

function saveLostUnitPrice(branchId) {
    const lostUnitPrice = document.getElementById(`lost_unit_price_${branchId}`).value;
    
    fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/prices`, {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json',
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            branch_id: branchId,
            lost_unit_price: lostUnitPrice || 0
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            showSuccessDialog('Berhasil', 'Lost Unit Price berhasil disimpan.');
            location.reload();
        } else {
            showErrorDialog('Gagal', data.message || 'Terjadi kesalahan.');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showErrorDialog('Gagal', 'Terjadi kesalahan.');
    });
}

function updateLostUnitPrice(branchId, priceId) {
    const lostUnitPrice = document.getElementById(`lost_unit_price_${branchId}`).value;
    
    fetch(`/warehouse/master-rentals/{{ $masterRental->id }}/prices/${priceId}`, {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json',
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            _method: 'PUT',
            branch_id: branchId,
            lost_unit_price: lostUnitPrice || 0
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            showSuccessDialog('Berhasil', 'Lost Unit Price berhasil diperbarui.');
            location.reload();
        } else {
            showErrorDialog('Gagal', data.message || 'Terjadi kesalahan.');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showErrorDialog('Gagal', 'Terjadi kesalahan.');
    });
}

function saveRecord() {
    showInfoDialog('Informasi', 'Semua perubahan tersimpan otomatis. Tombol ini hanya sebagai referensi.');
}

// Edit Master Rental Functions
function openEditModal() {
    // Fetch master rental data
    fetch(`{{ route('warehouse.master-rentals.edit', $masterRental->id) }}`, {
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        }
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            const rental = data.data;
            document.getElementById('edit_rental_code').value = rental.rental_code || '';
            document.getElementById('edit_rental_name').value = rental.rental_name || '';
            document.getElementById('edit_daily_price').value = rental.daily_price || 0;
            document.getElementById('edit_monthly_price').value = rental.monthly_price || 0;
            document.getElementById('edit_lost_unit_price').value = rental.lost_unit_price || 0;
            document.getElementById('edit_install_duration').value = rental.install_duration || '';
            document.getElementById('edit_service_duration').value = rental.service_duration || '';
            
            // Initialize Select2 for dropdowns
            if (typeof $ !== 'undefined' && $.fn.select2) {
                $('#edit_rental_type').val(rental.rental_type || 'unit_refill').select2({
                    dropdownParent: $('#editMasterRentalModal'),
                    placeholder: 'Select Rental Type',
                    allowClear: false
                }).trigger('change');
                
                $('#edit_service_frequency_id').val(rental.service_frequency_id || '').select2({
                    dropdownParent: $('#editMasterRentalModal'),
                    placeholder: 'Select Service Frequency',
                    allowClear: true
                }).trigger('change');
                
                $('#edit_alias').val(rental.alias || '').select2({
                    dropdownParent: $('#editMasterRentalModal'),
                    placeholder: 'Pilih Rental Alias',
                    allowClear: true
                }).trigger('change');
            }
            
            document.getElementById('editMasterRentalModal').classList.add('show');
        } else {
            showErrorDialog('Gagal', data.message || 'Data tidak berhasil dimuat.');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showErrorDialog('Gagal', 'Data tidak berhasil dimuat.');
    });
}

function closeEditModal() {
    document.getElementById('editMasterRentalModal').classList.remove('show');
    // Destroy Select2 if initialized
    if (typeof $ !== 'undefined' && $.fn.select2) {
        $('#edit_rental_type').select2('destroy');
        $('#edit_service_frequency_id').select2('destroy');
        $('#edit_alias').select2('destroy');
    }
}

function submitEditMasterRental(event) {
    event.preventDefault();
    
    const formData = new FormData(event.target);
    formData.append('_method', 'PUT');
    
    fetch(`{{ route('warehouse.master-rentals.update', $masterRental->id) }}`, {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json'
        },
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.status === 'success') {
            showSuccessDialog('Berhasil', 'Master Rental berhasil diperbarui.');
            closeEditModal();
            location.reload();
        } else {
            let errorMessage = data.message || 'Terjadi kesalahan.';
            if (data.errors) {
                errorMessage = Object.values(data.errors).flat().join('\n');
            }
            showErrorDialog('Gagal', errorMessage);
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showErrorDialog('Gagal', 'Terjadi kesalahan.');
    });
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeDetailModal();
        closeMaterialListModal();
        closeEditModal();
    }
});

// Product Type validation for Frequency and Rental Type Compliance
// Define global function to be accessible from editDetail
const currentRentalType = "{{ $masterRental->rental_type }}"; // unit_only, refill_only, or unit_refill

window.validateRentalCompliance = function() {
    const $productTypeSelect = $('#product_type_id');
    const $productSelect = $('#master_product_id');
    const $multiProductSelect = $('#master_product_ids');
    
    // Determine if selection is "Unit" based on Product Type or specific Product
    let hasUnitProduct = false;
    let hasNonUnitProduct = false;
    let source = ''; // 'type' or 'product'

    // Check specific Product(s) first (if selected)
    if ($multiProductSelect.length && $multiProductSelect.val() && $multiProductSelect.val().length) {
        const $selectedProductOptions = $multiProductSelect.find('option:selected');
        $selectedProductOptions.each(function() {
            const optionIsUnit = $(this).attr('data-is-unit') === 'true' || $(this).data('is-unit') === true;
            if (optionIsUnit) {
                hasUnitProduct = true;
            } else {
                hasNonUnitProduct = true;
            }
        });
        source = 'product';
    } else if ($productSelect.length && $productSelect.val()) {
        const $selectedProductOption = $productSelect.find('option:selected');
        const optionIsUnit = $selectedProductOption.attr('data-is-unit') === 'true' || $selectedProductOption.data('is-unit') === true;
        hasUnitProduct = optionIsUnit;
        hasNonUnitProduct = !optionIsUnit;
        source = 'product';
    } 
    // Fallback to Product Type
    else if ($productTypeSelect.length && $productTypeSelect.val()) {
        const $selectedTypeOption = $productTypeSelect.find('option:selected');
        hasUnitProduct = $selectedTypeOption.attr('data-is-unit') === 'true';
        hasNonUnitProduct = !hasUnitProduct;
        source = 'type';
    } else {
        return; // Nothing selected yet
    }

    console.log(`Compliance Check: RentalType=${currentRentalType}, hasUnit=${hasUnitProduct}, hasNonUnit=${hasNonUnitProduct} (Source: ${source})`);

    // Rule 1: Unit Only - cannot select non-unit
    if (currentRentalType === 'unit_only' && hasNonUnitProduct) {
        Swal.fire({
            icon: 'error',
            title: 'Invalid Selection',
            text: 'Rental type anda Unit Only, anda tidak dapat memilih product non unit.'
        }).then(() => {
            // Reset selection
            if (source === 'product') {
                $productSelect.val(null).trigger('change.select2');
                $multiProductSelect.val(null).trigger('change.select2');
            } else {
                $productTypeSelect.val('').trigger('change');
            }
        });
        return;
    }

    // Rule 2: Refill Only - cannot select unit
    if (currentRentalType === 'refill_only' && hasUnitProduct) {
        Swal.fire({
            icon: 'error',
            title: 'Invalid Selection',
            text: 'Rental type anda Refill Only, anda tidak dapat memilih product unit.'
        }).then(() => {
            // Reset selection
            if (source === 'product') {
                $productSelect.val(null).trigger('change.select2');
                $multiProductSelect.val(null).trigger('change.select2');
            } else {
                $productTypeSelect.val('').trigger('change');
            }
        });
        return;
    }
};

window.handleFrequencyValidation = function() {
    const $productCategorySelect = $('#product_category_id');
    const $productSelect = $('#master_product_id');
    const $multiProductSelect = $('#master_product_ids');
    const frequencyInput = document.getElementById('service_frequency_multiplier');
    
    if ($productCategorySelect.length && frequencyInput) {
        // Check Product Category first
        const selectedCategoryValue = $productCategorySelect.val();
        const $selectedCategoryOption = $productCategorySelect.find('option:selected');
        let isUnit = $selectedCategoryOption.attr('data-is-unit') === 'true';
        
        // If Product Type isn't unit, check the specific Product (if selected)
        if (!isUnit && $multiProductSelect.length && $multiProductSelect.val() && $multiProductSelect.val().length) {
            const hasNonUnitSelected = $multiProductSelect.find('option:selected').toArray().some(option => {
                return !($(option).attr('data-is-unit') === 'true' || $(option).data('is-unit') === true);
            });
            isUnit = !hasNonUnitSelected;
        } else if (!isUnit && $productSelect.length && $productSelect.val()) {
            const $selectedProductOption = $productSelect.find('option:selected');
            isUnit = $selectedProductOption.attr('data-is-unit') === 'true' || $selectedProductOption.data('is-unit') === true;
        }
        
        if (isUnit) {
            // If it is a unit (e.g. Dispenser), frequency CAN be 0
            frequencyInput.removeAttribute('min');
            $(frequencyInput).attr('min', '0').prop('min', 0);
        } else {
            // If NOT a Unit (e.g. Chemical), frequency must be at least 1
            $(frequencyInput).attr('min', '1').prop('min', 1);
            if (parseInt(frequencyInput.value) < 1) {
                frequencyInput.value = "1";
            }
        }
    }
};

document.addEventListener('DOMContentLoaded', function() {
    const productCategorySelect = document.getElementById('product_category_id');
    const productSelect = document.getElementById('master_product_id');
    const multiProductSelect = document.getElementById('master_product_ids');
    
    if (productCategorySelect) {
        // Attach event listener
        // Combine validation calls
        const handleChange = function() {
            if (this && this.id === 'product_category_id') {
                // Ganti kategori (mis. FRAGRANCE -> HEPA): produk kategori lama dilepas, dan bila
                // baris mengikuti seluruh kategori (auto expand), seluruh produk kategori baru
                // dipilih. Dulu produk lama tetap terpilih dan tersimpan sebagai produk utama.
                const previousCategoryId = this.dataset.previousCategoryId || '';
                const newCategoryId = this.value || '';
                let keepIds = getSelectedMultiProductIds();
                if (previousCategoryId && previousCategoryId !== newCategoryId) {
                    const wasAutoExpand = document.getElementById('auto_expand')?.value === '1';
                    const oldCategoryIds = new Set(masterProductsCatalog
                        .filter(product => String(product.product_category_id) === previousCategoryId)
                        .map(product => parseInt(product.id, 10)));
                    keepIds = keepIds.filter(id => !oldCategoryIds.has(id));
                    if (wasAutoExpand) {
                        keepIds = getProductsForSelectedCategory().map(product => parseInt(product.id, 10)).concat(keepIds);
                    }
                    const primary = document.getElementById('master_product_id');
                    if (primary && oldCategoryIds.has(parseInt(primary.value, 10))) {
                        primary.value = '';
                    }
                }
                this.dataset.previousCategoryId = newCategoryId;
                refreshProductsForSelectedCategory(keepIds);
                syncAutoExpandModeFromProductSelection();
            }
            window.validateRentalCompliance();
            window.handleFrequencyValidation();
        };

        // Didelegasikan ke document: handler yang dipasang langsung di elemen kategori hilang
        // (select2 memasang ulang elemen), jadi mengganti kategori lewat select2 tidak pernah
        // memanggil handleChange dan produk kategori lama tetap terpilih (UAT 17 Nov).
        if (typeof $ !== 'undefined') {
            $(document).on('change', '#product_category_id', handleChange);
        } else {
            document.addEventListener('change', function(event) {
                if (event.target && event.target.id === 'product_category_id') {
                    handleChange.call(event.target);
                }
            });
        }

        // Also listen for jQuery change if Select2 is used
        if (typeof $ !== 'undefined') {
            $(document).on('change', '#master_product_id', handleChange);
            $(document).on('change', '#master_product_ids', handleChange);
            $(document).on('change', '#master_product_ids', syncAutoExpandModeFromProductSelection);
        }
    }

    if (multiProductSelect && typeof $ === 'undefined') {
        multiProductSelect.addEventListener('change', function() {
            syncAutoExpandModeFromProductSelection();
            window.validateRentalCompliance();
            window.handleFrequencyValidation();
        });
    }
});
</script>

@endsection

