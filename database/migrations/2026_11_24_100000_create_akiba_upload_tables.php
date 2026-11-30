<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly Akiba deductions upload (UAT Round 2, A11): Akiba sends HR an Excel schedule of what to deduct for a month's payroll; HR uploads it,
 * checks the preview and confirms. One row per upload keeps who/when/totals and the original file; one row per line of the sheet keeps what
 * was read and what the check said about it.
 *
 * Also:
 * - "Akiba Consent" becomes a staff document type, attached once per staff member (the upload flags staff who have none).
 * - The Scheduled Deductions type "Sacco / Akiba loan" is renamed "Sacco loan (not Akiba)", because Akiba amounts come from this upload and
 *   keeping Akiba in both places would take it twice.
 */
return new class extends Migration
{
    private const OLD_TYPE = 'Sacco / Akiba loan';

    private const NEW_TYPE = 'Sacco loan (not Akiba)';

    public function up(): void
    {
        if (!Schema::hasTable('sys_hr_akiba_uploads')) {
            Schema::create('sys_hr_akiba_uploads', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('period_id')->index();
                // pending (checked, waiting for HR to confirm), confirmed (the one payroll uses), replaced (an earlier confirmed one), abandoned
                $table->string('status', 12)->default('pending')->index();
                $table->string('original_name');
                $table->string('file_path');
                $table->unsignedInteger('rows_count')->default(0);
                $table->unsignedInteger('staff_count')->default(0);
                $table->decimal('total_amount', 14, 2)->default(0);
                $table->decimal('loan_total', 14, 2)->default(0);
                $table->decimal('contribution_total', 14, 2)->default(0);
                $table->unsignedInteger('problems_count')->default(0);
                $table->unsignedInteger('warnings_count')->default(0);
                $table->unsignedBigInteger('uploaded_by')->nullable();
                $table->unsignedBigInteger('confirmed_by')->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamp('replaced_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('sys_hr_akiba_upload_rows')) {
            Schema::create('sys_hr_akiba_upload_rows', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('upload_id')->index();
                $table->unsignedInteger('row_number');
                $table->string('staff_number')->nullable();
                $table->string('staff_name')->nullable();
                $table->string('type_text')->nullable();
                // loan or contribution; empty when the type could not be read
                $table->string('type', 20)->nullable();
                $table->string('amount_text')->nullable();
                $table->decimal('amount', 12, 2)->nullable();
                $table->unsignedBigInteger('staff_id')->nullable()->index();
                $table->boolean('has_consent')->nullable();
                $table->text('problems')->nullable();
                $table->text('warnings')->nullable();
            });
        }

        if (Schema::hasTable('document_types') && !DB::table('document_types')->where('name', 'Akiba Consent')->exists()) {
            $row = ['name' => 'Akiba Consent'];
            if (Schema::hasColumn('document_types', 'is_mandatory')) {
                $row['is_mandatory'] = false;
            }
            if (Schema::hasColumn('document_types', 'created_at')) {
                $row['created_at'] = now();
                $row['updated_at'] = now();
            }
            DB::table('document_types')->insert($row);
        }

        if (Schema::hasTable('sys_hr_deduction_types')
            && DB::table('sys_hr_deduction_types')->where('name', self::OLD_TYPE)->exists()
            && !DB::table('sys_hr_deduction_types')->where('name', self::NEW_TYPE)->exists()) {
            DB::table('sys_hr_deduction_types')->where('name', self::OLD_TYPE)->update(['name' => self::NEW_TYPE, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_hr_akiba_upload_rows');
        Schema::dropIfExists('sys_hr_akiba_uploads');

        if (Schema::hasTable('sys_hr_deduction_types') && DB::table('sys_hr_deduction_types')->where('name', self::NEW_TYPE)->exists()) {
            DB::table('sys_hr_deduction_types')->where('name', self::NEW_TYPE)->update(['name' => self::OLD_TYPE, 'updated_at' => now()]);
        }
    }
};
