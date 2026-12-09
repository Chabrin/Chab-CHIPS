<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const PAGE = '/approvals/tenant-exits';
    private const PERMISSION = 'reconcile_tenant_exit_charges';

    public function up(): void
    {
        Schema::create('tenant_exit_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exit_id')->unique()->constrained('cb_tenant_exits');
            $table->unsignedBigInteger('lease_id');
            $table->unsignedBigInteger('prepared_by');
            $table->string('stage', 24)->index();
            $table->unsignedInteger('revision')->default(1);
            $table->date('vacated_on');
            $table->date('billing_hold_from');
            $table->string('keys_returned', 12);
            $table->text('evidence');
            $table->timestamp('accounts_resolved_at')->nullable()->index();
            $table->timestamps();
            $table->index(['lease_id', 'billing_hold_from']);
        });

        Schema::create('tenant_exit_review_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained('tenant_exit_reviews');
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('actor_id');
            $table->string('stage', 24);
            $table->string('action', 24);
            $table->text('notes')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at');
        });

        $module = DB::table('cb_modules')->where('module_name', 'Approval Control')->value('id');
        if (!$module) {
            throw new RuntimeException('Approval Control must exist before registering Tenant Exit Approvals.');
        }

        $menu = DB::table('cb_sub_modules')->insertGetId([
            'sub_module_url' => self::PAGE, 'sub_module_name' => 'Tenant Exit Approvals',
            'module_id' => $module, 'order' => (int) DB::table('cb_sub_modules')->where('module_id', $module)->max('order') + 1,
            'added_by' => 'migration', 'added_on' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $permission = DB::table('cb_permissions')->insertGetId([
            'name' => self::PERMISSION, 'display_name' => 'Reconcile tenant exit charges',
            'description' => 'Record the Accounts decision on final rent and service charges.',
            'module_id' => $module, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $roles = ['field_officer', 'zone_manager', 'internal_auditor', 'accounts', 'accountant', 'directors'];
        $labels = ['Field Officer', 'Zone Manager', 'Internal Auditor', 'Accounts', 'Accountant', 'Directors'];
        foreach (DB::table('cb_roles')->whereIn('name', $roles)->orWhereIn('display_name', $labels)->get() as $role) {
            DB::table('cb_sub_module_permissions')->insert([
                'role_id' => $role->id, 'sub_module_id' => $menu, 'added_by' => 'migration', 'added_on' => now(),
            ]);
            if (in_array(strtolower($role->name), ['accounts', 'accountant'], true)
                || in_array($role->display_name, ['Accounts', 'Accountant'], true)) {
                DB::table('cb_permission_role')->insert(['permission_id' => $permission, 'role_id' => $role->id]);
            }
        }
    }

    public function down(): void
    {
        if (DB::table('tenant_exit_reviews')->exists()) {
            throw new RuntimeException('Tenant exit approval and Accounts history must be preserved.');
        }

        $permission = DB::table('cb_permissions')->where('name', self::PERMISSION);
        $permissionId = $permission->value('id');
        DB::table('cb_permission_role')->where('permission_id', $permissionId)->delete();
        DB::table('cb_permission_user')->where('permission_id', $permissionId)->delete();
        $permission->delete();

        $menu = DB::table('cb_sub_modules')->where('sub_module_url', self::PAGE);
        DB::table('cb_sub_module_permissions')->where('sub_module_id', $menu->value('id'))->delete();
        $menu->delete();

        Schema::dropIfExists('tenant_exit_review_events');
        Schema::dropIfExists('tenant_exit_reviews');
    }
};
