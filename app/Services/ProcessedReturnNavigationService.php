<?php

namespace App\Services;

use App\Models\ReturnSummary;

/** Read-only navigation within a processed merged return, using the list's verified membership rules. */
class ProcessedReturnNavigationService
{
    public function context(ReturnSummary $return, ?array $allowedPropertyCodes): ?array
    {
        if (!in_array($return->return_type, ['MASTERRETURN', 'MAINRETURN', 'UTILITYRETURN'], true)) return null;
        if ($return->return_type !== 'MASTERRETURN' && $allowedPropertyCodes !== null
            && !in_array($return->property_code, $allowedPropertyCodes, true)) return null;

        // Consider every master in this landlord's period, including unpaid peers, to avoid an ambiguous legacy match.
        $masters = ReturnSummary::where('return_type', 'MASTERRETURN')
            ->where('landlord_code', $return->landlord_code)->where('year', $return->year)->where('month', $return->month)->get();
        if ($masters->isEmpty()) return null;

        $groups = collect(app(ReturnListService::class)->present($masters, null, null, processed: true)['data']);
        $group = $return->return_type === 'MASTERRETURN'
            ? $groups->firstWhere('id', $return->id)
            : $groups->first(fn ($group) => collect($group['children'])->contains(fn ($child) => (int) $child['id'] === (int) $return->id));
        if (!$group) return null;

        $master = $masters->firstWhere('id', $group['id']);
        if ($return->return_type !== 'MASTERRETURN' && (int) $master->paid_status !== 1) return null;

        $children = collect($group['children']);
        $records = ReturnSummary::whereKey($children->pluck('id')->all())->get()->keyBy('id');
        $rows = $children->map(function (array $child) use ($records, $return) {
            $record = $records->get($child['id']);
            return [
                'id' => (int) $child['id'],
                'property' => $child['property_name'],
                'property_code' => $child['property_code'],
                'return_code' => $child['return_code'],
                'type' => $child['return_type'] === 'UTILITYRETURN' ? 'Utility return' : 'Main return',
                'net' => (float) ($record->net_balance ?? $record->net_amount ?? 0),
                'status' => (int) ($record->paid_status ?? 0) === 1 ? 'Paid' : ((int) ($record->approved_status ?? 0) === 1 ? 'Approved' : 'Waiting approval'),
                'url' => route('processed.returns.details', $child['encrypted_id']),
                'active' => (int) $child['id'] === (int) $return->id,
            ];
        });
        $visible = $rows->filter(fn ($child) => $allowedPropertyCodes === null || in_array($child['property_code'], $allowedPropertyCodes, true))->values();
        if ($allowedPropertyCodes !== null && $visible->isEmpty()) return null;

        return [
            'master_code' => $master->return_code,
            'master_url' => route('processed.returns.details', encrypt($master->id)),
            'is_master' => (int) $return->id === (int) $master->id,
            'properties' => $visible->all(),
            'count' => $rows->count(),
            'hidden_count' => $rows->count() - $visible->count(),
            'total' => $rows->isEmpty() ? null : round((float) $rows->sum('net'), 2),
            'net' => (float) ($master->net_balance ?? $master->net_amount ?? 0),
        ];
    }
}
