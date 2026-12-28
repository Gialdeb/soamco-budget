<?php

use App\Services\SharedExpenses\SharedExpenseAllocation;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

test('amounts with more than two decimals are refused instead of being truncated', function () {
    (new SharedExpenseAllocation)->toCents('10.005');
})->throws(ValidationException::class);
