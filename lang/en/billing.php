<?php

return [
    'invoice_cancelled' => 'This invoice is cancelled.',
    'already_credited' => 'This invoice already has a credit note.',
    'credit_exceeds_balance' => 'The credit note exceeds what is left on the invoice.',
    'discount_exceeds_total' => 'The discount exceeds the invoice amount.',
    'schedule_sum_mismatch' => 'The instalments must add up to the amount to pay.',
    'schedule_dates_order' => 'Instalment dates must follow one another.',
    'schedule_min_two' => 'A payment schedule has at least two instalments.',
    'payment_exceeds_balance' => 'The amount exceeds the balance due.',
    'refund_exceeds_overpayment' => 'The refund exceeds the overpayment on this invoice.',
    'delete_payments_first' => 'Remove this invoice\'s payments first.',
    'session_on' => 'Session of :date',
    'remote_session_on' => 'Remote session of :date',
    'session_already_billed' => 'One of the sessions is already on another invoice. Close and reopen the invoice to refresh.',
    'session_in_person' => 'In-person session',
    'session_remote' => 'Remote session',
    'sessions' => 'Sessions',
    'journal' => [
        'refund' => 'Refund',
        'payment' => 'Payment',
    ],
];
