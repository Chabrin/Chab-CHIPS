<?php

return [
    // The staff document that shows a staff member agreed in writing to Akiba deductions (attached once, on their Documents tab).
    'document_type' => 'Akiba Consent',

    // false: a staff member with no Akiba consent on file is flagged on the upload preview and the pre-payroll check, but their Akiba
    // amount is still deducted. true: that amount is held back (not deducted) until the consent is attached. Set AKIBA_REQUIRE_CONSENT=true
    // once the consents are on file.
    'require_consent' => (bool) env('AKIBA_REQUIRE_CONSENT', false),
];
