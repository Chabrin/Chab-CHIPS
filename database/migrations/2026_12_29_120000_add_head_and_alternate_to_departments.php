<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The head of each department and an alternate (HR Settings > Departments). A disciplinary case about someone in the department goes to
 * its head first; the alternate takes it when the head is the person the case is about, reported it, or is a witness. A department with no
 * head selected sends its cases straight to HR.
 *
 * They are plain staff numbers with no foreign key, like the rest of this table, and both may stay empty. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sys_set_departments', function (Blueprint $table) {
            if (! Schema::hasColumn('sys_set_departments', 'head_staff_id')) {
                $table->integer('head_staff_id')->nullable();
            }
            if (! Schema::hasColumn('sys_set_departments', 'alternate_staff_id')) {
                $table->integer('alternate_staff_id')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sys_set_departments', function (Blueprint $table) {
            foreach (['head_staff_id', 'alternate_staff_id'] as $column) {
                if (Schema::hasColumn('sys_set_departments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
