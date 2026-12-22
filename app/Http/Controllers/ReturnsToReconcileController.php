<?php

namespace App\Http\Controllers;

use App\Exceptions\ClientAccountException;
use App\Models\Client;
use App\Models\CompanyBankAccount;
use App\Models\ReturnSummary;
use App\Services\ErrorDispatcher;
use App\Services\MergedReturnService;
use App\Services\ReturnBankChargeService;
use App\Services\ReturnReconciliationService;
use App\Traits\ChecksMenuAccess;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Returns to Reconcile (Accounting menu): the approved returns that have no payment voucher yet. A return with nothing
 * posted to the client account since it was generated goes straight to Create Voucher; one with late expenses is
 * reconciled first (the accountant ticks the expenses to add), then its voucher is created, with the option to take the
 * banking services charge. The old Returns Vouchers tab keeps working alongside.
 */
class ReturnsToReconcileController extends Controller
{
    use ChecksMenuAccess;

    const MENU_URL = '/accounting/returns-to-reconcile';
    const VOUCHER_MENU_URL = '/create/payment/voucher';
    const RECONCILE_PERMISSION = 'reconcile_returns';

    protected ReturnReconciliationService $reconciliation;
    protected MergedReturnService $merged;

    /**
     * Inject the reconcile service and the merged-return service that names a merged return's properties.
     */
    public function __construct(ReturnReconciliationService $reconciliation, MergedReturnService $merged) {
        $this->reconciliation = $reconciliation;
        $this->merged = $merged;
    }

    /**
     * Show the Returns to Reconcile page: the filters and the table the page fills from data().
     */
    public function index() {
        if (!$this->menuAllowed(self::MENU_URL)) {
            return $this->denied();
        }

        $years = range((int) date('Y') + 1, (int) date('Y') - 4);
        $currentYear = (int) date('Y');
        $currentMonth = (int) date('m');
        $canReconcile = Auth::user()->isAbleTo(self::RECONCILE_PERMISSION);
        $canCreateVoucher = $this->menuAllowed(self::VOUCHER_MENU_URL);

        return view('accounting.returns-to-reconcile.index', compact('years', 'currentYear', 'currentMonth', 'canReconcile', 'canCreateVoucher'));
    }

    /**
     * The returns without a voucher as JSON for the page's table: approved, not paid, no voucher, a merged return as one
     * row. Each row says whether it has expenses posted since it was generated (needs_reconcile).
     */
    public function data(Request $request) {
        if (!$this->menuAllowed(self::MENU_URL)) {
            return $this->denied('json');
        }

        try {
            $filters = $request->validate([
                'year' => ['required', 'integer', 'min:2000', 'max:2100'],
                'month' => ['required', 'integer', 'min:1', 'max:12'],
                'search' => ['nullable', 'string', 'max:100'],
            ]);

            $query = ReturnSummary::select([
                    'cb_returns_summary.id', 'cb_returns_summary.return_code', 'cb_returns_summary.landlord_code', 'cb_returns_summary.property_code',
                    'cb_returns_summary.year', 'cb_returns_summary.month', 'cb_returns_summary.net_balance', 'cb_returns_summary.return_description',
                    'cb_returns_summary.approved_date', 'cb_returns_summary.return_type', 'cb_returns_summary.reconciled_at', 'cb_returns_summary.reconciled_by', 'cb_returns_summary.prepared_date',
                    'sys_pm_clients.names as landlord_name', 'sys_pm_properties.property_name',
                ])
                ->leftJoin('sys_pm_clients', 'cb_returns_summary.landlord_code', '=', 'sys_pm_clients.reference_number')
                ->leftJoin('sys_pm_properties', 'cb_returns_summary.property_code', '=', 'sys_pm_properties.reference_number')
                ->where('cb_returns_summary.approved_status', 1)
                ->where('cb_returns_summary.paid_status', 0)
                ->where('cb_returns_summary.voucher_generated', 0)
                ->where('cb_returns_summary.net_balance', '>', 0)
                ->eligibleForVoucher()
                ->where('cb_returns_summary.year', $filters['year'])
                ->where('cb_returns_summary.month', $filters['month']);

            if (!empty($filters['search'])) {
                $like = '%' . mb_strtolower(trim($filters['search'])) . '%';
                $query->where(function ($q) use ($like) {
                    $q->whereRaw('LOWER(cb_returns_summary.return_code) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(cb_returns_summary.landlord_code) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(sys_pm_clients.names, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(sys_pm_properties.property_name, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(cb_returns_summary.property_code, \'\')) LIKE ?', [$like]);
                });
            }

            $returns = $query->orderBy('cb_returns_summary.landlord_code')->orderBy('cb_returns_summary.return_code')->get();
            $late = $this->reconciliation->lateTotals($returns);
            $older = $this->reconciliation->olderTotals($returns);

            return response()->json([
                'success' => true,
                'data' => $returns->map(function ($r) use ($late, $older) {
                    $isMaster = $r->return_type === 'MASTERRETURN';
                    $master = $isMaster ? ReturnSummary::find($r->id) : null;
                    $properties = $master ? $this->merged->propertyReturns($master) : collect();
                    $lateRow = $late[$r->id] ?? null;
                    $olderRow = $older[$r->id] ?? null;

                    return [
                        'id' => $r->id,
                        'return_code' => $r->return_code,
                        'return_type' => $r->return_type,
                        'is_master' => $isMaster,
                        'merged_properties' => $properties->map(fn ($p) => trim($p->property_code . ' ' . ($p->property_name ?? '')))->implode(', '),
                        'landlord_code' => $r->landlord_code,
                        'landlord_name' => $r->landlord_name ?? '-',
                        'property_code' => $r->property_code ?: '-',
                        'property_name' => $r->property_name ?? '-',
                        'period' => $r->year . '/' . str_pad((string) $r->month, 2, '0', STR_PAD_LEFT),
                        'net_balance' => number_format((float) $r->net_balance, 2),
                        'net_balance_raw' => (float) $r->net_balance,
                        'approved_date' => $r->approved_date ? $r->approved_date->format('d M Y') : '-',
                        'needs_reconcile' => $lateRow !== null,
                        'late_count' => $lateRow['count'] ?? 0,
                        'late_total' => $lateRow['total'] ?? 0,
                        'older_count' => $olderRow['count'] ?? 0,
                        'older_total' => $olderRow['total'] ?? 0,
                        'reconciled' => $r->reconciled_at !== null,
                        'reconcile_url' => route('accounting.returns-to-reconcile.reconcile', $r->id),
                        'voucher_url' => route('accounting.returns-to-reconcile.voucher', $r->id),
                    ];
                })->values(),
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading returns to reconcile: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to load the returns'], 500);
        }
    }

    /**
     * The Reconcile page of one return: the return's amount, the expenses already on it (ticked and locked) and the late
     * expenses the accountant can tick.
     */
    public function reconcileForm(int $id) {
        if (!$this->menuAllowed(self::MENU_URL) || !Auth::user()->isAbleTo(self::RECONCILE_PERMISSION)) {
            return $this->denied();
        }

        $return = $this->findReturn($id);

        if ($message = $this->reconciliation->refusal($return)) {
            return redirect()->route('accounting.returns-to-reconcile.index')->with('error', $message);
        }

        $client = Client::withoutGlobalScope('user_clients_properties')->where('reference_number', $return->landlord_code)->first();
        $isMaster = $return->return_type === 'MASTERRETURN';
        $properties = $isMaster ? $this->merged->propertyReturns($return)->map(fn ($p) => trim($p->property_code . ' ' . ($p->property_name ?? '')))->implode(', ') : '';
        $locked = $this->reconciliation->lockedExpenses($return);
        $late = $this->reconciliation->lateExpenses($return);

        return view('accounting.returns-to-reconcile.reconcile', [
            'return' => $return,
            'client' => $client,
            'isMaster' => $isMaster,
            'properties' => $properties,
            'locked' => $locked,
            'late' => $late,
            'older' => $this->reconciliation->olderExpenses($return),
            'lockedTotal' => round((float) $locked->sum('debit_amount'), 2),
            'netBalance' => round((float) $return->net_balance, 2),
            'listUrl' => route('accounting.returns-to-reconcile.index'),
            'voucherUrl' => route('accounting.returns-to-reconcile.voucher', $return->id),
            'storeUrl' => route('accounting.returns-to-reconcile.reconcile.store', $return->id),
        ]);
    }

    /**
     * Add the ticked expenses to the return (AJAX). Expects ids[] (ledger row ids). Answers with the new net and whether the
     * expenses used up the whole return.
     */
    public function reconcile(Request $request, int $id) {
        if (!$this->menuAllowed(self::MENU_URL) || !Auth::user()->isAbleTo(self::RECONCILE_PERMISSION)) {
            return $this->denied('json');
        }

        try {
            $validated = $request->validate(['ids' => ['nullable', 'array'], 'ids.*' => ['integer']]);
            $return = $this->findReturn($id);

            $result = DB::transaction(fn () => $this->reconciliation->reconcile($return, $validated['ids'] ?? [], (int) Auth::id(), (string) Auth::user()->name));

            return response()->json([
                'success' => true,
                'message' => $result['settled']
                    ? 'The expenses use up the whole return, so there is nothing to pay. The return is settled.'
                    : ($result['count'] === 0
                        ? 'Nothing was added to the return. It stays at ' . number_format($result['net_balance'], 2) . '.'
                        : number_format($result['total'], 2) . ' added to the return. It is now ' . number_format($result['net_balance'], 2) . '.'),
                'count' => $result['count'],
                'total' => $result['total'],
                'net_balance' => $result['net_balance'],
                'net_balance_formatted' => number_format($result['net_balance'], 2),
                'settled' => $result['settled'],
                'voucher_url' => route('accounting.returns-to-reconcile.voucher', $return->id),
                'list_url' => route('accounting.returns-to-reconcile.index'),
            ]);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        } catch (ClientAccountException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'That return could not be found.'], 404);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error reconciling a return: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to reconcile the return'], 500);
        }
    }

    /**
     * The Create Voucher page of one return: the old Returns Vouchers form for a single return, with the banking services
     * charge tick. A return with expenses still to reconcile is sent back to the Reconcile page.
     */
    public function voucherForm(int $id) {
        if (!$this->menuAllowed(self::MENU_URL) || !$this->menuAllowed(self::VOUCHER_MENU_URL)) {
            return $this->denied();
        }

        $return = $this->findReturn($id);

        if ($message = $this->reconciliation->refusal($return)) {
            return redirect()->route('accounting.returns-to-reconcile.index')->with('error', $message);
        }

        if ($this->reconciliation->lateExpenses($return, false, true)->isNotEmpty()) {
            return redirect()->route('accounting.returns-to-reconcile.reconcile', $return->id)->with('error', 'This return has expenses posted after it was generated. Reconcile it first.');
        }

        $client = Client::withoutGlobalScope('user_clients_properties')->where('reference_number', $return->landlord_code)->first();
        $isMaster = $return->return_type === 'MASTERRETURN';
        $property = $isMaster ? null : DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->first(['id', 'property_name']);
        $properties = $isMaster ? $this->merged->propertyReturns($return)->map(fn ($p) => trim($p->property_code . ' ' . ($p->property_name ?? '')))->implode(', ') : '';
        $bankAccounts = CompanyBankAccount::with('bank')->where('current_status_id', 1)->orderBy('account_name')->get(['id', 'account_name', 'account_number', 'bank_id']);
        $charge = ReturnBankChargeService::defaultAmount();
        $chargeNote = ReturnReconciliationService::creditRefusal($return)
            ?? (ReturnBankChargeService::fits($return, $charge) ? null : 'This return is too small to take the charge: its net must stay above zero after it.');
        $currentYear = (int) date('Y');

        return view('accounting.returns-to-reconcile.voucher', [
            'years' => range($currentYear, $currentYear - 4),
            'currentYear' => $currentYear,
            'currentMonth' => (int) date('m'),
            'landlordEncryptedId' => $client ? \Illuminate\Support\Facades\Crypt::encrypt($client->id) : null,
            'return' => $return,
            'client' => $client,
            'property' => $property,
            'isMaster' => $isMaster,
            'properties' => $properties,
            'bankAccounts' => $bankAccounts,
            'charge' => $charge,
            'chargeFits' => $chargeNote === null,
            'chargeNote' => $chargeNote,
            'merged' => $isMaster ? ['bank' => $this->merged->payeeBank($return)] : null,
            'listUrl' => route('accounting.returns-to-reconcile.index'),
            'storeUrl' => route('payment.vouchers.create.return'),
        ]);
    }

    /**
     * The return behind an id, or a 404.
     *
     * @param int $id
     */
    protected function findReturn(int $id): ReturnSummary {
        return ReturnSummary::findOrFail($id);
    }
}
