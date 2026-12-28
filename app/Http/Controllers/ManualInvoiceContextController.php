<?php

namespace App\Http\Controllers;

use App\Models\DebtorInvoice;
use App\Models\InvoiceableItem;
use App\Models\LeaseAgreementInvoiceableItem;
use App\Models\Property;
use App\Services\InvoiceBillingService;
use App\Services\LeaseAgreementApprovalService;
use App\Services\ManualInvoiceDuplicateLookup;
use App\Services\TenantReviewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Read-only lookups for manual invoicing; the normal invoice POST still performs every accounting check. */
class ManualInvoiceContextController extends Controller
{
    public static function allowed($user): bool
    {
        if (!$user || $user->block) return false;
        $role = DB::table('cb_role_user')->where('user_id', $user->id)->value('role_id');
        return TenantReviewAccess::roleHasPage((int) $role, '/tenants/invoiceitems');
    }

    private function tenancies()
    {
        // Scope the lease's property, not the tenant's current property: former leases remain searchable.
        return DB::table('sys_pm_lease_agreements as l')
            ->join('sys_pm_clients as t', 't.id', '=', 'l.tenant_id')
            ->join('sys_pm_properties as p', 'p.id', '=', 'l.property_id')
            ->join('sys_pm_units as u', fn ($join) => $join->on('u.id', '=', 'l.unit_id')->on('u.property_id', '=', 'l.property_id'))
            ->leftJoin('cb_tenant_records as tr', 'tr.id', '=', 't.id')
            ->whereIn('l.property_id', Property::select('id'))
            // New tenant records can have an unpopulated legacy type, but their shared tenant-record ID proves the tenancy.
            ->where(fn ($q) => $q->where('t.type_id', 2)->orWhere(fn ($new) => $new->whereNull('t.type_id')->whereNotNull('tr.id')))
            ->whereNotIn('l.lease_status', ['Cancelled', 'Withdrawn'])
            ->where(fn ($q) => $q->whereNull('l.current_status_id')->orWhere('l.current_status_id', '!=', LeaseAgreementApprovalService::STATUS_REJECTED))
            ->select('l.id as lease_id', 'l.tenant_id', 'l.property_id', 'l.unit_id', 'l.lease_status', 'l.ref_number as lease_reference',
                'l.date_start', 'l.date_end', 'p.property_name', 'p.reference_number as property_reference', 'p.acquisition_date',
                'u.unit_code', 'u.unit_name', 'u.rent_amount as unit_rent', 't.reference_number as tenant_reference')
            ->selectRaw("COALESCE(NULLIF(tr.names, ''), t.names) as tenant_name, COALESCE(NULLIF(tr.phone, ''), t.mobile_number) as phone");
    }

    public function search(Request $request)
    {
        abort_unless(self::allowed($request->user()), 403);
        $v = $request->validate(['q' => 'nullable|string|max:120', 'property_id' => 'nullable|integer|min:1',
            'tenant_id' => 'nullable|integer|min:1', 'unit_id' => 'nullable|integer|min:1', 'lease_id' => 'nullable|integer|min:1',
            'status' => 'nullable|in:all,active,former']);
        $term = trim($v['q'] ?? '');
        $hasContext = isset($v['property_id']) || isset($v['tenant_id']) || isset($v['lease_id']);
        if (mb_strlen($term) < 2 && !$hasContext) return response()->json(['results' => [], 'more' => false]);

        $query = $this->tenancies();
        foreach (['property_id', 'tenant_id', 'unit_id'] as $field) {
            if (isset($v[$field])) $query->where('l.'.$field, $v[$field]);
        }
        if (isset($v['lease_id'])) $query->where('l.id', $v['lease_id']);
        if (($v['status'] ?? '') === 'active') $query->where('l.lease_status', 'Active');
        if (($v['status'] ?? '') === 'former') $query->whereIn('l.lease_status', ['Vacating', 'Terminated', 'Expired']);

        // Multiple words can match different fields, e.g. "Sunrise A12 Kamau". Escape SQL wildcards.
        foreach (preg_split('/\s+/', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $pattern = '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($q) use ($pattern) {
                foreach (['t.names', 'tr.names', 't.mobile_number', 'tr.phone', 't.reference_number', 't.pin_number',
                    'tr.kra_pin', 't.national_id', 'tr.national_id', 't.passport_number', 'tr.passport_number',
                    'p.property_name', 'p.reference_number', 'u.unit_code', 'u.unit_name', 'l.ref_number'] as $column) {
                    $q->orWhereRaw("LOWER(COALESCE(CAST($column AS TEXT), '')) LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }
        $rows = $query->orderByRaw("CASE WHEN l.lease_status = 'Active' THEN 0 ELSE 1 END")
            ->orderBy('t.names')->orderByDesc('l.date_start')->orderByDesc('l.id')->limit(31)->get();
        return response()->json(['results' => $rows->take(30)->values(), 'more' => $rows->count() > 30]);
    }

    public function preview(Request $request)
    {
        abort_unless(self::allowed($request->user()), 403);
        $v = $request->validate(['lease_id' => 'required|integer|min:1', 'item_type_id' => 'nullable|integer|min:1',
            'billing_month' => 'nullable|date_format:Y-m']);
        $lease = $this->tenancies()->where('l.id', $v['lease_id'])->first();
        abort_unless($lease, 404);

        $configuredRent = LeaseAgreementInvoiceableItem::where('parent_id', $lease->lease_id)
            ->whereHas('item', fn ($q) => $q->where('billing_code', InvoiceBillingService::RENT_CODE))->orderByDesc('id')->value('amount');
        $balance = DebtorInvoice::tenantInvoices()->where('tenant_id', $lease->tenant_id)->where('property_id', $lease->property_id)
            ->where('unit_id', $lease->unit_id)->whereIn('current_status_id', [1, 8, 9])->where('current_balance', '>', 0)->sum('current_balance');
        $item = isset($v['item_type_id']) ? InvoiceableItem::whereIn('applies_to', ['TENANT', 'BOTH'])->findOrFail($v['item_type_id']) : null;
        $month = isset($v['billing_month']) ? $v['billing_month'].'-01' : null;
        $duplicate = $item && $month ? ManualInvoiceDuplicateLookup::find($item, (int) $lease->tenant_id, (int) $lease->unit_id, $month) : null;
        // A current unit rate must never be presented as a verified historical charge.
        $rent = $lease->lease_status === 'Active' ? $lease->unit_rent : $configuredRent;
        $isHistorical = $month && $month < now()->startOfMonth()->toDateString();
        return response()->json(['lease' => $lease, 'rent_reference' => $rent, 'lease_rent' => $configuredRent,
            'outstanding_invoices' => (float) $balance, 'suggested_amount' => $item && $item->billing_code === InvoiceBillingService::RENT_CODE && !$isHistorical && $lease->lease_status === 'Active' ? $lease->unit_rent : null,
            'duplicate' => $duplicate ? ['reference' => (int) $duplicate->property_id === (int) $lease->property_id ? $duplicate->reference_number : null,
                'url' => (int) $duplicate->property_id === (int) $lease->property_id && (int) $duplicate->debtor_type_id === 2
                    ? route('invoices.tenant.items.show', Crypt::encryptString((string) $duplicate->id)) : null] : null]);
    }
}
