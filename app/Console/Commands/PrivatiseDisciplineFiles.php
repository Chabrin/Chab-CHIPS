<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Move disciplinary files that were uploaded to the public disk onto the private one. Shows what it would move; --apply moves them. */
class PrivatiseDisciplineFiles extends Command
{
    protected $signature = 'discipline:privatise-files {--apply : move the files (otherwise only count them)}';

    protected $description = 'Move disciplinary documents from public to private storage';

    public function handle(): int
    {
        $files = Storage::disk('public')->allFiles('discipline');
        if (!$this->option('apply')) {
            $this->info('Preview only. Files open to anyone with the link: ' . count($files) . '. Run with --apply to move them.');

            return self::SUCCESS;
        }
        $moved = 0;
        foreach ($files as $path) {
            // Only delete the public copy once the private one is written
            if (Storage::disk('local')->put($path, Storage::disk('public')->get($path))) {
                Storage::disk('public')->delete($path);
                $moved++;
            }
        }
        $this->info("Moved {$moved} of " . count($files) . ' files to private storage.');

        return self::SUCCESS;
    }
}
