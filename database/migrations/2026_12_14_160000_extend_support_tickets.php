<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cb_tickets', function (Blueprint $t) {
            $t->string('module')->nullable();
            $t->string('stage')->nullable()->index();
            $t->text('technical')->nullable();
            foreach (['response_due', 'resolution_due', 'answered_at', 'resolved_at', 'paused_at', 'escalated_at'] as $column) {
                $t->timestamp($column)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('cb_tickets', fn (Blueprint $t) => $t->dropColumn(['module', 'stage', 'technical', 'response_due', 'resolution_due', 'answered_at', 'resolved_at', 'paused_at', 'escalated_at']));
    }
};
