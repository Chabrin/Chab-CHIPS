<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Probation review and outcome (UAT A4).
 *
 * - hr_probation_reviews: one row per contract once anything happens to its probation: the review meeting (date, time, who attends), the
 *   outcome (confirmed or terminated), and when the last reminder was sent. A contract with no row is simply "in progress, no meeting yet".
 *   An extension is not an outcome: it moves the end date on the contract and starts the cycle again.
 * - hr_probation_events: the history of each contract's probation, oldest first, so nothing is lost when a meeting is moved or probation extended.
 * - Three staff document types for what HR attaches: the signed evaluation form, the employee's signed agreement to an extension, and the letter
 *   for ending employment. The signed evaluation form etc. are kept as ordinary staff documents (HR roles only, like the others).
 *
 * Safe to run more than once.
 */
return new class extends Migration
{
    private const DOCUMENT_TYPES = ['Probation Evaluation Form', 'Probation Extension Agreement', 'Probation Termination Letter'];

    public function up(): void
    {
        if (!Schema::hasTable('hr_probation_reviews')) {
            Schema::create('hr_probation_reviews', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('contract_id')->unique();
                $table->unsignedBigInteger('staff_id')->index();
                $table->dateTime('meeting_at')->nullable();
                $table->string('meeting_venue')->nullable();
                $table->text('meeting_attendees')->nullable();
                $table->unsignedBigInteger('meeting_scheduled_by')->nullable();
                $table->dateTime('meeting_scheduled_at')->nullable();
                $table->string('outcome', 20)->nullable();
                $table->dateTime('outcome_at')->nullable();
                $table->unsignedBigInteger('outcome_by')->nullable();
                $table->text('outcome_comments')->nullable();
                $table->unsignedBigInteger('evaluation_document_id')->nullable();
                $table->text('termination_reasons')->nullable();
                $table->date('termination_notice_date')->nullable();
                $table->text('termination_response')->nullable();
                $table->unsignedBigInteger('termination_letter_document_id')->nullable();
                $table->date('last_reminder_on')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('hr_probation_events')) {
            Schema::create('hr_probation_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('contract_id')->index();
                $table->unsignedBigInteger('staff_id')->index();
                $table->string('type', 30);
                $table->text('summary');
                $table->text('data')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->dateTime('created_at')->nullable();
            });
        }

        if (Schema::hasTable('document_types')) {
            foreach (self::DOCUMENT_TYPES as $name) {
                if (DB::table('document_types')->where('name', $name)->exists()) {
                    continue;
                }
                $row = ['name' => $name];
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
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_probation_events');
        Schema::dropIfExists('hr_probation_reviews');
    }
};
