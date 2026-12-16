<?php

namespace App\Http\Controllers;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Services\ErrorDispatcher;
use App\Models\PaymentVoucherHeader;
use App\Models\PaymentVoucherLine;
use App\Models\ChartAccount;
use App\Models\InvoiceableItem;
use App\Models\CompanyBankAccount;
use App\Models\ReturnSummary;
use App\Models\Client;
use App\Models\ChequeLeaf;
use App\Services\ChequeBookService;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestLog;
use App\Services\ClientLedgerService;
use App\Services\ReturnVoucherBreakdownService;
use App\Services\VoucherCancellationService;
use App\Services\PaidOwnerReturnCorrectionService;
use App\Services\ReturnBankChargeService;
use App\Services\ReturnReconciliationService;
use App\Exceptions\ClientAccountException;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use App\Traits\ChecksMenuAccess;

class PaymentVouchersController extends Controller
{
    use ChecksMenuAccess;

    protected VoucherCancellationService $cancellation;
    protected ReturnVoucherBreakdownService $breakdown;
    protected ClientLedgerService $ledger;
    protected ReturnBankChargeService $bankCharges;
    protected ReturnReconciliationService $reconciliation;

    /**
     * Inject the services behind cancelling a voucher, explaining a return's amount, viewing a landlord's account, taking the
     * banking services charge and checking a return has been reconciled.
     */
    public function __construct(VoucherCancellationService $cancellation, ReturnVoucherBreakdownService $breakdown, ClientLedgerService $ledger, ReturnBankChargeService $bankCharges, ReturnReconciliationService $reconciliation) {
        $this->cancellation = $cancellation;
        $this->breakdown = $breakdown;
        $this->ledger = $ledger;
        $this->bankCharges = $bankCharges;
        $this->reconciliation = $reconciliation;
    }

    /**
     * Validate and consume a locked cheque leaf for a voucher line, marking it Used.
     * A cheque_number with no matching locked leaf is rejected outright — this is
     * what actually prevents an untracked/duplicate cheque number from being saved
     * (previously any typed cheque_number was accepted regardless of lock state).
     * Safe to call once per unique leaf even when several lines share the same
     * already-locked cheque (tracked via $usedLeafIds so it's only marked Used once).
     */
    private function consumeChequeLeaf(?string $chequeNumber, $leafId, ?string $lockToken, array &$usedLeafIds, string $usedFor): void
    {
        if (!$chequeNumber) {
            return;
        }

        if (!$leafId || !$lockToken) {
            throw ValidationException::withMessages([
                'cheque_number' => ['This cheque number is not linked to a locked cheque leaf. Pick a cheque from the cheque book instead of typing one in.'],
            ]);
        }

        $leafId = (int) $leafId;

        if (in_array($leafId, $usedLeafIds, true)) {
            return; // already marked Used earlier in this same request
        }

        $leaf = ChequeLeaf::find($leafId);
        if (!$leaf || $leaf->cheque_number !== $chequeNumber) {
            throw ValidationException::withMessages([
                'cheque_number' => ['The cheque number does not match the locked cheque leaf — it may have been edited after locking.'],
            ]);
        }

        try {
            app(ChequeBookService::class)->useCheque($leafId, $lockToken, Auth::id(), $usedFor);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['cheque_number' => [$e->getMessage()]]);
        }

        $usedLeafIds[] = $leafId;
    }

    /**
     * Display the payment vouchers listing page.
     */
    public function index()
    {
        try {
            $currentYear  = (int) date('Y');
            $currentMonth = (int) date('m');
            $years        = range($currentYear, $currentYear - 4);

            return view('finance.vouchers.index', compact('currentYear', 'currentMonth', 'years'));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading vouchers page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load payment vouchers page');
        }
    }

    /**
     * Show the create payment voucher form.
     */
    public function create()
    {
        try {
            $currentYear  = (int) date('Y');
            $currentMonth = (int) date('m');
            $years        = range($currentYear, $currentYear - 4);

            $invoiceableItems = InvoiceableItem::orderBy('item_name')
                ->where(function ($q) {
                    $q->whereNull('feature')->orWhere('feature', '!=', 'returns');
                })
                ->get(['id', 'item_name', 'billing_code']);

            $bankAccounts = CompanyBankAccount::with('bank')
                ->where('current_status_id', 1)
                ->orderBy('account_name')
                ->get(['id', 'account_name', 'account_number', 'bank_id']);

            $narrations = \App\Services\VoucherNarrations::LIST;

            return view('finance.vouchers.create', compact(
                'currentYear', 'currentMonth', 'years',
                'invoiceableItems', 'bankAccounts', 'narrations'
            ));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading create voucher page: ' . $e->getMessage());
            return redirect()->route('payment.vouchers.index')->with('error', 'Failed to load create voucher page');
        }
    }

    /**
     * Get vouchers data for DataTable (AJAX).
     */
    public function getVouchersData(Request $request)
    {
        try {
            $year  = $request->input('year', date('Y'));
            $month = $request->input('month', date('m'));

            $vouchers = PaymentVoucherHeader::where('year', $year)
                ->where('month', $month)
                ->where('is_deleted', 0)
                ->orderByDesc('voucher_sequence')
                ->get();

            return response()->json([
                'success' => true,
                'count'   => $vouchers->count(),
                'data'    => $vouchers->map(function ($v) {
                    return [
                        'id'             => $v->id,
                        'encrypted_id'   => encrypt($v->id),
                        'voucher_number' => $v->voucher_number,
                        'voucher_date'   => $v->voucher_date?->format('d/m/Y') ?? '-',
                        'description'    => $v->description ?? '-',
                        'vendor_id'      => $v->vendor_id ?? '-',
                        'vendor_name'    => $v->vendor_name ?? '-',
                        'debit_amount'   => number_format($v->debit_amount ?? 0, 2),
                        'entry_count'    => $v->entry_count ?? 0,
                        'voucher_status' => $v->voucher_status ?? 'Pending',
                        'prepared_by'    => $v->prepared_by ?? '-',
                    ];
                }),
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching vouchers data: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to fetch vouchers data'], 500);
        }
    }

    /**
     * Show voucher details page.
     */
    public function show($encryptedId)
    {
        try {
            $id      = decrypt($encryptedId);
            $voucher = PaymentVoucherHeader::findOrFail($id);

            $canCancel = Auth::user()->isAbleTo('cancel_payment_vouchers');
            $cancelRefusal = $canCancel ? $this->cancellation->refusal($voucher) : null;
            $ownershipIssue = $voucher->lineOwnershipIssue();
            $returnLine = $ownershipIssue ? null : $voucher->lines()->where('voucher_type', 'client_returns')->first();
            $returnId = $returnLine ? (int) $returnLine->entry_number : null;

            // The reason an approver gave when they rejected it, or sent it back, so the person who prepared it can see why
            $lastDecision = null;
            $approval = $voucher->approvalRequest();
            $canEdit = Auth::user()->isAbleTo(PaymentVoucherHeader::CREATE_PERMISSION)
                && !$ownershipIssue && $voucher->canEdit(Auth::user(), $approval);
            $editableLines = $canEdit ? $voucher->lines()->orderBy('id')->get() : collect();
            $approvalBlocker = $ownershipIssue;
            if (!$ownershipIssue && $voucher->isPendingVoucher()) {
                try {
                    $voucher->assertLineTotals();
                } catch (ClientAccountException $e) {
                    $approvalBlocker = $e->getMessage();
                }
            }
            if ($approval) {
                $lastDecision = ApprovalRequestLog::where('approval_request_id', $approval->id)
                    ->whereIn('action', [ApprovalRequestLog::ACTION_REJECTED, ApprovalRequestLog::ACTION_CHANGES_REQUESTED, ApprovalRequestLog::ACTION_RETURNED])
                    ->orderByDesc('id')
                    ->first();
            }

            return view('finance.vouchers.details', compact('voucher', 'canCancel', 'cancelRefusal', 'returnId', 'lastDecision', 'approval', 'canEdit', 'editableLines', 'approvalBlocker', 'ownershipIssue'));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading voucher details: ' . $e->getMessage());
            return redirect()->route('payment.vouchers.index')->with('error', 'Failed to load voucher details');
        }
    }

    /**
     * Create a full voucher (header + all lines) in one transaction (AJAX, JSON body).
     */
    public function createFull(Request $request)
    {
        if (!Auth::user()->isAbleTo(PaymentVoucherHeader::CREATE_PERMISSION)) {
            return response()->json(['success' => false, 'message' => 'Your role cannot create or edit payment vouchers. Ask your administrator to check Create Payment Vouchers access.'], 403);
        }

        try {
            $validated = $request->validate([
                'vendor_type'               => ['required', 'string', Rule::in(['Landlord', 'Other'])],
                'vendor_id'                 => ['nullable', 'string', 'max:50'],
                'vendor_name'               => ['required', 'string', 'max:255'],
                'voucher_date'              => ['required', 'date'],
                'year'                      => ['required', 'integer', 'min:2000', 'max:2099'],
                'month'                     => ['required', 'integer', 'min:1', 'max:12'],
                'cheque_number'             => ['nullable', 'string', 'max:50'],
                'voucher_type'              => ['nullable', 'string', Rule::in(['general_voucher', 'internal_voucher'])],
                'lines'                     => ['required', 'array', 'min:1'],
                'lines.*.entry_description' => ['required', 'string', 'max:500'],
                'lines.*.entry_number'      => ['nullable', 'string', 'max:100'],
                'lines.*.amount'            => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
                'lines.*.account_number'    => ['nullable', 'string', 'max:100'],
                'lines.*.account_bank'      => ['nullable', 'string', 'max:255'],
                'lines.*.cheque_number'     => ['nullable', 'string', 'max:50'],
                'lines.*.cheque_leaf_id'    => ['nullable', 'integer'],
                'lines.*.cheque_lock_token' => ['nullable', 'string'],
            ], [
                'lines.required' => 'Add at least one entry before creating the voucher.',
                'lines.min'      => 'Add at least one entry before creating the voucher.',
            ]);

            $voucherType = $validated['voucher_type'] ?? 'general_voucher';

            $header = DB::transaction(function () use ($validated, $voucherType) {
                // The number is taken inside the transaction that saves the voucher, so two people cannot get the same one.
                [$nextSeq, $voucherNum] = PaymentVoucherHeader::nextReference($validated['year'], $validated['month']);

                $header = PaymentVoucherHeader::create([
                    'voucher_sequence' => $nextSeq,
                    'voucher_number'   => $voucherNum,
                    'year'             => $validated['year'],
                    'month'            => $validated['month'],
                    'voucher_date'     => $validated['voucher_date'],
                    'description'      => $validated['lines'][0]['entry_description'],
                    'vendor_id'        => $validated['vendor_id'] ?? null,
                    'vendor_name'      => $validated['vendor_name'],
                    'vendor_type'      => $validated['vendor_type'],
                    'debit_amount'     => 0,
                    'credit_amount'    => 0,
                    'entry_count'      => count($validated['lines']),
                    'voucher_status'   => 'Pending',
                    'is_deleted'       => 0,
                    'prepared_by'      => Auth::user()->name,
                    'prepared_by_user_id' => Auth::id(),
                    'is_printed'       => 0,
                ]);

                $usedLeafIds = [];
                foreach ($validated['lines'] as $line) {
                    $this->consumeChequeLeaf(
                        $line['cheque_number'] ?? null,
                        $line['cheque_leaf_id'] ?? null,
                        $line['cheque_lock_token'] ?? null,
                        $usedLeafIds,
                        'Voucher ' . $voucherNum
                    );

                    PaymentVoucherLine::create([
                        'entry_id'          => $header->id,
                        'voucher_number'    => $voucherNum,
                        'entry_number'      => $line['entry_number'] ?? null,
                        'entry_year'        => $validated['year'],
                        'entry_month'       => $validated['month'],
                        'account_number'    => $line['account_number'] ?? null,
                        'account_bank'      => $line['account_bank'] ?? null,
                        'cheque_number'     => $line['cheque_number'] ?? null,
                        'cheque_leaf_id'    => $line['cheque_leaf_id'] ?? null,
                        'voucher_type'      => $voucherType,
                        'entry_description' => $line['entry_description'],
                        'payee_name'        => $validated['vendor_name'],
                        'amount'            => $line['amount'],
                        'dr_cr'             => 'DR',
                        'is_approved'       => 'No',
                    ]);
                }

                $header->refreshLineTotals();

                return $header;
            });

            $voucherNum = $header->voucher_number;

            return response()->json([
                'success'        => true,
                'message'        => 'Voucher ' . $voucherNum . ' created successfully',
                'voucher_number' => $voucherNum,
                'encrypted_id'   => encrypt($header->id),
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'errors' => $e->errors()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error creating full voucher: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to create voucher'], 500);
        }
    }

    /**
     * Store a new payment voucher header (AJAX).
     */
    public function storeHeader(Request $request)
    {
        if (!Auth::user()->isAbleTo(PaymentVoucherHeader::CREATE_PERMISSION)) {
            return response()->json(['success' => false, 'message' => 'Your role cannot create or edit payment vouchers. Ask your administrator to check Create Payment Vouchers access.'], 403);
        }

        try {
            $validated = $request->validate([
                'vendor_type'  => ['required', 'string', Rule::in(['Landlord', 'Other'])],
                'vendor_id'    => ['nullable', 'string', 'max:50'],
                'vendor_name'  => ['required', 'string', 'max:255'],
                'description'  => ['required', 'string', 'max:500'],
                'voucher_date' => ['required', 'date'],
                'year'         => ['required', 'integer', 'min:2000', 'max:2099'],
                'month'        => ['required', 'integer', 'min:1', 'max:12'],
            ]);

            // The number is taken inside the transaction that saves the header, so two people cannot get the same one.
            $header = DB::transaction(function () use ($validated) {
                [$nextSeq, $voucherNumber] = PaymentVoucherHeader::nextReference($validated['year'], $validated['month']);

                return PaymentVoucherHeader::create([
                    'voucher_sequence' => $nextSeq,
                    'voucher_number' => $voucherNumber,
                    'year' => $validated['year'],
                    'month' => $validated['month'],
                    'voucher_date' => $validated['voucher_date'],
                    'description' => $validated['description'],
                    'vendor_id' => $validated['vendor_id'] ?? null,
                    'vendor_name' => $validated['vendor_name'],
                    'vendor_type' => $validated['vendor_type'],
                    'debit_amount' => 0,
                    'credit_amount' => 0,
                    'entry_count' => 0,
                    'voucher_status' => 'Pending',
                    'is_deleted' => 0,
                    'prepared_by' => Auth::user()->name,
                    'prepared_by_user_id' => Auth::id(),
                    'is_printed' => 0,
                ]);
            });

            return response()->json([
                'success'        => true,
                'message'        => 'Voucher header created successfully',
                'voucher_number' => $header->voucher_number,
                'encrypted_id'   => encrypt($header->id),
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'errors' => $e->errors()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error creating voucher header: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to create voucher header'], 500);
        }
    }

    /**
     * Add a line to a voucher (AJAX).
     */
    public function addLine(Request $request, $encryptedId)
    {
        if (!Auth::user()->isAbleTo(PaymentVoucherHeader::CREATE_PERMISSION)) {
            return response()->json(['success' => false, 'message' => 'Your role cannot create or edit payment vouchers. Ask your administrator to check Create Payment Vouchers access.'], 403);
        }

        try {
            $id = decrypt($encryptedId);
            $validated = $request->validate([
                'entry_description' => ['required', 'string', 'max:250'],
                'account_number'    => ['nullable', 'string', 'max:30'],
                'account_bank'      => ['nullable', 'string', 'max:45'],
                'cheque_number'     => ['nullable', 'string', 'max:50'],
                'cheque_leaf_id'    => ['nullable', 'integer'],
                'cheque_lock_token' => ['nullable', 'string'],
                'amount'            => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
                'gl_account'        => ['nullable', 'string', 'max:50'],
                'credit_account'    => ['nullable', 'string', 'max:50'],
            ]);

            $line = DB::transaction(function () use ($validated, $id) {
                $voucher = $this->lockEditableVoucher($id);
                $usedLeafIds = [];
                $this->consumeChequeLeaf(
                    $validated['cheque_number'] ?? null,
                    $validated['cheque_leaf_id'] ?? null,
                    $validated['cheque_lock_token'] ?? null,
                    $usedLeafIds,
                    'Voucher ' . $voucher->voucher_number
                );

                $maxEntry  = $voucher->lines()->max('entry_number') ?? 0;
                $nextEntry = $maxEntry + 1;

                $line = PaymentVoucherLine::create([
                    'entry_id'          => $voucher->id,
                    'voucher_number'    => $voucher->voucher_number,
                    'entry_number'      => $nextEntry,
                    'entry_year'        => $voucher->year,
                    'entry_month'       => $voucher->month,
                    'account_number'    => $validated['account_number'] ?? null,
                    'account_bank'      => $validated['account_bank'] ?? null,
                    'cheque_number'     => $validated['cheque_number'] ?? null,
                    'cheque_leaf_id'    => $validated['cheque_leaf_id'] ?? null,
                    'voucher_type'      => $voucher->lines()->value('voucher_type') ?? 'general_voucher',
                    'entry_description' => $validated['entry_description'],
                    'payee_name'        => mb_substr($voucher->vendor_name ?? '', 0, 50),
                    'amount'            => $validated['amount'],
                    'gl_account'        => $validated['gl_account'] ?? null,
                    'credit_account'    => $validated['credit_account'] ?? null,
                    'dr_cr'             => 'DR',
                    'is_approved'       => 'No',
                ]);

                $voucher->refreshLineTotals();

                return $line;
            });

            return response()->json([
                'success' => true,
                'message' => 'Line added successfully',
                'line'    => [
                    'id'                => $line->id,
                    'entry_number'      => $line->entry_number,
                    'entry_description' => $line->entry_description,
                    'account_number'    => $line->account_number ?? '-',
                    'cheque_number'     => $line->cheque_number ?? '-',
                    'amount'            => number_format($line->amount, 2),
                    'gl_account'        => $line->gl_account ?? '-',
                    'credit_account'    => $line->credit_account ?? '-',
                    'voucher_number'    => $line->voucher_number,
                ],
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'errors' => $e->errors()], 422);
        } catch (ClientAccountException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error adding voucher line: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add line'], 500);
        }
    }

    /**
     * Remove a voucher line (AJAX).
     */
    public function removeLine($lineId)
    {
        if (!Auth::user()->isAbleTo(PaymentVoucherHeader::CREATE_PERMISSION)) {
            return response()->json(['success' => false, 'message' => 'Your role cannot create or edit payment vouchers. Ask your administrator to check Create Payment Vouchers access.'], 403);
        }

        try {
            DB::transaction(function () use ($lineId) {
                $headers = PaymentVoucherLine::findOrFail($lineId)->header()->limit(2)->pluck('id');
                if ($headers->count() !== 1) {
                    throw new ClientAccountException('This payment line cannot be traced to a single voucher. Ask Finance to verify it.');
                }
                $voucher = $this->lockEditableVoucher($headers->first());
                $line = $voucher->lines()->findOrFail($lineId);
                if ($line->cheque_number) {
                    $otherLines = $voucher->lines()->whereKeyNot($line->id)->where('cheque_number', $line->cheque_number);
                    if (!$line->cheque_leaf_id || !$otherLines->where('cheque_leaf_id', $line->cheque_leaf_id)->exists()) {
                        throw new ClientAccountException('This is the last line for its cheque. Cancel the voucher and cheque to replace it.');
                    }
                }

                $line->delete();
                $voucher->refreshLineTotals();
            });

            return response()->json(['success' => true, 'message' => 'Line removed successfully']);
        } catch (ClientAccountException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error removing voucher line: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to remove line'], 500);
        }
    }

    public function updateLine(Request $request, $encryptedId, $lineId)
    {
        if (!Auth::user()->isAbleTo(PaymentVoucherHeader::CREATE_PERMISSION)) {
            return response()->json(['success' => false, 'message' => 'Your role cannot create or edit payment vouchers. Ask your administrator to check Create Payment Vouchers access.'], 403);
        }

        try {
            $id = decrypt($encryptedId);
            $validated = $request->validate([
                'entry_description' => ['required', 'string', 'max:250'],
                'account_number' => ['present', 'nullable', 'string', 'max:30'],
                'account_bank' => ['present', 'nullable', 'string', 'max:45'],
                'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            ]);

            DB::transaction(function () use ($id, $lineId, $validated) {
                $voucher = $this->lockEditableVoucher($id);
                $voucher->lines()->findOrFail($lineId)->update($validated);
                $voucher->refreshLineTotals();
            });

            return response()->json(['success' => true, 'message' => 'Line updated successfully']);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'errors' => $e->errors(), 'message' => $e->getMessage()], 422);
        } catch (ClientAccountException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function updatePayee(Request $request, $encryptedId)
    {
        if (!Auth::user()->isAbleTo(PaymentVoucherHeader::CREATE_PERMISSION)) {
            return response()->json(['success' => false, 'message' => 'Your role cannot create or edit payment vouchers. Ask your administrator to check Create Payment Vouchers access.'], 403);
        }

        try {
            $id = decrypt($encryptedId);
            $validated = $request->validate(['vendor_name' => ['required', 'string', 'max:50']]);
            DB::transaction(function () use ($id, $validated) {
                $voucher = $this->lockEditableVoucher($id);
                if (!$voucher->hasEditablePayee()) {
                    throw new ClientAccountException('This payee is linked to a record. Cancel and recreate the voucher to change the payee.');
                }

                $voucher->update($validated);
                $voucher->lines()->update(['payee_name' => $validated['vendor_name']]);
            });

            return response()->json(['success' => true, 'message' => 'Payee updated successfully']);
        } catch (ValidationException | ClientAccountException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    private function lockEditableVoucher(int $id): PaymentVoucherHeader
    {
        // Approval and cancellation lock the request before the voucher. A new submission is serialized on the voucher.
        $approval = ApprovalRequest::forRequest('voucher', $id)->oldest('id')->lockForUpdate()->first();
        $voucher = PaymentVoucherHeader::whereKey($id)->lockForUpdate()->firstOrFail();
        $voucher->assertLineOwnership();
        $approval ??= $voucher->approvalRequest();
        if (!$voucher->isPendingVoucher()) {
            throw new ClientAccountException('This voucher is closed or unavailable. Refresh Payment Vouchers to check its status.');
        }
        if ($voucher->is_printed) {
            throw new ClientAccountException('This cheque was already marked as printed. Ask Finance to check the cheque and cancel it before issuing a replacement.');
        }
        if ($approval && $approval->status !== ApprovalRequest::STATUS_CHANGES_REQUESTED) {
            throw new ClientAccountException('This voucher has already been submitted. Ask the current approver to send it back for changes before editing.');
        }
        if (!$voucher->hasManualLines()) {
            throw new ClientAccountException('This voucher pays a return or client advance. Ask Finance to check the source record. Its payment lines cannot be edited here.');
        }
        if (!$voucher->canEdit(Auth::user(), $approval)) {
            throw new ClientAccountException('Only the original preparer can edit this voucher. Check Prepared by on Voucher Details and ask that person to make the correction.');
        }

        return $voucher;
    }

    /**
     * Search GL accounts for DR/CR selects (AJAX).
     */
    public function searchGlAccounts(Request $request)
    {
        try {
            $search = trim($request->input('search', ''));
            if (strlen($search) < 2) {
                return response()->json(['accounts' => []]);
            }

            $accounts = ChartAccount::where(function ($q) use ($search) {
                $q->where('account_code', 'ILIKE', "%{$search}%")
                  ->orWhere('account_name', 'ILIKE', "%{$search}%");
            })
            ->orderBy('account_code')
            ->limit(40)
            ->get(['account_code', 'account_name']);

            return response()->json([
                'accounts' => $accounts->map(fn($a) => [
                    'account_code' => $a->account_code,
                    'account_name' => $a->account_name,
                ]),
            ]);
        } catch (Exception $e) {
            Log::error('Error searching GL accounts: ' . $e->getMessage());
            return response()->json(['accounts' => []], 500);
        }
    }

    /**
     * Get voucher lines data (AJAX).
     */
    public function getVoucherLines($encryptedId)
    {
        try {
            $id      = decrypt($encryptedId);
            $voucher = PaymentVoucherHeader::findOrFail($id);

            if ($issue = $voucher->lineOwnershipIssue()) {
                return response()->json(['success' => false, 'message' => $issue], 422);
            }
            $lines = $voucher->lines()
                ->orderBy('id')
                ->get();

            return response()->json([
                'success' => true,
                'count'   => $lines->count(),
                'header'  => [
                    'voucher_number' => $voucher->voucher_number,
                    'voucher_date'   => $voucher->voucher_date?->format('d/m/Y') ?? '-',
                    'description'    => $voucher->description,
                    'vendor_id'      => $voucher->vendor_id,
                    'vendor_name'    => $voucher->vendor_name,
                    'vendor_type'    => $voucher->vendor_type,
                    'debit_amount'   => number_format($voucher->debit_amount ?? 0, 2),
                    'credit_amount'  => number_format($voucher->credit_amount ?? 0, 2),
                    'voucher_status' => $voucher->voucher_status,
                    'prepared_by'    => $voucher->prepared_by,
                    'checked_by'     => $voucher->checked_by,
                    'authorized_by'  => $voucher->authorized_by,
                ],
                'data'    => $lines->map(function ($l) {
                    return [
                        'billing_code'     => $l->entry_number ?? '-',
                        'entry_description' => $l->entry_description ?? '-',
                        'payee_name'        => $l->payee_name ?? '-',
                        'account_number'    => $l->account_number ?? '-',
                        'account_bank'      => $l->account_bank ?? '-',
                        'cheque_number'     => $l->cheque_number ?? '-',
                        'amount'            => number_format($l->amount ?? 0, 2),
                        'gl_account'        => $l->gl_account ?? '-',
                        'is_approved'       => $l->is_approved ?? '-',
                    ];
                }),
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching voucher lines: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to fetch voucher lines'], 500);
        }
    }

    /**
     * Cancel a voucher and the cheque it used (AJAX). Needs the cancel_payment_vouchers permission and a reason.
     */
    public function cancel(Request $request, $encryptedId)
    {
        if (!Auth::user()->isAbleTo('cancel_payment_vouchers')) {
            return response()->json(['success' => false, 'message' => 'Your role cannot cancel this voucher. Ask a staff member with Cancel Payment Vouchers access to review it.'], 403);
        }

        try {
            $voucher = PaymentVoucherHeader::findOrFail(decrypt($encryptedId));
            $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);

            $cheques = $this->cancellation->cancel($voucher, (int) Auth::id(), (string) Auth::user()->name, $validated['reason']);

            return response()->json([
                'success' => true,
                'message' => 'Voucher ' . $voucher->voucher_number . ' cancelled' . ($cheques ? ' with ' . $cheques . ' cheque(s).' : '.'),
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error cancelling voucher: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to cancel the voucher'], 500);
        }
    }

    /**
     * A landlord's account for the voucher screen (AJAX): who they are, the balance and the latest entries. Expects ?client=<encrypted id>.
     */
    public function landlordAccount(Request $request)
    {
        try {
            $clientId = (int) Crypt::decrypt((string) $request->input('client'));
            $account = $this->ledger->account($clientId);

            if (!$account) {
                return response()->json(['success' => false, 'message' => 'Landlord not found'], 404);
            }

            $entries = $this->ledger->entries($clientId);
            $latest = array_slice($entries, -25);

            return response()->json([
                'success' => true,
                'account' => $account + ['encrypted_id' => Crypt::encrypt($clientId)],
                'balance' => $entries ? end($entries)['balance'] : 0,
                'entry_count' => count($entries),
                'data' => array_reverse($latest),
            ]);
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            return response()->json(['success' => false, 'message' => 'Landlord not found'], 404);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading landlord account for voucher: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to load the landlord account'], 500);
        }
    }

    /**
     * How a return's amount was reached, for the voucher screens (AJAX).
     */
    public function returnBreakdown($returnId)
    {
        try {
            $return = ReturnSummary::findOrFail((int) $returnId);

            return response()->json(['success' => true, 'return_code' => $return->return_code] + $this->breakdown->forReturn($return));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error building return breakdown: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to load the breakdown'], 500);
        }
    }

    /**
     * Get approved unpaid returns for returns vouchers tab (AJAX).
     */
    public function getApprovedReturns(Request $request)
    {
        try {
            $year = $request->input('year', date('Y'));
            $month = $request->input('month', date('m'));

            $returns = ReturnSummary::select([
                    'cb_returns_summary.id',
                    'cb_returns_summary.return_code',
                    'cb_returns_summary.landlord_code',
                    'cb_returns_summary.property_code',
                    'cb_returns_summary.year',
                    'cb_returns_summary.month',
                    'cb_returns_summary.net_balance',
                    'cb_returns_summary.return_description',
                    'cb_returns_summary.approved_date',
                    'cb_returns_summary.return_type',
                    'sys_pm_clients.id as landlord_id',
                    'sys_pm_clients.names as landlord_name',
                    'sys_pm_clients.reference_number',
                    'sys_pm_properties.id as property_id',
                    'sys_pm_properties.property_name',
                ])
                ->leftJoin('sys_pm_clients', 'cb_returns_summary.landlord_code', '=', 'sys_pm_clients.reference_number')
                ->leftJoin('sys_pm_properties', 'cb_returns_summary.property_code', '=', 'sys_pm_properties.reference_number')
                ->where('cb_returns_summary.approved_status', 1)
                ->where('cb_returns_summary.paid_status', 0)
                ->where('cb_returns_summary.voucher_generated', 0)
                ->where('cb_returns_summary.net_balance', '>', 0)
                ->eligibleForVoucher()
                ->where('cb_returns_summary.year', $year)
                ->where('cb_returns_summary.month', $month)
                ->orderBy('cb_returns_summary.landlord_code')
                ->get();

            $merged = app(\App\Services\MergedReturnService::class);

            return response()->json([
                'success' => true,
                'data' => $returns->map(function ($r) use ($merged) {
                    $isMaster = $r->return_type === 'MASTERRETURN';
                    $master = $isMaster ? ReturnSummary::find($r->id) : null;
                    $properties = $master ? $merged->propertyReturns($master) : collect();

                    return [
                        'is_master' => $isMaster,
                        'merged_properties' => $properties->map(fn ($p) => trim($p->property_code . ' ' . ($p->property_name ?? '')))->implode(', '),
                        'merged_bank' => $master ? $merged->payeeBank($master) : null,
                        'id' => $r->id,
                        'encrypted_id' => encrypt($r->id),
                        'return_code' => $r->return_code,
                        'landlord_id' => $r->landlord_id,
                        'landlord_encrypted_id' => $r->landlord_id ? Crypt::encrypt($r->landlord_id) : null,
                        'landlord_code' => $r->landlord_code,
                        'landlord_name' => $r->landlord_name ?? '-',
                        'property_id' => $r->property_id,
                        'property_code' => $r->property_code ?? '-',
                        'property_name' => $r->property_name ?? '-',
                        'net_balance' => number_format($r->net_balance ?? 0, 2),
                        'net_balance_raw' => $r->net_balance ?? 0,
                        'return_description' => $r->return_description ?? '-',
                        'period' => $r->year . '/' . str_pad($r->month, 2, '0', STR_PAD_LEFT),
                        'approved_date' => $r->approved_date ? $r->approved_date->format('d M Y') : '-',
                    ];
                }),
                'summary' => [
                    'total_count' => $returns->count(),
                    'total_amount' => number_format($returns->sum('net_balance'), 2),
                ],
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching approved returns: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to fetch returns'], 500);
        }
    }

    /**
     * Create return voucher with automatic line splitting if amount > 1M
     */
    public function createReturnVoucher(Request $request)
    {
        if (!$this->menuAllowed(ReturnsToReconcileController::VOUCHER_MENU_URL)) {
            return response()->json(['success' => false, 'message' => 'Your role cannot create a return voucher. Ask your administrator to check access to the Create Payment Voucher menu.'], 403);
        }

        try {
            $validated = $request->validate([
                'return_summary_id' => 'required|integer',
                'landlord_id' => 'required|integer',
                'property_id' => 'nullable|integer',
                'vendor_name' => 'required|string',
                'vendor_type' => 'required|string',
                'bank_name' => 'nullable|string',
                'account_name' => 'nullable|string',
                'account_number' => 'nullable|string',
                'source_account_id' => 'nullable|integer',
                'cheque_number' => 'nullable|string',
                'cheque_leaf_id' => 'nullable|integer',
                'cheque_lock_token' => 'nullable|string',
                'voucher_date' => 'required|date',
                'post_year' => 'required|integer',
                'post_month' => 'required|integer|min:1|max:12',
                'net_balance' => 'required|numeric|min:0.01',
                'split_entries' => 'nullable|array',
                'split_entries.*.amount' => 'required|numeric|min:0.01|max:999999',
                'split_entries.*.source_account_id' => 'required|integer',
                'split_entries.*.cheque_number' => 'required|string',
                'split_entries.*.cheque_leaf_id' => 'nullable|integer',
                'split_entries.*.cheque_lock_token' => 'nullable|string',
            ]);

            DB::beginTransaction();

            // The voucher pays the return's own net balance, once: the amount is not taken from the screen
            $return = ReturnSummary::whereKey($validated['return_summary_id'])->lockForUpdate()->first();
            $netBalance = round((float) ($return->net_balance ?? 0), 2);

            if (!$return || (int) $return->approved_status !== 1 || (int) $return->paid_status !== 0 || (int) $return->voucher_generated !== 0) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This return is not approved, or it already has a payment voucher.'], 422);
            }

            if (!ReturnSummary::whereKey($return->id)->eligibleForVoucher()->exists()) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This property return must be paid through its merged return. Generate the merged return after all batch members are approved.'], 422);
            }

            app(PaidOwnerReturnCorrectionService::class)->assertPayoutReady($return);

            // From Returns to Reconcile only: the return must have been reconciled, and the banking services charge, when
            // ticked, is taken off the return first so the voucher pays the net of it. The old Returns Vouchers tab sends neither.
            $chargeLedgerId = null;

            if ($request->boolean('via_reconcile') && $this->reconciliation->lateExpenses($return, false, true)->isNotEmpty()) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This return has expenses posted after it was generated. Reconcile it first.'], 422);
            }

            if ($request->boolean('charge_bank')) {
                $chargeLedgerId = $this->bankCharges->post($return, ReturnBankChargeService::defaultAmount(), (int) Auth::id());
                $return->refresh();
                $netBalance = round((float) $return->net_balance, 2);
            }

            $splitTotal = round((float) collect($validated['split_entries'] ?? [])->sum('amount'), 2);

            if ($netBalance <= 0 || abs((float) $validated['net_balance'] - $netBalance) > 0.005 || ($splitTotal > 0 && abs($splitTotal - $netBalance) > 0.005)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'The voucher must pay the return\'s net balance of ' . number_format($netBalance, 2) . '.'], 422);
            }

            // Get next voucher sequence (inside this transaction, which holds the number until it commits)
            [$nextSeq, $voucherNumber] = PaymentVoucherHeader::nextReference($validated['post_year'], $validated['post_month']);
            $entryCount = 0;
            
            // Create header
            $header = PaymentVoucherHeader::create([
                'voucher_sequence' => $nextSeq,
                'voucher_number' => $voucherNumber,
                'year' => $validated['post_year'],
                'month' => $validated['post_month'],
                'voucher_date' => $validated['voucher_date'],
                'description' => 'RETURNS',
                'vendor_id' => $validated['landlord_id'],
                'vendor_name' => $validated['vendor_name'],
                'vendor_type' => $validated['vendor_type'],
                'debit_amount' => $validated['net_balance'],
                'credit_amount' => 0,
                'entry_count' => 0, // Will update after creating lines
                'voucher_status' => 'Pending',
                'is_deleted' => 0,
                'prepared_by' => Auth::user()->name,
                'is_printed' => 0,
            ]);

            // Determine line items
            $lineItems = [];
            
            if (isset($validated['split_entries']) && is_array($validated['split_entries']) && count($validated['split_entries']) > 0) {
                // Use provided split entries
                foreach ($validated['split_entries'] as $idx => $split) {
                    $sourceAccount = CompanyBankAccount::with('bank')->find($split['source_account_id']);
                    $lineItems[] = [
                        'line_number' => $idx + 1,
                        'amount' => $split['amount'],
                        'source_account_id' => $split['source_account_id'],
                        'source_account_name' => $sourceAccount ? $sourceAccount->account_name : null,
                        'source_bank_name' => $sourceAccount && $sourceAccount->bank ? $sourceAccount->bank->bank_name : null,
                        'cheque_number' => $split['cheque_number'],
                        'cheque_leaf_id' => $split['cheque_leaf_id'] ?? null,
                        'cheque_lock_token' => $split['cheque_lock_token'] ?? null,
                    ];
                }
            } else {
                // Fallback to single entry (should not happen if amount > 1M due to frontend validation)
                $sourceAccount = CompanyBankAccount::with('bank')->find($validated['source_account_id'] ?? null);
                $lineItems[] = [
                    'line_number' => 1,
                    'amount' => $netBalance,
                    'source_account_id' => $validated['source_account_id'] ?? null,
                    'source_account_name' => $sourceAccount ? $sourceAccount->account_name : null,
                    'source_bank_name' => $sourceAccount && $sourceAccount->bank ? $sourceAccount->bank->bank_name : null,
                    'cheque_number' => $validated['cheque_number'] ?? null,
                    'cheque_leaf_id' => $validated['cheque_leaf_id'] ?? null,
                    'cheque_lock_token' => $validated['cheque_lock_token'] ?? null,
                ];
            }

            // Create line items
            $usedLeafIds = [];
            foreach ($lineItems as $line) {
                $this->consumeChequeLeaf(
                    $line['cheque_number'] ?? null,
                    $line['cheque_leaf_id'] ?? null,
                    $line['cheque_lock_token'] ?? null,
                    $usedLeafIds,
                    'Voucher ' . $voucherNumber
                );

                PaymentVoucherLine::create([
                    'voucher_number' => $voucherNumber,
                    'entry_id' => $header->id,
                    'entry_number' => $validated['return_summary_id'],
                    'entry_year' => $validated['post_year'],
                    'entry_month' => $validated['post_month'],
                    'voucher_type' => 'client_returns',
                    'entry_description' => ($return->return_type === 'MASTERRETURN' ? 'RETURNS PAYMENT MERGED' : 'RETURNS PAYMENT') . (count($lineItems) > 1 ? ' (Entry ' . $line['line_number'] . ' of ' . count($lineItems) . ')' : ''),
                    'payee_name' => $validated['vendor_name'],
                    'account_bank' => $validated['bank_name'] ?? null,
                    'account_name' => $validated['account_name'] ?? null,
                    'account_number' => $validated['account_number'] ?? null,
                    'cheque_number' => $line['cheque_number'],
                    'cheque_leaf_id' => $line['cheque_leaf_id'],
                    'amount' => $line['amount'],
                    'dr_cr' => 'DR',
                    'is_approved' => 'No',
                    'cheque_type' => 'Cheque',
                    'source_account' => $line['source_account_name'],
                    'source_bank' => $line['source_bank_name'],
                    'source_account_id' => $line['source_account_id'] ?? null,
                ]);
                $entryCount++;
            }

            // Update header with entry count
            $header->update(['entry_count' => $entryCount]);

            if ($chargeLedgerId) {
                $this->bankCharges->attachVoucher($chargeLedgerId, $voucherNumber);
            }

            // Flag return summary as voucher generated
            ReturnSummary::where('id', $validated['return_summary_id'])
                ->update(['voucher_generated' => 1]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Return voucher created successfully',
                'voucher_number' => $voucherNumber,
                'encrypted_id'   => encrypt($header->id),
                'line_items_count' => $entryCount,
            ]);

        } catch (ClientAccountException $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (Exception $e) {
            DB::rollBack();
            ErrorDispatcher::dispatch($e);
            Log::error('Error creating return voucher: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to create return voucher'], 500);
        }
    }
}
