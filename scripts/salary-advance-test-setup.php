<?php
/**
 * Local test helper for the salary advance screens. It changes the LOCAL database only, and does nothing else (no mail, no files).
 *
 * It is a dry run unless you add --apply: everything is done inside a transaction that is rolled back at the end, so the report
 * shows exactly what would happen.
 *
 *   php scripts/salary-advance-test-setup.php prepare [--users=2,1643] [--no-passwords] [--apply]
 *       sets the test password (Test@12345) on the logins used in the test plan (or only on the user ids after --users=, or on none with
 *       --no-passwords), and gives the Senior Field Officer role the
 *       "My Salary Advancements" menu so the field supervisors can open it
 *   php scripts/salary-advance-test-setup.php reliever on [--apply]
 *       puts the two field supervisors (staff 7 and 295) on approved leave from today for 3 days, with a Director (staff 182) as the relief colleague
 *   php scripts/salary-advance-test-setup.php reliever off [--apply]
 *       takes that leave away again
 *   php scripts/salary-advance-test-setup.php reset [--apply]
 *       removes every salary advance request, its history, its overrides and its bell alerts, and the deductions made for them that
 *       payroll has not taken yet. The settings are kept. A deduction payroll has already taken is kept and listed.
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['mail.default' => 'array', 'queue.default' => 'sync']);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$arguments = array_values(array_filter(array_slice($argv, 1), fn ($a) => !str_starts_with($a, '--')));
$apply = in_array('--apply', $argv, true);
$command = $arguments[0] ?? null;

// Only ever run against a database on this machine
$host = (string) config('database.connections.' . config('database.default') . '.host');
if (app()->environment('production') || !in_array($host, ['127.0.0.1', 'localhost', '::1', ''], true)) {
    fwrite(STDERR, "Refusing to run: the database is '$host' ('" . app()->environment() . "'). This helper is for a local database only.\n");
    exit(1);
}
if (!in_array($command, ['prepare', 'reliever', 'reset'], true) || ($command === 'reliever' && !in_array($arguments[1] ?? null, ['on', 'off'], true))) {
    fwrite(STDERR, "Usage: php scripts/salary-advance-test-setup.php prepare | reliever on | reliever off | reset   [--apply]\n");
    exit(1);
}

const TEST_PASSWORD = 'Test@12345';
const LEAVE_NOTE = 'SALARY ADVANCE TEST';
// Staff 7 and 295 supervise the field staff; staff 182 is a Director with their own login and a current staff record
const SUPERVISOR_STAFF = [7, 295];
const RELIEVER_STAFF = 182;
// The logins in the test plan: the two field supervisors, the Director who is the reliever, a second Director, the HR Manager and the Accountant
const TEST_LOGINS = [2, 1643, 1598, 1605, 1635, 1647];

echo ($apply ? "APPLYING to the local database\n" : "DRY RUN (nothing is kept; add --apply to keep it)\n") . str_repeat('-', 70) . "\n";
DB::beginTransaction();
try {
    if ($command === 'prepare') {
        // Every login in the plan, only the user ids given after --users=, or none at all with --no-passwords
        $only = null;
        foreach ($argv as $argument) {
            if (str_starts_with($argument, '--users=')) {
                $only = array_map('intval', array_filter(explode(',', substr($argument, 8))));
            }
        }
        $ids = in_array('--no-passwords', $argv, true) ? [] : ($only ?? TEST_LOGINS);
        if (!$ids) {
            echo "no passwords changed\n";
        }
        foreach ($ids as $id) {
            $user = App\Models\User::find($id);
            if (!$user) {
                echo "user $id: not found, skipped\n";
                continue;
            }
            $role = DB::table('cb_role_user')->join('cb_roles', 'cb_roles.id', '=', 'role_id')->where('user_id', $id)->value('cb_roles.name');
            $user->password = TEST_PASSWORD;
            $user->save();
            echo "user $id  {$user->name}  ($role): password set to " . TEST_PASSWORD . "\n";
        }
        $menu = DB::table('cb_sub_modules')->where('sub_module_url', '/self-service/my-salary-advancements')->value('id');
        $role = DB::table('cb_roles')->where('name', 'senior_field_officer')->value('id');
        if (!$menu || !$role) {
            echo "menu entry or Senior Field Officer role not found: run the SalaryAdvancesMenuSeeder first\n";
        } elseif (DB::table('cb_sub_module_permissions')->where(['role_id' => $role, 'sub_module_id' => $menu])->exists()) {
            echo "Senior Field Officer already has My Salary Advancements\n";
        } else {
            DB::table('cb_sub_module_permissions')->insert(['role_id' => $role, 'sub_module_id' => $menu, 'added_by' => 'test setup', 'added_on' => now(), 'created_at' => now(), 'updated_at' => now()]);
            echo "Senior Field Officer now has My Salary Advancements\n";
        }
    } elseif ($command === 'reliever') {
        $on = $arguments[1] === 'on';
        $removed = DB::table('sys_hr_leave_requests')->where('handover_notes', LEAVE_NOTE)->delete();
        echo "removed $removed earlier test leave row(s)\n";
        if ($on) {
            $leaveType = DB::table('sys_hr_leave_types')->orderBy('id')->value('id');
            foreach (SUPERVISOR_STAFF as $staffId) {
                DB::table('sys_hr_leave_requests')->insert([
                    'staff_id' => $staffId, 'leave_type_id' => $leaveType, 'start_date' => now()->startOfDay()->setTime(8, 0), 'end_date' => now()->addDays(3)->setTime(17, 0),
                    'current_status_id' => 5, 'handover_staff_id' => RELIEVER_STAFF, 'handover_notes' => LEAVE_NOTE, 'date_time' => now(),
                ]);
                echo 'staff ' . $staffId . ' (' . DB::table('sys_staff')->where('id', $staffId)->value('full_names') . ') is on approved leave until ' . now()->addDays(3)->format('d M Y') . ', reliever staff ' . RELIEVER_STAFF . "\n";
            }
        } else {
            echo "the supervisors are back\n";
        }
    } else {
        $advanceIds = Schema::hasTable('sys_hr_salary_advances') ? DB::table('sys_hr_salary_advances')->pluck('id') : collect();
        $deductionIds = DB::table('sys_hr_salary_advances')->whereNotNull('scheduled_deduction_id')->pluck('scheduled_deduction_id');
        $taken = DB::table('sys_hr_scheduled_deduction_repeats')->whereIn('deduction_id', $deductionIds)->pluck('deduction_id')->unique();
        $removable = $deductionIds->diff($taken);
        echo "advance requests: {$advanceIds->count()}; deductions made for them: {$deductionIds->count()} ({$taken->count()} already taken by payroll, kept)\n";
        DB::table('sys_hr_scheduled_deduction_events')->whereIn('deduction_id', $removable)->delete();
        DB::table('sys_hr_scheduled_deductions')->whereIn('id', $removable)->delete();
        DB::table('sys_hr_salary_advance_overrides')->delete();
        DB::table('sys_hr_salary_advance_events')->delete();
        DB::table('sys_hr_salary_advances')->delete();
        $bells = DB::table('notifications')->where('type', 'like', 'SalaryAdvance%')->delete();
        echo "removed: {$advanceIds->count()} request(s), {$removable->count()} deduction(s), $bells bell alert(s)\n";
        foreach ($taken as $id) {
            echo "kept deduction $id (payroll already took it)\n";
        }
    }
    $apply ? DB::commit() : DB::rollBack();
} catch (Throwable $e) {
    DB::rollBack();
    fwrite(STDERR, "FAILED, nothing was kept: " . $e->getMessage() . "\n");
    exit(1);
}
echo str_repeat('-', 70) . "\n" . ($apply ? "Done: kept.\n" : "Dry run finished: nothing was changed. Run it again with --apply to keep this.\n");
