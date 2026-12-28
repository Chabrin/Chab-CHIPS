<?php

namespace App\Http\Controllers;

use App\Models\ReturnSummary;
use App\Services\ErrorDispatcher;
use App\Services\ReturnEmailService;
use App\Traits\ChecksMenuAccess;

/**
 * The "Email to client" button on a processed return.
 */
class ReturnEmailController extends Controller
{
    use ChecksMenuAccess;

    protected ReturnEmailService $returns;

    /**
     * Inject the service that emails returns.
     */
    public function __construct(ReturnEmailService $returns) {
        $this->returns = $returns;
    }

    /**
     * Who the return would be sent to, shown in the warning before sending.
     */
    public function show($id) {
        if (!$this->menuAllowed('/processed/returns')) {
            return $this->denied('json');
        }

        $return = ReturnSummary::findOrFail(decrypt($id));
        $recipient = $this->returns->recipient($return);

        return response()->json([
            'success' => !$recipient['problem'],
            'message' => $recipient['problem'],
            'name' => $recipient['name'],
            'email' => $recipient['email'],
            'return_code' => $return->return_code,
            'period' => date('F Y', mktime(0, 0, 0, (int) $return->month, 1, (int) $return->year)),
            'amount' => number_format((float) $return->net_amount, 2),
            'last_sent' => $this->returns->lastSentAt($return),
        ]);
    }

    /**
     * Email the return to the client now.
     */
    public function send($id) {
        if (!$this->menuAllowed('/processed/returns')) {
            return $this->denied('json');
        }

        try {
            [$ok, $message] = $this->returns->send(ReturnSummary::findOrFail(decrypt($id)), auth()->id());

            return response()->json(['success' => $ok, 'message' => $message], $ok ? 200 : 422);
        } catch (\Exception $e) {
            ErrorDispatcher::dispatch($e);

            return response()->json(['success' => false, 'message' => 'The return could not be emailed.'], 500);
        }
    }
}
