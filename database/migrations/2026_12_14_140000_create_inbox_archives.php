<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_archives', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->string('kind', 16);
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->primary(['user_id', 'kind', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_archives');
    }
};
