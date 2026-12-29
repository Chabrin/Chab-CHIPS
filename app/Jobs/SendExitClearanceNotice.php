<?php

namespace App\Jobs;

use App\Services\Exits\ExitClearanceNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Emails the notice to clear of one staff exit after the page has already answered, so HR is not left waiting on the mail server.
 *
 * The exit keeps the notice as "sending" until the email has really gone out: only then does it become "sent" and do the days the person
 * has to clear start counting. If every attempt fails it becomes "failed" and HR is told in the bell. See App\Services\Exits\ExitClearanceNotice.
 */
class SendExitClearanceNotice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** A stalled mail server must not hold the worker for ever. */
    public int $timeout = 90;

    public function __construct(public int $exitId) {}

    /** @return array<int, int> seconds to wait before the second and third attempt */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(ExitClearanceNotice $notices): void
    {
        $notices->deliver($this->exitId);
    }

    public function failed(?\Throwable $exception): void
    {
        app(ExitClearanceNotice::class)->failed($this->exitId, $exception);
    }
}
