<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The gratuity line of the final dues is now called "Gratuity/service pay". A line keeps the label it was made with, so the lines already on
 * file are renamed too; only the label changes, never an amount or a note. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('Gratuity', 'Gratuity/service pay');
    }

    public function down(): void
    {
        $this->rename('Gratuity/service pay', 'Gratuity');
    }

    private function rename(string $from, string $to): void
    {
        if (Schema::hasTable('hr_exit_dues_lines') && Schema::hasColumn('hr_exit_dues_lines', 'label')) {
            DB::table('hr_exit_dues_lines')->where('line_key', 'gratuity')->where('label', $from)->update(['label' => $to]);
        }
    }
};
