<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            DB::statement('LOCK TABLE cb_returns_summary IN SHARE ROW EXCLUSIVE MODE');
            $this->advanceSummaryIdSequence();
            $this->archiveDisplacedApprovals();
        });
    }

    private function advanceSummaryIdSequence(): void
    {
        $sequence = DB::scalar("SELECT pg_get_serial_sequence('cb_returns_summary', 'id')");
        if (!$sequence) {
            throw new RuntimeException('No PostgreSQL sequence owns cb_returns_summary.id. Check how CHIPS assigns return summary IDs before applying this repair.');
        }

        $minimumId = (int) DB::scalar("
            SELECT GREATEST(
                COALESCE((SELECT MAX(id) FROM cb_returns_summary), 0),
                COALESCE((SELECT MAX(item_id) FROM cb_approval_items
                    WHERE item_type IN ('return_summary', 'archived_return_summary')), 0)
            ) + 1
        ");
        $sequenceNextId = (int) DB::scalar("SELECT last_value + is_called::integer FROM {$sequence}");

        // RESTART is transactional and serializes with inserts using this sequence.
        if ($minimumId > $sequenceNextId) {
            DB::statement("ALTER SEQUENCE {$sequence} RESTART WITH {$minimumId}");
        }
    }

    private function archiveDisplacedApprovals(): void
    {
        // References contain the period, landlord and property after the return type and sequence.
        // Detach only when those details identify a different return and the current draft has no history of its own.
        $identity = '^RU?[1-9]([0-9]{4}(?:0[1-9]|1[0-2])LAN-[0-9]{5}[A-Z0-9]+)$';
        $historicalIdentity = '^RU?[1-9]([0-9]{4}(?:0[1-9]|1[0-2])LAN-[0-9]{5}[A-Z0-9-]*)$';
        $periodPrefix = '^RU?[1-9]([0-9]{4}(?:0[1-9]|1[0-2]))[^0-9]';

        $archived = DB::update("
            UPDATE cb_approval_items AS approval
            SET item_type = 'archived_return_summary'
            FROM cb_returns_summary AS draft
            WHERE approval.item_type = 'return_summary'
              AND approval.item_id = draft.id
              AND draft.return_type IN ('MAINRETURN', 'UTILITYRETURN', 'MINIRETURN')
              AND draft.approved_status = 0
              AND draft.paid_status = 0
              AND COALESCE(NULLIF(draft.voucher_generated::text, ''), '0') = '0'
              AND NOT draft.paid_owner_correction_pending
              AND approval.item_reference <> draft.return_code
              AND (
                  (
                      SUBSTRING(draft.return_code FROM CAST(? AS text)) = CONCAT(draft.return_period, draft.landlord_code, draft.property_code)
                      AND SUBSTRING(approval.item_reference FROM CAST(? AS text)) <> SUBSTRING(draft.return_code FROM CAST(? AS text))
                  )
                  OR (
                      SUBSTRING(approval.item_reference FROM CAST(? AS text)) <> SUBSTRING(draft.return_code FROM CAST(? AS text))
                      AND SUBSTRING(approval.item_reference FROM CAST(? AS text)) <> TRIM(draft.return_period::text)
                  )
                  OR EXISTS (
                      SELECT 1 FROM cb_returns_summary AS original
                      WHERE original.return_code = approval.item_reference
                      HAVING COUNT(*) = 1 AND MIN(original.return_period) <> draft.return_period
                  )
              )
              AND NOT EXISTS (
                  SELECT 1 FROM cb_approval_items AS correct_history
                  WHERE correct_history.item_type IN ('return_summary', 'archived_return_summary')
                    AND correct_history.item_reference = draft.return_code
              )
              AND NOT EXISTS (
                  SELECT 1 FROM cb_approval_items AS archived
                  WHERE archived.item_type = 'archived_return_summary' AND archived.item_id = approval.item_id
              )
        ", [$identity, $historicalIdentity, $identity, $periodPrefix, $periodPrefix, $periodPrefix]);

        Log::info('Displaced return approval repair complete.', ['archived' => $archived]);
    }

    public function down(): void
    {
        throw new RuntimeException('Archived approvals cannot be reattached to unrelated returns by rolling back this migration.');
    }
};
