<?php

namespace App\Jobs;

use App\Services\Discipline\DisciplineNotices;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** Tells people about a step of a disciplinary case, on the bell. It never sends email (see DisciplineNotices). */
class SendDisciplineNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(protected $case, protected $stepNumber, protected $notificationType)
    {
    }

    public function handle(): void
    {
        try {
            app(DisciplineNotices::class)->send($this->case->fresh() ?? $this->case, $this->notificationType);
        } catch (\Throwable $e) {
            // A missed bell must never break the step that was just saved
            Log::error("Discipline notification {$this->notificationType} for case {$this->case->case_number} failed: " . $e->getMessage());
        }
    }
}
