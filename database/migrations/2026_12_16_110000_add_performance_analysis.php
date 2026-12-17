<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Performance analysis (quantitative and qualitative):
 *   performance_reviews.skill_areas            the skill gaps ticked from HR's list, so they can be counted
 *   performance_reviews.hr_analysis, ...       HR's written analysis of one employee and the recommendation
 *   performance_cycles.management_analysis     HR's written analysis of the whole cycle
 *   performance_follow_ups                     what happened to each goal (met, partly, not met) and training need (planned, done, cancelled)
 * Only adds columns and a table. Safe to run more than once.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'performance_reviews' => ['skill_areas' => 'text', 'hr_analysis' => 'text', 'recommendation' => 'string', 'analysed_by' => 'bigint', 'analysed_at' => 'timestamp'],
        'performance_cycles' => ['management_analysis' => 'text', 'management_analysis_by' => 'bigint', 'management_analysis_at' => 'timestamp'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            foreach ($columns as $column => $type) {
                if (!Schema::hasTable($name) || Schema::hasColumn($name, $column)) {
                    continue;
                }
                Schema::table($name, function (Blueprint $table) use ($column, $type) {
                    match ($type) {
                        'text' => $table->text($column)->nullable(),
                        'bigint' => $table->unsignedBigInteger($column)->nullable(),
                        'timestamp' => $table->timestamp($column)->nullable(),
                        default => $table->string($column, 40)->nullable(),
                    };
                });
            }
        }

        if (!Schema::hasTable('performance_follow_ups')) {
            Schema::create('performance_follow_ups', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('review_id')->index(); // the review whose meeting set the goal or training need
                $table->string('kind', 20); // goal, training
                $table->string('item_hash', 40); // identifies the line in the meeting notes
                $table->text('text');
                $table->string('status', 20);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['review_id', 'kind', 'item_hash']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_follow_ups');
        foreach (self::COLUMNS as $name => $columns) {
            foreach (array_keys($columns) as $column) {
                if (Schema::hasTable($name) && Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
