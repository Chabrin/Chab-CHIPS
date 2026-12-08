<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Confirming a recovery now records its deduction in the money recoveries table (cb_money_recoveries), numbered with the
 * recovery reference (REC-2026-00001, 14 characters). The migrated table holds only 10 characters in transaction_number, so
 * it is widened to 30. Safe to run more than once: nothing happens when it is already wide enough.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cb_money_recoveries') || DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $length = DB::table('information_schema.columns')->where('table_name', 'cb_money_recoveries')->where('column_name', 'transaction_number')
            ->whereRaw('table_schema = current_schema()')->value('character_maximum_length');

        if ($length !== null && (int) $length < 30) {
            DB::statement('ALTER TABLE cb_money_recoveries ALTER COLUMN transaction_number TYPE varchar(30)');
        }
    }

    public function down(): void
    {
        // Left wide: shrinking it could cut the references that were written since.
    }
};
