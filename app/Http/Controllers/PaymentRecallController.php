<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentReversalException;
use App\Http\Middleware\RequiresPermission;
use App\Services\PaymentMoveService;
use App\Services\PaymentRecallService;
use App\Services\UnappliedPaymentService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * The page for one payment, where it is recalled from its invoices, and the allocation by hand of the Payment
 * Allocations page, which also offers to move a payment to another unit.
 */
class PaymentRecallController extends Controller implements HasMiddleware
{
    private PaymentRecallService $recalls;

    private UnappliedPaymentService $unapplied;

    private PaymentMoveService $moves;

    /**
     * Inject the recall, the allocation by hand and the move.
     */
    public function __construct(PaymentRecallService $recalls, UnappliedPaymentService $unapplied, PaymentMoveService $moves) {
        $this->recalls = $recalls;
        $this->unapplied = $unapplied;
        $this->moves = $moves;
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
     * The page for one payment: recalling it while it is on invoices, the way to Payment Allocations when it has money
     * free, and what has been done to it before.
     */
    public function show(int $payment) {
        $details = $this->moves->preview($payment);
        abort_unless($details, 404, 'That payment does not exist.');

        return view('property.payments.recall', [
            'payment' => $details,
            'preview' => $this->recalls->previewPayment($payment),
            'awaitsAllocation' => $this->unapplied->awaits($payment),
            'recalls' => $this->recalls->history($payment),
            'moves' => $this->moves->history($payment),
        ]);
    }

    /**
     * Recall the payment from every invoice it paid.
     */
    public function store(Request $request, int $payment) {
        $data = $request->validate(['reason' => 'required|string|max:500']);

        try {
            $records = $this->recalls->recallPayment($payment, $data['reason'], (int) Auth::id());
        } catch (PaymentReversalException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Payment recall failed', ['payment_id' => $payment, 'error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'The payment could not be recalled. Nothing was changed.');
        }

        return redirect()->route('tenant.payments.recall', $payment)->with('success', 'Payment recalled. Reference ' . $records->pluck('reference')->implode(', ') . '.');
    }

    /**
     * The payments that still have money to allocate (AJAX).
     */
    public function payments() {
        return response()->json(['payments' => $this->unapplied->payments()]);
    }

    /**
     * The open invoices one payment can be put on, and, for those who may move a payment, why it cannot go to another
     * unit; no reason means it can (AJAX).
     */
    public function invoices(int $payment) {
        try {
            $invoices = $this->unapplied->invoices($payment);
        } catch (PaymentReversalException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $mayMove = Auth::user()?->isAbleTo(PaymentRecallService::PERMISSION) && $this->moves->installed();

        return response()->json(['invoices' => $invoices, 'move' => $mayMove ? ['refusals' => $this->moves->refusals($payment)] : null]);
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
