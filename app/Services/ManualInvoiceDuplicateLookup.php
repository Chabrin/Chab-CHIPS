<?php

namespace App\Services;

use App\Models\DebtorInvoice;
use App\Models\InvoiceableItem;
use Illuminate\Support\Facades\DB;

/** Shared by the form preview and the authoritative, locked invoice creation path. */
class ManualInvoiceDuplicateLookup
{
    public static function find(InvoiceableItem $item, int $tenantId, int $unitId, string $period): ?DebtorInvoice
    {
        if (!in_array($item->item_name, ['Water Bill', 'Service Charge', 'RENT', 'Electricity Bill',
            'House Deposit', 'Electricity Deposit', 'Water Deposit'], true)) {
            return null;
        }

        $date = new \DateTime($period);
        $match = InvoiceBillingService::sameItemCondition('sys_pm_debtors_invoices', (string) (int) $item->id, DB::getPdo()->quote($item->item_name));
        if (DB::connection()->getDriverName() === 'sqlite') $match = str_replace(' ILIKE ', ' LIKE ', $match);

        // Keep the existing rule, including migrated invoices and tenants who moved units.
        return DebtorInvoice::where('tenant_id', $tenantId)->where('unit_id', $unitId)
            ->whereRaw($match)->whereYear('returns_period', $date->format('Y'))
            ->whereMonth('returns_period', $date->format('m'))->orderBy('id')->first();
    }
}
