<?php

use App\DTO\Automation\AutomationAlertData;
use App\DTO\Currency\ExchangeRateData;
use App\Enums\AccountBalanceNatureEnum;
use App\Enums\AccountBalanceSnapshotSourceTypeEnum;
use App\Enums\AccountTypeCodeEnum;
use App\Enums\BillingReconciliationStatusEnum;
use App\Enums\BudgetTypeEnum;
use App\Enums\CategoryDirectionTypeEnum;
use App\Enums\CreditDebtStatusEnum;
use App\Enums\HouseholdMembershipStatusEnum;
use App\Enums\HouseholdRoleEnum;
use App\Enums\HouseholdStatusEnum;
use App\Enums\ImportFormatStatusEnum;
use App\Enums\ImportRowParseStatusEnum;
use App\Enums\ImportSourceTypeEnum;
use App\Enums\ImportStatusEnum;
use App\Enums\InvitationStatusEnum;
use App\Enums\MerchantAliasMatchTypeEnum;
use App\Enums\RecurringEntryRecurrenceTypeEnum;
use App\Enums\RecurringOccurrenceStatusEnum;
use App\Enums\ScheduledEntryStatusEnum;
use App\Enums\SubscriptionStatusEnum;
use App\Enums\TransactionDirectionEnum;
use App\Enums\TransactionKindEnum;
use App\Enums\TransactionMatcherFieldEnum;
use App\Enums\TransactionMatcherTypeEnum;
use App\Enums\TransactionReviewActionEnum;
use App\Enums\TransactionSourceTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\UserStatusEnum;
use Carbon\CarbonImmutable;

dataset('translatable enums', [
    AccountBalanceNatureEnum::class,
    AccountBalanceSnapshotSourceTypeEnum::class,
    AccountTypeCodeEnum::class,
    BudgetTypeEnum::class,
    CategoryDirectionTypeEnum::class,
    HouseholdMembershipStatusEnum::class,
    HouseholdRoleEnum::class,
    HouseholdStatusEnum::class,
    ImportFormatStatusEnum::class,
    ImportRowParseStatusEnum::class,
    ImportSourceTypeEnum::class,
    ImportStatusEnum::class,
    InvitationStatusEnum::class,
    MerchantAliasMatchTypeEnum::class,
    RecurringEntryRecurrenceTypeEnum::class,
    RecurringOccurrenceStatusEnum::class,
    ScheduledEntryStatusEnum::class,
    SubscriptionStatusEnum::class,
    TransactionDirectionEnum::class,
    TransactionKindEnum::class,
    TransactionMatcherFieldEnum::class,
    TransactionMatcherTypeEnum::class,
    TransactionReviewActionEnum::class,
    TransactionSourceTypeEnum::class,
    TransactionStatusEnum::class,
    UserStatusEnum::class,
]);

test('every enum case has a distinct translated label in every locale', function (string $enum) {
    foreach (['it', 'en'] as $locale) {
        app()->setLocale($locale);
        app()->setFallbackLocale($locale);

        $labels = [];

        foreach ($enum::cases() as $case) {
            $label = $case->label();

            expect($label)->toBeString()->not->toBeEmpty()
                ->not->toMatch('/^[a-z_]+(\.[A-Za-z0-9_]+)+$/', "{$enum}::{$case->name} is not translated in {$locale}");

            $labels[] = $label;
        }

        expect(array_unique($labels))->toHaveCount(count($labels));

        if (method_exists($enum, 'options')) {
            expect($enum::options())->toBe(array_map(
                fn ($case): array => ['value' => $case->value, 'label' => $case->label()],
                $enum::cases(),
            ));
        }
    }
})->with('translatable enums');

test('enum values lists every backed value in declaration order', function (string $enum) {
    expect($enum::values())->toBe(array_map(fn ($case) => $case->value, $enum::cases()));
})->with([
    AccountBalanceNatureEnum::class,
    AccountBalanceSnapshotSourceTypeEnum::class,
    AccountTypeCodeEnum::class,
    BillingReconciliationStatusEnum::class,
    BudgetTypeEnum::class,
    CategoryDirectionTypeEnum::class,
    CreditDebtStatusEnum::class,
    ImportRowParseStatusEnum::class,
    ImportSourceTypeEnum::class,
    ImportStatusEnum::class,
    MerchantAliasMatchTypeEnum::class,
    RecurringEntryRecurrenceTypeEnum::class,
    RecurringOccurrenceStatusEnum::class,
    ScheduledEntryStatusEnum::class,
    SubscriptionStatusEnum::class,
    TransactionDirectionEnum::class,
    TransactionKindEnum::class,
    TransactionMatcherFieldEnum::class,
    TransactionMatcherTypeEnum::class,
    TransactionReviewActionEnum::class,
    TransactionSourceTypeEnum::class,
    TransactionStatusEnum::class,
    UserStatusEnum::class,
]);

test('automation alert data exposes its payload', function () {
    $alert = new AutomationAlertData('failure', 'recurring', 'Title', 'Message', ['run' => 7]);

    expect($alert->toArray())->toBe([
        'type' => 'failure',
        'pipeline' => 'recurring',
        'title' => 'Title',
        'message' => 'Message',
        'context' => ['run' => 7],
    ]);
});

test('exchange rate data serializes dates in stable formats', function () {
    $rate = new ExchangeRateData(
        'EUR',
        'USD',
        '1.10000000',
        CarbonImmutable::parse('2026-03-04 15:00:00', 'UTC'),
        'frankfurter',
        CarbonImmutable::parse('2026-03-05 10:11:12', 'UTC'),
    );

    expect($rate->toArray())->toBe([
        'from_currency_code' => 'EUR',
        'to_currency_code' => 'USD',
        'rate' => '1.10000000',
        'date' => '2026-03-04',
        'source' => 'frankfurter',
        'fetched_at' => '2026-03-05T10:11:12+00:00',
        'resolved_from' => 'provider',
    ]);
});
