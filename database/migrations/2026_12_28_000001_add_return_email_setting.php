<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the Returns category on System Controls with the switch for emailing returns. It starts switched off.
     * A row that already exists is left as it is, so running this again never overwrites a changed value.
     */
    public function up(): void
    {
        if (!Schema::hasTable('control_categories') || !Schema::hasTable('cb_system_configs')
            || DB::table('cb_system_configs')->where('setting', 'returns_auto_email')->exists()) {
            return;
        }

        $categoryId = DB::table('control_categories')->where('category_name', 'returns')->value('id');
        if (!$categoryId) {
            $categoryId = DB::table('control_categories')->insertGetId([
                'category_name' => 'returns', 'display_name' => 'Returns',
                'precedence' => (int) DB::table('control_categories')->max('precedence') + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('cb_system_configs')->insert([
            'category_id' => $categoryId, 'display_name' => 'Email returns to clients automatically', 'precedence' => 1,
            'value' => '0', 'setting' => 'returns_auto_email', 'toggle_boolean' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Remove the switch and its category.
     */
    public function down(): void
    {
        if (!Schema::hasTable('control_categories') || !Schema::hasTable('cb_system_configs')) {
            return;
        }

        DB::table('cb_system_configs')->where('setting', 'returns_auto_email')->delete();
        DB::table('control_categories')->where('category_name', 'returns')->delete();
    }
};
