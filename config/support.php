<?php

return [
    'email' => env('SUPPORT_EMAIL_ENABLED', false),
    // Elapsed minutes to first response and resolution. Set only after agreement.
    'targets' => [
        'urgent' => [env('SUPPORT_URGENT_RESPONSE'), env('SUPPORT_URGENT_RESOLUTION')],
        'high' => [env('SUPPORT_HIGH_RESPONSE'), env('SUPPORT_HIGH_RESOLUTION')],
        'medium' => [env('SUPPORT_MEDIUM_RESPONSE'), env('SUPPORT_MEDIUM_RESOLUTION')],
        'low' => [env('SUPPORT_LOW_RESPONSE'), env('SUPPORT_LOW_RESOLUTION')],
    ],
];
