<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The ways a bonus amount can be set ("How is the amount set?" on the bonus form), kept as a list HR can change on the Settings tab: rename a
 * way, hide it, and add new ones, which go at the end of the list (a set amount, a set share of basic pay, a set number of days of basic pay).
 *
 * The four that exist today are put in the list as built-in ways, with the names they already had, so nothing changes until HR changes it.
 * A request keeps the key of the way it was asked with, so the column that holds it is widened to take the key of a new way.
 * Only adds a table and widens a column; safe to run more than once.
 */
return new class extends Migration
{
    private const BUILT_IN = [
        ['key' => 'fixed', 'label' => 'A fixed amount', 'method' => 'typed_amount', 'sort_order' => 1],
        ['key' => 'percent', 'label' => 'A share of basic pay', 'method' => 'typed_percent', 'sort_order' => 2],
        ['key' => 'review', 'label' => 'From a performance review', 'method' => 'review', 'sort_order' => 3],
        ['key' => 'gratuity', 'label' => 'Gratuity/service pay owed on the contract', 'method' => 'gratuity', 'sort_order' => 4],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('sys_hr_bonus_ways')) {
            Schema::create('sys_hr_bonus_ways', function (Blueprint $table) {
                $table->id();
                $table->string('key', 40)->unique();
                $table->string('label', 80);
                // typed_amount, typed_percent, review, gratuity (built in) or set_amount, set_percent, set_days (added by HR)
                $table->string('method', 20);
                // For the "set" methods: the amount, the percent of basic pay or the number of days
                $table->decimal('value', 12, 2)->nullable();
                // One line shown under the way on the form, so whoever asks knows when to use it
                $table->string('help', 255)->nullable();
                $table->boolean('is_builtin')->default(false);
                $table->boolean('active')->default(true);
                // The place in the list, shown as a number (1, 2, 3 ... never past 9); the lowest comes first, and it follows the order they were added
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        foreach (self::BUILT_IN as $way) {
            if (!DB::table('sys_hr_bonus_ways')->where('key', $way['key'])->exists()) {
                DB::table('sys_hr_bonus_ways')->insert($way + ['is_builtin' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        if (Schema::hasTable('sys_hr_bonus_requests') && Schema::hasColumn('sys_hr_bonus_requests', 'basis')) {
            Schema::table('sys_hr_bonus_requests', fn (Blueprint $table) => $table->string('basis', 40)->default('fixed')->change());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_hr_bonus_ways');
    }
};
