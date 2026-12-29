<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The few columns of the property, lease, invoice, ticket and training tables that the Performance Review measures read
 * (rent collection, occupancy, tickets and so on), for tests that need them.
 */
trait BuildsMeasureSourceTables
{
    /** The few columns of the property, lease, invoice, ticket and training tables the figures read. */
    protected function buildMeasureSourceTables(): void
    {
        Schema::create('sys_pm_properties', function (Blueprint $t) {
            $t->id();
            $t->integer('active')->default(1);
            $t->unsignedBigInteger('field_officer_id')->nullable();
            $t->unsignedBigInteger('zone_manager_id')->nullable();
            $t->unsignedBigInteger('zone_supervisor_id')->nullable();
        });
        Schema::create('sys_pm_units', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id')->nullable();
        });
        Schema::create('sys_pm_lease_agreements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('unit_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable();
            $t->integer('current_status_id')->nullable();
            $t->string('lease_status')->nullable();
            $t->dateTime('date_end')->nullable();
            $t->boolean('open_ended')->default(false);
        });
        Schema::create('sys_pm_debtors_invoices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id')->nullable();
            $t->dateTime('date_time')->nullable();
            $t->decimal('total_amount', 14, 2)->default(0);
            $t->decimal('current_balance', 14, 2)->default(0);
        });
        Schema::create('cb_tickets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('response_due')->nullable();
            $t->dateTime('answered_at')->nullable();
            $t->dateTime('resolution_due')->nullable();
            $t->dateTime('resolved_at')->nullable();
        });
        Schema::create('training_sessions', function (Blueprint $t) {
            $t->id();
            $t->dateTime('scheduled_at')->nullable();
        });
        Schema::create('training_session_attendees', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('training_session_id');
            $t->unsignedBigInteger('staff_id');
            $t->dateTime('attended_at')->nullable();
        });
    }
}
