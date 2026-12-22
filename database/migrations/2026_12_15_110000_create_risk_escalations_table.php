<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Escalations (Risk and Compliance): a Critical risk that HR or the Directors sent to the Risk Committee, and the decision the committee took.
 * What the risk looked like at that moment is kept on the row (the figure, the working, the red line and what to do), because the scorecard moves
 * on every day. One open escalation (no decision yet) per measure at a time. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('risk_escalations')) {
            Schema::create('risk_escalations', function (Blueprint $table) {
                $table->id();
                $table->string('metric_key', 60)->index();
                $table->string('metric_name');
                $table->string('figure');
                $table->text('working')->nullable();
                $table->string('red_line')->nullable();
                $table->text('action')->nullable();
                $table->date('period_from');
                $table->date('period_to');
                $table->unsignedBigInteger('escalated_by')->nullable();
                $table->string('escalated_by_name')->nullable();
                $table->timestamp('escalated_at')->nullable();
                $table->unsignedInteger('notified_count')->default(0);
                $table->text('decision_note')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->string('decided_by_name')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('risk_escalations');
    }
};
