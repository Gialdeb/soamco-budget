<?php

use App\Enums\ImportFormatStatusEnum;
use App\Enums\ImportFormatTypeEnum;
use App\Enums\TransactionKindEnum;
use App\Models\Account;
use App\Models\BillingPlan;
use App\Models\ChangelogItem;
use App\Models\ChangelogRelease;
use App\Models\ChangelogSection;
use App\Models\ContextualHelpEntry;
use App\Models\CounterpartyRelation;
use App\Models\CreditDebtItem;
use App\Models\CreditDebtPayment;
use App\Models\ImportFormat;
use App\Models\KnowledgeArticle;
use App\Models\KnowledgeSection;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

test('translations prefer the requested locale, then the fallback, then any', function (string $model, bool $loaded) {
    $record = new $model;
    $record->id = 1;
    $translationModel = $record->translations()->getRelated();
    $translations = $record->translations()->getRelated()->newCollection(
        collect(['de', 'en', 'it'])->map(fn (string $locale) => (clone $translationModel)->forceFill(['locale' => $locale]))->all(),
    );

    if ($loaded) {
        $record->setRelation('translations', $translations);
    } else {
        $foreignKey = $record->translations()->getForeignKeyName();
        g3Translations($record, $foreignKey, ['de', 'en', 'it']);
    }

    expect($record->resolveTranslation('it', 'en')->locale)->toBe('it')
        ->and($record->resolveTranslation('fr', 'en')->locale)->toBe('en')
        ->and($record->resolveTranslation('fr', 'es')->locale)->toBe('de');

    if (method_exists($record, 'availableLocales')) {
        expect($record->availableLocales())->toEqualCanonicalizing(['de', 'en', 'it']);
    }
})->with([
    ChangelogItem::class,
    ChangelogRelease::class,
    ChangelogSection::class,
    ContextualHelpEntry::class,
    KnowledgeArticle::class,
    KnowledgeSection::class,
])->with(['eager loaded' => true, 'queried' => false]);

/** @param list<string> $locales */
function g3Translations(object $record, string $foreignKey, array $locales): void
{
    DB::statement('PRAGMA defer_foreign_keys = ON');
    $table = $record->translations()->getRelated()->getTable();

    foreach ($locales as $locale) {
        $row = [$foreignKey => $record->id, 'locale' => $locale];
        foreach (Schema::getColumns($table) as $column) {
            if (! isset($row[$column['name']]) && ! $column['auto_increment'] && ! $column['nullable'] && $column['default'] === null) {
                $row[$column['name']] = 'x'.$locale;
            }
        }
        DB::table($table)->insert($row);
    }
}

test('billing plan extends a period by its configured interval', function (?string $unit, ?int $count, string $expected) {
    $plan = new BillingPlan(['interval_unit' => $unit, 'duration_count' => $count]);

    expect($plan->extendFrom(Carbon::parse('2026-01-15'))->toDateString())->toBe($expected);
})->with([
    ['day', 10, '2026-01-25'],
    ['month', 2, '2026-03-15'],
    ['year', 1, '2027-01-15'],
    [null, 3, '2026-01-15'],
    ['month', null, '2026-01-15'],
]);

test('billing plan rejects an unknown interval', function () {
    (new BillingPlan(['interval_unit' => 'week', 'duration_count' => 1]))->extendFrom(Carbon::parse('2026-01-15'));
})->throws(InvalidArgumentException::class, 'week');

test('billing plan reminds only when the reminder date is still ahead', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $plan = new BillingPlan(['reminder_days_before_end' => 7]);

    expect($plan->reminderAt(Carbon::parse('2026-02-01'))->toDateString())->toBe('2026-01-25')
        ->and($plan->reminderAt(Carbon::parse('2026-01-05')))->toBeNull()
        ->and((new BillingPlan)->reminderAt(Carbon::parse('2026-02-01')))->toBeNull();
});

test('account exposes its currency and a rounded credit limit', function () {
    $account = new Account(['currency_code' => 'CHF', 'settings' => ['credit_limit' => '1500.456']]);

    expect($account->currencyCode())->toBe('CHF')
        ->and($account->creditCardLimit())->toBe(1500.46)
        ->and((new Account(['settings' => ['credit_limit' => 'none']]))->creditCardLimit())->toBeNull()
        ->and((new Account)->creditCardLimit())->toBeNull();
});

test('transaction knows whether it is an opening balance', function () {
    expect((new Transaction(['kind' => TransactionKindEnum::OPENING_BALANCE]))->isOpeningBalance())->toBeTrue()
        ->and((new Transaction(['kind' => TransactionKindEnum::MANUAL]))->isOpeningBalance())->toBeFalse();
});

test('a rectified payment can no longer be edited or deleted', function () {
    $user = User::factory()->create();
    $transaction = userTransaction($user, createTestAccount($user));
    $transaction->forceFill(['payment_rectified_at' => now()])->save();

    expect(fn () => $transaction->update(['amount' => '1.00']))->toThrow(ValidationException::class)
        ->and(fn () => $transaction->delete())->toThrow(ValidationException::class)
        ->and((float) $transaction->fresh()->amount)->toBe(100.0)
        ->and($transaction->fresh()->trashed())->toBeFalse();
});

test('an unsaved transaction has no plan refund to protect', function () {
    (new Transaction)->ensureNoPlanRefund();

    expect(Transaction::query()->count())->toBe(0);
});

function g3CreditItem(User $user, string $total, array $payments, ?string $due = null, string $type = 'credit'): CreditDebtItem
{
    $item = CreditDebtItem::factory()->create(['user_id' => $user->id, 'total_amount' => $total, 'due_date' => $due, 'type' => $type]);

    foreach ($payments as $amount) {
        CreditDebtPayment::query()->create(['user_id' => $user->id, 'credit_debt_item_id' => $item->id, 'account_id' => createTestAccount($user)->id,
            'amount' => $amount, 'currency_code' => 'EUR', 'paid_at' => '2026-01-01']);
    }

    return $item;
}

test('credit and debt scopes separate items by type, payment progress and due date', function () {
    $user = User::factory()->create();
    $open = g3CreditItem($user, '100.00', [], '2026-01-01');
    $partial = g3CreditItem($user, '100.00', ['30.00', '10.00'], '2026-01-31', 'debit');
    $settled = g3CreditItem($user, '0.30', ['0.10', '0.20'], '2026-02-15');
    $ids = fn ($query): array => $query->orderBy('id')->pluck('id')->all();

    expect($ids(CreditDebtItem::query()->open()))->toBe([$open->id])
        ->and($ids(CreditDebtItem::query()->partial()))->toBe([$partial->id])
        ->and($ids(CreditDebtItem::query()->settled()))->toBe([$settled->id])
        ->and($ids(CreditDebtItem::query()->credits()))->toBe([$open->id, $settled->id])
        ->and($ids(CreditDebtItem::query()->debts()))->toBe([$partial->id])
        ->and($ids(CreditDebtItem::query()->dueBefore('2026-01-31')))->toBe([$open->id, $partial->id])
        ->and($ids(CreditDebtItem::query()->dueBetween('2026-01-15', '2026-01-31')))->toBe([$partial->id])
        ->and($partial->isPartial())->toBeTrue()
        ->and($open->isPartial())->toBeFalse()
        ->and($open->canBeDeleted())->toBeTrue()
        ->and($partial->canBeDeleted())->toBeFalse()
        ->and($ids(CreditDebtPayment::query()->forItem($settled)))->toHaveCount(2);
});

test('soft deleted payments do not count towards settlement', function () {
    $user = User::factory()->create();
    $item = g3CreditItem($user, '50.00', ['50.00']);
    $item->payments()->sole()->delete();

    expect(CreditDebtItem::query()->settled()->exists())->toBeFalse()
        ->and(CreditDebtItem::query()->partial()->exists())->toBeFalse();
});

test('deleting an item tracked by an active common relation reverses its recognised amount', function () {
    config(['features.credits_debts.enabled' => true]);
    $relation = CounterpartyRelation::factory()->create(['activated_at' => now()]);
    $item = CreditDebtItem::factory()->create(['user_id' => $relation->user_id, 'counterparty_id' => $relation->counterparty_id]);
    $obligation = $relation->obligations()->where('source_identity', $item->uuid)->sole();

    expect((int) $obligation->ledgerEntries()->sum('signed_minor'))->toBe(10000);

    $item->delete();

    expect((int) $obligation->ledgerEntries()->sum('signed_minor'))->toBe(0);
});

test('a personal relation requires a matching counterparty and keeps its identity', function () {
    $relation = CounterpartyRelation::factory()->create();
    $stranger = User::factory()->create();

    expect(fn () => CounterpartyRelation::factory()->create(['user_id' => $stranger->id, 'counterparty_id' => $relation->counterparty_id]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $relation->update(['currency_code' => 'USD']))->toThrow(ValidationException::class)
        ->and($relation->fresh()->currency_code)->toBe('EUR')
        ->and(CounterpartyRelation::query()->count())->toBe(1);
});

test('built-in import formats are created once and repaired when they drift', function (string $method, string $code, ImportFormatTypeEnum $type, ?string $bank) {
    $format = ImportFormat::{$method}();
    $original = $format->only(['code', 'name', 'type', 'status', 'is_generic', 'bank_id']);

    expect($format->code)->toBe($code)
        ->and($format->type)->toBe($type)
        ->and($format->status)->toBe(ImportFormatStatusEnum::ACTIVE)
        ->and($format->is_generic)->toBe($bank === null)
        ->and($format->bank?->slug)->toBe($bank);

    $format->forceFill(['name' => 'Tampered', 'status' => ImportFormatStatusEnum::DISABLED])->save();
    $repaired = ImportFormat::{$method}();

    expect($repaired->id)->toBe($format->id)
        ->and($repaired->only(['code', 'name', 'type', 'status', 'is_generic', 'bank_id']))->toBe($original)
        ->and(ImportFormat::query()->where('code', $code)->count())->toBe(1);
})->with([
    ['ensureGenericCsvV1', 'generic_csv_v1', ImportFormatTypeEnum::GENERIC_CSV, null],
    ['ensureMediobancaXlsx', 'mediobanca_xlsx_v1', ImportFormatTypeEnum::BANK_CSV, 'mediobanca'],
    ['ensureRevolutCsv', 'revolut_csv_v1', ImportFormatTypeEnum::BANK_CSV, 'revolut'],
    ['ensureHypeXlsx', 'hype_xlsx_v1', ImportFormatTypeEnum::BANK_CSV, 'hype'],
    ['ensureN26Csv', 'n26_csv_v1', ImportFormatTypeEnum::BANK_CSV, 'n26'],
    ['ensurePayPalCsv', 'paypal_csv_v1', ImportFormatTypeEnum::BANK_CSV, 'paypal'],
    ['ensureSatispayXlsx', 'satispay_xlsx_v1', ImportFormatTypeEnum::BANK_CSV, 'satispay'],
]);
