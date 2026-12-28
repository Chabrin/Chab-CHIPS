<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('property_water_billing_policies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id')->index();
            $t->date('effective_month');
            $t->string('mode', 24);
            $t->string('payment_rule', 24);
            $t->json('unit_amounts')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['property_id', 'effective_month']);
        });
        Schema::table('sys_pm_debtors_invoices', function (Blueprint $t) {
            $t->unsignedBigInteger('water_policy_id')->nullable();
            $t->date('water_bill_period')->nullable();
            $t->string('water_payment_rule', 24)->nullable();
            $t->unique(['lease_id', 'water_bill_period'], 'invoice_water_lease_period_unique');
        });
    }
    public function down(): void {
        Schema::table('sys_pm_debtors_invoices', function (Blueprint $t) {
            $t->dropUnique('invoice_water_lease_period_unique');
            $t->dropColumn(['water_policy_id', 'water_bill_period', 'water_payment_rule']);
        });
        Schema::dropIfExists('property_water_billing_policies');
    }
};
