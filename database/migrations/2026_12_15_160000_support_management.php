<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cb_support_settings', function (Blueprint $t) {
            $t->id();
            $t->json('settings');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::table('cb_tickets', function (Blueprint $t) {
            $t->json('support_calendar')->nullable();
            $t->integer('paused_minutes')->default(0);
            $t->timestamp('response_warning')->nullable();
            $t->timestamp('resolution_warning')->nullable();
            $t->timestamp('response_escalated')->nullable();
            $t->timestamp('resolution_escalated')->nullable();
            $t->timestamp('resolution_start')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cb_tickets', fn (Blueprint $t) => $t->dropColumn(['support_calendar', 'paused_minutes', 'response_warning', 'resolution_warning', 'response_escalated', 'resolution_escalated', 'resolution_start']));
        Schema::dropIfExists('cb_support_settings');
    }
};
