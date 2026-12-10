@extends('layouts.app')

@section('title', 'Stock Adjustment Detail')

@section('content')

<style>
    .container-fluid {
        padding: 0 !important;
        margin: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
    }
    
    .row {
        margin: 0 !important;
        display: flex !important;
        flex-wrap: wrap !important;
        width: 100% !important;
    }
    
    .col-12 {
        padding: 15px !important;
        width: 100% !important;
    }
    
    .card {
        width: 100% !important;
        margin-bottom: 1rem !important;
        border-radius: 8px !important;
        box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075) !important;
        border: 1px solid rgba(0, 0, 0, 0.125) !important;
    }
    
    .card-header {
        padding: 1rem 1.5rem !important;
        border-bottom: 1px solid rgba(0, 0, 0, 0.125) !important;
    }
    
    .card-body {
        padding: 1.5rem !important;
    }

    .table th {
        background-color: #f8f9fa !important;
        border-top: none !important;
        font-weight: 600 !important;
        color: #495057 !important;
        padding: 12px !important;
    }
    
    .table td {
        padding: 12px !important;
        vertical-align: middle !important;
    }

    .adjustment-badge {
        padding: 4px 12px;
        border-radius: 20px;
        font-size: 12px;
        font-weight: 500;
        text-transform: uppercase;
    }
    .adjustment-increase { background-color: #d1fae5; color: #065f46; }
    .adjustment-decrease { background-color: #fee2e2; color: #991b1b; }
    
    .d-none { display: none !important; }
</style>

<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <!-- Header Section -->
            <div class="card mb-3" style="background-color: #1e3a8a; color: white; border: none; border-radius: 10px;">
                <div class="card-header" style="background-color: #1e3a8a; border: none; padding: 1rem 1.5rem;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <a href="{{ route('warehouse.stock-adjustments.index') }}" class="btn btn-light btn-sm">
                                <i class="fas fa-arrow-left"></i> Back to List
                            </a>
                        </div>
                        <div>
                            <h3 class="card-title mb-0" style="color: white; font-size: 1.5rem; font-weight: bold;">
                                {{ $adjustment->adjustment_no }} - 
                                <span style="font-size: 0.9rem; font-weight: normal;">
                                    {{ strtoupper($adjustment->status) }}
                                </span>
                            </h3>
                        </div>
                        <div>
                            @if($adjustment->status === 'draft')
                            <button type="button" class="btn btn-primary btn-sm" onclick="submitForApproval()">
                                <i class="fas fa-paper-plane"></i> Submit for Approval
                            </button>
                            <!-- Edit Header Button could go here -->
                            @endif
                            
                            @if($adjustment->status === 'waiting for approval' && auth()->user()->hasPermission('warehouse.stock-adjustments.approve'))
                            <div style="display: inline-flex; gap: 10px;">
                                <button type="button" class="btn btn-success btn-sm" onclick="approveAdjustment()">
                                    <i class="fas fa-check-circle"></i> Approve
                                </button>
                                <button type="button" class="btn btn-danger btn-sm" onclick="openRejectModal()">
                                    <i class="fas fa-times-circle"></i> Reject
                                </button>
                            </div>
                            @endif

                            @if(in_array($adjustment->status, ['waiting for approval', 'rejected'], true) && auth()->user()->hasPermission('warehouse.stock-adjustments.update'))
                            <button type="button" class="btn btn-warning btn-sm" onclick="unpostAdjustment()">
                                <i class="fas fa-undo"></i> Kembali ke Draft
                            </button>
                            @endif

                            @if($adjustment->status === 'approved' && auth()->user()->hasPermission('warehouse.stock-adjustments.rollback'))
                            <button type="button" class="btn btn-warning btn-sm" onclick="rollbackAdjustment()">
                                <i class="fas fa-undo"></i> Rollback to Draft
                            </button>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <!-- Basic Info Section -->
            <div class="card mb-3">
                <div class="card-header" style="background-color: #f8f9fa; border-bottom: 2px solid #1e3a8a;">
                    <h5 class="card-title mb-0" style="color: #1e3a8a;">
                        <i class="fas fa-info-circle me-2"></i>Header Info
                    </h5>
                </div>
                <div class="card-body">
                    <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 2rem;">
                        <div>
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.5rem;">Adjustment No</div>
                            <div style="font-size: 1rem; font-weight: 600; color: #212529;">{{ $adjustment->adjustment_no }}</div>
                        </div>
                        <div>
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.5rem;">Status</div>
                            <div>
                                <span class="badge" style="background-color: {{ $adjustment->status === 'approved' ? '#059669' : ($adjustment->status === 'waiting for approval' ? '#d97706' : ($adjustment->status === 'rejected' ? '#ef4444' : '#2563eb')) }}; color: white; padding: 0.35rem 0.75rem; font-size: 0.8rem;">
                                    {{ strtoupper($adjustment->status) }}
                                </span>
                            </div>
                        </div>
                        <div>
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.5rem;">Adjustment Date</div>
                            <div style="font-size: 1rem; color: #212529;">
                                {{ $adjustment->adjustment_date ? \Carbon\Carbon::parse($adjustment->adjustment_date)->format('d/M/Y') : '-' }}
                            </div>
                        </div>
                        <div>
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.5rem;">Warehouse</div>
                            <div style="font-size: 1rem; color: #212529;">{{ $adjustment->warehouse->name ?? '-' }}</div>
                        </div>
                        
                        <div style="grid-column: span 2;">
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.5rem;">Reason</div>
                            <div style="font-size: 1rem; color: #212529;">{{ $adjustment->reason ?? '-' }}</div>
                        </div>
                        <div style="grid-column: span 2;">
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.5rem;">Notes</div>
                            <div style="font-size: 1rem; color: #212529;">{{ $adjustment->notes ?? '-' }}</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Summary Bar -->
            <div class="card mb-3" style="border: none; background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%); border-radius: 12px; box-shadow: 0 4px 6px rgba(0,0,0,0.05);">
                <div class="card-body" style="padding: 1.25rem 2rem;">
                    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 2rem;">
                        <div style="display: flex; align-items: center; gap: 3rem;">
                            <!-- Total Items -->
                            <div style="display: flex; align-items: center; gap: 1rem;">
                                <div style="width: 48px; height: 48px; background: #1e3a8a; border-radius: 12px; display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 10px rgba(30, 58, 138, 0.2);">
                                    <i class="fas fa-boxes" style="color: white; font-size: 1.2rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size: 0.75rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 2px;">Total Items</div>
                                    <div style="font-size: 1.1rem; font-weight: 600; color: #1e293b;">
                                        {{ $adjustment->items->count() }}
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Total Increase -->
                            <div style="display: flex; align-items: center; gap: 1rem;">
                                <div style="width: 48px; height: 48px; background: #059669; border-radius: 12px; display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 10px rgba(5, 150, 105, 0.2);">
                                    <i class="fas fa-arrow-up" style="color: white; font-size: 1.2rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size: 0.75rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 2px;">Total Increase</div>
                                    <div style="font-size: 1.1rem; font-weight: 600; color: #059669;">
                                        +{{ $adjustment->items->where('adjustment_type', 'increase')->sum('adjustment_qty') }}
                                    </div>
                                </div>
                            </div>

                            <!-- Total Decrease -->
                            <div style="display: flex; align-items: center; gap: 1rem;">
                                <div style="width: 48px; height: 48px; background: #dc2626; border-radius: 12px; display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 10px rgba(220, 38, 38, 0.2);">
                                    <i class="fas fa-arrow-down" style="color: white; font-size: 1.2rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size: 0.75rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 2px;">Total Decrease</div>
                                    <div style="font-size: 1.1rem; font-weight: 600; color: #dc2626;">
                                        -{{ $adjustment->items->where('adjustment_type', 'decrease')->sum('adjustment_qty') }}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Item List Section -->
            <div class="card mb-3">
                <div class="card-header" style="background-color: #f8f9fa; border-bottom: 2px solid #1e3a8a;">
                    <div class="d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0" style="color: #1e3a8a;">
                            <i class="fas fa-list-alt me-2"></i>Item List
                        </h5>
                        @if($adjustment->status === 'draft')
                        <button class="btn btn-primary btn-sm" onclick="openAddItemModal()">
                            <i class="fas fa-plus"></i> Add Item
                        </button>
                        @endif
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped mb-0">
                            <thead>
                                <tr>
                                    <th>Product Name</th>
                                    <th>SKU</th>
                                    <th class="text-center">Type</th>
                                    <th class="text-end">Quantity</th>
                                    <th>Serial Numbers</th>
                                    <th>Notes</th>
                                    @if($adjustment->status === 'draft')
                                    <th class="text-center" style="width: 100px;">Action</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($adjustment->items as $item)
                                <tr>
                                    <td>{{ $item->masterProduct->name }}</td>
                                    <td>{{ $item->masterProduct->sku }}</td>
                                    <td class="text-center">
                                        <span class="adjustment-badge {{ $item->adjustment_type === 'increase' ? 'adjustment-increase' : 'adjustment-decrease' }}">
                                            {{ strtoupper($item->adjustment_type) }}
                                        </span>
                                    </td>
                                    <td class="text-end font-weight-bold">{{ number_format($item->adjustment_qty, 0) }}</td>
                                    <td>
                                        @if(is_array($item->serial_numbers) && count($item->serial_numbers) > 0)
                                            <div style="display:flex; flex-wrap:wrap; gap:4px;">
                                                @foreach($item->serial_numbers as $serialNumber)
                                                    <span class="badge badge-info font-mono">{{ $serialNumber }}</span>
                                                @endforeach
                                            </div>
                                        @elseif($item->masterProduct?->requiresSerialNumber())
                                            <span class="text-danger">SN belum diinput</span>
                                        @else
                                            <span class="text-muted">-</span>
                                        @endif
                                    </td>
                                    <td>{{ $item->notes ?: '-' }}</td>
                                    @if($adjustment->status === 'draft')
                                    <td class="text-center" style="white-space: nowrap;">
                                        <button class="btn btn-primary btn-sm" title="Edit Item"
                                            data-item="{{ json_encode(['id' => $item->id, 'master_product_id' => $item->master_product_id, 'adjustment_type' => $item->adjustment_type, 'adjustment_qty' => (int) $item->adjustment_qty, 'notes' => $item->notes, 'serial_numbers' => array_values((array) ($item->serial_numbers ?? []))]) }}"
                                            onclick="openEditItemModal(JSON.parse(this.dataset.item))">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <button class="btn btn-danger btn-sm" onclick="deleteItem({{ $item->id }})" title="Remove Item">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </td>
                                    @endif
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="{{ $adjustment->status === 'draft' ? 7 : 6 }}" class="text-center text-muted p-4">
                                        <i class="fas fa-info-circle me-2"></i>No items added to this adjustment yet.
                                    </td>
                                </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Audit Info -->
            <div class="card mb-3">
                <div class="card-header" style="background-color: #f8f9fa; border-bottom: 2px solid #1e3a8a; padding: 0.75rem 1.5rem;">
                    <h5 class="card-title mb-0" style="color: #1e3a8a; font-size: 0.95rem;">
                        <i class="fas fa-history me-2"></i>Audit Information
                    </h5>
                </div>
                <div class="card-body" style="padding: 1rem 1.5rem;">
                    <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 1.5rem;">
                        <div>
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.25rem;">Created By</div>
                            <div style="font-size: 0.9rem; color: #212529;">{{ $adjustment->createdBy->name ?? '-' }}</div>
                        </div>
                        <div>
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.25rem;">Created At</div>
                            <div style="font-size: 0.9rem; color: #212529;">{{ $adjustment->created_at ? $adjustment->created_at->format('d/M/Y H:i') : '-' }}</div>
                        </div>
                        <div>
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.25rem;">Last Updated By</div>
                            <div style="font-size: 0.9rem; color: #212529;">{{ $adjustment->updatedBy->name ?? '-' }}</div>
                        </div>
                        <div>
                            <div style="font-size: 0.75rem; font-weight: 600; color: #6c757d; text-transform: uppercase; margin-bottom: 0.25rem;">Last Updated At</div>
                            <div style="font-size: 0.9rem; color: #212529;">{{ $adjustment->updated_at ? $adjustment->updated_at->format('d/M/Y H:i') : '-' }}</div>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- Add Item Modal -->
<div id="addItemModal" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50" style="display: none; overflow-y: auto;">
    <div class="bg-white rounded-lg shadow-xl w-full max-w-md mx-4" style="max-width: 500px; margin: 60px auto; max-height: calc(100vh - 120px); overflow-y: auto;">
        <div class="bg-blue-900 text-white p-4 flex justify-between items-center" style="background-color: #1e3a8a; padding: 1rem;">
            <h3 id="addItemModalTitle" class="text-lg font-semibold m-0" style="color: white;">Add Product to Adjustment</h3>
            <button onclick="closeAddItemModal()" class="text-white hover:text-gray-200" style="background: none; border: none; color: white;">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="p-6" style="padding: 1.5rem;">
            <form id="addItemForm" onsubmit="submitAddItem(event)">
                <div class="mb-4" style="margin-bottom: 1rem;">
                    <label class="block text-sm font-medium text-gray-700 mb-1" style="display: block; margin-bottom: 0.5rem;">Product</label>
                    <select id="item_product_id" class="form-control" required style="width: 100%; padding: 0.5rem;">
                        <option value="">Loading products...</option>
                    </select>
                </div>
                <div class="row mb-4" style="margin-bottom: 1rem;">
                    <div class="col-6">
                        <label class="block text-sm font-medium text-gray-700 mb-1" style="display: block; margin-bottom: 0.5rem;">Type</label>
                        <select id="item_type" class="form-control" required style="width: 100%; padding: 0.5rem;">
                            <option value="increase">Increase (+)</option>
                            <option value="decrease">Decrease (-)</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="block text-sm font-medium text-gray-700 mb-1" style="display: block; margin-bottom: 0.5rem;">Quantity</label>
                        <input type="number" id="item_qty" step="0.01" min="0.01" class="form-control" required style="width: 100%; padding: 0.5rem;">
                    </div>
                </div>
                <div class="mb-4" style="margin-bottom: 1rem;">
                    <label class="block text-sm font-medium text-gray-700 mb-1" style="display: block; margin-bottom: 0.5rem;">Notes (Optional)</label>
                    <textarea id="item_notes" class="form-control" rows="2" style="width: 100%; padding: 0.5rem;"></textarea>
                </div>
                <div id="item_serial_wrapper" class="mb-4" style="margin-bottom: 1rem; display:none;">
                    <label id="item_serial_label" class="block text-sm font-medium text-gray-700 mb-1" style="display: block; margin-bottom: 0.5rem;">Serial Numbers</label>
                    <div id="item_serial_increase_group" style="display:none;">
                        <textarea id="item_serial_numbers" class="form-control" rows="4" style="width: 100%; padding: 0.5rem;" placeholder="Masukkan SN baru, 1 SN per baris"></textarea>
                    </div>

                    {{-- Decrease: SN yang dikeluarkan dipilih dengan scan, bukan dicari
                         satu-satu di listbox. Daftar tersedia tetap ada sebagai jalan
                         manual kalau label SN-nya sudah tidak terbaca. --}}
                    <div id="item_serial_decrease_group" style="display:none;">
                        <div class="input-group" style="margin-bottom: 0.5rem;">
                            <input type="text" id="item_decrease_scan_input" class="form-control" autocomplete="off"
                                placeholder="Scan QR atau ketik SN yang dikeluarkan"
                                style="padding: 0.5rem;">
                            <button type="button" class="btn btn-success" onclick="addDecreaseSerialFromInput()" style="white-space: nowrap;">
                                <i class="fas fa-plus me-1"></i>Add
                            </button>
                        </div>
                        <div id="item_decrease_feedback" class="d-none" style="margin-bottom: 0.5rem; font-size: 0.85rem;"></div>
                        <div id="item_decrease_chips" style="margin-bottom: 0.5rem;"></div>
                        <div style="border-top: 1px solid #e5e7eb; padding-top: 0.5rem;">
                            <div class="d-flex justify-content-between align-items-center" style="gap: 0.5rem; margin-bottom: 0.5rem;">
                                <span style="font-size: 0.8rem; font-weight: 600; color: #374151;">SN tersedia di warehouse</span>
                                <input type="text" id="item_decrease_filter" class="form-control form-control-sm" autocomplete="off"
                                    placeholder="Cari SN..." style="max-width: 180px;"
                                    oninput="decreaseSerialFilter = this.value; renderDecreaseSerialSelection();">
                            </div>
                            <div id="item_decrease_available" style="max-height: 180px; overflow-y: auto; padding-right: 4px;"></div>
                        </div>
                    </div>

                    {{-- Kamera dipakai kedua mode, jadi tombol dan viewport-nya dipindah
                         keluar dari grup increase (dulu decrease tidak bisa scan sama sekali). --}}
                    <div id="item_serial_scan_row" style="display:none; margin-top: 0.5rem;">
                        <button type="button" class="btn btn-primary" onclick="toggleStockAdjustmentQRScanner()" id="stockAdjustmentScanBtn" style="border-radius: 8px; white-space: nowrap; background: linear-gradient(135deg, #1e3a8a 0%, #3b82f6 100%); border: none; padding: 0.5rem 0.75rem;">
                            <i class="fas fa-camera me-1"></i>Scan
                        </button>
                    </div>
                    <div id="stockAdjustmentQRReaderContainer" style="display:none; margin-top: 0.5rem;">
                        <div id="stockAdjustmentQRReader" style="width: 100%; max-width: 400px; margin: 0 auto;"></div>
                        <div class="text-center mt-2">
                            <button type="button" class="btn btn-sm btn-secondary" onclick="stopStockAdjustmentQRScanner()">
                                <i class="fas fa-stop me-1"></i>Stop Camera
                            </button>
                        </div>
                    </div>
                    <small id="item_serial_help" class="text-muted d-block mt-1"></small>
                </div>
                <div class="flex justify-end gap-3 mt-6 text-end">
                    <button type="button" onclick="closeAddItemModal()" class="btn btn-secondary me-2">Cancel</button>
                    <button type="submit" id="addItemSubmitBtn" class="btn btn-primary">Add Item</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Reject Modal -->
<div id="rejectModal" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50" style="display: none;">
    <div class="bg-white rounded-lg shadow-xl w-full max-w-md mx-4 overflow-hidden" style="max-width: 500px; margin: 100px auto;">
        <div class="bg-red-600 text-white p-4 flex justify-between items-center" style="background-color: #dc2626; padding: 1rem;">
            <h3 class="text-lg font-semibold m-0" style="color: white;">Reject Adjustment</h3>
            <button onclick="closeRejectModal()" class="text-white hover:text-gray-200" style="background: none; border: none; color: white;">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="p-6" style="padding: 1.5rem;">
            <form id="rejectForm" onsubmit="submitReject(event)">
                <div class="mb-4" style="margin-bottom: 1rem;">
                    <label class="block text-sm font-medium text-gray-700 mb-1" style="display: block; margin-bottom: 0.5rem;">Rejection Reason</label>
                    <textarea id="reject_notes" class="form-control" rows="4" required style="width: 100%; padding: 0.5rem;"></textarea>
                </div>
                <div class="flex justify-end gap-3 mt-6 text-end">
                    <button type="button" onclick="closeRejectModal()" class="btn btn-secondary me-2">Cancel</button>
                    <button type="submit" class="btn btn-danger">Reject</button>
                </div>
            </form>
        </div>
    </div>
</div>

@endsection

@push('scripts')
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
    const adjustmentId = {{ $adjustment->id }};
    const warehouseId = {{ $adjustment->warehouse_id }};
    const stockAdjustmentProducts = {};

    function submitForApproval() {
        showConfirmDialog(
            'Ajukan untuk Persetujuan?',
            'Stock adjustment akan dikirim untuk persetujuan.',
            'Ya, ajukan',
            'Batal'
        ).then((confirmed) => {
            if (!confirmed) return;

            fetch(`/warehouse/stock-adjustments/${adjustmentId}`, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: JSON.stringify({ status: 'waiting for approval' })
            })
            .then(r => r.json())
            .then(res => {
                if(res.status === 'success') location.reload();
                else showErrorDialog('Gagal', res.message);
            });
        });
    }

    function approveAdjustment() {
        showConfirmDialog(
            'Setujui Stock Adjustment?',
            'Seluruh stok akan diperbarui setelah adjustment disetujui.',
            'Ya, setujui',
            'Batal'
        ).then((confirmed) => {
            if (!confirmed) return;

            fetch(`/warehouse/stock-adjustments/${adjustmentId}/approve`, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
            })
            .then(r => r.json())
            .then(res => {
                if(res.status === 'success') location.reload();
                else showErrorDialog('Gagal', res.message);
            });
        });
    }

    function rollbackAdjustment() {
        showConfirmDialog(
            'Rollback ke Draft?',
            'Efek stok, serial number, dan inventory movement dari adjustment ini akan dibatalkan, dan status dikembalikan ke draft. Serial number hasil increase harus masih ready di warehouse.',
            'Ya, rollback',
            'Batal'
        ).then((confirmed) => {
            if (!confirmed) return;

            fetch(`/warehouse/stock-adjustments/${adjustmentId}/rollback`, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' }
            })
            .then(r => r.json())
            .then(res => {
                if(res.status === 'success') location.reload();
                else showErrorDialog('Gagal', res.message);
            });
        });
    }

    function unpostAdjustment() {
        showConfirmDialog(
            'Kembalikan ke Draft?',
            'Adjustment dikembalikan ke draft supaya item dan serial number bisa diperbaiki, lalu diajukan ulang.',
            'Ya, kembalikan',
            'Batal'
        ).then((confirmed) => {
            if (!confirmed) return;

            fetch(`/warehouse/stock-adjustments/${adjustmentId}/unpost`, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' }
            })
            .then(r => r.json())
            .then(res => {
                if(res.status === 'success') location.reload();
                else showErrorDialog('Gagal', res.message);
            });
        });
    }

    // Overlay modal dipindah ke <body> (bebas dari container halaman) dan isinya ditengahkan.
    function showCenteredOverlay(modal, alignItems) {
        if (modal.parentElement !== document.body) {
            document.body.appendChild(modal);
        }
        modal.style.display = 'flex';
        modal.style.justifyContent = 'center';
        modal.style.alignItems = alignItems || 'flex-start';
        modal.style.position = 'fixed';
        modal.style.top = '0';
        modal.style.left = '0';
        modal.style.width = '100%';
        modal.style.height = '100%';
        modal.style.backgroundColor = 'rgba(0,0,0,0.5)';
        modal.style.zIndex = '1050';
    }

    // null = tambah item; berisi id = edit item (QA 30 Nov 2026).
    let editingItemId = null;

    function setItemModalMode(item) {
        editingItemId = item ? item.id : null;
        document.getElementById('addItemModalTitle').textContent = item ? 'Edit Item Adjustment' : 'Add Product to Adjustment';
        document.getElementById('addItemSubmitBtn').textContent = item ? 'Simpan' : 'Add Item';
        document.getElementById('item_type').disabled = !!item;
        const productSelect = document.getElementById('item_product_id');
        productSelect.disabled = !!item;
        if (typeof $ !== 'undefined' && $(productSelect).hasClass('select2-hidden-accessible')) {
            $(productSelect).prop('disabled', !!item).trigger('change.select2');
        }
    }

    function openEditItemModal(item) {
        showCenteredOverlay(document.getElementById('addItemModal'));
        resetDecreaseSerialSelection();
        setItemModalMode(item);

        loadProducts().then(() => {
            const productSelect = document.getElementById('item_product_id');
            productSelect.value = String(item.master_product_id);
            if (typeof $ !== 'undefined' && $(productSelect).hasClass('select2-hidden-accessible')) {
                $(productSelect).trigger('change.select2');
            }
            document.getElementById('item_type').value = item.adjustment_type;
            document.getElementById('item_qty').value = item.adjustment_qty;
            document.getElementById('item_notes').value = item.notes || '';
            document.getElementById('item_serial_numbers').value = item.adjustment_type === 'increase'
                ? (item.serial_numbers || []).join('\n')
                : '';
            decreaseSerialSelection = item.adjustment_type === 'decrease' ? [...(item.serial_numbers || [])] : [];
            updateSerialNumberInput();
        });
    }

    // Modal Controls
    function openAddItemModal() {
        // QA 30 Nov 2026: modal muncul di kiri, sekarang ditengahkan.
        showCenteredOverlay(document.getElementById('addItemModal'));
        resetDecreaseSerialSelection();
        document.getElementById('addItemForm').reset();
        document.getElementById('item_serial_numbers').value = '';
        setItemModalMode(null);
        loadProducts().then(() => updateSerialNumberInput());
    }

    function closeAddItemModal() {
        stopStockAdjustmentQRScanner();
        resetDecreaseSerialSelection();
        document.getElementById('addItemModal').style.display = 'none';
        setItemModalMode(null);
    }

    function openRejectModal() {
        // QA 30 Nov 2026: pop up Reject menempel di kiri, sekarang ditengahkan.
        showCenteredOverlay(document.getElementById('rejectModal'));
    }

    function closeRejectModal() {
        document.getElementById('rejectModal').style.display = 'none';
    }

    function loadProducts() {
        const select = document.getElementById('item_product_id');
        if(select.options.length > 1) return Promise.resolve(); // already loaded

        return fetch(`/warehouse/stock-adjustments/create?warehouse_id=${warehouseId}&adjustment_id={{ $adjustment->id }}`, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(r => r.json())
        .then(data => {
            select.innerHTML = '<option value="">Pilih Produk</option>';
            if(data.data.products) {
                data.data.products.forEach(p => {
                    stockAdjustmentProducts[p.id] = p;
                    let text = p.name;
                    if(p.sku) text += ` (${p.sku})`;
                    
                    // Add packaging size if available (either from relation or direct field)
                    const pkgSize = p.packaging_size?.name || p.packaging_size;
                    if(pkgSize) text += ` - ${pkgSize}`;
                    
                    select.innerHTML += `<option value="${p.id}">${text}</option>`;
                });
            }
            initProductSelect2();
            updateSerialNumberInput();
        })
        .catch(err => {
            console.error(err);
            select.innerHTML = '<option value="">Error loading products</option>';
        });
    }

    // Auto-init Select2 global (layouts/app.blade.php) melewatkan select ini: saat
    // page load isinya cuma 1 option placeholder dan #addItemModal tidak memakai
    // class .modal-body/.modal-container, dan option yang di-inject belakangan tidak
    // memicu MutationObserver-nya. Jadi Select2 dipasang manual setelah data masuk.
    function initProductSelect2() {
        if (typeof $ === 'undefined' || !$.fn.select2) return;

        const $select = $('#item_product_id');

        if ($select.hasClass('select2-hidden-accessible')) {
            $select.select2('destroy');
        }

        $select.select2({
            placeholder: 'Pilih Produk',
            dropdownParent: $('#addItemModal'),
            width: '100%',
            minimumResultsForSearch: 0
        });
    }

    function parseSerialNumbers(value) {
        return (value || '')
            .split(/[\s,;]+/)
            // SN case-sensitive: jangan di-uppercase, cukup trim (dipakai untuk SN increase).
            .map(sn => sn.trim())
            .filter(Boolean);
    }

    let stockAdjustmentQRScanner = null;
    let isStockAdjustmentScanning = false;

    function toggleStockAdjustmentQRScanner() {
        if (isStockAdjustmentScanning) {
            stopStockAdjustmentQRScanner();
        } else {
            startStockAdjustmentQRScanner();
        }
    }

    async function startStockAdjustmentQRScanner() {
        const container = document.getElementById('stockAdjustmentQRReaderContainer');
        const scanBtn = document.getElementById('stockAdjustmentScanBtn');
        const textarea = document.getElementById('item_serial_numbers');

        const isSecureContext = window.isSecureContext || window.location.protocol === 'https:' || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
        if (!isSecureContext) {
            showErrorDialog('Kamera tidak dapat diakses', 'Akses kamera membutuhkan koneksi HTTPS atau localhost. Silakan input Serial Number secara manual.');
            return;
        }

        try {
            container.style.display = 'block';
            scanBtn.innerHTML = '<i class="fas fa-stop me-1"></i>Stop';
            isStockAdjustmentScanning = true;

            if (stockAdjustmentQRScanner) {
                try { await stockAdjustmentQRScanner.clear(); } catch (e) {}
            }

            stockAdjustmentQRScanner = new Html5Qrcode("stockAdjustmentQRReader");

            await stockAdjustmentQRScanner.start(
                { facingMode: "environment" },
                {
                    fps: 20,
                    qrbox: (viewfinderWidth, viewfinderHeight) => {
                        const minEdge = Math.min(viewfinderWidth, viewfinderHeight);
                        const qrboxSize = Math.floor(minEdge * 0.7);
                        return { width: qrboxSize, height: qrboxSize };
                    }
                },
                (decodedText) => {
                    const scanned = decodedText.trim();
                    if (!scanned) return;

                    // Decrease picks an SN that already exists, so it goes through the same
                    // validation as a typed one; increase is still free text for brand-new SNs.
                    if (document.getElementById('item_type').value === 'decrease') {
                        addDecreaseSerial(scanned);
                        return;
                    }

                    // SN case-sensitive di seluruh sistem: hasil scan dipakai apa adanya (hanya di-trim).
                    const cleanedSN = scanned;
                    const existingLines = parseSerialNumbers(textarea.value);
                    if (!existingLines.includes(cleanedSN)) {
                        existingLines.push(cleanedSN);
                        textarea.value = existingLines.join('\n');
                    }
                },
                () => {
                    // ignore per-frame scan errors, scanner keeps trying
                }
            );
        } catch (err) {
            console.error('Error starting QR scanner:', err);
            showErrorDialog('Gagal membuka kamera', err.message || 'Pastikan browser mendukung akses kamera dan izin sudah diberikan. Anda tetap bisa input Serial Number secara manual.');
            stopStockAdjustmentQRScanner();
        }
    }

    async function stopStockAdjustmentQRScanner() {
        const container = document.getElementById('stockAdjustmentQRReaderContainer');
        const scanBtn = document.getElementById('stockAdjustmentScanBtn');

        if (stockAdjustmentQRScanner && isStockAdjustmentScanning) {
            try {
                await stockAdjustmentQRScanner.stop();
                await stockAdjustmentQRScanner.clear();
            } catch (err) {
                console.log('Error stopping scanner:', err);
            }
            stockAdjustmentQRScanner = null;
        }

        isStockAdjustmentScanning = false;
        if (container) container.style.display = 'none';
        if (scanBtn) scanBtn.innerHTML = '<i class="fas fa-camera me-1"></i>Scan';
    }

    // ==================== DECREASE: PILIH SN DENGAN SCAN ====================
    let decreaseSerialSelection = [];
    let decreaseSerialFilter = '';

    function getSelectedDecreaseSerialNumbers() {
        return [...decreaseSerialSelection];
    }

    function currentAdjustmentProduct() {
        return stockAdjustmentProducts[document.getElementById('item_product_id').value];
    }

    function currentAdjustmentQty() {
        return parseInt(document.getElementById('item_qty').value || '0', 10);
    }

    /**
     * How many of each code are ready in this warehouse. A batch/refill code has one row
     * per physical item, so the same code can legitimately be taken more than once.
     */
    function availableSerialCounts(product) {
        const counts = new Map();

        (product?.available_serial_numbers || []).forEach(sn => {
            const code = String(typeof sn === 'string' ? sn : (sn.serial_number || '')).trim();
            if (!code) return;
            counts.set(code, (counts.get(code) || 0) + 1);
        });

        return counts;
    }

    /**
     * Match the typed/scanned code against what the warehouse actually holds, adopting the
     * stored spelling. Serial numbers are case-sensitive in the database, so blindly
     * upper-casing the input would make a lowercase SN impossible to find.
     */
    function resolveAvailableSerial(product, typed) {
        const counts = availableSerialCounts(product);
        const raw = String(typed || '').trim();
        if (!raw) return null;
        if (counts.has(raw)) return raw;

        const lowered = raw.toLowerCase();
        for (const code of counts.keys()) {
            if (code.toLowerCase() === lowered) return code;
        }

        return null;
    }

    function setDecreaseFeedback(message, type) {
        const box = document.getElementById('item_decrease_feedback');
        if (!box) return;

        if (!message) {
            box.classList.add('d-none');
            box.textContent = '';
            return;
        }

        box.textContent = message;
        box.style.color = type === 'error' ? '#b91c1c' : '#047857';
        box.classList.remove('d-none');
    }

    function addDecreaseSerialFromInput() {
        const input = document.getElementById('item_decrease_scan_input');
        if (!input) return;

        if (addDecreaseSerial(input.value)) {
            input.value = '';
        }

        input.focus();
    }

    function addDecreaseSerial(typedSerial) {
        const product = currentAdjustmentProduct();
        if (!product?.requires_serial_number) return false;

        const qty = currentAdjustmentQty();
        if (qty > 0 && decreaseSerialSelection.length >= qty) {
            setDecreaseFeedback(`Sudah ${qty} SN sesuai quantity. Hapus salah satu dulu kalau mau ganti.`, 'error');
            return false;
        }

        const raw = String(typedSerial || '').trim();
        if (!raw) return false;

        const serial = resolveAvailableSerial(product, raw);
        if (!serial) {
            setDecreaseFeedback(`SN ${raw} tidak ada di daftar ready warehouse ini untuk produk yang dipilih.`, 'error');
            return false;
        }

        const availableCount = availableSerialCounts(product).get(serial) || 0;
        const alreadyChosen = decreaseSerialSelection.filter(chosen => chosen === serial).length;

        if (alreadyChosen >= availableCount) {
            setDecreaseFeedback(availableCount === 1
                ? `SN ${serial} sudah dipilih.`
                : `SN ${serial} cuma tersedia ${availableCount} di warehouse ini, sudah terpilih semua.`, 'error');
            return false;
        }

        decreaseSerialSelection.push(serial);
        setDecreaseFeedback(`${serial} dipilih (${decreaseSerialSelection.length}/${qty || '?'})`, 'success');
        renderDecreaseSerialSelection();

        return true;
    }

    function removeDecreaseSerialAt(index) {
        decreaseSerialSelection.splice(index, 1);
        setDecreaseFeedback('');
        renderDecreaseSerialSelection();
    }

    function escapeAdjustmentText(value) {
        const div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML;
    }

    function renderDecreaseSerialSelection() {
        const chipsBox = document.getElementById('item_decrease_chips');
        const availableBox = document.getElementById('item_decrease_available');
        if (!chipsBox || !availableBox) return;

        const product = currentAdjustmentProduct();
        const qty = currentAdjustmentQty();

        chipsBox.innerHTML = decreaseSerialSelection.length
            ? decreaseSerialSelection.map((serial, index) => `
                <span style="display: inline-flex; align-items: center; gap: 6px; font-family: monospace; font-size: 0.8rem; background: #e0e7ff; color: #1e3a8a; border-radius: 999px; padding: 2px 4px 2px 10px; margin: 2px 4px 2px 0;">
                    ${escapeAdjustmentText(serial)}
                    <button type="button" title="Hapus SN ini"
                        style="border: none; background: #c7d2fe; color: #1e3a8a; border-radius: 999px; width: 18px; height: 18px; line-height: 1; font-size: 0.75rem; cursor: pointer;"
                        onclick="removeDecreaseSerialAt(${index})">&times;</button>
                </span>
            `).join('')
            : '<span class="text-muted" style="font-style: italic; font-size: 0.8rem;">belum ada SN dipilih</span>';

        const counts = availableSerialCounts(product);
        const filter = decreaseSerialFilter.trim().toLowerCase();
        const codes = [...counts.keys()]
            .filter(code => !filter || code.toLowerCase().includes(filter))
            .sort();

        if (!codes.length) {
            availableBox.innerHTML = `<div class="text-muted" style="font-style: italic; font-size: 0.8rem;">${
                filter ? 'Tidak ada SN yang cocok dengan pencarian.' : 'Tidak ada SN ready untuk produk ini di warehouse.'
            }</div>`;
        } else {
            availableBox.innerHTML = codes.map(code => {
                const total = counts.get(code) || 0;
                const chosen = decreaseSerialSelection.filter(serial => serial === code).length;
                const left = total - chosen;

                return `
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 3px 0; font-size: 0.82rem; ${left <= 0 ? 'opacity: 0.45;' : ''}">
                        <span style="font-family: monospace; color: #1e3a8a;">${escapeAdjustmentText(code)}</span>
                        <span style="display: flex; align-items: center; gap: 8px; white-space: nowrap;">
                            ${total > 1 ? `<span class="text-muted" style="font-size: 0.75rem;">sisa ${left}/${total}</span>` : ''}
                            <button type="button" class="btn btn-sm btn-outline-secondary" style="padding: 0 8px; font-size: 0.75rem;"
                                ${left <= 0 ? 'disabled' : ''}
                                onclick="addDecreaseSerial('${escapeAdjustmentText(code).replace(/'/g, "\\'")}')">+</button>
                        </span>
                    </div>
                `;
            }).join('');
        }

        const help = document.getElementById('item_serial_help');
        if (help && document.getElementById('item_type').value === 'decrease') {
            help.textContent = `Scan atau ketik SN yang dikeluarkan. Terpilih ${decreaseSerialSelection.length} dari ${qty || 0} SN.`;
        }
    }

    function resetDecreaseSerialSelection() {
        decreaseSerialSelection = [];
        decreaseSerialFilter = '';

        const filterInput = document.getElementById('item_decrease_filter');
        if (filterInput) filterInput.value = '';

        const scanInput = document.getElementById('item_decrease_scan_input');
        if (scanInput) scanInput.value = '';

        setDecreaseFeedback('');
    }

    function updateSerialNumberInput() {
        const product = stockAdjustmentProducts[document.getElementById('item_product_id').value];
        const type = document.getElementById('item_type').value;
        const qty = parseInt(document.getElementById('item_qty').value || '0', 10);
        const wrapper = document.getElementById('item_serial_wrapper');
        const increaseGroup = document.getElementById('item_serial_increase_group');
        const decreaseGroup = document.getElementById('item_serial_decrease_group');
        const scanRow = document.getElementById('item_serial_scan_row');
        const label = document.getElementById('item_serial_label');
        const help = document.getElementById('item_serial_help');

        increaseGroup.style.display = 'none';
        decreaseGroup.style.display = 'none';
        scanRow.style.display = 'none';
        wrapper.style.display = 'none';
        help.textContent = '';
        stopStockAdjustmentQRScanner();

        if (!product || !product.requires_serial_number) {
            return;
        }

        wrapper.style.display = 'block';
        scanRow.style.display = 'block';
        label.textContent = type === 'increase'
            ? `Serial Numbers Baru (${qty || 0} SN wajib)`
            : `Serial Numbers yang Dikeluarkan (${qty || 0} SN wajib)`;

        if (type === 'increase') {
            increaseGroup.style.display = 'block';
            // UAT 18 Nov: dulu selalu "SN unit" padahal refill/non-unit juga lewat sini (batch SN boleh berulang).
            help.textContent = product.requires_unique_serial_number
                ? 'Untuk increase, masukkan Serial Number unit tambahan yang belum pernah terdaftar. Pisahkan dengan baris baru, koma, atau spasi, atau klik Scan untuk scan QR code.'
                : 'Untuk increase, masukkan Serial Number (batch) tambahan. Pisahkan dengan baris baru, koma, atau spasi, atau klik Scan untuk scan QR code.';
            return;
        }

        decreaseGroup.style.display = 'block';
        renderDecreaseSerialSelection();
    }

    function submitAddItem(e) {
        e.preventDefault();
        const product = stockAdjustmentProducts[document.getElementById('item_product_id').value];
        const type = document.getElementById('item_type').value;
        const qty = parseInt(document.getElementById('item_qty').value || '0', 10);
        const serialNumbers = product?.requires_serial_number
            ? (type === 'decrease' ? getSelectedDecreaseSerialNumbers() : parseSerialNumbers(document.getElementById('item_serial_numbers').value))
            : [];

        if (product?.requires_serial_number && serialNumbers.length !== qty) {
            showErrorDialog('Gagal', `Produk ini wajib ${qty} serial number. Saat ini terisi ${serialNumbers.length}.`);
            return;
        }
        
        const data = {
            master_product_id: document.getElementById('item_product_id').value,
            adjustment_type: type,
            adjustment_qty: qty,
            notes: document.getElementById('item_notes').value,
            serial_numbers: serialNumbers
        };
        const url = editingItemId
            ? `/warehouse/stock-adjustments/items/${editingItemId}`
            : `/warehouse/stock-adjustments/${adjustmentId}/add-item`;

        fetch(url, {
            method: editingItemId ? 'PUT' : 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify(data)
        })
        .then(r => r.json())
        .then(res => {
            if(res.status === 'success') location.reload();
            else showErrorDialog('Gagal', res.message);
        });
    }

    function submitReject(e) {
        e.preventDefault();
        const notes = document.getElementById('reject_notes').value;

        fetch(`/warehouse/stock-adjustments/${adjustmentId}/reject`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: JSON.stringify({ notes: notes })
        })
        .then(r => r.json())
        .then(res => {
            if(res.status === 'success') location.reload();
            else showErrorDialog('Gagal', res.message);
        });
    }

    // Changing product or type invalidates whatever was picked; changing qty must not,
    // or the selection would be wiped while the operator types the number.
    document.getElementById('item_product_id')?.addEventListener('change', () => {
        resetDecreaseSerialSelection();
        updateSerialNumberInput();
    });
    document.getElementById('item_type')?.addEventListener('change', () => {
        resetDecreaseSerialSelection();
        updateSerialNumberInput();
    });
    document.getElementById('item_qty')?.addEventListener('input', updateSerialNumberInput);

    // Enter in the scan box adds the SN instead of submitting the whole item form.
    document.getElementById('item_decrease_scan_input')?.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            addDecreaseSerialFromInput();
        }
    });

    function deleteItem(itemId) {
        showConfirmDialog(
            'Hapus Item?',
            'Item ini akan dihapus dari stock adjustment.',
            'Ya, hapus',
            'Batal'
        ).then((confirmed) => {
            if (!confirmed) return;

            fetch(`/warehouse/stock-adjustments/items/${itemId}`, {
                method: 'DELETE',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                }
            })
            .then(r => r.json())
            .then(res => {
                if(res.status === 'success') location.reload();
                else showErrorDialog('Gagal', res.message);
            });
        });
    }
</script>
@endpush
