<?php

namespace App\Http\Controllers;

use App\Exceptions\ClientAccountException;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\PaymentVoucherHeader;
use App\Services\ApprovalService;
use App\Services\ErrorDispatcher;
use App\Services\VoucherPrintService;

class ChequePrintingController extends Controller
{
    private const PRINT_DENIED = 'Your role cannot print cheques or submit vouchers. Ask your administrator to check the Update permission under Print Cheques.';

    protected VoucherPrintService $voucherPrints;

    /**
     * Inject the service that works out what the printed voucher shows.
     */
    public function __construct(VoucherPrintService $voucherPrints) {
        $this->voucherPrints = $voucherPrints;
    }

    /**
     * List all unprinted vouchers pending cheque printing.
     */
    public function index()
    {
        try {
            return view('finance.cheques.printing');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading cheque printing page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load cheque printing page');
        }
    }

    /**
     * AJAX: fetch unprinted vouchers for DataTable. Pending ones from the last 3 days, and Approved ones from the last
     * 30 days, because a cheque is normally printed once its voucher is approved.
     */
    public function getData()
    {
        try {
            $pendingCutoff = now()->subDays(3)->startOfDay();
            $approvedCutoff = now()->subDays(30)->startOfDay();

            $vouchers = PaymentVoucherHeader::where('is_printed', 0)
                ->where('is_deleted', 0)
                ->where(function ($query) use ($pendingCutoff, $approvedCutoff) {
                    $query->where(function ($pending) use ($pendingCutoff) {
                        $pending->where('voucher_status', 'Pending')->where('created_at', '>=', $pendingCutoff);
                    })->orWhere(function ($approved) use ($approvedCutoff) {
                        $approved->where('voucher_status', 'Approved')->where('created_at', '>=', $approvedCutoff);
                    });
                })
                ->orderByDesc('id')
                ->get();

            $data = $vouchers->map(function ($v) {
                return [
                    'id'             => $v->id,
                    'encrypted_id'   => encrypt($v->id),
                    'voucher_number' => $v->voucher_number,
                    'voucher_date'   => $v->voucher_date?->format('d/m/Y') ?? '-',
                    'vendor_name'    => $v->vendor_name ?? '-',
                    'vendor_type'    => $v->vendor_type ?? '-',
                    'debit_amount'   => number_format($v->debit_amount ?? 0, 2),
                    'cheque_number'  => $v->cheque_number ?? '-',
                    'prepared_by'    => $v->prepared_by ?? '-',
                    'voucher_status' => $v->voucher_status ?? 'Pending',
                    'is_printed'     => $v->is_printed,
                ];
            });

            return response()->json(['success' => true, 'data' => $data]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching unprinted vouchers: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to fetch data'], 500);
        }
    }

    /**
     * Show cheque printing details for a single voucher.
     */
    public function show(string $encryptedId)
    {
        try {
            $id      = decrypt($encryptedId);
            $voucher = PaymentVoucherHeader::findOrFail($id);
            if ($issue = $voucher->lineOwnershipIssue()) {
                return redirect()->route('cheque.printing.index')->with('error', $issue);
            }
            $lines = $voucher->lines()
                ->orderBy('id')
                ->get();

            $approvalRequest = $voucher->approvalRequest();
            $printBlocker = null;
            try {
                $voucher->assertLineTotals();
            } catch (ClientAccountException $e) {
                $printBlocker = $e->getMessage();
            }

            return view('finance.cheques.printing-details', compact('voucher', 'lines', 'approvalRequest', 'printBlocker'));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading cheque printing details: ' . $e->getMessage());
            return redirect()->route('cheque.printing.index')->with('error', 'Failed to load voucher details');
        }
    }

    /**
     * Mark voucher as printed and optionally send to approval.
     */
    public function markPrinted(Request $request, string $encryptedId)
    {
        if (!Auth::user()->isAbleTo(PaymentVoucherHeader::PRINT_PERMISSION)) {
            return response()->json(['success' => false, 'message' => self::PRINT_DENIED], 403);
        }

        try {
            $id = decrypt($encryptedId);
            $sendToApproval = $request->boolean('send_to_approval');
            DB::transaction(function () use ($id, $sendToApproval) {
                $voucher = PaymentVoucherHeader::whereKey($id)->lockForUpdate()->firstOrFail();
                $voucher->assertLineTotals();
                if ($sendToApproval) {
                    $this->initiateApproval($voucher);
                }
                $voucher->update(['is_printed' => 1]);
            });

            return response()->json([
                'success'           => true,
                'message'           => 'Voucher marked as printed' . ($sendToApproval ? ' and sent for approval' : ''),
                'approval_initiated' => $sendToApproval,
            ]);
        } catch (ClientAccountException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error marking voucher as printed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to update voucher'], 500);
        }
    }

    /**
     * Submit voucher to approval workflow regardless of print status.
     */
    public function submitToApproval(string $encryptedId)
    {
        if (!Auth::user()->isAbleTo(PaymentVoucherHeader::PRINT_PERMISSION)) {
            return response()->json(['success' => false, 'message' => self::PRINT_DENIED], 403);
        }

        try {
            $id      = decrypt($encryptedId);
            $voucher = PaymentVoucherHeader::findOrFail($id);

            $this->initiateApproval($voucher);

            return response()->json([
                'success' => true,
                'message' => 'Voucher submitted for approval successfully',
            ]);
        } catch (ClientAccountException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error submitting voucher to approval: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to submit for approval'], 500);
        }
    }

    private function initiateApproval(PaymentVoucherHeader $voucher): void
    {
        if (!app(ApprovalService::class)->initiateApproval('voucher', $voucher->id, 'voucher_approval', Auth::id())) {
            throw new ClientAccountException('Submission stopped. Ask your administrator to activate Voucher Approval in Accounting Approvals and assign an active approver at level 1. Then retry this voucher.');
        }
    }

    /**
     * Render a printable Payment Voucher document.
     */
    public function printVoucher(string $encryptedId)
    {
        abort_unless(Auth::user()->isAbleTo(PaymentVoucherHeader::PRINT_PERMISSION), 403, self::PRINT_DENIED);

        try {
            $id      = decrypt($encryptedId);
            $voucher = PaymentVoucherHeader::findOrFail($id);
            if ($issue = $voucher->lineOwnershipIssue()) {
                return redirect()->back()->with('error', $issue);
            }
            $print = $this->voucherPrints->forVoucher($voucher);

            return view('finance.cheques.print-voucher', compact('voucher', 'print'));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error printing voucher: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to generate printable voucher');
        }
    }

    /**
     * Render a printable Cheque document and mark the voucher as printed.
     */
    public function printCheque(string $encryptedId)
    {
        abort_unless(Auth::user()->isAbleTo(PaymentVoucherHeader::PRINT_PERMISSION), 403, self::PRINT_DENIED);

        try {
            $id = decrypt($encryptedId);
            [$voucher, $entries] = DB::transaction(function () use ($id) {
                $voucher = PaymentVoucherHeader::whereKey($id)->lockForUpdate()->firstOrFail();
                $voucher->assertLineTotals();
                $entries = $voucher->lines()->orderBy('id')->get();
                if (!$voucher->is_printed) {
                    $voucher->update(['is_printed' => 1]);
                }

                return [$voucher, $entries];
            });

            $cheques = $entries->map(function ($line) {
                return [
                    'line'            => $line,
                    'amount_in_words' => $this->numberToWords($line->amount ?? 0),
                ];
            });

            return view('finance.cheques.print-cheque', compact('voucher', 'cheques'));
        } catch (ClientAccountException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error printing cheque: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to generate printable cheque');
        }
    }

    /**
     * Convert a numeric amount into words (e.g. "Two Million Kenya Shillings Only").
     */
    private function numberToWords(float $amount): string
    {
        $amount = round($amount, 2);
        $whole  = (int) floor($amount);
        $cents  = (int) round(($amount - $whole) * 100);

        $result = ($whole === 0 ? 'Zero' : $this->convertWholeNumber($whole)) . ' Kenya Shillings';

        if ($cents > 0) {
            $result .= ' and ' . $this->convertWholeNumber($cents) . ' Cents';
        }

        return $result . ' Only';
    }

    private function convertWholeNumber(int $number): string
    {
        if ($number === 0) {
            return '';
        }

        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
                'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
                'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        $words = '';

        foreach ([1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand'] as $value => $label) {
            if ($number >= $value) {
                $words .= $this->convertWholeNumber((int) floor($number / $value)) . ' ' . $label . ' ';
                $number %= $value;
            }
        }

        if ($number >= 100) {
            $words .= $ones[(int) floor($number / 100)] . ' Hundred ';
            $number %= 100;
        }

        if ($number >= 20) {
            $words .= $tens[(int) floor($number / 10)];
            if ($number % 10 > 0) {
                $words .= '-' . $ones[$number % 10];
            }
        } elseif ($number > 0) {
            $words .= $ones[$number];
        }

        return trim($words);
    }
}
