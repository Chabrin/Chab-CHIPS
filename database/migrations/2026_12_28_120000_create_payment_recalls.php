<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSION = 'recall_tenant_payments';

    /**
     * Create the record of recalled payments and the permission to recall one. The directors role is given the
     * permission; other roles can be ticked in the role settings. Safe to re-run.
     */
    public function up(): void {
        if (!Schema::hasTable('cb_payment_recalls')) {
            Schema::create('cb_payment_recalls', function (Blueprint $table) {
                $table->id();
                // The allocation row is deleted by the recall, so its id can only be recalled once
                $table->unsignedBigInteger('allocation_id')->unique();
                $table->unsignedBigInteger('payment_id')->index();
                $table->unsignedBigInteger('invoice_id')->index();
                $table->decimal('amount', 19, 4);
                $table->string('reason', 500);
                $table->unsignedBigInteger('recalled_by');
                $table->unsignedBigInteger('journal_id')->nullable();
                $table->json('details');
                $table->timestamps();
            });
        }

        $this->addPermission();
    }

    /**
     * Drop the record of recalls and the permission.
     */
    public function down(): void {
        Schema::dropIfExists('cb_payment_recalls');

        if (Schema::hasTable('cb_permissions')) {
            $id = DB::table('cb_permissions')->where('name', self::PERMISSION)->value('id');
            if ($id) {
                DB::table('cb_permission_role')->where('permission_id', $id)->delete();
                DB::table('cb_permissions')->where('id', $id)->delete();
            }
        }
    }

    /**
     * Add the permission under the module that holds Tenant Payments, and give it to the directors role.
     */
    private function addPermission(): void {
        if (!Schema::hasTable('cb_permissions') || !Schema::hasTable('cb_sub_modules') || !Schema::hasTable('cb_roles')) {
            return;
        }

        $now = now();
        $moduleId = DB::table('cb_sub_modules')->where('sub_module_url', '/tenant/payments')->value('module_id');
        if (!$moduleId) {
            return;
        }

        if (!DB::table('cb_permissions')->where('name', self::PERMISSION)->exists()) {
            DB::table('cb_permissions')->insert(['name' => self::PERMISSION, 'display_name' => self::PERMISSION, 'module_id' => $moduleId, 'created_at' => $now, 'updated_at' => $now]);
        }

        $permissionId = DB::table('cb_permissions')->where('name', self::PERMISSION)->value('id');
        $roleId = DB::table('cb_roles')->where('name', 'directors')->value('id');
        $pair = ['permission_id' => $permissionId, 'role_id' => $roleId];

        if ($roleId && !DB::table('cb_permission_role')->where($pair)->exists()) {
            DB::table('cb_permission_role')->insert($pair + ['created_at' => $now, 'updated_at' => $now]);
        }
    }
};
