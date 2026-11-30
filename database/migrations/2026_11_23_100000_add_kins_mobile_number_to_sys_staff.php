<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // The next of kin's mobile number. The Add Staff and onboarding forms asked for it under the name mobile_number, so it replaced the
    // staff member's own number when the form was sent; it now has its own column. The name stays in kins_names.
    public function up(): void
    {
        if (!Schema::hasColumn('sys_staff', 'kins_mobile_number')) {
            Schema::table('sys_staff', function (Blueprint $table) {
                $table->string('kins_mobile_number', 30)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sys_staff', 'kins_mobile_number')) {
            Schema::table('sys_staff', function (Blueprint $table) {
                $table->dropColumn('kins_mobile_number');
            });
        }
    }
};
