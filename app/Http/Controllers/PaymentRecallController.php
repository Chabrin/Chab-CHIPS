<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentReversalException;
use App\Http\Middleware\RequiresPermission;
use App\Services\PaymentRecallService;
use App\Services\UnappliedPaymentService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Recalling a payment from an invoice, and putting money that is free on a payment onto a chosen invoice.
 */
class PaymentRecallController extends Controller implements HasMiddleware
{
    private PaymentRecallService $recalls;

    private UnappliedPaymentService $unapplied;

    /**
     * Inject the recall and the allocation by hand.
     */
    public function __construct(PaymentRecallService $recalls, UnappliedPaymentService $unapplied) {
        $this->recalls = $recalls;
        $this->unapplied = $unapplied;
    }

    /**
     * Recalling needs the recall permission. Allocating is open to those who may match payments as well.
     */
    public static function middleware(): array {
        return [
            new Middleware(RequiresPermission::make(PaymentRecallService::PERMISSION), only: ['show', 'store']),
            new Middleware(RequiresPermission::make(['create_invoices', PaymentRecallService::PERMISSION]), only: ['payments', 'invoices', 'apply']),
        ];
    }

    /**
     * The page reviewing a recall before it is made, or showing what was done once it has been.
     */
    public function show(int $allocation) {
        if ($record = $this->recalls->find($allocation)) {
            return view('property.payments.recall', ['record' => $record, 'preview' => null]);
        }

        $preview = $this->recalls->preview($allocation);
        abort_if($preview === null, 404, 'That payment is no longer on that invoice.');

        return view('property.payments.recall', ['record' => null, 'preview' => $preview]);
    }

    /**
     * Recall the payment from the invoice.
     */
    public function store(Request $request, int $allocation) {
        $data = $request->validate(['reason' => 'required|string|max:500']);

        try {
            $record = $this->recalls->recall($allocation, $data['reason'], (int) Auth::id());
        } catch (PaymentReversalException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Payment recall failed', ['allocation_id' => $allocation, 'error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'The payment could not be recalled. Nothing was changed.');
        }

        return redirect()->route('tenant.payments.recall', $allocation)->with('success', 'Payment recalled. Reference ' . $record->reference . '.');
    }

    /**
     * The payments that still have money to allocate (AJAX).
     */
    public function payments() {
        return response()->json(['payments' => $this->unapplied->payments()]);
    }

    /**
     * The open invoices one payment can be put on (AJAX).
     */
    public function invoices(int $payment) {
        try {
            return response()->json(['invoices' => $this->unapplied->invoices($payment)]);
        } catch (PaymentReversalException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Put a payment on the chosen invoice (AJAX).
     */
    public function apply(Request $request, int $payment) {
        $data = $request->validate(['invoice_id' => 'required|integer']);

        try {
            $amount = $this->unapplied->apply($payment, (int) $data['invoice_id']);
        } catch (PaymentReversalException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Log::error('Allocation by hand failed', ['payment_id' => $payment, 'invoice_id' => $data['invoice_id'], 'error' => $e->getMessage()]);

            return response()->json(['message' => 'The payment could not be allocated. Nothing was changed.'], 500);
        }

        return response()->json(['message' => 'KES ' . number_format($amount, 2) . ' allocated to the invoice.']);
    }
}
