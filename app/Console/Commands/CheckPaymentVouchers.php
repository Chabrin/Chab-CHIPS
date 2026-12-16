<?php

namespace App\Console\Commands;

use App\Models\ApprovalRequest;
use App\Models\PaymentVoucherHeader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckPaymentVouchers extends Command
{
    protected $signature = 'vouchers:check {--details : Show the IDs and numbers of all flagged vouchers}';

    protected $description = 'Read-only review of pending vouchers and the current cheque printing queue';

    public function handle(): int
    {
        $pending = now()->subDays(3)->startOfDay();
        $approved = now()->subDays(30)->startOfDay();
        $numbers = DB::table('cb_payment_vouchers_headers_new')
            ->selectRaw('voucher_number, COUNT(*) AS owners')->groupBy('voucher_number');
        $lines = DB::table('cb_payment_vouchers_lines_new')
            ->selectRaw('voucher_number, COUNT(*) AS entries, SUM(amount) AS total')->groupBy('voucher_number');
        $active = DB::table('approval_requests')->select('request_id')->distinct()
            ->where('request_type', 'voucher')->whereIn('status', [
                ApprovalRequest::STATUS_PENDING, ApprovalRequest::STATUS_IN_PROGRESS, ApprovalRequest::STATUS_CHANGES_REQUESTED,
            ]);

        $records = DB::table('cb_payment_vouchers_headers_new as h')
            ->leftJoinSub($numbers, 'n', 'n.voucher_number', '=', 'h.voucher_number')
            ->leftJoinSub($lines, 'l', 'l.voucher_number', '=', 'h.voucher_number')
            ->leftJoinSub($active, 'a', 'a.request_id', '=', 'h.id')
            ->where('h.is_deleted', 0)
            ->where(fn ($q) => $q->whereIn('h.voucher_status', ['Draft', 'Pending'])
                ->orWhere(fn ($q) => $q->where('h.voucher_status', 'Approved')
                    ->where('h.is_printed', 0)->where('h.created_at', '>=', $approved)))
            ->select(['h.id', 'h.voucher_number', 'a.request_id'])
            ->selectRaw("CASE WHEN h.is_printed = 0 AND
                ((h.voucher_status = 'Pending' AND h.created_at >= ?) OR
                 (h.voucher_status = 'Approved' AND h.created_at >= ?)) THEN 1 ELSE 0 END AS in_queue", [$pending, $approved])
            ->selectRaw("CASE
                WHEN NULLIF(TRIM(h.voucher_number), '') IS NULL THEN 'Missing number'
                WHEN n.owners > 1 THEN 'Shared number'
                WHEN l.entries IS NULL AND (COALESCE(h.entry_count, 0) <> 0 OR COALESCE(h.debit_amount, 0) <> 0) THEN 'Missing lines'
                WHEN l.entries IS NULL THEN 'Empty voucher'
                WHEN COALESCE(l.total, 0) <= 0 THEN 'Non-positive total'
                WHEN l.entries <> COALESCE(h.entry_count, 0) OR ROUND(l.total, 2) <> COALESCE(h.debit_amount, 0) THEN 'Totals or counts differ'
                ELSE NULL END AS issue")
            ->orderBy('h.id');

        $counts = [];
        $checked = $blocked = 0;
        foreach ($records->cursor() as $record) {
            ++$checked;
            $issue = $record->issue;
            $current = $record->request_id !== null || $record->in_queue;
            if ($current && !$issue) {
                // Run the same ownership and payment checks as the approval screen for live work.
                try {
                    PaymentVoucherHeader::findOrFail($record->id)->assertLineTotals();
                } catch (\App\Exceptions\ClientAccountException $e) {
                    $issue = $e->getMessage();
                }
            }
            if (!$issue) {
                continue;
            }
            $counts[$issue] = ($counts[$issue] ?? 0) + 1;
            if ($current) {
                ++$blocked;
            }
            if ($current || $this->option('details')) {
                $this->line(sprintf('%sID %s  %s  %s', $current ? '[ACTIVE] ' : '', $record->id, $record->voucher_number, $issue));
            }
        }

        $this->info("Checked {$checked} vouchers. No data changed.");
        foreach ($counts as $issue => $count) {
            $this->line("{$issue} — {$count}");
        }
        $this->line("Flagged in open approvals or cheque printing — {$blocked}");

        return $blocked ? self::FAILURE : self::SUCCESS;
    }
}
