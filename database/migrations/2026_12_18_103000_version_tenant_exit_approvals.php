<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_exit_workflow_versions', function (Blueprint $table) {
            $table->unsignedInteger('version')->primary();
            $table->json('steps');
            $table->unsignedBigInteger('accountant_id')->nullable();
            $table->unsignedBigInteger('author_id');
            $table->timestamp('created_at');
        });
        // Null identifies the original five-step process, including exits already in progress.
        Schema::table('tenant_exit_reviews', fn (Blueprint $table) => $table->json('workflow')->nullable());
    }

    public function down(): void
    {
        if (DB::table('tenant_exit_workflow_versions')->exists() || DB::table('tenant_exit_reviews')->whereNotNull('workflow')->exists()) {
            throw new RuntimeException('Published exit assignments and review history must be preserved.');
        }
        Schema::table('tenant_exit_reviews', fn (Blueprint $table) => $table->dropColumn('workflow'));
        Schema::dropIfExists('tenant_exit_workflow_versions');
    }
};
