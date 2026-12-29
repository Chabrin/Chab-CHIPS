<?php

namespace App\Jobs;

use App\Services\ReturnEmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Emails one return to its client after its payment voucher was approved. It runs on its own after the approval is
 * saved, so an email problem can never undo or hold up a payment. It tries once, so a client never gets it twice.
 */
class SendReturnJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 300;

    public int $returnId;
    public ?int $sentBy;

    /**
     * @param int $returnId
     * @param int|null $sentBy the approver
     */
    public function __construct(int $returnId, ?int $sentBy = null) {
        $this->returnId = $returnId;
        $this->sentBy = $sentBy;
    }

    /**
     * Send the return.
     *
     * @param ReturnEmailService $returns
     */
    public function handle(ReturnEmailService $returns): void {
        $returns->sendAutomatically($this->returnId, $this->sentBy);
    }
}
