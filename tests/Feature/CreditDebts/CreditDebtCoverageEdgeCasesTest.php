<?php

use App\Models\CounterpartyRelation;
use App\Models\CreditDebtItem;
use App\Models\CreditDebtPayment;
use App\Models\TrackedItem;
use App\Models\User;
use App\Services\Counterparties\CounterpartyAuthority;
use App\Services\Counterparties\CounterpartyLedgerService;
use App\Services\CreditDebts\AlignManualEconomicSubjects;
use App\Services\CreditDebts\CounterpartyBalanceService;
use App\Services\CreditDebts\CreditDebtItemService;
use App\Services\CreditDebts\CreditDebtPaymentService;
use App\Services\CreditDebts\DerivedObligationsService;
use App\Services\CreditDebts\ManualEconomicSubjectResolver;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function () {
    config(['features.credits_debts.enabled' => true, 'counterparty_ledger.shadow_manual_enabled' => false]);
});

function g5Party(User $user, array $attributes = []): TrackedItem
{
    return TrackedItem::query()->create(['user_id' => $user->id, 'name' => 'Subject '.fake()->uuid(), 'slug' => fake()->uuid(), 'is_active' => true, 'is_shared_expense_counterpart' => true, ...$attributes]);
}

/** @return array{User, TrackedItem, CreditDebtItem} */
function g5Item(array $attributes = []): array
{
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $party = g5Party($user);
    $item = app(CreditDebtItemService::class)->create($user, ['reference_id' => $party->id, 'type' => 'credit', 'description' => 'Item', 'total_amount' => '100.00', 'currency_code' => 'EUR', ...$attributes]);

    return [$user, $party, $item];
}

/** Change the second database read of an item, as a concurrent request would between preview and lock. */
function g5ChangeOnSecondRead(array $attributes): void
{
    $reads = 0;
    Event::listen('eloquent.retrieved: '.CreditDebtItem::class, function (CreditDebtItem $item) use (&$reads, $attributes): void {
        if (++$reads === 2) {
            $item->setRawAttributes([...$item->getAttributes(), ...$attributes], true);
        }
    });
}

function g5Errors(Closure $operation): array
{
    try {
        $operation();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

it('reports a currency change on an item with payments against the currency field', function () {
    [$user, , $item] = g5Item();
    app(CreditDebtPaymentService::class)->create($user, $item, ['account_id' => createTestAccount($user)->id, 'amount' => '10.00', 'paid_at' => now()->toDateString()]);

    $errors = g5Errors(fn () => app(CreditDebtItemService::class)->update($user, $item->fresh(), ['currency_code' => 'USD']));

    expect($errors)->toBe(['currency_code' => [__('credit_debts.validation.locked_with_payments')]])
        ->and($item->fresh()->currency_code)->toBe('EUR');
});

it('rejects an update when the subject changed concurrently', function () {
    [$user, , $item] = g5Item();
    g5ChangeOnSecondRead(['reference_id' => g5Party($user)->id]);

    expect(g5Errors(fn () => app(CreditDebtItemService::class)->update($user, $item, ['description' => 'New'])))
        ->toBe(['reference_id' => [__('form_errors.the_subject_has_changed_reload_the_position')]])
        ->and($item->fresh()->description)->toBe('Item');
});

it('rejects a confirmation whose technical counterparty differs from the reference', function () {
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $item = legacyCreditDebtItem($user, ['reference_id' => g5Party($user)->id]);

    $errors = g5Errors(fn () => app(CreditDebtItemService::class)->update($user, $item, [
        'confirm_reference' => true, 'counterparty_id' => g5Party($user)->id,
    ]));

    expect($errors)->toBe(['reference_id' => [__('credit_debts.validation.reference_confirmation_invalid')]])
        ->and($item->fresh()->counterparty_id)->toBeNull();
});

it('refuses to delete an item of another user', function () {
    [, , $item] = g5Item();

    app(CreditDebtItemService::class)->delete(User::factory()->create(), $item);
})->throws(NotFoundHttpException::class);

it('refuses payments for foreign items and foreign payments', function () {
    [$user, , $item] = g5Item();
    $stranger = User::factory()->create();
    $service = app(CreditDebtPaymentService::class);
    $payment = $service->create($user, $item, ['account_id' => createTestAccount($user)->id, 'amount' => '10.00', 'paid_at' => now()->toDateString()]);

    expect(fn () => $service->create($stranger, $item, ['account_id' => 1, 'amount' => '1.00', 'paid_at' => now()->toDateString()]))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $service->delete($stranger, $payment))->toThrow(NotFoundHttpException::class)
        ->and(CreditDebtPayment::query()->count())->toBe(1);
});

it('rejects a payment when the counterparty changed before the lock', function () {
    [$user, , $item] = g5Item();
    $other = g5Party($user);
    g5ChangeOnSecondRead(['reference_id' => $other->id, 'counterparty_id' => $other->id]);

    expect(g5Errors(fn () => app(CreditDebtPaymentService::class)->create($user, $item, ['account_id' => createTestAccount($user)->id, 'amount' => '10.00', 'paid_at' => now()->toDateString()])))
        ->toBe(['counterparty' => [__('form_errors.the_counterparty_has_changed_reload_the_position_before_recording_the_payment')]])
        ->and(CreditDebtPayment::query()->count())->toBe(0);
});

it('rejects a payment when the relationship is activated before the lock', function () {
    [$user, , $item] = g5Item();
    $this->mock(CounterpartyAuthority::class)->shouldReceive('activeRelation')->andReturn(null, new CounterpartyRelation);

    expect(g5Errors(fn () => app(CreditDebtPaymentService::class)->create($user, $item, ['account_id' => createTestAccount($user)->id, 'amount' => '10.00', 'paid_at' => now()->toDateString()])))
        ->toBe(['counterparty' => [__('form_errors.use_record_payment_in_the_counterparty_relationship')]])
        ->and(CreditDebtPayment::query()->count())->toBe(0);
});

it('only confirms an active personal reference that is not blocked', function () {
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $item = legacyCreditDebtItem($user);
    $service = app(AlignManualEconomicSubjects::class);

    expect(g5Errors(fn () => $service->confirmReference($user, $item, g5Party($user, ['is_active' => false])->id)))
        ->toBe(['reference_id' => [__('credit_debts.validation.reference_confirmation_invalid')]]);

    $item->delete();

    expect(g5Errors(fn () => $service->confirmReference($user, $item, g5Party($user)->id)))
        ->toBe(['reference_id' => [__('credit_debts.validation.reference_confirmation_deleted')]]);
});

it('aborts an alignment when the subject changes while locking', function () {
    $user = User::factory()->create(['base_currency_code' => 'EUR']);
    $item = legacyCreditDebtItem($user, ['reference_id' => g5Party($user)->id]);
    g5ChangeOnSecondRead(['reference_id' => g5Party($user)->id]);

    expect(g5Errors(fn () => app(AlignManualEconomicSubjects::class)->item($user, $item->uuid, apply: true)))
        ->toBe(['reference_id' => [__('form_errors.subject_changed_concurrently_run_the_dry_run_again')]])
        ->and($item->fresh()->counterparty_id)->toBeNull();
});

it('rejects invalid or contradicting economic subjects when normalizing', function () {
    $user = User::factory()->create();
    $resolver = app(ManualEconomicSubjectResolver::class);
    $foreign = g5Party(User::factory()->create());

    expect(g5Errors(fn () => $resolver->normalize(new CreditDebtItem(['user_id' => $user->id, 'reference_id' => $foreign->id]))))->toHaveKey('reference_id')
        ->and(g5Errors(function () use ($resolver, $user): void {
            $item = new CreditDebtItem(['reference_id' => g5Party($user)->id, 'counterparty_id' => g5Party($user)->id]);
            $item->user_id = $user->id;
            $resolver->normalize($item, true);
        }))->toHaveKey('counterparty_id');
});

it('explains why a captured item cannot be confirmed', function () {
    [$user, $party, $item] = g5Item();
    app(CounterpartyLedgerService::class)->relation($user, $party, 'EUR');
    $item->setRawAttributes([...$item->getAttributes(), 'reference_capture_0' => 1, 'reference_capture_1' => null, 'reference_capture_2' => null]);

    expect(app(ManualEconomicSubjectResolver::class)->confirmationBlockReason($item))
        ->toBe(__('credit_debts.validation.reference_confirmation_captured'));
});

it('computes legacy balances before the public ledger lifecycle is migrated', function () {
    [$user, $party] = g5Item();
    $this->mock(CounterpartyAuthority::class)->shouldReceive('hasActivationColumn')->andReturn(false);

    $balances = app(CounterpartyBalanceService::class)->forUser($user);

    expect($balances[$party->uuid][0])->toMatchArray(['currency' => 'EUR', 'manual_cents' => 10000, 'total_cents' => 10000]);
});

it('ignores balances of counterparties the user does not own', function () {
    $user = User::factory()->create();
    $foreign = g5Party(User::factory()->create());

    $positions = app(DerivedObligationsService::class)->positions($user, [
        $foreign->uuid => [['currency' => 'EUR', 'manual_cents' => 0, 'shared_cents' => 500, 'total_cents' => 500]],
    ]);

    expect(collect($positions)->where('type', 'shared'))->toBeEmpty();
});

it('requires an explicit alignment before editing a legacy subject', function () {
    $user = User::factory()->create();
    $item = legacyCreditDebtItem($user, ['reference_id' => g5Party($user)->id]);

    expect(g5Errors(fn () => app(ManualEconomicSubjectResolver::class)->normalize($item)))
        ->toBe(['reference_id' => [__('form_errors.explicitly_align_the_legacy_subject_before_editing_the_position')]]);
});
