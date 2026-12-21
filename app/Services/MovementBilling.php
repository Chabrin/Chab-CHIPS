<?php

namespace App\Services;

use App\Models\InvoiceableItem;
use App\Models\InvoiceableItemCycle;
use App\Models\TenantMovementItem;
use App\Services\UnitChangeWorkflow as Check;
use App\Traits\LeaseCreationTrait;

class MovementBilling
{
    use LeaseCreationTrait;

    public function options(): array
    {
        $items = InvoiceableItem::query()->where('current_status_id', 1)->whereIn('applies_to', ['TENANT', 'BOTH'])
            ->orderBy('item_name')->get(['id', 'item_name', 'billing_code', 'default_cycle_id', 'commissionable'])->keyBy('id');
        $cycles = InvoiceableItemCycle::orderBy('id')->pluck('cycle_name', 'id');

        return compact('items', 'cycles');
    }

    /** Bind the submitted charge identifiers to the configured items before approval and again at execution. */
    public function inspect(array $rows, float $rent): array
    {
        ['items' => $items,'cycles' => $cycles] = $this->options();
        $rentItem = $items->firstWhere('billing_code', '0024');
        $monthly = $cycles->search(fn ($name) => strtolower(trim($name)) === 'monthly');
        if (! $rentItem || ! $monthly) {
            Check::fail('Set up active tenant rent (0024) and the Monthly billing cycle before moving the tenant.');
        }

        $charges = [];
        if (! collect($rows)->contains('item', $rentItem->id)) {
            array_unshift($rows, ['item' => $rentItem->id, 'amount' => $rent, 'cycle' => $monthly]);
        }
        foreach ($rows as $row) {
            $item = $items->get((int) $row['item']);
            $cycle = (int) $row['cycle'];
            $amount = round((float) $row['amount'], 2);
            if (! $item || ! $cycles->has($cycle) || $amount <= 0 || isset($charges[$item->id])) {
                Check::fail('Choose a valid tenant charge, positive amount and billing cycle. Enter each item only once.');
            }
            if ($item->billing_code === '0024' && ($item->id !== $rentItem->id || $amount !== round($rent, 2))) {
                Check::fail('Rent must match the destination unit. Refresh the form to check the current rent.');
            }
            if (in_array($item->billing_code, ['0024', '2001'], true) && $cycle !== $monthly) {
                Check::fail('Rent and service charge are invoiced monthly. Select Monthly for these items.');
            }
            $charges[$item->id] = ['item' => $item->id, 'name' => $item->item_name, 'code' => $item->billing_code,
                'amount' => $amount, 'cycle' => $cycle, 'cycle_name' => $cycles[$cycle], 'commissionable' => $item->commissionable];
        }

        return array_values($charges);
    }

    public function store(int $movementId, int $leaseId, array $items): void
    {
        foreach ($items as $item) {
            TenantMovementItem::create(['parent_id' => $movementId, 'item_id' => $item['item'], 'amount' => $item['amount'], 'cycle_id' => $item['cycle']]);
        }
        $this->storeInvoiceableItems($leaseId,$items);
    }
}
