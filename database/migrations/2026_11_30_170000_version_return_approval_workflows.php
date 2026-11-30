<?php

use App\Console\Commands\ConfigureReturnApprovalPolicy;
use App\Services\ReturnApprovalSetupService;
use App\Services\ReturnApprovalWorkflowService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $page = DB::table('cb_sub_modules')->where('sub_module_url', ReturnApprovalSetupService::REVIEW_PAGE)->first(['id', 'module_id']);
        if (!$page?->module_id) throw new RuntimeException('The Returns List module must exist before publishing returns approval.');

        $workflow = app(ReturnApprovalWorkflowService::class);
        $levels = $workflow->legacyLevels();
        if (($levels[1] ?? []) !== [ReturnApprovalWorkflowService::SEAT_FIELD_OFFICER]) {
            // Some installations still have the previous three-step policy.
            // Reuse the audited translation before saving the first workflow version.
            app(ConfigureReturnApprovalPolicy::class)->applyPolicy(knownLegacyOnly: true);
            $levels = $workflow->legacyLevels();
        }
        $roles = DB::table('cb_roles')->get()->keyBy('id');
        $steps = [];
        foreach ($levels as $seats) {
            $seat = count($seats) === 1 ? $seats[0] : null;
            $roleId = is_string($seat) && str_starts_with($seat, 'role:') ? (int) substr($seat, 5) : null;
            if (in_array($seat, ['field_officer', 'zone_manager'], true)) $roleId = $roles->first(fn ($r) => $r->name === $seat)->id ?? null;
            $label = $seat === 'field_officer' ? 'Field Officer' : ($seat === 'zone_manager' ? 'Zone Manager' : ($roles->get($roleId)->display_name ?? $roles->get($roleId)->name ?? 'Configured approvers'));
            $steps[] = ['role_id' => $roleId, 'label' => $label, 'scope' => in_array($seat, ['field_officer', 'zone_manager'], true) ? $seat : 'role', 'seats' => $seats];
        }
        Schema::create('return_approval_workflow_versions', function (Blueprint $table) {
            $table->id(); $table->unsignedInteger('number')->unique(); $table->json('steps');
            $table->unsignedBigInteger('published_by')->nullable(); $table->timestamp('created_at');
        });
        Schema::create('return_approval_workflows', function (Blueprint $table) {
            $table->id(); $table->foreignId('published_version_id')->constrained('return_approval_workflow_versions');
        });
        $version = DB::table('return_approval_workflow_versions')->insertGetId(['number' => 1, 'steps' => json_encode($steps), 'created_at' => now()]);
        DB::table('return_approval_workflows')->insert(['id' => 1, 'published_version_id' => $version]);
        Schema::table('cb_returns_summary', fn (Blueprint $table) => $table->foreignId('return_workflow_version_id')->nullable()->constrained('return_approval_workflow_versions'));
        DB::table('cb_returns_summary')->where(fn ($q) => $q->where('return_type', '!=', 'MASTERRETURN')->orWhereNull('return_type'))->update(['return_workflow_version_id' => $version]);

        $permission = DB::table('cb_permissions')->where('name', ReturnApprovalSetupService::REVIEW_PERMISSION)->value('id');
        if (!$permission) $permission = DB::table('cb_permissions')->insertGetId(['name' => ReturnApprovalSetupService::REVIEW_PERMISSION,
            'display_name' => 'Review client returns', 'description' => 'Verify, approve or return only client returns assigned by their saved approval workflow.',
            'module_id' => $page->module_id, 'created_at' => now(), 'updated_at' => now()]);
        // Preserve access for the existing preparer and reviewers. New roles must be granted access in Roles before publication.
        foreach ($steps as $step) {
            if ($step['role_id'] && !DB::table('cb_sub_module_permissions')->where('role_id', $step['role_id'])->where('sub_module_id', $page->id)->exists()) {
                DB::table('cb_sub_module_permissions')->insert(['role_id' => $step['role_id'], 'sub_module_id' => $page->id, 'added_by' => 'migration', 'added_on' => now()]);
            }
        }
        foreach (array_slice($steps, 1) as $step) {
            if (!$step['role_id']) continue;
            if (!DB::table('cb_permission_role')->where('role_id', $step['role_id'])->where('permission_id', $permission)->exists()) {
                DB::table('cb_permission_role')->insert(['role_id' => $step['role_id'], 'permission_id' => $permission]);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Return workflow versions preserve approval history and cannot be removed by rollback.');
    }
};
