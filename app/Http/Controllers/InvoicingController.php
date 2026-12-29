<?php

namespace App\Http\Controllers;

use App\Exports\ClientInvoicesExport;
use App\Exports\TenantInvoicesExport;
use App\Exports\TenantStatementExport;
use App\Models\Client;
use App\Models\DebtorInvoice;
use App\Models\Deposit;
use App\Models\InvoiceableItem;
use App\Models\InvoiceLineItem;
use App\Models\InvoiceWorkflow;
use App\Models\LeaseAgreement;
use App\Models\Property;
use App\Models\ServiceAgreement;
use App\Models\Unit;
use App\Services\ErrorDispatcher;
use App\Services\InvoiceJournalService;
use App\Services\TenantStatementService;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;

class InvoicingController extends Controller
{
    use \App\Traits\InvoiceCreationTrait;
    use \App\Traits\PdfPageNumbers;

    /**
     * Inject the services that post invoices to the GL and bill water.
     */
    public function __construct(InvoiceJournalService $invoiceJournals, private \App\Services\WaterBillingService $water, private \App\Services\SharedUnitLeaseService $sharedUnits) {
        $this->invoiceJournals = $invoiceJournals;
    }

    /**
     * Display tenant invoices page
     */
    public function tenantInvoices()
    {
        try {
            return view('property.invoices.tenant-invoices');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading tenant invoices page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load tenant invoices page');
        }
    }

    /**
     * Display tenant invoice items listing page
     */
    public function tenantInvoiceItems()
    {
        try {
            return view('property.invoices.tenant-invoice-items');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading tenant invoice items page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load tenant invoice items page');
        }
    }

    public function tenantInvoiceDetails(Request $request, string $encryptedId)
    {
        // Detail URLs are not menu entries, so check the parent menu explicitly.
        $roleId = DB::table('cb_role_user')->where('user_id', $request->user()->id)->value('role_id');
        abort_unless(DB::table('cb_sub_module_permissions as p')
            ->join('cb_sub_modules as m', 'm.id', '=', 'p.sub_module_id')
            ->where('p.role_id', $roleId)
            ->where('m.sub_module_url', '/tenants/invoiceitems')->exists(), 403);

        try {
            $id = Crypt::decryptString($encryptedId);
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            abort(404);
        }

        // Respect the property's normal staff/zone visibility, including direct URLs.
        $invoice = DebtorInvoice::tenantInvoices()->whereHas('property')
            ->with(['tenant', 'property', 'unit', 'lease', 'paymentAllocations.payment'])
            ->findOrFail($id);
        $item = InvoiceableItem::find($invoice->item_type_id);
        $creator = DB::table('josya_users')->where('id', $invoice->created_by)->value('name');
        $deposits = Deposit::where('invoice_id', $invoice->id)->get();
        $transactions = \App\Models\TenantAccountTransaction::where('invoice_id', $invoice->id)
            ->orderBy('date_time')->orderBy('id')->get();
        $batchInvoices = filled($invoice->batch_number)
            ? DebtorInvoice::tenantInvoices()->where('batch_number', $invoice->batch_number)
                ->where('property_id', $invoice->property_id)->orderBy('id')->limit(21)->get()
            : collect();
        $arrearAudit = $invoice->is_arrear_id === 'Yes' && \Illuminate\Support\Facades\Schema::hasTable('cb_audit_logs')
            ? \App\Models\AuditLogs::where('table_name', $invoice->getTable())->where('record_id', $invoice->id)
                ->where('operation', 'historical_invoice')->latest()->first() : null;

        return view('property.invoices.tenant-invoice-details', compact(
            'invoice', 'item', 'creator', 'deposits', 'transactions', 'batchInvoices', 'arrearAudit'
        ));
    }

    /**
     * Search invoice items (AJAX)
     */
    public function searchInvoiceItems(Request $request)
    {
        try {
            $hasDateFrom = $request->filled('date_from');
            $hasDateTo = $request->filled('date_to');

            // Which date column the range filters against — whitelisted against
            // anything else the client might send.
            $dateFilterType = $request->input('date_filter_type');
            $dateColumn = in_array($dateFilterType, ['date_time', 'date_due'], true) ? $dateFilterType : 'date_time';

            // A date search must be a bounded range — reject anything open-ended or
            // wider than 30 days rather than let it fall through to an unbounded
            // scan of a 795k+ row table.
            if ($hasDateFrom || $hasDateTo) {
                if (!$hasDateFrom || !$hasDateTo) {
                    return $this->invoiceItemsRejection($request, 'Please provide both a start and end date to search.');
                }

                $dateFrom = \Carbon\Carbon::parse($request->date_from)->startOfDay();
                $dateTo = \Carbon\Carbon::parse($request->date_to)->startOfDay();

                if ($dateTo->lt($dateFrom)) {
                    return $this->invoiceItemsRejection($request, 'Date To cannot be earlier than Date From.');
                }

                if ($dateFrom->diffInDays($dateTo) > 30) {
                    return $this->invoiceItemsRejection($request, 'Date range cannot exceed 30 days. Please narrow your search.');
                }
            }

            $baseQuery = DebtorInvoice::tenantInvoices();
            $recordsTotal = (clone $baseQuery)->count();

            $query = clone $baseQuery;

            // Apply filters
            if ($hasDateFrom) {
                $query->whereDate($dateColumn, '>=', $request->date_from);
            }

            if ($hasDateTo) {
                $query->whereDate($dateColumn, '<=', $request->date_to);
            }

            // Per-column top filters
            if ($request->filled('f_date')) {
                $query->whereDate('date_time', $request->input('f_date'));
            }
            if ($request->filled('f_reference')) {
                $query->where('reference_number', 'ILIKE', '%' . $request->input('f_reference') . '%');
            }
            if ($request->filled('f_tenant')) {
                $val = $request->input('f_tenant');
                $query->whereHas('tenant', fn($q) => $q->where('names', 'ILIKE', '%' . $val . '%'));
            }
            if ($request->filled('f_property')) {
                $val = $request->input('f_property');
                $query->whereHas('property', fn($q) => $q->where('property_name', 'ILIKE', '%' . $val . '%'));
            }
            if ($request->filled('f_unit')) {
                $val = $request->input('f_unit');
                $query->whereHas('unit', fn($q) => $q->where('unit_name', 'ILIKE', '%' . $val . '%'));
            }
            if ($request->filled('f_amount') && is_numeric($request->input('f_amount'))) {
                $query->where('total_amount', (float) $request->input('f_amount'));
            }

            // No date range given — this isn't a bounded search, it's the default
            // browse view, so cap it to the 100 most recent instead of paging
            // through the entire table.
            if (!$hasDateFrom && !$hasDateTo) {
                $recentIds = (clone $query)->orderBy('date_time', 'desc')->limit(100)->pluck('id');
                $query->whereIn('id', $recentIds);
                $recordsTotal = $recentIds->count();
            }

            $recordsFiltered = (clone $query)->count();

            $columns = [
                1 => 'date_time',
                2 => 'reference_number',
                6 => 'total_amount',
            ];
            $orderIndex = (int) data_get($request->all(), 'order.0.column', 1);
            $orderBy = $columns[$orderIndex] ?? 'date_time';
            $orderDir = strtolower((string) data_get($request->all(), 'order.0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';

            $start = max((int) $request->input('start', 0), 0);
            $length = (int) $request->input('length', 25);
            if ($length <= 0) {
                $length = 25;
            }
            $length = min($length, 100);

            // Only the current page needs the relations eager-loaded — the table
            // has 795k+ rows, so loading/serializing every filtered match at once
            // (the previous behaviour) could exhaust memory/time and break the
            // DataTables ajax call with no useful error.
            $invoices = $query->with(['tenant.tenantRecord', 'property', 'unit'])
                ->orderBy($orderBy, $orderDir)
                ->skip($start)
                ->take($length)
                ->get();

            return response()->json([
                'draw' => (int) $request->input('draw', 1),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $invoices->map(function ($invoice) {
                    return [
                        'id' => $invoice->id,
                        'date_time' => $invoice->date_time ? $invoice->date_time->format('d-m-Y') : '-',
                        'reference_number' => $invoice->reference_number ?? '-',
                        'details_url' => route('invoices.tenant.items.show', Crypt::encryptString((string) $invoice->id)),
                        'tenant_name' => $invoice->tenant->names ?? '-',
                        'tenant_encrypted_id' => $invoice->tenant ? $invoice->tenant->encrypted_id : null,
                        'property_name' => $invoice->property->property_name ?? '-',
                        'property_encrypted_id' => $invoice->property ? $invoice->property->encrypted_id : null,
                        'unit_name' => $invoice->unit->unit_name ?? '-',
                        'total_amount' => number_format($invoice->total_amount, 2),
                        'current_balance' => number_format($invoice->current_balance, 2),
                        'status_name' => $invoice->status_name,
                        'current_status_id' => $invoice->current_status_id,
                        'narration' => $invoice->narration ?? '-'
                    ];
                })
            ]);
        } catch (\Throwable $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error searching invoice items: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to search invoice items'
            ], 500);
        }
    }

    /**
     * A DataTables-shaped empty response carrying a rejection message — kept as
     * HTTP 200 with an empty result set so DataTables renders it normally instead
     * of surfacing its own generic "Ajax error" popup; the frontend reads `error`
     * and shows it via toastr.
     */
    private function invoiceItemsRejection(Request $request, string $message)
    {
        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => 0,
            'recordsFiltered' => 0,
            'data' => [],
            'error' => $message,
        ]);
    }

    /**
     * Display create invoice item page
     */
    public function createInvoiceItem()
    {
        abort_unless(ManualInvoiceContextController::allowed(request()->user()), 403);
        try {
            $properties = Property::orderBy('property_name')->get(['id', 'property_name', 'reference_number']);
            return view('property.invoices.create-invoice-item', compact('properties'));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading create invoice item page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load create invoice item page');
        }
    }

    /**
     * Store new invoice item (AJAX)
     */
    public function storeInvoiceItem(Request $request)
    {
        $roleId = DB::table('cb_role_user')->where('user_id', $request->user()?->id)->value('role_id');
        abort_unless($request->user() && !$request->user()->block && \App\Services\TenantReviewAccess::roleHasPage((int) $roleId, '/tenants/invoiceitems'), 403);
        try {
            $validated = $request->validate([
                'tenant_id' => 'required|integer',
                'property_id' => 'required|integer',
                'unit_id' => 'required|integer',
                'lease_id' => 'required|integer',
                'item_type_id' => 'required|integer',
                'date_due' => 'required|date',
                'returns_period' => 'required|date',
                'total_amount' => 'required|numeric|min:0',
                'is_arrear' => 'required|in:Yes,No',
                'arrear_reason' => 'nullable|required_if:is_arrear,Yes|string|max:1000',
            ]);

            $property = Property::whereKey($validated['property_id'])->first();
            $lease = LeaseAgreement::whereKey($validated['lease_id'])->first();
            $unit = \App\Models\Unit::whereKey($validated['unit_id'])->first();
            if (!$property || !$lease || !$unit || (int) $lease->tenant_id !== (int) $validated['tenant_id']
                || (int) $lease->property_id !== (int) $property->id || (int) $lease->unit_id !== (int) $unit->id
                || (int) $unit->property_id !== (int) $property->id) {
                throw new \RuntimeException('Select the correct tenant, property, unit and lease before creating the invoice.');
            }
            if ((int) $lease->current_status_id === \App\Services\LeaseAgreementApprovalService::STATUS_REJECTED
                || in_array($lease->lease_status, ['Cancelled', 'Withdrawn'], true)) {
                throw new \RuntimeException('An invoice cannot be created against a rejected, cancelled or withdrawn lease.');
            }
            $item = InvoiceableItem::find($validated['item_type_id']);
            if (!$item) {
                throw new \RuntimeException('Select a valid invoice item.');
            }
            $period = \App\Services\InvoiceBillingService::firstOfMonth($validated['returns_period']);
            if ($item->billing_code === \App\Services\InvoiceBillingService::RENT_CODE || strtoupper(trim((string) $item->item_name)) === 'RENT') {
                if ($period < now()->startOfMonth()->toDateString() && $validated['is_arrear'] !== 'Yes') {
                    throw new \RuntimeException('For a previous rent month, select Is Arrear = Yes and enter the reason.');
                }
                if ($validated['is_arrear'] === 'Yes' && $period >= now()->startOfMonth()->toDateString()) {
                    throw new \RuntimeException('Historical rent must relate to an earlier billing month. For current or future rent, select Normal invoice.');
                }
                if ($validated['is_arrear'] === 'Yes' && (float) $validated['total_amount'] <= 0) {
                    throw new \RuntimeException('Enter the positive outstanding rent amount.');
                }
            }
            $invoice = $this->createSingleDebtorInvoice($validated);

            return response()->json([
                'success' => true,
                'message' => 'Invoice created successfully',
                'invoice' => $invoice,
                'details_url' => route('invoices.tenant.items.show', Crypt::encryptString((string) $invoice->id)),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => ['item_type_id' => [$e->getMessage()]],
            ], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error storing invoice item: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to create invoice'
            ], 500);
        }
    }

    /**
     * Display create tenant invoice page
     */
    public function createTenantInvoice()
    {
        try {
            return view('property.invoices.create-tenant-invoice');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading create tenant invoice page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load create tenant invoice page');
        }
    }

    /**
     * Display client invoices page
     */
    public function clientInvoices()
    {
        try {
            return view('property.invoices.client-invoices');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading client invoices page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load client invoices page');
        }
    }

    /**
     * Display create client invoice page
     */
    public function createClientInvoice()
    {
        try {
            return view('property.invoices.create-client-invoice');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading create client invoice page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load create client invoice page');
        }
    }

    /**
     * Get invoiceable items (AJAX)
     */
    public function getInvoiceableItems()
    {
        try {
            $items = InvoiceableItem::whereIn('applies_to', ['TENANT', 'BOTH'])
                ->orderBy('item_name', 'asc')
                ->get();
            return response()->json([
                'success' => true,
                'items' => $items
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading invoiceable items: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to load invoiceable items'
            ], 500);
        }
    }

    /**
     * Get properties for statement search (AJAX)
     */
    public function getPropertiesForStatements(Request $request)
    {
        try {
            $query = Property::select('id', 'property_name', 'reference_number');
            //->where('current_status_id', 1);

            if ($request->filled('search')) {
                $search = $request->input('search');
                $query->where(function ($q) use ($search) {
                    $q->where('property_name', 'ILIKE', "%{$search}%")
                        ->orWhere('reference_number', 'ILIKE', "%{$search}%");
                });
            }

            $properties = $query->orderBy('property_name')->limit(50)->get();

            return response()->json([
                'success' => true,
                'properties' => $properties
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading properties for statements: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to load properties'], 500);
        }
    }

    /**
     * Get tenants by property (AJAX)
     */
    public function getTenantsByProperty(Request $request)
    {
        try {
            if (!$request->filled('property_id')) {
                return response()->json(['success' => false, 'message' => 'Property ID is required'], 400);
            }

            $query = LeaseAgreement::where('property_id', $request->property_id)
                ->whereNotNull('tenant_id')
                ->with([
                    'tenant:id,names,mobile_number,national_id,reference_number,email_address',
                    'tenant.tenantRecord:id,names,phone,email,national_id',
                    'unit:id,unit_code,unit_number,unit_name',
                ])
                ->select('id', 'tenant_id', 'property_id', 'unit_id', 'ref_number');

            if ($request->filled('search')) {
                $search = $request->input('search');
                $query->whereHas('tenant', function ($q) use ($search) {
                    $q->where('reference_number', 'ILIKE', "%{$search}%")
                        ->orWhereHas('tenantRecord', function ($tr) use ($search) {
                            $tr->where('names', 'ILIKE', "%{$search}%")
                                ->orWhere('phone', 'ILIKE', "%{$search}%")
                                ->orWhere('national_id', 'ILIKE', "%{$search}%");
                        });
                });
            }

            $tenants = $query->get()
                ->filter(fn($lease) => $lease->tenant !== null)
                ->groupBy('tenant_id')
                ->map(function ($leases) {
                    $lease = $leases->first();

                    return [
                        'id' => $lease->tenant->id,
                        'encrypted_id' => \Illuminate\Support\Facades\Crypt::encrypt($lease->tenant->id),
                        'names' => $lease->tenant->names,
                        'mobile_number' => $lease->tenant->mobile_number,
                        'national_id' => $lease->tenant->national_id,
                        'reference_number' => $lease->tenant->reference_number,
                        'email_address' => $lease->tenant->email_address,
                        'unit_code' => $lease->unit->unit_code ?? 'N/A',
                        'unit_codes' => $leases->pluck('unit.unit_code')->filter(fn($code) => filled($code))->unique()->values(),
                        'unit_labels' => $this->statementUnitLabels($leases),
                        'lease_ref' => $lease->ref_number,
                    ];
                })
                ->sortBy('names', SORT_NATURAL | SORT_FLAG_CASE)
                ->values();

            return response()->json([
                'success' => true,
                'tenants' => $tenants,
                'count' => $tenants->count()
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading tenants by property: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to load tenants'], 500);
        }
    }

    /**
     * Search tenants directly by name/reference/phone/email/ID (AJAX)
     */
    public function searchTenantsDirectly(Request $request)
    {
        try {
            $search = $request->input('search', '');
            if (strlen($search) < 2) {
                return response()->json(['success' => false, 'message' => 'Enter at least 2 characters'], 400);
            }

            $tenantsRaw = Client::tenants()
                ->leftJoin('cb_tenant_records', 'cb_tenant_records.id', '=', 'sys_pm_clients.id')
                ->select(
                    'sys_pm_clients.id',
                    'sys_pm_clients.reference_number',
                    DB::raw('COALESCE(cb_tenant_records.names, sys_pm_clients.names) as tenant_name'),
                    DB::raw('COALESCE(cb_tenant_records.phone, sys_pm_clients.mobile_number) as tenant_mobile'),
                    DB::raw('COALESCE(cb_tenant_records.email, sys_pm_clients.email_address) as tenant_email'),
                    DB::raw('COALESCE(cb_tenant_records.national_id, sys_pm_clients.national_id) as tenant_national_id')
                )
                ->where(function ($q) use ($search) {
                    $q->where('sys_pm_clients.reference_number', 'ILIKE', "%{$search}%")
                        ->orWhere('cb_tenant_records.names', 'ILIKE', "%{$search}%")
                        ->orWhere('cb_tenant_records.phone', 'ILIKE', "%{$search}%")
                        ->orWhere('cb_tenant_records.email', 'ILIKE', "%{$search}%")
                        ->orWhere('cb_tenant_records.national_id', 'ILIKE', "%{$search}%")
                        ->orWhereExists(function ($sub) use ($search) {
                            $sub->select(DB::raw(1))
                                ->from('sys_pm_lease_agreements as la')
                                ->join('sys_pm_units as u', 'u.id', '=', 'la.unit_id')
                                ->whereColumn('la.tenant_id', 'sys_pm_clients.id')
                                ->where('u.unit_code', 'ILIKE', "%{$search}%");
                        });
                })
                ->orderBy('tenant_name')
                ->limit(50)
                ->get();

            $tenantIds = $tenantsRaw->pluck('id')->all();
            $unitCodesByTenant = [];
            if (!empty($tenantIds)) {
                DB::table('sys_pm_lease_agreements as la')
                    ->join('sys_pm_units as u', 'u.id', '=', 'la.unit_id')
                    ->whereIn('la.tenant_id', $tenantIds)
                    ->whereNotNull('u.unit_code')
                    ->select('la.tenant_id', 'u.unit_code')
                    ->distinct()
                    ->get()
                    ->each(function ($row) use (&$unitCodesByTenant) {
                        $unitCodesByTenant[$row->tenant_id][] = $row->unit_code;
                    });
            }

            $tenants = $tenantsRaw->map(function ($t) use ($unitCodesByTenant) {
                return [
                    'id'               => $t->id,
                    'encrypted_id'     => encrypt($t->id),
                    'names'            => $t->tenant_name ?? 'N/A',
                    'mobile_number'    => $t->tenant_mobile,
                    'email_address'    => $t->tenant_email,
                    'national_id'      => $t->tenant_national_id,
                    'reference_number' => $t->reference_number,
                    'unit_codes'       => $unitCodesByTenant[$t->id] ?? [],
                ];
            });

            return response()->json(['success' => true, 'tenants' => $tenants]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error searching tenants directly: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to search tenants'], 500);
        }
    }

    /**
     * Get properties owned by a landlord (AJAX)
     */
    public function getPropertiesByLandlord(Request $request)
    {
        try {
            if (!$request->filled('landlord_id')) {
                return response()->json(['success' => false, 'message' => 'Landlord ID is required'], 400);
            }

            try {
                $landlordId = (int) Crypt::decrypt($request->landlord_id);
            } catch (\Exception $e) {
                $landlordId = (int) $request->landlord_id;
            }

            $properties = Property::where('client_id', $landlordId)
                ->select('id', 'property_name', 'reference_number')
                ->orderBy('property_name')
                ->get();

            return response()->json(['success' => true, 'properties' => $properties]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading properties by landlord: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to load properties'], 500);
        }
    }

    /**
     * Search the tenant ledger for statement transactions and balances.
     */
    public function searchTenantInvoices(Request $request, TenantStatementService $statements)
    {
        if (!$request->filled('tenant_id')) {
            return response()->json(['success' => false, 'message' => 'Tenant ID is required'], 400);
        }

        try {
            $data = $statements->build($this->statementTenantId($request), ...$this->statementFilters($request));

            return response()->json(['success' => true] + $data);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error generating tenant statement: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Failed to generate statement'], 500);
        }
    }

    public function exportTenantStatementExcel(Request $request, TenantStatementService $statements)
    {
        try {
            $data = $this->tenantStatementExportData($request, $statements);
            if ($data === null) {
                return redirect()->back()->with('error', 'Tenant not found');
            }

            return Excel::download(new TenantStatementExport($data), $data['fileName'] . '.xlsx');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error exporting tenant statement: ' . $e->getMessage());

            return redirect()->back()->with('error', 'Failed to export tenant statement');
        }
    }

    public function exportTenantStatementPdf(Request $request, TenantStatementService $statements)
    {
        try {
            $data = $this->tenantStatementExportData($request, $statements);
            if ($data === null) {
                return redirect()->back()->with('error', 'Tenant not found');
            }

            $pdf = Pdf::loadView('property.invoices.tenant-statement-pdf', $data)
                ->setPaper('A4', 'portrait')
                ->setOption(['enable_font_subsetting' => true]);

            // Render first so the page numbers can be written on every page.
            $pdf->render();
            $this->addPdfPageNumbers($pdf->getDomPDF());

            return $pdf->download($data['fileName'] . '.pdf');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error exporting tenant statement PDF: ' . $e->getMessage());

            return redirect()->back()->with('error', 'Failed to export tenant statement PDF');
        }
    }

    private function statementTenantId(Request $request): int
    {
        try {
            return (int) Crypt::decrypt($request->input('tenant_id'));
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            return (int) $request->input('tenant_id');
        }
    }

    private function statementFilters(Request $request): array
    {
        $propertyId = $request->filled('property_id') ? (int) $request->input('property_id') : null;
        $dateType = $request->input('date_type', 'range');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        if ($dateType === 'range' && $dateFrom && $dateTo) {
            return [$propertyId, $dateFrom, $dateTo];
        }

        return [$propertyId, null, $dateType === 'end' && $dateTo ? $dateTo : null];
    }

    private function tenantStatementExportData(Request $request, TenantStatementService $statements): ?array
    {
        $tenant = Client::find($this->statementTenantId($request));
        if ($tenant === null) {
            return null;
        }

        [$propertyId, $dateFrom, $dateTo] = $this->statementFilters($request);
        $property = null;
        $units = '';
        if ($propertyId !== null) {
            $property = Property::find($propertyId);
            $leases = LeaseAgreement::where('tenant_id', $tenant->id)
                ->where('property_id', $propertyId)
                ->with('unit:id,unit_number,unit_name')
                ->get(['unit_id']);
            $units = $this->statementUnitLabels($leases)->implode(', ');
        }

        return $statements->build($tenant->id, $propertyId, $dateFrom, $dateTo) + [
            'tenantInfo' => [
                'tenant_name' => $tenant->names ?? 'N/A',
                'tenant_email' => $tenant->email_address ?? 'N/A',
                'tenant_phone' => $tenant->mobile_number ?? 'N/A',
                'property_name' => $propertyId === null ? 'All properties' : ($property?->property_name ?? 'N/A'),
                'unit_name' => $units ?: 'N/A',
            ],
            'dateFrom' => $dateFrom ? date('d M Y', strtotime($dateFrom)) : 'Beginning',
            'dateTo' => $dateTo ? date('d M Y', strtotime($dateTo)) : 'Present',
            'fileName' => 'Tenant_Statement_' . ($tenant->reference_number ?? $tenant->id) . '_' . date('Y-m-d'),
        ];
    }

    private function statementUnitLabels(Collection $leases): Collection
    {
        return $leases->map(function ($lease) {
            $number = $lease->unit?->unit_number;

            return filled($number) ? $number : $lease->unit?->unit_name;
        })->filter(fn($label) => filled($label))->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * Format date with ordinal suffix (1st, 2nd, 3rd, etc.)
     */
    private function formatOrdinalDate($date)
    {
        $timestamp = strtotime($date);
        $day = date('j', $timestamp);
        $month = date('M', $timestamp);
        $year = date('Y', $timestamp);

        $suffix = 'th';
        if ($day == 1 || $day == 21 || $day == 31) {
            $suffix = 'st';
        } elseif ($day == 2 || $day == 22) {
            $suffix = 'nd';
        } elseif ($day == 3 || $day == 23) {
            $suffix = 'rd';
        }

        return $day . $suffix . ' ' . $month . ' ' . $year;
    }

    /**
     * Search client invoices (AJAX)
     */
    public function searchClientInvoices(Request $request)
    {
        try {
            $query = DebtorInvoice::with(['client', 'property'])
                ->clientInvoices();

            // Apply filters
            if ($request->filled('client_id')) {
                $query->where('client_id', $request->client_id);
            }

            if ($request->filled('property_id')) {
                $query->where('property_id', $request->property_id);
            }

            if ($request->filled('reference_number')) {
                $query->where('reference_number', 'LIKE', '%' . $request->reference_number . '%');
            }

            if ($request->filled('status_id')) {
                $query->where('current_status_id', $request->status_id);
            }

            if ($request->filled('date_from')) {
                $query->whereDate('date_time', '>=', $request->date_from);
            }

            if ($request->filled('date_to')) {
                $query->whereDate('date_time', '<=', $request->date_to);
            }

            $invoices = $query->orderBy('date_time', 'desc')->get();

            return response()->json([
                'success' => true,
                'invoices' => $invoices->map(function ($invoice) {
                    return [
                        'id' => $invoice->id,
                        'reference_number' => $invoice->reference_number ?? '-',
                        'client_name' => $invoice->client->names ?? '-',
                        'property_name' => $invoice->property->property_name ?? '-',
                        'date_time' => $invoice->date_time ? $invoice->date_time->format('d-m-Y') : '-',
                        'date_due' => $invoice->date_due ? $invoice->date_due->format('d-m-Y') : '-',
                        'total_amount' => number_format($invoice->total_amount, 2),
                        'current_balance' => number_format($invoice->current_balance, 2),
                        'comm_ammount' => number_format($invoice->comm_ammount ?? 0, 2),
                        'payable_amount' => number_format($invoice->payable_amount ?? 0, 2),
                        'status' => $invoice->status_name,
                        'narration' => $invoice->narration ?? '-'
                    ];
                })
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error searching client invoices: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to search invoices'
            ], 500);
        }
    }

    /**
     * Create tenant invoice (AJAX)
     */
    public function storeTenantInvoice(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'tenant_id' => 'required|exists:sys_pm_clients,id',
                'lease_id' => 'required|exists:sys_pm_lease_agreements,id',
                'unit_id' => 'required|exists:sys_pm_units,id',
                'property_id' => 'required|exists:sys_pm_properties,id',
                'date_due' => 'required|date',
                'narration' => 'required|string',
                'line_items' => 'required|array|min:1',
                'line_items.*.item_id' => 'required',
                'line_items.*.amount' => 'required|numeric|min:0',
                'line_items.*.quantity' => 'required|numeric|min:1'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            DB::beginTransaction();

            // Calculate total amount
            $totalAmount = 0;
            foreach ($request->line_items as $item) {
                $totalAmount += $item['amount'] * $item['quantity'];
            }

            // Generate reference number
            $referenceNumber = 'TI-' . date('Ymd') . '-' . str_pad(DebtorInvoice::tenantInvoices()->count() + 1, 5, '0', STR_PAD_LEFT);

            // Create invoice
            $invoice = DebtorInvoice::create([
                'date_time' => now(),
                'date_due' => $request->date_due,
                'debtor_type_id' => 2, // Tenant invoice
                'tenant_id' => $request->tenant_id,
                'lease_id' => $request->lease_id,
                'unit_id' => $request->unit_id,
                'property_id' => $request->property_id,
                'client_id' => $request->client_id ?? null,
                'zone_id' => $request->zone_id ?? null,
                'sla_id' => $request->sla_id ?? null,
                'reference_number' => $referenceNumber,
                'narration' => $request->narration,
                'total_amount' => $totalAmount,
                'current_balance' => $totalAmount,
                'current_status_id' => 1, // Pending
                'created_by' => Auth::id(),
                'created_date' => now()
            ]);

            // Create line items
            foreach ($request->line_items as $item) {
                InvoiceLineItem::create([
                    'parent_id' => $invoice->id,
                    'item_id' => $item['item_id'],
                    'quantity' => $item['quantity'],
                    'amount' => $item['amount'],
                    'current_status_id' => 1
                ]);
            }

            // Create workflow entry
            InvoiceWorkflow::create([
                'parent_id' => $invoice->id,
                'action_by_id' => Auth::id(),
                'action_position_id' => 1,
                'action_id' => 1,
                'action_date_time' => now(),
                'remark' => 'Created invoice: ' . $request->narration
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Tenant invoice created successfully',
                'invoice' => [
                    'id' => $invoice->id,
                    'reference_number' => $invoice->reference_number
                ]
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            ErrorDispatcher::dispatch($e);
            Log::error('Error creating tenant invoice: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to create tenant invoice'
            ], 500);
        }
    }

    /**
     * Create client invoice (AJAX)
     */
    public function storeClientInvoice(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'client_id' => 'required|exists:sys_pm_clients,id',
                'date_due' => 'required|date',
                'narration' => 'required|string',
                'line_items' => 'required|array|min:1',
                'line_items.*.item_id' => 'required',
                'line_items.*.amount' => 'required|numeric|min:0',
                'line_items.*.quantity' => 'required|numeric|min:1',
                'comm_per' => 'nullable|numeric|min:0|max:100',
                'vat_per' => 'nullable|numeric|min:0|max:100'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            DB::beginTransaction();

            // Calculate amounts
            $totalAmount = 0;
            foreach ($request->line_items as $item) {
                $totalAmount += $item['amount'] * $item['quantity'];
            }

            $commPer = $request->comm_per ?? 0;
            $vatPer = $request->vat_per ?? 0;

            $commissionableAmount = $totalAmount;
            $commAmount = ($commissionableAmount * $commPer) / 100;
            $vatOnCommission = ($commAmount * $vatPer) / 100;
            $payableAmount = $totalAmount - $commAmount;

            // Generate reference number
            $referenceNumber = 'CI-' . date('Ymd') . '-' . str_pad(DebtorInvoice::clientInvoices()->count() + 1, 5, '0', STR_PAD_LEFT);

            // Create invoice
            $invoice = DebtorInvoice::create([
                'date_time' => now(),
                'date_due' => $request->date_due,
                'debtor_type_id' => 3, // Client invoice (not tenant)
                'client_id' => $request->client_id,
                'property_id' => $request->property_id ?? null,
                'reference_number' => $referenceNumber,
                'narration' => $request->narration,
                'total_amount' => $totalAmount,
                'current_balance' => $totalAmount,
                'comm_per' => $commPer,
                'comm_ammount' => $commAmount,
                'commisionable_amount' => $commissionableAmount,
                'payable_amount' => $payableAmount,
                'vat_per' => $vatPer,
                'vat_on_commission' => $vatOnCommission,
                'current_status_id' => 1, // Pending
                'created_by' => Auth::id(),
                'created_date' => now()
            ]);

            // Create line items
            foreach ($request->line_items as $item) {
                InvoiceLineItem::create([
                    'parent_id' => $invoice->id,
                    'item_id' => $item['item_id'],
                    'quantity' => $item['quantity'],
                    'amount' => $item['amount'],
                    'current_status_id' => 1
                ]);
            }

            // Create workflow entry
            InvoiceWorkflow::create([
                'parent_id' => $invoice->id,
                'action_by_id' => Auth::id(),
                'action_position_id' => 1,
                'action_id' => 1,
                'action_date_time' => now(),
                'remark' => 'Created invoice: ' . $request->narration
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Client invoice created successfully',
                'invoice' => [
                    'id' => $invoice->id,
                    'reference_number' => $invoice->reference_number
                ]
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            ErrorDispatcher::dispatch($e);
            Log::error('Error creating client invoice: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to create client invoice'
            ], 500);
        }
    }

    /**
     * Export tenant invoices to Excel
     */
    public function exportTenantInvoices(Request $request)
    {
        try {
            $query = DebtorInvoice::with(['tenant.tenantRecord', 'property', 'unit', 'lease'])
                ->tenantInvoices();

            // Apply same filters as search
            if ($request->filled('tenant_id')) {
                $query->where('tenant_id', $request->tenant_id);
            }
            if ($request->filled('property_id')) {
                $query->where('property_id', $request->property_id);
            }
            if ($request->filled('reference_number')) {
                $query->where('reference_number', 'LIKE', '%' . $request->reference_number . '%');
            }
            if ($request->filled('status_id')) {
                $query->where('current_status_id', $request->status_id);
            }
            if ($request->filled('date_from')) {
                $query->whereDate('date_time', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $query->whereDate('date_time', '<=', $request->date_to);
            }

            $invoices = $query->orderBy('date_time', 'desc')->get();

            $fileName = 'tenant_invoices_' . date('Ymd_His') . '.xlsx';

            return Excel::download(new TenantInvoicesExport($invoices), $fileName);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error exporting tenant invoices: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to export tenant invoices');
        }
    }

    /**
     * Export client invoices to Excel
     */
    public function exportClientInvoices(Request $request)
    {
        try {
            $query = DebtorInvoice::with(['client', 'property'])
                ->clientInvoices();

            // Apply same filters as search
            if ($request->filled('client_id')) {
                $query->where('client_id', $request->client_id);
            }
            if ($request->filled('property_id')) {
                $query->where('property_id', $request->property_id);
            }
            if ($request->filled('reference_number')) {
                $query->where('reference_number', 'LIKE', '%' . $request->reference_number . '%');
            }
            if ($request->filled('status_id')) {
                $query->where('current_status_id', $request->status_id);
            }
            if ($request->filled('date_from')) {
                $query->whereDate('date_time', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $query->whereDate('date_time', '<=', $request->date_to);
            }

            $invoices = $query->orderBy('date_time', 'desc')->get();

            $fileName = 'client_invoices_' . date('Ymd_His') . '.xlsx';

            return Excel::download(new ClientInvoicesExport($invoices), $fileName);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error exporting client invoices: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to export client invoices');
        }
    }

    /**
     * Get tenants for dropdown (AJAX)
     */
    public function getTenants(Request $request)
    {
        try {
            $search = $request->search;

            $tenants = Client::tenants()
                ->select(['id', 'names', 'mobile_number', 'reference_number'])
                ->when($search, function ($query, $search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('names', 'LIKE', "%{$search}%")
                            ->orWhere('mobile_number', 'LIKE', "%{$search}%")
                            ->orWhere('reference_number', 'LIKE', "%{$search}%");
                    });
                })
                ->limit(50)
                ->get();

            return response()->json([
                'success' => true,
                'tenants' => $tenants
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching tenants: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch tenants'
            ], 500);
        }
    }

    /**
     * Get clients for dropdown (AJAX)
     */
    public function getClients(Request $request)
    {
        try {
            $search = $request->search;

            $clients = Client::typeOne()
                ->select(['id', 'names', 'mobile_number', 'reference_number'])
                ->when($search, function ($query, $search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('names', 'LIKE', "%{$search}%")
                            ->orWhere('mobile_number', 'LIKE', "%{$search}%")
                            ->orWhere('reference_number', 'LIKE', "%{$search}%");
                    });
                })
                ->limit(50)
                ->get();

            return response()->json([
                'success' => true,
                'clients' => $clients
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching clients: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch clients'
            ], 500);
        }
    }

    /**
     * Get properties by client (AJAX)
     */
    public function getPropertiesByClient(Request $request, $clientId)
    {
        try {
            $properties = Property::where('client_id', $clientId)
                ->select(['id', 'property_name', 'reference_number'])
                ->get();

            return response()->json([
                'success' => true,
                'properties' => $properties
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching properties: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch properties'
            ], 500);
        }
    }

    /**
     * Get units by property (AJAX)
     */
    public function getUnitsByProperty(Request $request, $propertyId)
    {
        try {
            $units = Unit::where('property_id', $propertyId)
                ->select(['id', 'unit_name', 'reference_number'])
                ->get();

            return response()->json([
                'success' => true,
                'units' => $units
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching units: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch units'
            ], 500);
        }
    }

    /**
     * Get leases by tenant (AJAX)
     */
    public function getLeasesByTenant(Request $request, $tenantId)
    {
        try {
            $leases = LeaseAgreement::where('tenant_id', $tenantId)
                ->with(['property', 'unit'])
                ->select(['id', 'ref_number', 'property_id', 'unit_id', 'date_start', 'date_end'])
                ->get();

            return response()->json([
                'success' => true,
                'leases' => $leases->map(function ($lease) {
                    return [
                        'id' => $lease->id,
                        'ref_number' => $lease->ref_number,
                        'property_id' => $lease->property_id,
                        'unit_id' => $lease->unit_id,
                        'property_name' => $lease->property->property_name ?? '-',
                        'unit_name' => $lease->unit->unit_name ?? '-',
                        'date_start' => $lease->date_start ? $lease->date_start->format('d-m-Y') : '-',
                        'date_end' => $lease->date_end ? $lease->date_end->format('d-m-Y') : '-'
                    ];
                })
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching leases: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch leases'
            ], 500);
        }
    }

    /**
     * Display tenant deposits page
     */
    public function tenantDeposits()
    {
        try {
            return view('property.deposits.tenant-deposits');
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading tenant deposits page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load tenant deposits page');
        }
    }

    /**
     * Search deposits (AJAX)
     */
    public function searchDeposits(Request $request)
    {
        try {
            $query = Deposit::with(['tenant.tenantRecord', 'property', 'unit', 'lease']);

            // Apply filters
            if ($request->filled('tenant_id')) {
                $query->where('tenant_id', $request->tenant_id);
            }

            if ($request->filled('property_id')) {
                $query->where('property_id', $request->property_id);
            }

            if ($request->filled('reference_number')) {
                $query->where('reference_number', 'LIKE', '%' . $request->reference_number . '%');
            }

            if ($request->filled('date_from')) {
                $query->whereDate('date_time', '>=', $request->date_from);
            }

            if ($request->filled('date_to')) {
                $query->whereDate('date_time', '<=', $request->date_to);
            }

            // Limit to latest 100 if no specific filters
            if (!$request->filled('tenant_id') && !$request->filled('date_from') && !$request->filled('date_to')) {
                $deposits = $query->orderBy('date_time', 'desc')->limit(100)->get();
            } else {
                $deposits = $query->orderBy('date_time', 'desc')->get();
            }

            return response()->json([
                'success' => true,
                'deposits' => $deposits->map(function ($deposit) {
                    return [
                        'id' => $deposit->id,
                        'reference_number' => $deposit->reference_number ?? '-',
                        'tenant_name' => $deposit->tenant->names ?? '-',
                        'property_name' => $deposit->property->property_name ?? '-',
                        'unit_name' => $deposit->unit->unit_name ?? '-',
                        'date_time' => $deposit->date_time ? $deposit->date_time->format('d-m-Y') : '-',
                        'amount' => number_format($deposit->amount, 2),
                        'payment_mode' => $deposit->payment_mode ?? '-',
                        'held_by' => $deposit->held_by ?? 'Not specified',
                        'narration' => $deposit->narration ?? '-'
                    ];
                })
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error searching deposits: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to search deposits'
            ], 500);
        }
    }

    /**
     * Get deposit details with linked invoices (AJAX)
     */
    public function getDepositDetails($id)
    {
        try {
            $deposit = Deposit::with(['tenant.tenantRecord', 'property', 'unit', 'lease'])->findOrFail($id);

            // Get linked invoices - assuming there's a relationship or join table
            // If deposits link directly to invoices via invoice_id field in deposits table
            $invoices = collect();

            // Check if there's a direct invoice_id relationship
            if (isset($deposit->invoice_id) && $deposit->invoice_id) {
                $invoices = DebtorInvoice::where('id', $deposit->invoice_id)->get();
            }
            // Or if there's a many-to-many relationship through allocations
            else {
                $invoices = $deposit->invoices ?? collect();
            }

            return response()->json([
                'success' => true,
                'deposit' => [
                    'id' => $deposit->id,
                    'reference_number' => $deposit->reference_number ?? 'N/A',
                    'date_time' => $deposit->date_time ? $deposit->date_time->format('d M Y') : 'N/A',
                    'amount' => number_format($deposit->amount, 2),
                    'payment_mode' => $deposit->payment_mode ?? 'N/A',
                    'narration' => $deposit->narration,
                    'tenant_name' => $deposit->tenant->names ?? 'N/A',
                    'property_name' => $deposit->property->property_name ?? 'N/A',
                    'unit_name' => $deposit->unit->unit_name ?? 'N/A'
                ],
                'invoices' => $invoices->map(function ($invoice) {
                    return [
                        'id' => $invoice->id,
                        'reference_number' => $invoice->reference_number ?? 'N/A',
                        'date_time' => $invoice->date_time ? $invoice->date_time->format('d M Y') : 'N/A',
                        'date_due' => $invoice->date_due ? $invoice->date_due->format('d M Y') : 'N/A',
                        'narration' => $invoice->narration ?? 'N/A',
                        'total_amount' => number_format($invoice->total_amount, 2),
                        'current_balance' => number_format($invoice->current_balance, 2),
                        'current_status_id' => $invoice->current_status_id,
                        'status_name' => $invoice->status_name
                    ];
                })
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading deposit details: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to load deposit details'
            ], 500);
        }
    }

    /**
     * Display deposit details with linked invoices
     */
    public function depositDetails($id)
    {
        try {
            $deposit = Deposit::with(['tenant.tenantRecord', 'property', 'unit', 'lease', 'invoices', 'allocations.invoice'])
                ->findOrFail($id);

            return view('property.deposits.deposit-details', compact('deposit'));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading deposit details: ' . $e->getMessage());
            return redirect()->route('deposits.tenant.index')->with('error', 'Failed to load deposit details');
        }
    }

    /**
     * Display invoice generation page
     */
    public function showGenerateInvoices()
    {
        try {
            // The page offers next month first, so the units it would skip are listed for that month
            $sharedUnits = $this->sharedUnits->forMonth(now()->startOfMonth()->addMonth()->toDateString());

            return view('property.invoices.generate-invoices', compact('sharedUnits'));
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading generate invoices page: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to load generate invoices page');
        }
    }

    /**
     * Get months where invoices have already been generated for current year (AJAX)
     */
    public function getGeneratedMonths(Request $request)
    {
        try {
            $year = $request->input('year', date('Y'));

            // Get months from the generated invoice months tracking table
            $generatedMonths = DB::table('sys_pm_generated_invoice_months')
                ->where('month_year', 'LIKE', $year . '-%')
                ->pluck('month_year')
                ->toArray();

            return response()->json([
                'success' => true,
                'generated_months' => $generatedMonths
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching generated months: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch generated months'
            ], 500);
        }
    }

    /**
     * Get generation history with details (AJAX)
     */
    public function getGenerationHistory(Request $request)
    {
        try {
            // Get generation history with user details
            $history = DB::table('sys_pm_generated_invoice_months as g')
                ->leftJoin('josya_users as u', 'g.generated_by', '=', 'u.id')
                ->select(
                    'g.month_year',
                    'g.invoice_count',
                    'g.generated_by',
                    'g.generated_at',
                    'u.name as generated_by_name'
                )
                ->orderBy('g.generated_at', 'desc')
                ->limit(10)
                ->get();

            Log::info('Generation history fetched: ' . $history->count() . ' records');

            return response()->json([
                'success' => true,
                'history' => $history
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error fetching generation history: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch generation history'
            ], 500);
        }
    }

    /**
     * Process bulk invoice generation (AJAX)
     */
    public function processGenerateInvoices(Request $request)
    {
        try {
            // Validate request
            $validated = $request->validate([
                'billing_month' => 'required|date_format:Y-m',
            ]);

            $billingMonth = $validated['billing_month'];
            $billingDate = $billingMonth . '-01';
            $billingDateFormatted = date('Y-m-d', strtotime($billingDate));

            // Check if this month has already been generated
            $alreadyGenerated = DB::table('sys_pm_generated_invoice_months')
                ->where('month_year', $billingMonth)
                ->exists();

            if ($alreadyGenerated) {
                return response()->json([
                    'success' => false,
                    'message' => "Invoices for " . date('F Y', strtotime($billingDate)) . " have already been generated."
                ], 422);
            }

            // Get VAT on commission setting
            $vatOnCommission = DB::table('sys_set_global_settings')
                ->select('vat_on_commission')
                ->first();

            $vatOnCommRate = $vatOnCommission->vat_on_commission ?? 0;

            // A rejected lease keeps lease_status Active, so it is excluded by its approval status
            // (legacy leases are Active with status 1, so this cannot filter on "approved").
            $rejectedLease = \App\Services\LeaseAgreementApprovalService::STATUS_REJECTED;

            // The duplicate guard also recognises legacy invoices, which have no item_type_id (see the service).
            $itemMatch = \App\Services\InvoiceBillingService::sameItemCondition('existing', 'src.item_id', 'src.item_name');
            $billingHold = \App\Models\TenantExitReview::billingHoldQuery($billingDateFormatted)
                ?->selectRaw('1')->whereColumn('tenant_exit_reviews.lease_id', 'src.lease_id');
            $holdCondition = $billingHold ? 'AND NOT EXISTS ('.$billingHold->toSql().')' : '';

            $unitBilling = '';
            if (\App\Models\UnitChange::installed()) {
                $due = \App\Models\UnitChange::whereIn('state',['scheduled','blocked'])
                    ->whereIn('kind', ['movement', 'rent'])
                    ->whereIn('unit_id', LeaseAgreement::query()->billable()->select('unit_id'))
                    ->whereDate('effective_on', '<=', $billingDateFormatted)->first();
                if ($due) {
                    return response()->json(['success'=>false,'message'=>'Complete '.$due->reference().
                        ' in Unit Change Approvals before generating this month. Check the effective date and scheduler.'],422);
                }
                // A legacy unit code alone is insufficient evidence of a rent-free occupancy.
                $unitBilling = ' AND ' . \App\Services\InvoiceBillingService::unitPaysRentSql('src.unit_id', $billingDateFormatted);
            }

            // A lease that has not started yet is not billed
            $started = \App\Services\InvoiceBillingService::leaseStartedSql('l', $billingDateFormatted);

            // Two leases on one unit: neither is billed until staff end the wrong one
            $sharedUnits = $this->sharedUnits->forMonth($billingDateFormatted);
            $sharedCondition = $sharedUnits->isEmpty() ? '' : 'AND src.unit_id NOT IN (' . $sharedUnits->keys()->map(fn ($id) => (int) $id)->implode(',') . ')';

            // PostgreSQL invoice generation query
            $sql = "
                INSERT INTO sys_pm_debtors_invoices(
                    date_time,
                    date_due,
                    returns_period,
                    zone_id,
                    property_id,
                    unit_id,
                    lease_id,
                    tenant_id,
                    client_id,
                    sla_id,
                    created_by,
                    reference_number,
                    batch_number,
                    narration,
                    debtor_type_id,
                    total_amount,
                    trans_details,
                    current_status_id,
                    processed,
                    comm_ammount,
                    comm_per,
                    vat_ammount,
                    vat_per,
                    commisionable_amount,
                    payable_amount,
                    item_type_id,
                    return_type_id,
                    cycle_id,
                    current_balance,
                    occupancy_status_id,
                    field_officer_id,
                    zone_supervisor_id,
                    zone_manager_id,
                    vat_on_commission,
                    override_period_check,
                    created_at
                )
                SELECT
                    ?::date AS date_time,
                    ?::date AS date_due,
                    ?::date AS returns_period,
                    src.zone_id,
                    src.property_id,
                    src.unit_id,
                    src.lease_id,
                    src.tenant_id,
                    src.client_id,
                    src.sla_id,
                    ? AS created_by,
                    CONCAT(
                        'INV',
                        TO_CHAR(?::date, 'YYYY'),
                        TO_CHAR(?::date, 'FMMM'),
                        src.unit_code,
                        '-',
                        src.item_name,
                        ' for ',
                        TO_CHAR(?::date, 'Month YYYY'),
                        '-',
                        src.lease_id
                    ) AS reference_number,
                    ? AS batch_number,
                    CONCAT(src.item_name, ' FOR ', TO_CHAR(?::date, 'FMMonth YYYY')) AS narration,
                    2 AS debtor_type_id,
                    src.base_amount AS total_amount,
                    CONCAT('18:', src.lease_id, ':', EXTRACT(EPOCH FROM NOW())::bigint) AS trans_details,
                    1 AS current_status_id,
                    'No' AS processed,
                    CASE
                        WHEN src.commissionable = 'Yes' THEN
                            CASE
                                WHEN src.vat_able = 'Yes' THEN
                                    ROUND(
                                        (src.base_amount - ROUND(src.base_amount * 16 / 116, 2))
                                        * (src.commission_percentage / 100),
                                        2
                                    )
                                ELSE
                                    ROUND(src.base_amount * (src.commission_percentage / 100), 2)
                            END
                        ELSE 0.00
                    END AS comm_ammount,
                    CASE
                        WHEN src.commissionable = 'Yes' THEN src.commission_percentage
                        ELSE 0.00
                    END AS comm_per,
                    CASE
                        WHEN src.vat_able = 'Yes' THEN
                            ROUND(src.base_amount * 16 / 116, 2)
                        ELSE 0.00
                    END AS vat_ammount,
                    16.00 AS vat_per,
                    CASE
                        WHEN src.commissionable = 'Yes' THEN
                            CASE
                                WHEN src.vat_able = 'Yes' THEN
                                    src.base_amount - ROUND(src.base_amount * 16 / 116, 2)
                                ELSE
                                    src.base_amount
                            END
                        ELSE 0.00
                    END AS commisionable_amount,
                    CASE
                        WHEN src.commissionable = 'Yes' THEN
                            CASE
                                WHEN src.vat_able = 'Yes' THEN
                                    ROUND(
                                        src.base_amount -
                                        ROUND(
                                            (src.base_amount - ROUND(src.base_amount * 16 / 116, 2))
                                            * (src.commission_percentage / 100),
                                            2
                                        ),
                                        2
                                    )
                                ELSE
                                    ROUND(src.base_amount - ROUND(src.base_amount * (src.commission_percentage / 100), 2), 2)
                            END
                        ELSE src.base_amount
                    END AS payable_amount,
                    src.item_id AS item_type_id,
                    src.item_name AS return_type_id,
                    1 AS cycle_id,
                    src.base_amount AS current_balance,
                    src.occupancy_status_id,
                    src.field_officer_id,
                    src.zone_supervisor_id,
                    src.zone_manager_id,
                    CASE
                        WHEN src.commissionable = 'Yes' THEN
                            ROUND(
                                CASE
                                    WHEN src.vat_able = 'Yes' THEN
                                        ROUND(
                                            (src.base_amount - ROUND(src.base_amount * 16 / 116, 2))
                                            * (src.commission_percentage / 100),
                                            2
                                        ) * (? / 100)
                                    ELSE
                                        ROUND(src.base_amount * (src.commission_percentage / 100), 2)
                                        * (? / 100)
                                END,
                                2
                            )
                        ELSE 0.00
                    END AS vat_on_commission,
                    1 AS override_period_check,
                    NOW() AS created_at
                FROM (
                    -- RENT — one per active lease with a rent amount set
                    SELECT
                        l.zone_id, l.property_id, l.unit_id, l.id AS lease_id, l.tenant_id, l.client_id, l.sla_id,
                        u.unit_code, i.item_name, i.id AS item_id, 'Yes' AS commissionable, -- rent is always commissionable
                        u.rent_amount AS base_amount,
                        u.vat_able,
                        COALESCE(sla.commission_percentage, 0) AS commission_percentage, -- no SLA (or no percentage) means no commission, never NULL
                        u.occupancy_status_id, p.field_officer_id, p.zone_supervisor_id, p.zone_manager_id
                    FROM sys_pm_lease_agreements l
                    INNER JOIN sys_pm_units u ON u.id = l.unit_id
                    INNER JOIN sys_pm_properties p ON p.id = l.property_id
                    LEFT JOIN sys_pm_service_agreements sla
                        ON sla.id = (
                            SELECT sla2.id
                            FROM sys_pm_service_agreements sla2
                            WHERE sla2.property_id = l.property_id
                            ORDER BY sla2.date_start DESC NULLS LAST, sla2.id DESC
                            LIMIT 1
                        )
                    CROSS JOIN sys_set_invoiceable_items i
                    WHERE
                        i.billing_code = '0024'
                        AND l.lease_status = 'Active'
                        AND (l.current_status_id IS NULL OR l.current_status_id <> {$rejectedLease})
                        AND {$started}
                        AND u.rent_amount > 0

                    UNION ALL

                    -- Service Charge — lease-level override takes priority; falls back to the
                    -- property's current SLA (service_charges_selected = 1 with a non-zero cost)
                    -- when the lease agreement doesn't specify its own amount. Resolved by
                    -- property_id (most recent date_start), not l.sla_id — that column is not
                    -- populated on leases, and this way every lease at a property shares the
                    -- same SLA-derived charge, same as resolveSlaId() in LeasesController.
                    SELECT
                        l.zone_id, l.property_id, l.unit_id, l.id AS lease_id, l.tenant_id, l.client_id, l.sla_id,
                        u.unit_code, i.item_name, i.id AS item_id, i.commissionable,
                        COALESCE(l.service_charges_amount, sla.service_charges_cost) AS base_amount,
                        'No' AS vat_able, -- only rent carries VAT
                        COALESCE(sla.commission_percentage, 0) AS commission_percentage, -- no SLA (or no percentage) means no commission, never NULL
                        u.occupancy_status_id, p.field_officer_id, p.zone_supervisor_id, p.zone_manager_id
                    FROM sys_pm_lease_agreements l
                    INNER JOIN sys_pm_units u ON u.id = l.unit_id
                    INNER JOIN sys_pm_properties p ON p.id = l.property_id
                    LEFT JOIN sys_pm_service_agreements sla
                        ON sla.id = (
                            SELECT sla2.id
                            FROM sys_pm_service_agreements sla2
                            WHERE sla2.property_id = l.property_id
                            ORDER BY sla2.date_start DESC NULLS LAST, sla2.id DESC
                            LIMIT 1
                        )
                    CROSS JOIN sys_set_invoiceable_items i
                    WHERE
                        i.billing_code = '2001'
                        AND l.lease_status = 'Active'
                        AND (l.current_status_id IS NULL OR l.current_status_id <> {$rejectedLease})
                        AND {$started}
                        AND (
                            (l.service_charges_amount IS NOT NULL AND l.service_charges_amount > 0)
                            OR (
                                l.service_charges_amount IS NULL
                                AND sla.service_charges_selected = 1
                                AND sla.service_charges_cost IS NOT NULL
                                AND sla.service_charges_cost > 0
                            )
                        )
                ) src
                WHERE NOT EXISTS (
                    SELECT 1
                    FROM sys_pm_debtors_invoices existing
                    WHERE existing.lease_id = src.lease_id
                      AND {$itemMatch}
                      AND existing.returns_period = ?::date
                )
                {$holdCondition}
                {$unitBilling}
                {$sharedCondition}
                ORDER BY src.lease_id
            ";

            DB::beginTransaction();

            try {
                // Serialize the vacancy handover with this batch's lease selection.
                $heldLeases = 0;
                if ($billingHold) {
                    $activeLeases = LeaseAgreement::query()->billable()->select('id');
                    (clone $activeLeases)->orderBy('id')->lockForUpdate()->get();
                    $heldLeases = \App\Models\TenantExitReview::billingHoldQuery($billingDateFormatted)
                        ->whereIn('lease_id', $activeLeases)->distinct()->count('lease_id');
                }

                // Minute-precision batch identifier shared by every invoice this run
                // creates — replaces matching by created_by + a time window (fragile:
                // two runs close together, or a slow query, could bleed into each
                // other). Checked manually against existing batches; on the rare
                // collision (two runs within the same minute) a 2-digit disambiguator
                // is appended.
                $batchNumber = now()->format('YmdHi');
                $suffix = 0;
                while (DB::table('sys_pm_generated_invoice_months')->where('batch_number', $batchNumber)->exists()) {
                    $suffix++;
                    if ($suffix > 99) {
                        throw new \RuntimeException('Could not generate a unique batch number, please try again.');
                    }
                    $batchNumber = now()->format('YmdHi') . sprintf('%02d', $suffix);
                }

                // Create the tracking row first as a placeholder, filled in once
                // generation actually succeeds. Since this is inside the same
                // transaction as everything below, a failure anywhere rolls this
                // back too — it never lingers as a stale/incomplete record.
                $trackingId = DB::table('sys_pm_generated_invoice_months')->insertGetId([
                    'month_year' => $billingMonth,
                    'batch_number' => $batchNumber,
                    'invoice_count' => 0,
                    'generated_by' => Auth::id(),
                    'generated_at' => now(),
                    'notes' => 'Generation in progress',
                ]);

                // Execute the invoice generation query
                $insertedRows = DB::insert($sql, [
                    $billingDateFormatted,              // date_time: dated the 1st of the billing month, like legacy (it was the generation time)
                    $billingDateFormatted,              // date_due
                    $billingDateFormatted,              // returns_period (same billing month as date_due)
                    Auth::id(),                          // created_by
                    $billingDateFormatted,              // for reference year (YYYY)
                    $billingDateFormatted,              // for reference month number (M)
                    $billingDateFormatted,              // for reference month name (Month YYYY)
                    $batchNumber,                        // batch_number
                    $billingDateFormatted,               // for narration month name (Month YYYY)
                    $vatOnCommRate,                      // vat_on_commission rate (first)
                    $vatOnCommRate,                      // vat_on_commission rate (second)
                    $billingDateFormatted,               // NOT EXISTS guard: skip leases already invoiced for this period
                    ...($billingHold?->getBindings() ?? []),
                ]);

                // Insert DR entries into the tenant accounts ledger for each generated invoice
                $drSql = "
                    INSERT INTO sys_pm_tenants_accounts_trans (
                        date_time,
                        narration,
                        pay_for,
                        dr_cr,
                        debit_amount,
                        credit_amount,
                        entry_ref,
                        del_status,
                        invoice_number,
                        invoice_id,
                        zone_id,
                        property_id,
                        unit_id,
                        lease_id,
                        client_id,
                        tenant_id,
                        sla_id,
                        field_officer_id,
                        zone_supervisor_id,
                        zone_manager_id,
                        current_status_id
                    )
                    SELECT
                        inv.date_time,
                        inv.narration,
                        i.item_name                     AS pay_for,
                        'DR'                            AS dr_cr,
                        inv.total_amount                AS debit_amount,
                        0.00                            AS credit_amount,
                        inv.trans_details               AS entry_ref,
                        'Not Deleted'                   AS del_status,
                        inv.reference_number            AS invoice_number,
                        inv.id                          AS invoice_id,
                        inv.zone_id,
                        inv.property_id,
                        inv.unit_id,
                        inv.lease_id,
                        inv.client_id,
                        inv.tenant_id,
                        inv.sla_id,
                        inv.field_officer_id,
                        inv.zone_supervisor_id,
                        inv.zone_manager_id,
                        1                               AS current_status_id
                    FROM sys_pm_debtors_invoices inv
                    LEFT JOIN sys_set_invoiceable_items i ON i.id = inv.item_type_id
                    WHERE inv.batch_number = ?
                ";

                DB::statement($drSql, [$batchNumber]);

                // One GL journal per property for the whole run, in the same transaction (off until the accountant agrees the timing).
                $this->invoiceJournals->postBatch($batchNumber, (int) Auth::id());

                // Get count of inserted records — exact match on batch_number now,
                // not a fuzzy created_by + time-window guess.
                $generatedCount = DB::table('sys_pm_debtors_invoices')
                    ->where('batch_number', $batchNumber)
                    ->count();

                // Fixed water uses the same invoice and journal path; a property with a faulty setup is skipped, not the run.
                $water = $this->water->generateFixedForRun($billingDateFormatted, $billingDateFormatted, $batchNumber);
                $generatedCount += $water['count'];
                $waterNote = $water['skipped'] ? ' Fixed water not billed: ' . implode(' | ', $water['skipped']) : '';
                $unitsSkipped = $this->sharedUnits->lines($sharedUnits);
                $unitNote = $unitsSkipped ? ' Units not billed, more than one active lease: ' . implode(' | ', $unitsSkipped) : '';
                // Fill in the tracking row created above with the final outcome.
                DB::table('sys_pm_generated_invoice_months')
                    ->where('id', $trackingId)
                    ->update([
                        'invoice_count' => $generatedCount,
                        'notes' => "Generated {$generatedCount} invoices. {$heldLeases} lease(s) held for Tenant Exit Accounts review.{$unitNote}{$waterNote}",
                    ]);

                app(\App\Services\ReturnFinancialRefreshService::class)->invoicesChanged(
                    DB::table('sys_pm_debtors_invoices')->where('batch_number', $batchNumber)
                        ->distinct()->get(['property_id', 'returns_period']), 'Monthly invoices posted', (int) Auth::id());
                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => "Successfully generated {$generatedCount} invoices for " . date('F Y', strtotime($billingDate))
                        . ($heldLeases ? ". {$heldLeases} lease(s) held for Tenant Exit Accounts review." : ''),
                    'count' => $generatedCount,
                    'held_for_accounts' => $heldLeases,
                    'water_skipped' => $water['skipped'],
                    'units_skipped' => $unitsSkipped,
                ]);
            } catch (\PDOException $e) {
                DB::rollBack();
                ErrorDispatcher::dispatch($e);
                Log::error('Database error during invoice generation: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'message' => 'Database error: ' . $e->getMessage()
                ], 500);
            } catch (\Illuminate\Database\QueryException $e) {
                DB::rollBack();
                ErrorDispatcher::dispatch($e);
                Log::error('Query error during invoice generation: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'message' => 'Query error: ' . $e->getMessage()
                ], 500);
            } catch (\Exception $e) {
                DB::rollBack();
                ErrorDispatcher::dispatch($e);
                Log::error('Error during invoice generation: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'message' => 'Error: ' . $e->getMessage()
                ], 500);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error generating invoices: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to generate invoices: ' . $e->getMessage()
            ], 500);
        }
    }
}
