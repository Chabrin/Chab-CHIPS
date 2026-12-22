<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_change_versions', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 24);
            $t->unsignedInteger('version');
            $t->json('steps');
            $t->boolean('direct');
            $t->unsignedBigInteger('author_id')->nullable();
            $t->timestamp('created_at');
            $t->unique(['kind', 'version']);
        });
        Schema::create('unit_changes', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 24);
            $t->unsignedInteger('version');
            $t->json('steps');
            $t->boolean('direct');
            $t->unsignedBigInteger('creator_id');
            $t->unsignedBigInteger('property_id')->index();
            $t->unsignedBigInteger('unit_id')->index();
            $t->unsignedBigInteger('destination_id')->nullable()->index();
            $t->unsignedBigInteger('payment_id')->nullable()->unique();
            $t->string('state', 24);
            $t->unsignedInteger('step');
            $t->unsignedInteger('revision');
            $t->date('effective_on');
            $t->json('details');
            $t->json('result')->nullable();
            $t->string('evidence')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
            $t->index(['state', 'effective_on']);
        });
        Schema::create('unit_change_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('change_id')->constrained('unit_changes');
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedInteger('revision');
            $t->unsignedInteger('step');
            $t->string('action', 32);
            $t->text('notes')->nullable();
            $t->json('snapshot')->nullable();
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_change_events');
        Schema::dropIfExists('unit_changes');
        Schema::dropIfExists('unit_change_versions');
    }
};
