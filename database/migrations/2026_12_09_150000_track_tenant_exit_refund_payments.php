<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cb_tenant_exit_deposit_refunds', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable();
            $table->date('paid_at')->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->foreignId('payment_voucher_id')->nullable()->constrained('cb_payment_vouchers_headers_new')->nullOnDelete();
            $table->foreignId('payment_recorded_by')->nullable()->constrained('josya_users')->nullOnDelete();
            $table->timestamp('payment_recorded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cb_tenant_exit_deposit_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_voucher_id');
            $table->dropConstrainedForeignId('payment_recorded_by');
            $table->dropColumn(['approved_at', 'paid_at', 'payment_reference', 'payment_recorded_at']);
        });
    }
};
