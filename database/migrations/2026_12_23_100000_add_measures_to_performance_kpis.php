<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Criteria measured by a figure the system works out (Performance Review > KPIs > "Measured by"):
 *   performance_kpis.measure_key     which built-in measure (for example rent_collection_rate); empty = a plain rating
 *   performance_kpis.target_value    what counts as meeting it (98 for 98%); empty when there is no measure
 *   performance_kpis.is_starter      loaded as a starter by the seeder, so HR can tell it from one it wrote itself
 *   performance_review_items.measure_key, target_value   the copy a published review keeps, like the weight
 * Only adds columns. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('performance_kpis')) {
            Schema::table('performance_kpis', function (Blueprint $table) {
                if (! Schema::hasColumn('performance_kpis', 'measure_key')) {
                    $table->string('measure_key', 60)->nullable();
                }
                if (! Schema::hasColumn('performance_kpis', 'target_value')) {
                    $table->decimal('target_value', 14, 2)->nullable();
                }
                if (! Schema::hasColumn('performance_kpis', 'is_starter')) {
                    $table->boolean('is_starter')->default(false);
                }
            });
        }

        if (Schema::hasTable('performance_review_items')) {
            Schema::table('performance_review_items', function (Blueprint $table) {
                if (! Schema::hasColumn('performance_review_items', 'measure_key')) {
                    $table->string('measure_key', 60)->nullable();
                }
                if (! Schema::hasColumn('performance_review_items', 'target_value')) {
                    $table->decimal('target_value', 14, 2)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('performance_kpis')) {
            Schema::table('performance_kpis', function (Blueprint $table) {
                foreach (['measure_key', 'target_value', 'is_starter'] as $column) {
                    if (Schema::hasColumn('performance_kpis', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
        if (Schema::hasTable('performance_review_items')) {
            Schema::table('performance_review_items', function (Blueprint $table) {
                foreach (['measure_key', 'target_value'] as $column) {
                    if (Schema::hasColumn('performance_review_items', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
