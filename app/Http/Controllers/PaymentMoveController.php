<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentReversalException;
use App\Http\Middleware\RequiresPermission;
use App\Services\BankStatement\BankStatementManualMatchService;
use App\Services\PaymentMoveService;
use App\Services\PaymentRecallService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Moving a payment that was paid in to the wrong unit, from the Payment Allocations page. The landlord, property and unit lookups are
 * the ones used to match a bank statement line by hand.
 */
class PaymentMoveController extends Controller implements HasMiddleware
{
    private PaymentMoveService $moves;

    private BankStatementManualMatchService $picker;

    /**
     * Inject the move and the lookups.
     */
    public function __construct(PaymentMoveService $moves, BankStatementManualMatchService $picker) {
        $this->moves = $moves;
        $this->picker = $picker;
    }

    /**
     * Moving is open to those who may recall a payment.
     */
    public static function middleware(): array {
        return [new Middleware(RequiresPermission::make(PaymentRecallService::PERMISSION))];
    }

    /**
     * Move the payment to the chosen unit and tenant.
     */
    public function store(Request $request, int $payment) {
        $data = $request->validate(
            ['unit_id' => 'required|integer', 'lease_id' => 'required|integer', 'reason' => 'required|string|max:500'],
            ['unit_id.required' => 'Choose the unit.', 'lease_id.required' => 'Choose the unit and tenant.']
        );

        try {
            $move = $this->moves->move($payment, (int) $data['unit_id'], (int) $data['lease_id'], $data['reason'], (int) Auth::id());
        } catch (PaymentReversalException $e) {
            return $this->backToPayment($payment)->withInput()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            Log::error('Payment move failed', ['payment_id' => $payment, 'lease_id' => $data['lease_id'], 'error' => $e->getMessage()]);

            return $this->backToPayment($payment)->withInput()->with('error', 'The payment could not be moved. Nothing was changed.');
        }

        $message = 'Payment moved to ' . $move->to_unit . '. Reference ' . $move->reference . '. KES ' . number_format($move->allocated, 2) . ' put on invoices, KES ' . number_format($move->amount - $move->allocated, 2) . ' free.';

        return $this->backToPayment($payment)->with('success', $message);
    }

    /**
     * The landlords, found by the text typed (AJAX).
     */
    public function clients(Request $request) {
        return response()->json($this->picker->clients($this->term($request)));
    }

    /**
     * The properties of the chosen landlord (AJAX).
     */
    public function properties(Request $request) {
        return response()->json($this->picker->properties((int) $request->input('client_id'), $this->term($request)));
    }

    /**
     * The leases of the chosen property, each a unit with its tenant; ended ones too when asked (AJAX).
     */
    public function leases(Request $request) {
        return response()->json($this->picker->leases((int) $request->input('property_id'), $this->term($request), $request->boolean('include_ended')));
    }

    /**
     * Back to the Payment Allocations page with this payment chosen.
     */
    private function backToPayment(int $payment): RedirectResponse {
        return redirect()->route('payment.allocations.page', ['payment' => $payment]);
    }

    /**
     * The text typed in a search box, kept to a sensible length.
     */
    private function term(Request $request): string {
        return mb_substr((string) $request->input('q', ''), 0, 100);
    }
}
