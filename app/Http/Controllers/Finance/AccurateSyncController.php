<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Finance\Invoice;
use App\Services\Accurate\AccurateInvoiceSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class AccurateSyncController extends Controller
{
    /** "Kirim ulang ke Accurate" button on the invoice page: queue and send now. */
    public function resend(Invoice $invoice, AccurateInvoiceSyncService $service): JsonResponse
    {
        if (! AccurateInvoiceSyncService::pushActive()) {
            return response()->json(['success' => false, 'message' => 'Integrasi Accurate belum diaktifkan.'], 422);
        }

        $sendable = [Invoice::STATUS_APPROVED, Invoice::STATUS_TAX_APPROVED, Invoice::STATUS_SENT, Invoice::STATUS_PAID, Invoice::STATUS_OVERDUE];
        if (! in_array($invoice->invoice_status, $sendable, true)) {
            return response()->json(['success' => false, 'message' => 'Hanya invoice yang sudah Approved yang bisa dikirim ke Accurate.'], 422);
        }

        if (AccurateInvoiceSyncService::waitingForFaktur($invoice)) {
            return response()->json(['success' => false, 'message' => 'Invoice ber-PPN baru bisa dikirim ke Accurate setelah Faktur Pajak CoreTax ter-import.'], 422);
        }

        if ($invoice->isSettledByDp()) {
            return response()->json(['success' => false, 'message' => 'Invoice CI yang sudah tertutup DP tidak dikirim ke Accurate; yang dikirim invoice DP-nya.'], 422);
        }

        $sync = $service->enqueue($invoice, Auth::id(), true);
        $result = $service->push($sync);
        $sync->refresh();

        return response()->json([
            'success' => $result === 'sent',
            'message' => $result === 'sent'
                ? 'Invoice terkirim ke Accurate (no. '.($sync->accurate_number ?: '-').').'
                : 'Gagal kirim ke Accurate: '.($sync->last_error ?: $result),
            'status' => $sync->status,
        ], $result === 'sent' ? 200 : 422);
    }
}
