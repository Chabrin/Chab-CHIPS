<?php

namespace App\Http\Controllers;

use App\Models\TenantPayment;
use App\Services\PaymentAllocationService;
use App\Services\PaymentMoveService;
use App\Services\PaymentRecallService;
use App\Services\TenantPaymentRowService;
use Illuminate\Validation\ValidationException;
use App\Models\TenantPaymentAllocation;
use App\Models\TenantPaymentAllocated;
use App\Models\DebtorInvoice;
use App\Models\Client;
use App\Models\Property;
use App\Services\BankStatement\BankStatementBanks;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\TenantPaymentsAllocatedExport;

class TenantPaymentsController extends Controller
{
    private const ALLOCATED_PAYMENT_FILTER_RULES = [
        'property_id' => 'required|integer',
        'date_from' => 'required|date_format:Y-m-d',
        'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
    ];

    protected PaymentAllocationService $allocationService;

    private PaymentRecallService $recallService;

    private TenantPaymentRowService $paymentRows;

    private PaymentMoveService $moveService;

    /**
     * Inject the allocation the manual allocation goes through, the recall and move that decide which rows offer them,
     * and the rows of the payments page.
     */
    public function __construct(PaymentAllocationService $allocationService, PaymentRecallService $recallService, TenantPaymentRowService $paymentRows, PaymentMoveService $moveService) {
        $this->allocationService = $allocationService;
        $this->recallService = $recallService;
        $this->paymentRows = $paymentRows;
        $this->moveService = $moveService;
    }

    /**
     * Display the tenant payments listing page
     */
    public function index()
    {
        $properties = Property::select('id', 'property_name', 'reference_number')
            ->orderBy('property_name')->get();
        return view('property.payments.tenant-payments', compact('properties'));
    }

    /**
     * Display payment details page with allocation trail
     */
    public function showPaymentDetails($encryptedId)
    {
        try {
            $paymentId = decrypt($encryptedId);

            $payment = TenantPayment::with(['tenant', 'property', 'unit'])
                ->find($paymentId);

            if (!$payment) {
                return redirect()->route('tenant.payments.index')
                    ->with('error', 'Payment not found');
            }

            // Get allocations with invoice details
            $allocations = DB::table('sys_pm_tenants_payments_invoices as api')
                ->select([
                    'api.*',
                    'i.reference_number',
                    'i.total_amount',
                    'i.current_balance'
                ])
                ->leftJoin('sys_pm_debtors_invoices as i', 'api.invoice_id', '=', 'i.id')
                ->where('api.payment_id', $paymentId)
                ->orderBy('api.date_time', 'asc')
                ->get();

            // Add invoice relationship manually
            foreach ($allocations as $allocation) {
                $allocation->invoice = (object)[
                    'id' => $allocation->invoice_id,
                    'reference_number' => $allocation->reference_number,
                    'total_amount' => $allocation->total_amount,
                    'current_balance' => $allocation->current_balance
                ];
            }

            $totalAllocated = $allocations->sum('amount_allocated');
            $unallocated = $payment->amount - $totalAllocated;

            // Determine allocation status
            if ($totalAllocated == 0) {
                $allocationStatus = 'None';
            } elseif ($unallocated > 0) {
                $allocationStatus = 'Partial';
            } else {
                $allocationStatus = 'Full';
            }

            return view('property.payments.payment-details', compact(
                'payment',
                'allocations',
                'totalAllocated',
                'unallocated',
                'allocationStatus'
            ));
        } catch (\Exception $e) {
            Log::error('Error loading payment details', [
                'encrypted_id' => $encryptedId,
                'error' => $e->getMessage()
            ]);

            return redirect()->route('tenant.payments.index')
                ->with('error', 'Failed to load payment details');
        }
    }

    /**
     * Search and filter tenant payments
     */
    public function searchPayments(Request $request)
    {
        try {
            Log::info('Tenant payments search started', [
                'allocation_status' => $request->allocation_status,
                'date_from' => $request->date_from,
                'date_to' => $request->date_to
            ]);

            $query = TenantPayment::query();

            // Filter by date range
            if ($request->filled('date_from')) {
                $query->whereDate('payment_date', '>=', $request->date_from);
            }

            if ($request->filled('date_to')) {
                $query->whereDate('payment_date', '<=', $request->date_to);
            }

            // Filter by allocation status
            if ($request->filled('allocation_status')) {
                $status = $request->allocation_status;

                if ($status === 'unallocated') {
                    // Payments with no allocations
                    $query->whereDoesntHave('allocations');
                } elseif ($status === 'partially_allocated') {
                    // Payments where sum of allocations < amount
                    $query->whereHas('allocations')
                        ->whereRaw('amount > (SELECT COALESCE(SUM(amount_allocated), 0) FROM sys_pm_tenants_payments_invoices WHERE payment_id = sys_pm_tenants_payments.id)');
                } elseif ($status === 'fully_allocated') {
                    // Payments where sum of allocations >= amount
                    $query->whereRaw('amount <= (SELECT COALESCE(SUM(amount_allocated), 0) FROM sys_pm_tenants_payments_invoices WHERE payment_id = sys_pm_tenants_payments.id)');
                }
            }

            // Filter by reference
            if ($request->filled('reference')) {
                $query->where('reference', 'like', '%' . $request->reference . '%');
            }

            // Filter by tenant
            if ($request->filled('tenant_id')) {
                $query->where('tenant_id', $request->tenant_id);
            }

            // Order by payment date descending
            $query->orderBy('payment_date', 'desc')->limit(100);

            Log::info('Query built, executing...');

            $payments = $query->get();

            Log::info('Payments retrieved', ['count' => $payments->count()]);

            // Map data for response
            $mappedPayments = $payments->map(function ($payment) {
                try {
                    // Load relationships individually to catch errors
                    $tenant = $payment->tenant;
                    $property = $payment->property;
                    $unit = $payment->unit;
                    $allocations = $payment->allocations;

                    $totalAllocated = $allocations->sum('amount_allocated') ?? 0;
                    $unallocated = $payment->amount - $totalAllocated;

                    // Determine allocation status
                    if ($totalAllocated == 0) {
                        $allocationStatus = 'Unallocated';
                        $statusBadge = '<span class="badge badge-warning">Unallocated</span>';
                    } elseif ($unallocated > 0) {
                        $allocationStatus = 'Partially Allocated';
                        $statusBadge = '<span class="badge badge-info">Partially Allocated</span>';
                    } else {
                        $allocationStatus = 'Fully Allocated';
                        $statusBadge = '<span class="badge badge-success">Fully Allocated</span>';
                    }

                    return [
                        'id' => $payment->id,
                        'encrypted_id' => encrypt($payment->id),
                        'payment_date' => $payment->payment_date ? $payment->payment_date->format('Y-m-d') : '-',
                        'reference' => $payment->reference ?? '-',
                        'tenant_name' => $tenant ? trim(($tenant->sur_name ?? '') . ' ' . ($tenant->first_name ?? '') . ' ' . ($tenant->other_names ?? '')) : '-',
                        'tenant_encrypted_id' => $tenant ? encrypt($tenant->id) : null,
                        'property_name' => $property ? $property->property_name : '-',
                        'property_encrypted_id' => $property ? encrypt($property->id) : null,
                        'unit_name' => $unit ? $unit->unit_name : '-',
                        'amount' => number_format($payment->amount, 2),
                        'amount_raw' => $payment->amount,
                        'allocated_amount' => number_format($totalAllocated, 2),
                        'allocated_amount_raw' => $totalAllocated,
                        'unallocated_amount' => number_format($unallocated, 2),
                        'unallocated_amount_raw' => $unallocated,
                        'narration' => $payment->narration ?? '-',
                        'channel' => '-',
                        'status_name' => '-',
                        'allocation_status' => $allocationStatus,
                        'allocation_status_badge' => $statusBadge,
                        'receipt_number' => $payment->receipt_number ?? '-'
                    ];
                } catch (\Exception $mapError) {
                    Log::error('Error mapping payment', [
                        'payment_id' => $payment->id,
                        'error' => $mapError->getMessage(),
                        'trace' => $mapError->getTraceAsString()
                    ]);
                    throw $mapError;
                }
            });

            Log::info('Payments mapped successfully');

            return response()->json([
                'success' => true,
                'payments' => $mappedPayments
            ]);
        } catch (\Exception $e) {
            Log::error('Error searching tenant payments', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error fetching payments: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get payment details with allocations
     */
    public function getPaymentDetails($id)
    {
        try {
            $paymentId = decrypt($id);

            $payment = TenantPayment::with([
                'tenant',
                'property',
                'unit',
                'lease',
                'allocations.invoice'
            ])->findOrFail($paymentId);

            $totalAllocated = $payment->allocations->sum('amount_allocated') ?? 0;
            $unallocated = $payment->amount - $totalAllocated;

            // The status and channel relations point at tables that do not exist, so the labels are worked out here
            $statusName = $totalAllocated == 0 ? 'Unallocated' : ($unallocated > 0 ? 'Partially Allocated' : 'Fully Allocated');
            $channelName = $payment->channel_id ? DB::table('sys_fin_pay_channels')->where('id', $payment->channel_id)->value('channel_name') : null;

            $allocations = $payment->allocations->map(function ($allocation) {
                return [
                    'id' => $allocation->id,
                    'invoice_id' => $allocation->invoice_id,
                    'invoice_reference' => $allocation->invoice ? $allocation->invoice->reference_number : '-',
                    'amount_allocated' => number_format($allocation->amount_allocated, 2),
                    'amount_allocated_raw' => $allocation->amount_allocated,
                    'payment_priority' => '-',
                    'allocation_id' => $allocation->id,
                    'allocated_on' => $allocation->date_time ? substr((string) $allocation->date_time, 0, 16) : '-'
                ];
            });

            return response()->json([
                'success' => true,
                'payment' => [
                    'id' => $payment->id,
                    'reference' => $payment->reference,
                    'payment_date' => $payment->payment_date ? $payment->payment_date->format('Y-m-d') : '-',
                    'amount' => number_format($payment->amount, 2),
                    'amount_raw' => $payment->amount,
                    'tenant_name' => $payment->tenant ? ($payment->tenant->sur_name . ' ' . $payment->tenant->first_name . ' ' . $payment->tenant->other_names) : '-',
                    'property_name' => $payment->property ? $payment->property->property_name : '-',
                    'unit_name' => $payment->unit ? $payment->unit->unit_name : '-',
                    'narration' => $payment->narration ?? '-',
                    'channel' => $channelName ?: '-',
                    'receipt_number' => $payment->receipt_number ?? '-',
                    'status' => $statusName,
                    'total_allocated' => number_format($totalAllocated, 2),
                    'total_allocated_raw' => $totalAllocated,
                    'unallocated_amount' => number_format($unallocated, 2),
                    'unallocated_amount_raw' => $unallocated,
                    'trans_details' => $payment->trans_details ?? '-'
                ],
                'allocations' => $allocations
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching payment details: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error fetching payment details: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get tenant invoices for allocation
     */
    public function getTenantInvoices($tenantId)
    {
        try {
            $tenant = Client::findOrFail($tenantId);

            // Get unpaid or partially paid invoices for this tenant
            $invoices = DebtorInvoice::where('tenant_id', $tenantId)
                ->where('debtor_type_id', 2) // Tenant invoices
                ->whereIn('current_status_id', [1, 6, 8])
                ->whereRaw('COALESCE(current_balance, total_amount) > 0')
                ->with('status')
                ->orderBy('date_time', 'desc')
                ->get();

            $mappedInvoices = $invoices->map(function ($invoice) {
                $totalAmount = (float) $invoice->total_amount;
                $paidAmount = (float) $invoice->payments()->sum('amount_allocated');
                $balance = (float) ($invoice->current_balance ?? $totalAmount - $paidAmount);

                return [
                    'id' => $invoice->id,
                    'reference_number' => $invoice->reference_number,
                    'date' => $invoice->date_time ? $invoice->date_time->format('Y-m-d') : '-',
                    'total_amount' => number_format($totalAmount, 2),
                    'total_amount_raw' => $totalAmount,
                    'paid_amount' => number_format($paidAmount, 2),
                    'paid_amount_raw' => $paidAmount,
                    'balance' => number_format($balance, 2),
                    'balance_raw' => $balance,
                    'status' => $invoice->status ? $invoice->status->status_name : '-'
                ];
            });

            return response()->json([
                'success' => true,
                'invoices' => $mappedInvoices
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching tenant invoices: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error fetching invoices: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Allocate a payment to one invoice through the allocation service, so the invoice, payment, tenant ledger,
     * landlord ledger and GL are updated exactly as for an automatic allocation. The amount is not chosen by the
     * caller: it is the lesser of the payment's unallocated balance and the invoice's balance.
     */
    public function allocatePayment(Request $request, $id) {
        try {
            $request->validate(['invoice_id' => 'required|integer|exists:sys_pm_debtors_invoices,id']);

            $result = $this->allocationService->manualAllocate((int) decrypt($id), (int) $request->invoice_id);

            if (!$result['success']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Nothing was allocated: the payment is already fully allocated or the invoice is already paid.'
                ], 422);
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment allocated successfully',
                'allocation' => [
                    'amount_allocated' => number_format($result['result']['amount'], 2),
                    'invoice_status' => $result['result']['invoice_status']
                ]
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error allocating payment: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error allocating payment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Allocations cannot be removed from here. An allocation has already posted a tenant ledger credit, a landlord
     * ledger and return-threshold update and a GL journal, and deleting the allocation row alone would leave all of
     * those standing. Removing an allocation needs a full reversal, which is the payment recall on Tenant Payments.
     */
    public function deleteAllocation($allocationId) {
        return response()->json([
            'success' => false,
            'message' => 'An allocation cannot be removed here because it has already posted to the ledgers and the GL. Use Recall on Tenant Payments.'
        ], 422);
    }

    /**
     * Display payment allocation page
     */
    public function allocatePage()
    {
        return view('property.payments.allocate-payment');
    }

    /**
     * Search payments for allocation (with unallocated balance)
     * If no search term provided, returns top 100 unallocated payments
     */
    public function searchPaymentsForAllocation(Request $request)
    {
        try {
            $searchTerm = $request->search;

            $query = TenantPayment::query();

            // Search by reference or receipt number if search term provided
            if ($searchTerm && strlen($searchTerm) > 0) {
                $query->where(function ($q) use ($searchTerm) {
                    $q->where('reference', 'like', '%' . $searchTerm . '%')
                        ->orWhere('receipt_number', 'like', '%' . $searchTerm . '%');
                });
            }

            // Only get payments with unallocated balance
            $query->whereRaw('amount > (SELECT COALESCE(SUM(amount_allocated), 0) FROM sys_pm_tenants_payments_invoices WHERE payment_id = sys_pm_tenants_payments.id)');

            // Return top 100 for initial load or search results
            $query->orderBy('payment_date', 'desc')->limit(100);

            $payments = $query->get();

            $mappedPayments = $payments->map(function ($payment) {
                $tenant = $payment->tenant;
                $property = $payment->property;
                $allocations = $payment->allocations;

                $totalAllocated = $allocations->sum('amount_allocated') ?? 0;
                $unallocated = $payment->amount - $totalAllocated;

                return [
                    'id' => $payment->id,
                    'encrypted_id' => encrypt($payment->id),
                    'reference' => $payment->reference ?? '-',
                    'receipt_number' => $payment->receipt_number ?? '-',
                    'payment_date' => $payment->payment_date ? $payment->payment_date->format('Y-m-d') : '-',
                    'tenant_id' => $payment->tenant_id,
                    'tenant_name' => $tenant ? trim(($tenant->sur_name ?? '') . ' ' . ($tenant->first_name ?? '') . ' ' . ($tenant->other_names ?? '')) : '-',
                    'property_name' => $property ? $property->property_name : '-',
                    'amount' => number_format($payment->amount, 2),
                    'amount_raw' => $payment->amount,
                    'allocated_amount' => number_format($totalAllocated, 2),
                    'allocated_amount_raw' => $totalAllocated,
                    'unallocated_amount' => number_format($unallocated, 2),
                    'unallocated_amount_raw' => $unallocated
                ];
            });

            return response()->json([
                'success' => true,
                'payments' => $mappedPayments
            ]);
        } catch (\Exception $e) {
            Log::error('Error searching payments for allocation', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error searching payments: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Search tenant invoices for allocation
     * If no search term provided, returns top 100 unpaid invoices for the tenant
     */
    public function searchTenantInvoicesForAllocation(Request $request)
    {
        try {
            $tenantId = $request->tenant_id;
            $searchTerm = $request->search;

            if (!$tenantId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tenant ID is required'
                ], 400);
            }

            $query = DebtorInvoice::where('tenant_id', $tenantId)
                ->where('debtor_type_id', 2)
                ->whereIn('current_status_id', [1, 6, 8])
                ->whereRaw('COALESCE(current_balance, total_amount) > 0');

            // Search by reference if search term provided
            if ($searchTerm && strlen($searchTerm) > 0) {
                $query->where('reference_number', 'like', '%' . $searchTerm . '%');
            }

            // Return top 100 for initial load or search results
            $query->orderBy('date_time', 'desc')->limit(100);

            $invoices = $query->get();

            $mappedInvoices = $invoices->map(function ($invoice) {
                $totalAmount = (float) $invoice->total_amount;
                $paidAmount = (float) TenantPaymentAllocation::where('invoice_id', $invoice->id)->sum('amount_allocated');
                $balance = (float) ($invoice->current_balance ?? $totalAmount - $paidAmount);

                // Only include invoices with balance > 0
                if ($balance <= 0) {
                    return null;
                }

                return [
                    'id' => $invoice->id,
                    'reference_number' => $invoice->reference_number,
                    'date' => $invoice->date_time ? $invoice->date_time->format('Y-m-d') : '-',
                    'due_date' => $invoice->date_due ? $invoice->date_due->format('Y-m-d') : '-',
                    'total_amount' => number_format($totalAmount, 2),
                    'total_amount_raw' => $totalAmount,
                    'paid_amount' => number_format($paidAmount, 2),
                    'paid_amount_raw' => $paidAmount,
                    'balance' => number_format($balance, 2),
                    'balance_raw' => $balance,
                    'status' => $invoice->current_status_id == 1 ? 'Pending' : 'Partially Paid'
                ];
            })->filter()->values();

            return response()->json([
                'success' => true,
                'invoices' => $mappedInvoices
            ]);
        } catch (\Exception $e) {
            Log::error('Error searching tenant invoices', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error searching invoices: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Search allocated payments (AJAX)
     */
    public function searchAllocatedPayments(Request $request)
    {
        // With no property the page shows the latest payments; the export still needs one
        $filters = $request->validate(['property_id' => 'nullable|integer'] + self::ALLOCATED_PAYMENT_FILTER_RULES);
        $propertyId = isset($filters['property_id']) ? (int) $filters['property_id'] : null;
        if ($propertyId) {
            Property::findOrFail($propertyId);
        }

        try {
            $payments = $this->paymentRows->rows($this->allocatedPayments($filters), $propertyId, $filters['date_from'], $filters['date_to']);
            $propertyNames = DB::table('sys_pm_properties')->whereIn('id', $payments->pluck('property_id')->filter()->unique()->values()->all())->pluck('property_name', 'id');
            // Only a bank statement payment that is on invoices can be recalled: the link, or else why not
            $mayRecall = (bool) Auth::user()?->isAbleTo(PaymentRecallService::PERMISSION);
            // A payment on no invoice can be moved to another unit, by the same people
            $mayMove = $mayRecall && $this->moveService->installed();
            // Payments already recalled or moved keep a way to the record of it
            $ids = $payments->pluck('bank_payment_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $withHistory = $mayRecall ? $this->moveService->movedPayments($ids)->merge($this->recallService->recalledPayments($ids)) : collect();

            return response()->json([
                'success' => true,
                'payments' => $payments->map(function ($p) use ($mayRecall, $mayMove, $withHistory, $propertyNames) {
                    $refusals = $mayRecall && $p->bank_payment_id && $p->amount > 0 ? $this->recallService->refusals((int) $p->bank_payment_id) : null;
                    $moveRefusals = $mayMove && $p->bank_payment_id && $p->amount == 0 ? $this->moveService->refusals((int) $p->bank_payment_id) : null;
                    // A row that cannot be recalled still opens the payment page when there is something to do or see there
                    $openLabel = $mayRecall && $p->bank_payment_id && $refusals !== [] ? $this->openLabel((float) $p->free, $moveRefusals, $withHistory->contains((int) $p->bank_payment_id)) : null;

                    return [
                        'id' => $p->id,
                        'invoice_ref' => $p->invoice_ref ?? '-',
                        'recall_url' => $refusals === [] ? route('tenant.payments.recall', $p->bank_payment_id) : null,
                        'recall_note' => $refusals[0] ?? null,
                        'open_url' => $openLabel ? route('tenant.payments.recall', $p->bank_payment_id) : null,
                        'open_label' => $openLabel,
                        'move_note' => $moveRefusals[0] ?? null,
                        'free' => $p->bank_payment_id ? number_format($p->free, 2) : '-',
                        'free_raw' => $p->free ?? 0,
                        'property_amount_raw' => $p->property_amount ?? $p->amount,
                        'date_time' => $p->date_time ? $p->date_time->format('d-m-Y H:i') : '-',
                        'payment_date' => $p->payment_date ? $p->payment_date->format('d-m-Y') : '-',
                        'tenant_id' => (int) $p->tenant_id,
                        'tenant_name' => $p->tenant->names ?? '-',
                        'property_name' => $propertyNames->get($p->property_id, '-'),
                        'amount' => number_format($p->amount, 2),
                        'amount_raw' => $p->amount,
                        'trans_amount' => number_format($p->trans_amount, 2),
                        'trans_amount_raw' => $p->trans_amount,
                        'narration' => $p->narration ?? '-',
                        'pay_for' => $p->pay_for ?? '-',
                        'payment_mode' => $p->payment_mode ?? '-',
                        'payment_channel' => $p->payment_channel ?? '-',
                        'security_code' => $p->security_code ?? '-',
                        'trans_remarks' => $p->trans_remarks ?? '-',
                        'trans_type' => $p->trans_type ?? '-',
                        'payment_year' => $p->payment_year ?? '-',
                        'payment_month' => $p->payment_month ?? '-',
                    ];
                }),
                'count' => $payments->count()
            ]);
        } catch (\Exception $e) {
            Log::error('Error searching allocated payments: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to search payments'], 500);
        }
    }

    /**
     * What the button to the payment page says on a row that is not offered a recall: free money to allocate or move, or
     * the record of an earlier recall or move. Null when there is neither.
     */
    private function openLabel(float $free, ?array $moveRefusals, bool $hasHistory): ?string {
        if ($moveRefusals === []) {
            return 'Allocate or move';
        }
        if ($free > 0) {
            return 'Allocate';
        }

        return $hasHistory ? 'History' : null;
    }

    /**
     * Export allocated payments to Excel
     */
    public function exportAllocatedPayments(Request $request)
    {
        $filters = $request->validate(self::ALLOCATED_PAYMENT_FILTER_RULES);
        $property = Property::findOrFail($filters['property_id']);

        try {
            $propertyName = $property->property_name ?? 'Unknown';
            $payments = $this->allocatedPayments($filters);

            $fileName = 'Allocated_Payments_' . str_replace(' ', '_', $propertyName) . '_' . $request->date_from . '_to_' . $request->date_to . '.xlsx';

            return Excel::download(new TenantPaymentsAllocatedExport($payments, $propertyName, $request->date_from, $request->date_to), $fileName);
        } catch (\Exception $e) {
            Log::error('Error exporting allocated payments: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to export payments');
        }
    }

    /** @return Collection<int, TenantPaymentAllocated> */
    private function allocatedPayments(array $filters): Collection
    {
        $from = $filters['date_from'];
        $to = $filters['date_to'];
        $propertyId = $filters['property_id'] ?? null;
        // With no property chosen: the latest payments across the properties this user may see
        $visible = $propertyId ? null : Property::query()->select('sys_pm_properties.id')->toBase();
        $legacy = TenantPaymentAllocated::query()
            ->when($propertyId, fn ($query) => $query->where('property_id', $propertyId), fn ($query) => $query
                ->whereIn('property_id', $visible)->orderByDesc('payment_date')->orderByDesc('id')->limit(TenantPaymentRowService::LATEST))
            ->where('current_status_id', 1)
            // Compared as a range, not by date, so the index on this table can be used: it holds over a million rows
            ->where('payment_date', '>=', $from)
            ->where('payment_date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->get();

        // A paid line identifies the bank import. Reading allocations keeps one row per invoice paid.
        $banks = BankStatementBanks::all();
        // The property of an invoice paid, or else of the allocation; the names are wrapped so a table prefix applies
        $paidProperty = 'COALESCE(' . DB::getQueryGrammar()->wrap('i.property_id') . ', ' . DB::getQueryGrammar()->wrap('a.property_id') . ')';
        $bankQuery = DB::table('sys_pm_tenants_payments_invoices as a')
            ->join('sys_pm_tenants_payments as p', 'p.id', '=', 'a.payment_id')
            ->join('cb_bank_statement_uploads as s', 's.id', '=', 'p.extract_id')
            ->join('sys_pm_debtors_invoices as i', 'i.id', '=', 'a.invoice_id')
            ->when($propertyId, fn (Builder $query) => $query->where(function (Builder $query) use ($propertyId) {
                $query->where('i.property_id', $propertyId)->orWhere(function (Builder $fallback) use ($propertyId) {
                    $fallback->whereNull('i.property_id')->where('a.property_id', $propertyId);
                });
            }), fn (Builder $query) => $query->whereIn(DB::raw($paidProperty), $visible))
            ->whereDate('p.payment_date', '>=', $from)
            ->whereDate('p.payment_date', '<=', $to)
            ->where(function (Builder $query) use ($banks) {
                foreach ($banks as $key => $bank) {
                    $query->orWhere(function (Builder $source) use ($key, $bank) {
                        $source->where('s.bank', $key)->whereExists(function (Builder $lines) use ($bank) {
                            $lines->selectRaw('1')->from($bank['table'] . ' as l')
                                ->whereColumn('l.upload_id', 's.id')
                                ->whereColumn('l.payment_id', 'p.id')
                                ->where('l.match_status', 'Paid');
                        });
                    });
                }
            });

        if (!$propertyId) {
            $latest = (clone $bankQuery)->select('p.id', 'p.payment_date')->distinct()->orderByDesc('p.payment_date')->orderByDesc('p.id')
                ->limit(TenantPaymentRowService::LATEST)->get()->pluck('id')->all();
            $bankQuery->whereIn('p.id', $latest);
        }

        $bankAllocations = $bankQuery->get([
                'a.id', 'p.id as bank_payment_id', 'a.date_time', 'a.amount_allocated as amount', 'p.tenant_id', 'p.payment_date',
                'p.amount as trans_amount', 'p.reference', 'p.receipt_number', 'p.narration as payment_narration',
                'i.narration', 'i.return_type_id as pay_for', 's.bank', 'i.reference_number as invoice_ref',
                DB::raw($paidProperty . ' as property_id'),
            ]);

        $bankRows = TenantPaymentAllocated::hydrate($bankAllocations->map(function ($row) use ($banks) {
            $paymentDate = $row->payment_date ? Carbon::parse($row->payment_date) : null;

            return array_replace((array) $row, [
                'narration' => $row->narration ?: $row->payment_narration,
                'payment_mode' => 'Bank statement',
                'payment_channel' => $banks[$row->bank]['label'],
                'trans_remarks' => implode(' · ', array_filter([$row->receipt_number, $row->reference], 'filled')),
                'payment_year' => $paymentDate?->year,
                'payment_month' => $paymentDate?->format('F'),
            ]);
        })->all());

        return $legacy->concat($bankRows)->sortBy([['payment_date', 'asc'], ['id', 'asc']])->values()
            ->load('tenant.tenantRecord');
    }

    /**
     * Get properties for allocated payments Select2 (AJAX)
     */
    public function getPropertiesForPayments(Request $request)
    {
        try {
            $search = $request->input('q', '');

            $query = Property::select('id', 'property_name', 'reference_number');

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('property_name', 'ILIKE', "%{$search}%")
                        ->orWhere('reference_number', 'ILIKE', "%{$search}%");
                });
            }

            $properties = $query->orderBy('property_name')->limit(50)->get();

            return response()->json([
                'results' => $properties->map(function ($p) {
                    return [
                        'id' => $p->id,
                        'text' => $p->property_name . ' (' . ($p->reference_number ?? '') . ')',
                    ];
                })
            ]);
        } catch (\Exception $e) {
            Log::error('Error loading properties for payments: ' . $e->getMessage());
            return response()->json(['results' => []]);
        }
    }
}
