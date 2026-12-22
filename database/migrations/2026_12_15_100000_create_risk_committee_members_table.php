<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Risk Committee (Risk and Compliance): the staff a Critical risk is escalated to. A standing list of its own, separate from the Performance
 * Review committee (which is a pool HR picks from for each review meeting). Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('risk_committee_members')) {
            Schema::create('risk_committee_members', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('staff_id')->unique();
                $table->unsignedBigInteger('added_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('risk_committee_members');
    }
};
