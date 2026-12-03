<?php

return [
    // Post a GL journal when a tenant invoice is raised (Dr Tenants / Cr Clients net / Cr Commission). Off until the
    // accountant has agreed the posting timing; invoices and ledger rows are written either way.
    'post_invoice_journals' => env('ACCOUNTING_POST_INVOICE_JOURNALS', false),

    // Post the VAT on commission to VAT Control when a return is approved (Dr Clients Account / Cr VAT Control). Off until
    // the accountant has agreed that this is where and when the VAT is recognised; the return's ledger rows are written either way.
    'post_return_vat_journals' => env('ACCOUNTING_POST_RETURN_VAT_JOURNALS', false),

    // The banking services charge taken from a client when a return voucher is created from Returns to Reconcile (one per
    // voucher). The old system charged 100 on every payout in 2026.
    'return_bank_charge' => (float) env('ACCOUNTING_RETURN_BANK_CHARGE', 100),
];
