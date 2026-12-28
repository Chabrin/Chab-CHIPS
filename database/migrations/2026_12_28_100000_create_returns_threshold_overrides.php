<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Approved overrides of the 85% rule on a return's rent line. One active row per invoice and return period:
 * generation reads it instead of the 85% decision, so a regenerated draft keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cb_returns_threshold_overrides')) {
            Schema::create('cb_returns_threshold_overrides', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('invoice_id');
                $table->unsignedInteger('return_period');
                $table->unsignedBigInteger('property_id');
                $table->unsignedBigInteger('unit_id')->nullable();
                $table->unsignedBigInteger('tenant_id')->nullable();
                $table->unsignedBigInteger('lease_id')->nullable();
                $table->string('direction', 10);
                $table->text('reason');
                $table->unsignedBigInteger('unit_change_id')->nullable()->index();
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->unsignedBigInteger('reversed_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['property_id', 'return_period']);
            });
        }

        // One active override per invoice and period; a superseded one keeps its row with reversed_at set.
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS cb_returns_threshold_overrides_active_unique
            ON cb_returns_threshold_overrides (invoice_id, return_period) WHERE reversed_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('cb_returns_threshold_overrides');
    }
};
