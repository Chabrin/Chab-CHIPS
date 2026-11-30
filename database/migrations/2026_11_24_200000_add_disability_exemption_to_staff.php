<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A staff member who has a disability and holds a tax exemption certificate (UAT: disability).
 *
 * - sys_staff.disability_exemption_expiry: the day the certificate runs out. Only meaningful while Disability is YES.
 * - the document type "Disability Tax Exemption Certificate": the certificate itself is kept with the staff member's other documents.
 *
 * Nothing about pay changes here: payroll still reads only the YES / NO answer.
 */
return new class extends Migration
{
    private const DOCUMENT_TYPE = 'Disability Tax Exemption Certificate';

    public function up(): void
    {
        if (Schema::hasTable('sys_staff') && !Schema::hasColumn('sys_staff', 'disability_exemption_expiry')) {
            Schema::table('sys_staff', function (Blueprint $table) {
                $table->date('disability_exemption_expiry')->nullable();
            });
        }

        if (Schema::hasTable('document_types') && !DB::table('document_types')->where('name', self::DOCUMENT_TYPE)->exists()) {
            $row = ['name' => self::DOCUMENT_TYPE];
            if (Schema::hasColumn('document_types', 'is_mandatory')) {
                $row['is_mandatory'] = false;
            }
            if (Schema::hasColumn('document_types', 'created_at')) {
                $row['created_at'] = now();
                $row['updated_at'] = now();
            }
            DB::table('document_types')->insert($row);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sys_staff') && Schema::hasColumn('sys_staff', 'disability_exemption_expiry')) {
            Schema::table('sys_staff', function (Blueprint $table) {
                $table->dropColumn('disability_exemption_expiry');
            });
        }
        // The document type is left in place: certificates already uploaded point at it
    }
};
