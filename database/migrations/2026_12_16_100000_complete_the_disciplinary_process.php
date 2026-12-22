<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What HR's disciplinary process asks for and the module did not record:
 *   discipline_investigation_reports  records and policy reviewed, the law relied on, and whether there are grounds (step 2)
 *   responses                         "no response" and HR's review of the answer (step 4)
 *   hearing minutes                   the things a fair hearing must show (step 6)
 *   outcomes and appeals              who recorded the decision and what an appeal changed (steps 7 and 8)
 *   the decision column               accepts Caution and Summary Dismissal, which the old list of allowed values left out
 * Only adds tables and columns. Safe to run more than once.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'discipline_employee_responses' => ['no_response' => 'boolean', 'review_notes' => 'text', 'reviewed_by' => 'bigint', 'reviewed_at' => 'timestamp'],
        'discipline_hearing_minutes' => [
            'evidence_presented' => 'boolean', 'employee_heard' => 'boolean', 'employee_evidence' => 'text', 'witnesses_questioned' => 'text',
            'adjourned_at' => 'string', 'absence_reason' => 'text',
        ],
        'discipline_outcomes' => ['recorded_by' => 'bigint', 'appeal_result' => 'string', 'final_decision' => 'string'],
        'discipline_appeals' => ['new_decision' => 'string'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('discipline_investigation_reports')) {
            Schema::create('discipline_investigation_reports', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('case_id')->unique();
                $table->text('records_reviewed');
                $table->text('policy_breached');
                $table->text('law_reference')->nullable();
                $table->text('summary');
                $table->boolean('grounds');
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamps();
            });
        }

        // The column was created as a fixed list without Caution and Summary Dismissal, so those decisions could not be saved
        if (Schema::hasTable('discipline_outcomes')) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE discipline_outcomes DROP CONSTRAINT IF EXISTS discipline_outcomes_decision_check');
            } else {
                Schema::table('discipline_outcomes', fn (Blueprint $table) => $table->string('decision', 60)->change());
            }
        }

        foreach (self::COLUMNS as $name => $columns) {
            foreach ($columns as $column => $type) {
                if (!Schema::hasTable($name) || Schema::hasColumn($name, $column)) {
                    continue;
                }
                Schema::table($name, function (Blueprint $table) use ($column, $type) {
                    match ($type) {
                        'boolean' => $table->boolean($column)->nullable(),
                        'text' => $table->text($column)->nullable(),
                        'bigint' => $table->unsignedBigInteger($column)->nullable(),
                        'timestamp' => $table->timestamp($column)->nullable(),
                        default => $table->string($column, 60)->nullable(),
                    };
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('discipline_investigation_reports');
        foreach (self::COLUMNS as $name => $columns) {
            foreach (array_keys($columns) as $column) {
                if (Schema::hasTable($name) && Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
