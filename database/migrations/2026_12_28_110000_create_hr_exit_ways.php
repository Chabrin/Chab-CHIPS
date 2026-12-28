<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The ways a staff member can leave (Human Resource > Employee Termination > Ways of leaving), kept in the database so HR can add
 * its own, rename them, say whether notice is expected and whether supporting documents are compulsory, and switch them on or off.
 *
 * The eleven that were always built in keep the numbers the termination records already hold (1 to 11), so nothing already saved
 * changes meaning. The rules in code that hang on a particular way (notice for probation, the severance for redundancy, what is
 * done when someone dies) stay with those eleven, which can be renamed or switched off (except the two other pages depend on) but not
 * deleted. A way HR adds gets the plain rules: notice only if HR says so.
 *
 * Resignation starts with supporting documents compulsory (the resignation letter). The order is 1 to 11 for the built-in ways, so the first
 * one HR adds is 12. Safe to run more than once.
 */
return new class extends Migration
{
    /** number => [key on the staff record, name, explanation, expects notice, needs documents, cannot be switched off] */
    private const BUILT_IN = [
        1 => ['retired', 'Retirement', 'Reached retirement age, or retired early.', true, false, false],
        2 => ['resigned', 'Resignation', 'The employee chose to leave.', true, true, false],
        3 => ['terminated', 'Termination', 'The company ends employment with notice, for example for poor performance or ill health.', true, false, true],
        4 => ['summary_dismissal', 'Summary dismissal', 'Gross misconduct: employment ends without notice.', false, false, false],
        5 => ['redundancy', 'Redundancy', 'The position is no longer needed.', true, false, false],
        6 => ['contract_end', 'Contract ended', 'A fixed-term contract came to its end and was not renewed.', false, false, false],
        7 => ['died', 'Death', 'The employee passed away.', false, false, false],
        8 => ['absconded', 'Absconded', 'Stopped coming to work without notice.', false, false, false],
        9 => ['probation_not_confirmed', 'Probation not confirmed', 'Employment ended during or at the end of probation.', true, false, true],
        10 => ['mutual_agreement', 'Mutual agreement', 'Both sides agreed to end employment on a set date.', false, false, false],
        11 => ['other', 'Other', 'Explain in the reason.', false, false, false],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('hr_exit_ways')) {
            Schema::create('hr_exit_ways', function (Blueprint $table) {
                $table->id();                                              // 1 to 11 are the built-in ways; HR's own start at 12
                $table->string('key', 60)->unique();                       // what the staff record keeps as exit_type
                $table->string('name', 80);
                $table->string('hint', 255)->nullable();
                $table->boolean('expects_notice')->default(false);
                $table->boolean('requires_documents')->default(false);
                $table->boolean('is_active')->default(true);
                $table->boolean('is_builtin')->default(false);
                $table->boolean('is_core')->default(false);                // other pages create exits with it, so it cannot be switched off
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        foreach (self::BUILT_IN as $id => [$key, $name, $hint, $notice, $documents, $core]) {
            if (DB::table('hr_exit_ways')->where('id', $id)->exists()) {
                continue;
            }
            DB::table('hr_exit_ways')->insert([
                'id' => $id, 'key' => $key, 'name' => $name, 'hint' => $hint, 'expects_notice' => $notice, 'requires_documents' => $documents,
                'is_active' => true, 'is_builtin' => true, 'is_core' => $core, 'sort_order' => $id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // The order was first 10, 20, 30 and so on: where that is still how a built-in way is numbered, number it 1, 2, 3 instead
        foreach (array_keys(self::BUILT_IN) as $id) {
            DB::table('hr_exit_ways')->where('id', $id)->where('sort_order', $id * 10)->update(['sort_order' => $id]);
        }

        // The numbers were inserted by hand, so the next one HR adds must start after them
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('hr_exit_ways', 'id'), GREATEST((SELECT COALESCE(MAX(id), 1) FROM hr_exit_ways), 11))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_exit_ways');
    }
};
