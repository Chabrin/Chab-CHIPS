<?php

namespace App\Services;

use App\Models\ReturnSummary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReturnTenantExitSnapshotService
{
    /** SQL for invoice alias i. Compare the billed month, even when the invoice was posted early. */
    public static function eligiblePeriodSql(string $itemExpression): string
    {
        // Older installations without exit history still use the invoice status rules.
        if (!\Illuminate\Support\Facades\Schema::hasTable('cb_tenant_history')) {
            return 'TRUE';
        }

        $cutoff = InvoiceBillingService::RENT_EXIT_CUTOFF_DAY;
        return "NOT EXISTS (
            SELECT 1 FROM cb_tenant_history h
            LEFT JOIN sys_pm_lease_agreements outgoing ON outgoing.id = i.lease_id
            WHERE h.property_id = i.property_id AND h.unit_id = i.unit_id AND h.tenant_id = i.tenant_id
              AND UPPER(TRIM({$itemExpression})) IN ('RENT', 'RENT CURRENT', 'RENT ARREARS', 'SERVICE CHARGE', 'SERVICE CHARGES')
              AND h.exit_date::date < date_trunc('month', i.returns_period::date)::date
                  + CASE WHEN UPPER(TRIM({$itemExpression})) IN ('RENT', 'RENT CURRENT', 'RENT ARREARS') THEN {$cutoff} ELSE 0 END
              AND (outgoing.date_start IS NULL OR outgoing.date_start::date <= h.exit_date)
        )";
    }

    /** Capture occupancy and former-tenant invoice amounts when the property return is generated. */
    public function capture(ReturnSummary $return): array
    {
        $start = CarbonImmutable::create((int) $return->year, (int) $return->month, 1);
        $end = $start->endOfMonth()->toDateString();
        $exits = DB::table('cb_tenant_history as h')
            ->join('sys_pm_properties as p', 'p.id', '=', 'h.property_id')
            ->join('sys_pm_units as u', 'u.id', '=', 'h.unit_id')
            ->join('sys_pm_clients as t', 't.id', '=', 'h.tenant_id')
            ->where('p.reference_number', $return->property_code)
            ->whereDate('h.exit_date', '<=', $end)
            ->orderByDesc('h.exit_date')->orderByDesc('h.id')
            ->get(['h.property_id', 'h.unit_id', 'h.tenant_id', 'h.landlord_id', 'h.exit_date', 'u.unit_number', 'u.unit_code', 't.names'])
            ->unique(fn ($exit) => $exit->unit_id . ':' . $exit->tenant_id)
            ->keyBy(fn ($exit) => $exit->unit_id . ':' . $exit->tenant_id);

        if ($exits->isEmpty()) {
            return [];
        }

        $propertyId = (int) $exits->first()->property_id;
        $unitIds = $exits->pluck('unit_id')->unique();
        $occupants = DB::table('sys_pm_lease_agreements as l')
            ->join('sys_pm_clients as t', 't.id', '=', 'l.tenant_id')
            ->whereIn('l.unit_id', $unitIds)->whereIn('l.current_status_id', [1, 5])
            ->where(fn ($q) => $q->whereNull('l.lease_status')->orWhere('l.lease_status', '!=', 'Vacating'))
            ->where(fn ($q) => $q->whereNull('l.date_start')->orWhereDate('l.date_start', '<=', $end))
            ->where(fn ($q) => $q->whereNull('l.date_end')->orWhereDate('l.date_end', '>=', $end))
            ->orderByDesc('l.date_start')->orderByDesc('l.id')
            ->get(['l.id', 'l.unit_id', 'l.tenant_id', 't.names'])->unique('unit_id')->keyBy('unit_id');

        $included = DB::table('cb_returns_clients as r')
            ->leftJoin('sys_pm_debtors_invoices as i', 'i.id', '=', 'r.invoice_id')
            ->leftJoin('sys_pm_lease_agreements as l', 'l.id', '=', 'i.lease_id')
            ->where('r.return_code', $return->return_code)->where('r.dr_cr', 'CR')->where('r.net_amount', '>', 0)
            ->whereIn('r.unit_id', $unitIds)->whereNotNull('r.tenant_id')
            ->get(['r.unit_id', 'r.tenant_id', 'r.entry_type as item_name', 'r.net_amount as amount', 'l.id as lease_id', 'l.date_start as lease_start']);

        $openInvoices = DB::table('sys_pm_debtors_invoices as i')
            ->join('sys_pm_lease_agreements as l', 'l.id', '=', 'i.lease_id')
            ->leftJoin('sys_set_invoiceable_items as item', 'item.id', '=', 'i.item_type_id')
            ->whereRaw(self::eligiblePeriodSql("COALESCE(item.item_name, NULLIF(i.return_type_id, ''), split_part(i.narration, ' FOR ', 1))"))
            ->where('i.property_id', $propertyId)->whereIn('i.unit_id', $unitIds)
            ->whereIn('i.tenant_id', $exits->pluck('tenant_id')->unique())
            ->where('i.debtor_type_id', '2')->whereIn('i.current_status_id', [1, 8])->where('i.current_balance', '>', 0)
            ->where(fn ($q) => $q->whereDate('i.returns_period', '<=', $end)
                ->orWhere(fn ($q) => $q->whereNull('i.returns_period')->whereDate('i.date_time', '<=', $end)))
            ->get(['i.unit_id', 'i.tenant_id', 'i.current_balance as amount', 'l.id as lease_id', 'l.date_start as lease_start',
                'item.item_name', 'i.return_type_id', 'i.narration']);

        $utilityReturn = str_starts_with((string) $return->return_code, 'RU');
        $separate = $utilityReturn || app(UtilityReturnsService::class)->modeForProperty($propertyId) === UtilityReturnsService::SEPARATE_RETURN;
        $landlordId = DB::table('sys_pm_clients')->where('reference_number', $return->landlord_code)->value('id');
        $rooms = [];
        $amounts = [];

        foreach (['included' => $included, 'outstanding' => $openInvoices] as $kind => $transactions) {
            foreach ($transactions as $transaction) {
                $key = $transaction->unit_id . ':' . $transaction->tenant_id;
                $exit = $exits->get($key);
                $occupant = $occupants->get($transaction->unit_id);
                if (!$exit || ($occupant && $occupant->id === $transaction->lease_id)
                    || ($transaction->lease_start && substr($transaction->lease_start, 0, 10) > $exit->exit_date)
                    || (!$transaction->lease_start && (int) ($occupant->tenant_id ?? 0) === (int) $transaction->tenant_id)) {
                    continue;
                }

                $item = $this->itemName($transaction);
                $utility = UtilityReturnsService::isUtilityItemName($item);
                if ($item === '' || ($separate && $utility !== $utilityReturn)) {
                    continue;
                }
                if ($kind === 'outstanding' && $exit->landlord_id && (int) $exit->landlord_id !== (int) $landlordId) {
                    continue;
                }

                $part = $utility ? ReturnStatementService::PART_UTILITY : ReturnStatementService::PART_RENT;
                $amounts[$key][$part][$kind][$item] = ($amounts[$key][$part][$kind][$item] ?? 0) + (float) $transaction->amount;
            }
        }

        $narrations = [];
        foreach ($exits as $key => $exit) {
            $parts = $amounts[$key] ?? [];
            foreach ($parts as $part => $amount) {
                if ($return->return_type === 'MINIRETURN' && empty($amount['included'])) {
                    unset($parts[$part]);
                }
            }
            if (!$parts && ($return->return_type !== 'MAINRETURN' || $exit->exit_date < $start->toDateString())) {
                continue;
            }

            $code = (string) $exit->unit_code;
            $prefix = $return->property_code . '-';
            $room = trim((string) $exit->unit_number) ?: (str_starts_with($code, $prefix) ? substr($code, strlen($prefix)) : $code);
            $rooms[$exit->unit_id] = ['room' => $room, 'occupant' => $occupants->get($exit->unit_id)->names ?? '[VACANT]'];
            if ($parts) {
                $narrations[] = ['room' => $room, 'tenant' => $exit->names, 'parts' => $parts];
            }
        }

        return ['rooms' => $rooms, 'narrations' => $narrations];
    }

    private function itemName(object $transaction): string
    {
        $name = trim((string) ($transaction->item_name ?: ($transaction->return_type_id ?? null) ?: explode(' FOR ', $transaction->narration ?? '', 2)[0]));
        $name = strtoupper($name);
        if ($name === '' || str_contains($name, 'DEPOSIT') || in_array($name, ['HODE', 'ELDE', 'WADE'])) {
            return '';
        }

        return match ($name) {
            'RENT CURRENT', 'RENT ARREARS' => 'RENT',
            'WABILL' => 'WATER BILL',
            'ELBILL' => 'ELECTRICITY BILL',
            'SERVICE CHARGES' => 'SERVICE CHARGE',
            default => $name,
        };
    }
}
