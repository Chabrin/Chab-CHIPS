<?php

use App\Models\User;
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

        $legacyLevels = app(ReturnApprovalWorkflowService::class)->legacyLevels();
        $roles = DB::table('cb_roles')->get()->keyBy('id');
        $rolesByName = $roles->keyBy('name');
        $fieldOfficer = ReturnApprovalWorkflowService::SEAT_FIELD_OFFICER;
        $zoneManager = ReturnApprovalWorkflowService::SEAT_ZONE_MANAGER;
        $newLevels = $legacyLevels;
        if ($legacyLevels[1] !== [$fieldOfficer] || count($legacyLevels) < 2) {
            $auditor = $rolesByName->get('internal_auditor');
            if (!$auditor) throw new RuntimeException('The Internal Auditor role must exist before publishing the new returns approval workflow.');

            $newLevels = [1 => [$fieldOfficer], 2 => [$zoneManager], 3 => ['role:' . $auditor->id]];
        }

        $roleForSeat = fn ($seat) => match (true) {
            in_array($seat, [$fieldOfficer, $zoneManager], true) => $rolesByName->get($seat),
            is_string($seat) && str_starts_with($seat, 'role:') => $roles->get((int) substr($seat, 5)),
            default => null,
        };
        $saveVersion = function (int $number, array $levels) use ($roleForSeat, $fieldOfficer, $zoneManager): int {
            $steps = [];
            foreach ($levels as $seats) {
                $seat = count($seats) === 1 ? $seats[0] : null;
                $role = $roleForSeat($seat);
                $steps[] = [
                    'role_id' => $role->id ?? null,
                    'label' => match ($seat) {
                        $fieldOfficer => 'Field Officer',
                        $zoneManager => 'Zone Manager',
                        default => $role->display_name ?? $role->name ?? 'Configured approvers',
                    },
                    'scope' => in_array($seat, [$fieldOfficer, $zoneManager], true) ? $seat : 'role',
                    'seats' => $seats,
                ];
            }

            return DB::table('return_approval_workflow_versions')->insertGetId([
                'number' => $number, 'steps' => json_encode($steps, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        };

        Schema::create('return_approval_workflow_versions', function (Blueprint $table) {
            $table->id(); $table->unsignedInteger('number')->unique(); $table->json('steps');
            $table->unsignedBigInteger('published_by')->nullable(); $table->timestamp('created_at');
        });
        Schema::create('return_approval_workflows', function (Blueprint $table) {
            $table->id(); $table->foreignId('published_version_id')->constrained('return_approval_workflow_versions');
        });
        Schema::table('cb_returns_summary', fn (Blueprint $table) => $table->foreignId('return_workflow_version_id')->nullable()->constrained('return_approval_workflow_versions'));

        // Attach the existing route without changing the recorded approvals or their level numbers.
        $legacyVersion = $saveVersion(1, $legacyLevels);
        $publishedVersion = $newLevels === $legacyLevels ? $legacyVersion : $saveVersion(2, $newLevels);
        DB::table('return_approval_workflows')->insert(['id' => 1, 'published_version_id' => $publishedVersion]);
        DB::table('cb_returns_summary')->where(fn ($q) => $q->where('return_type', '!=', 'MASTERRETURN')->orWhereNull('return_type'))
            ->update(['return_workflow_version_id' => $legacyVersion]);

        $permission = DB::table('cb_permissions')->where('name', ReturnApprovalSetupService::REVIEW_PERMISSION)->value('id');
        if (!$permission) $permission = DB::table('cb_permissions')->insertGetId(['name' => ReturnApprovalSetupService::REVIEW_PERMISSION,
            'display_name' => 'Review client returns', 'description' => 'Verify, approve or return only client returns assigned by their saved approval workflow.',
            'module_id' => $page->module_id, 'created_at' => now(), 'updated_at' => now()]);
        $seats = collect([$legacyLevels, $newLevels])->flatten()->uniqueStrict();
        foreach ($seats as $seat) {
            if ($role = $roleForSeat($seat)) {
                $pageGrant = ['role_id' => $role->id, 'sub_module_id' => $page->id];
                if (!DB::table('cb_sub_module_permissions')->where($pageGrant)->exists()) {
                    DB::table('cb_sub_module_permissions')->insert($pageGrant + ['added_by' => 'migration', 'added_on' => now()]);
                }
                $reviewGrant = ['role_id' => $role->id, 'permission_id' => $permission];
                if ($seat !== $fieldOfficer && !DB::table('cb_permission_role')->where($reviewGrant)->exists()) {
                    DB::table('cb_permission_role')->insert($reviewGrant);
                }
            } elseif (is_int($seat) && DB::table('josya_users')->where('id', $seat)->exists()) {
                $reviewGrant = ['permission_id' => $permission, 'user_id' => $seat, 'user_type' => (new User)->getMorphClass()];
                if (!DB::table('cb_permission_user')->where($reviewGrant)->exists()) {
                    DB::table('cb_permission_user')->insert($reviewGrant);
                }
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Return workflow versions preserve approval history and cannot be removed by rollback.');
    }
};
