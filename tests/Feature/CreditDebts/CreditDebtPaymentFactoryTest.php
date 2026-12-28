<?php

use App\Models\CreditDebtPayment;

test('the payment factory builds a payment with an account owned by the same user', function () {
    $payment = CreditDebtPayment::factory()->create();

    expect($payment->account->user_id)->toBe($payment->user_id)
        ->and($payment->account->currency_code)->toBe($payment->currency_code);
});
