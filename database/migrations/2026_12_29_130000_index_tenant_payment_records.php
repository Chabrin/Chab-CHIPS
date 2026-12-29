<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'sys_pm_tenants_payments_allocated';

    private const INDEXES = [
        'tenant_payment_records_property_date' => ['property_id', 'payment_date'],
        'tenant_payment_records_date' => ['payment_date'],
    ];

    /**
     * Index the old payment records on what the Tenant Payments page searches them by. The table holds over a million
     * rows and had only its primary key. Safe to re-run.
     */
    public function up(): void {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (self::INDEXES as $name => $columns) {
            if (!Schema::hasIndex(self::TABLE, $name)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
    }

    /**
     * Drop the indexes.
     */
    public function down(): void {
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasTable(self::TABLE) && Schema::hasIndex(self::TABLE, $name)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
