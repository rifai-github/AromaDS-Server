<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\CustomerCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Menu "Master Customer Category" (route & izin tetap system.customer-types / marketing.customer-types
 * supaya pengaturan role tidak berubah).
 *
 * Tim 1 Des 2026: menu ini dulu mengelola tabel customer_types (PT, UD, CV, test) yang sudah tidak
 * dipakai, sedangkan pilihan Category di form customer (Hotel, Mall, Restaurant, ...) diambil dari
 * customer_categories (Customer::customerCategory(), sejak UAT 17 Nov) dan tidak punya menu.
 * Kini menu ini mengelola customer_categories.
 */
class CustomerTypeController extends Controller
{
    public function index()
    {
        $customerTypes = CustomerCategory::with(['createdBy', 'updatedBy'])
            ->withCount('customers')
            ->orderBy('name')
            ->get();

        return view('system.customer-types.index', compact('customerTypes'));
    }

    public function create()
    {
        return view('system.customer-types.create');
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), $this->rules());

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        CustomerCategory::create([
            'name' => trim($request->input('name')),
            'description' => $request->input('description'),
            'is_active' => $request->boolean('is_active', true),
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]);

        return redirect()->route('system.customer-types.index')
            ->with('success', 'Customer category berhasil dibuat.');
    }

    public function show(CustomerCategory $customerType)
    {
        $customerType->loadCount('customers');

        return view('system.customer-types.show', compact('customerType'));
    }

    /** Daftar category aktif (JSON). */
    public function getCustomerTypes()
    {
        $customerTypes = CustomerCategory::active()->orderBy('name')->get(['id', 'name', 'description', 'is_active']);

        return response()->json([
            'status' => 'success',
            'data' => $customerTypes,
        ]);
    }

    public function edit(CustomerCategory $customerType)
    {
        return view('system.customer-types.edit', compact('customerType'));
    }

    public function update(Request $request, CustomerCategory $customerType)
    {
        $validator = Validator::make($request->all(), $this->rules($customerType->id));

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        $customerType->update([
            'name' => trim($request->input('name')),
            'description' => $request->input('description'),
            'is_active' => $request->boolean('is_active', (bool) $customerType->is_active),
            'updated_by' => Auth::id(),
        ]);

        return redirect()->route('system.customer-types.index')
            ->with('success', 'Customer category berhasil diperbarui.');
    }

    public function destroy(CustomerCategory $customerType)
    {
        // Category yang masih dipakai customer tidak dihapus (customer akan kehilangan kategorinya);
        // nonaktifkan saja supaya tidak muncul lagi di pilihan.
        $used = $customerType->customers()->count();
        if ($used > 0) {
            return redirect()->route('system.customer-types.index')
                ->with('error', "Category \"{$customerType->name}\" masih dipakai {$used} customer. Nonaktifkan saja (Edit → Status Nonaktif) supaya tidak muncul di pilihan.");
        }

        $customerType->delete();

        return redirect()->route('system.customer-types.index')
            ->with('success', 'Customer category berhasil dihapus.');
    }

    private function rules(?int $ignoreId = null): array
    {
        $unique = Rule::unique('customer_categories', 'name')->whereNull('deleted_at');
        if ($ignoreId) {
            $unique->ignore($ignoreId);
        }

        return [
            'name' => ['required', 'string', 'max:255', $unique],
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ];
    }
}
