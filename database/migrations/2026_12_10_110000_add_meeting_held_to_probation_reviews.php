<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Probation reviews (UAT A4): the review meeting has to be recorded as held, with proof, before a decision can be recorded.
 *
 * Until now the meeting counted as held once its date had passed. Now HR records that it really took place: when, who attended, and the
 * minutes or a signed attendance sheet. The decision (confirm, extend, terminate) stays locked until then. The columns say what was recorded
 * and by whom; the minutes are kept as an ordinary staff document of a new type.
 *
 * Safe to run more than once.
 */
return new class extends Migration
{
    private const MINUTES = 'Probation Meeting Minutes';

    public function up(): void
    {
        if (Schema::hasTable('hr_probation_reviews')) {
            Schema::table('hr_probation_reviews', function (Blueprint $table) {
                if (!Schema::hasColumn('hr_probation_reviews', 'meeting_held_at')) {
                    // When the meeting really took place (not when it was planned), who was there, and who recorded it and when
                    $table->dateTime('meeting_held_at')->nullable();
                    $table->text('meeting_held_attendees')->nullable();
                    $table->unsignedBigInteger('meeting_held_by')->nullable();
                    $table->dateTime('meeting_held_recorded_at')->nullable();
                    $table->unsignedBigInteger('meeting_minutes_document_id')->nullable();
                    $table->text('meeting_held_notes')->nullable();
                }
            });
        }

        if (Schema::hasTable('document_types') && !DB::table('document_types')->where('name', self::MINUTES)->exists()) {
            $row = ['name' => self::MINUTES];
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
        // Keep the columns and the document type: they may hold records HR relies on.
    }
};
