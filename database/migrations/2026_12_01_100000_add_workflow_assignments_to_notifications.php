<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('action_subject', 80)->nullable();
            $table->string('assignment_key', 80)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->index(['action_subject', 'resolved_at']);
            $table->unique(['assignment_key', 'notifiable_id']);
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique(['assignment_key', 'notifiable_id']);
            $table->dropIndex(['action_subject', 'resolved_at']);
            $table->dropColumn(['action_subject', 'assignment_key', 'resolved_at']);
        });
    }
};
