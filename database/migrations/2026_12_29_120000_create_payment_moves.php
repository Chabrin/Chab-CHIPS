<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the record of payments moved to another unit. Moving uses the permission to recall a payment, so no
     * permission is added. Safe to re-run.
     */
    public function up(): void {
        if (!Schema::hasTable('cb_payment_moves')) {
            Schema::create('cb_payment_moves', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('payment_id')->index();
                $table->decimal('amount', 19, 4);
                $table->decimal('allocated', 19, 4)->default(0);
                $table->unsignedBigInteger('from_tenant_id')->nullable();
                $table->unsignedBigInteger('from_unit_id')->nullable();
                $table->unsignedBigInteger('to_tenant_id');
                $table->unsignedBigInteger('to_unit_id');
                $table->string('reason', 500);
                $table->unsignedBigInteger('moved_by');
                $table->json('details');
                $table->timestamps();
            });
        }
    }

    /**
     * Drop the record of moves.
     */
    public function down(): void {
        Schema::dropIfExists('cb_payment_moves');
    }
};
