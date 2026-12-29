<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who handles a disciplinary case. A case is handled either at the department (by the head of the accused's department) or by HR.
 * Every case that exists today stays with HR (the default), so nothing changes for them. Only adds columns; safe to run more than once.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'handling_level' => 'level',          // 'hr' or 'department'
        'department_id' => 'bigint',          // the accused's department when the case was opened
        'head_staff_id' => 'bigint',          // the head (or alternate) who handles it at the department
        'routed_reason' => 'string',          // why it went to HR from the start, in words
        'escalated_at' => 'timestamp',
        'escalated_by' => 'bigint',           // the user; empty when the system did it
        'escalation_kind' => 'string',        // head, hr_takeover, conflict, sanction, stalled
        'escalation_reason' => 'text',
        'recommended_decision' => 'string',   // what the head recommends when the sanction is above what the head may decide
        'recommendation_notes' => 'text',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('discipline_cases')) {
            return;
        }
        foreach (self::COLUMNS as $column => $type) {
            if (Schema::hasColumn('discipline_cases', $column)) {
                continue;
            }
            Schema::table('discipline_cases', function (Blueprint $table) use ($column, $type) {
                match ($type) {
                    'level' => $table->string($column, 20)->default('hr'),
                    'bigint' => $table->unsignedBigInteger($column)->nullable(),
                    'timestamp' => $table->timestamp($column)->nullable(),
                    'text' => $table->text($column)->nullable(),
                    default => $table->string($column, 255)->nullable(),
                };
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $column) {
            if (Schema::hasTable('discipline_cases') && Schema::hasColumn('discipline_cases', $column)) {
                Schema::table('discipline_cases', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
