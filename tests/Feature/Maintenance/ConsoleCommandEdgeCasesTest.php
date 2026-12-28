<?php

use App\Enums\ImportStatusEnum;
use App\Models\Account;
use App\Models\AccountMembership;
use App\Models\ChangelogRelease;
use App\Models\CounterpartyRelation;
use App\Models\CreditDebtItem;
use App\Models\Household;
use App\Models\HouseholdMembership;
use App\Models\Import;
use App\Models\TrackedItem;
use App\Models\User;
use App\Services\Counterparties\CounterpartyBackfillService;
use App\Supports\Currency\ExchangeRateService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

function g1Party(User $user, string $name = 'Pino'): TrackedItem
{
    return TrackedItem::create(['user_id' => $user->id, 'name' => $name, 'slug' => (string) str()->uuid(), 'is_active' => true, 'settings' => ['economic_subject' => true]]);
}

function g1Import(User $user, ImportStatusEnum $status, int $ageDays): Import
{
    $account = createTestAccount($user);
    $import = Import::query()->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'original_filename' => 'g1.csv',
        'source_type' => 'csv',
        'status' => $status->value,
    ]);
    $import->forceFill(['created_at' => now()->subDays($ageDays)])->saveQuietly();

    return $import;
}

test('subject alignment rejects unusable selections', function (array $options, string $message) {
    $user = User::factory()->create();
    $options = array_map(fn ($value) => $value === ':user' ? (string) $user->id : $value, $options);

    $this->artisan('credits-debts:align-subjects', $options)
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'no user' => [[], 'Select --user'],
    'apply and dry run' => [['--user' => ':user', '--apply' => true, '--dry-run' => true], 'Select --user'],
    'unknown user' => [['--user' => '999999'], 'Invalid user or item.'],
    'malformed item' => [['--user' => ':user', '--item' => 'nope'], 'Invalid user or item.'],
    'foreign item' => [['--user' => ':user', '--item' => '0b9c1c1e-6d3a-4a53-9a3b-2b0c6f0f8a11'], 'Item not found'],
]);

test('subject alignment only reports on the selected item', function () {
    $user = User::factory()->create();
    $selected = CreditDebtItem::factory()->create(['user_id' => $user->id, 'reference_id' => g1Party($user)->id]);
    $other = CreditDebtItem::factory()->create(['user_id' => $user->id, 'reference_id' => g1Party($user, 'Mario')->id]);

    Artisan::call('credits-debts:align-subjects', ['--user' => $user->uuid, '--item' => $selected->uuid]);

    expect(Artisan::output())->toContain($selected->uuid)->not->toContain($other->uuid);
});

test('counterparty backfill rejects inconsistent scopes', function (Closure $options, string $message) {
    $user = User::factory()->create();

    $this->artisan('counterparties:backfill', $options($user))
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'apply and dry run' => [fn (User $user) => ['--apply' => true, '--dry-run' => true], 'Use either'],
    'unknown relation' => [fn (User $user) => ['--relation' => (string) str()->uuid()], 'Relation not found.'],
    'unknown counterparty' => [fn (User $user) => ['--counterparty' => (string) str()->uuid()], 'Personal counterparty not found.'],
    'malformed user' => [fn (User $user) => ['--user' => 'abc'], 'Invalid user ID or UUID.'],
    'no scope' => [fn (User $user) => [], 'Select a consistent'],
    'foreign counterparty' => [fn (User $user) => ['--user' => (string) $user->id, '--counterparty' => g1Party(User::factory()->create())->uuid], 'Select a consistent'],
]);

test('counterparty backfill reports failing currencies and keeps processing the others', function () {
    $user = User::factory()->create();
    $party = g1Party($user);

    $this->partialMock(CounterpartyBackfillService::class, function ($mock) {
        $mock->shouldReceive('currencies')->andReturn(['EUR', 'USD']);
        $mock->shouldReceive('run')->andReturnUsing(function ($user, $party, string $currency) {
            if ($currency === 'EUR') {
                throw new RuntimeException('legacy conflict');
            }

            return ['currency' => $currency];
        });
    });

    $exitCode = Artisan::call('counterparties:backfill', ['--counterparty' => $party->uuid]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain($party->uuid.' EUR: legacy conflict')->toContain('{"currency":"USD"}')
        ->and(CounterpartyRelation::count())->toBe(0);
});

test('household backfill dry run announces the work without writing anything', function () {
    $user = User::factory()->create();
    $account = createTestAccount($user);
    Household::query()->delete();
    HouseholdMembership::query()->delete();
    AccountMembership::query()->delete();
    Account::query()->update(['household_id' => null]);

    $this->artisan('app:backfill-households-accounts', ['--dry-run' => true])
        ->expectsOutputToContain("Prepared household for user #{$user->id}")
        ->expectsOutputToContain("Prepared account membership for account #{$account->id}")
        ->assertSuccessful();

    expect(Household::count())->toBe(0)
        ->and(HouseholdMembership::count())->toBe(0)
        ->and(AccountMembership::count())->toBe(0)
        ->and($account->fresh()->household_id)->toBeNull();
});

test('household backfill skips accounts of users who registered while it was running', function () {
    User::factory()->create();
    $late = null;

    HouseholdMembership::created(function () use (&$late): void {
        $late ??= false;

        if ($late === false) {
            $late = createTestAccount(User::factory()->create());
        }
    });

    $exitCode = Artisan::call('app:backfill-households-accounts');

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain("No personal household found for account #{$late->id}, skipped.");
});

test('changelog upsert rejects unusable input without writing', function (array $arguments, string $message) {
    $this->artisan('changelog:upsert-release', ['version' => '1.2.3', ...$arguments])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(ChangelogRelease::count())->toBe(0);
})->with([
    'invalid version' => [['version' => 'banana'], 'The provided version label is invalid.'],
    'both payload sources' => [['--payload' => '{}', '--payload-file' => '/nope.json'], 'Use either --payload or --payload-file'],
    'missing payload file' => [['--payload-file' => '/nope/g1.json'], 'does not exist'],
    'malformed json' => [['--payload' => '{'], 'The changelog JSON payload is invalid'],
    'scalar json' => [['--payload' => '42'], 'must be a JSON object'],
    'invalid payload version' => [['--payload' => '{"version_label":"banana"}'], 'The resolved changelog payload version is invalid.'],
]);

test('changelog upsert reads a payload file and applies the command line release defaults', function () {
    $path = tempnam(sys_get_temp_dir(), 'g1');
    file_put_contents($path, json_encode(['translations' => [
        ['locale' => 'it', 'title' => 'Titolo', 'summary' => '<p>Ciao</p>', 'excerpt' => 'Breve'],
        ['locale' => 'en', 'title' => 'Title', 'summary' => '<p>Hi</p>', 'excerpt' => 'Short'],
    ]]));

    try {
        $this->artisan('changelog:upsert-release', [
            'version' => '2.0.0',
            '--payload-file' => $path,
            '--sort-order' => '7',
            '--published' => '0',
        ])->assertSuccessful();
    } finally {
        unlink($path);
    }

    $release = ChangelogRelease::query()->where('version_label', '2.0.0')->firstOrFail();

    expect($release->sort_order)->toBe(7)
        ->and($release->is_published)->toBeFalse()
        ->and($release->is_pinned)->toBeFalse()
        ->and($release->translations()->where('locale', 'en')->value('title'))->toBe('Title');
});

test('changelog upsert honours a custom sort order with the generated content', function () {
    $this->artisan('changelog:upsert-release', ['version' => '2.1.0', '--sort-order' => '3'])->assertSuccessful();

    expect(ChangelogRelease::query()->where('version_label', '2.1.0')->value('sort_order'))->toBe(3);
});

test('currency sync rejects an unsupported base currency', function () {
    $this->artisan('currencies:sync-rates', ['--base' => 'ZZZ'])
        ->expectsOutputToContain('Invalid base currency code.')
        ->assertFailed();
});

test('currency sync succeeds with nothing to do when no currencies are configured', function () {
    config()->set('currencies.supported', []);

    $this->artisan('currencies:sync-rates')
        ->expectsOutputToContain('No relevant currency pairs were found to sync.')
        ->assertSuccessful();
});

test('currency sync skips a base currency that has no quotes', function () {
    $this->mock(ExchangeRateService::class)->shouldNotReceive('sync');
    Log::spy();

    $this->artisan('currencies:sync-rates', ['--base' => 'EUR', '--currencies' => 'EUR'])->assertSuccessful();

    Log::shouldHaveReceived('info')->withArgs(fn (string $message) => str_contains($message, 'skipped'))->once();
});

test('currency sync derives the quotes from the data when only a base is given', function () {
    createTestAccount(User::factory()->create(), ['currency' => 'GBP', 'currency_code' => 'GBP']);

    $this->mock(ExchangeRateService::class)
        ->shouldReceive('sync')
        ->once()
        ->withArgs(fn (string $base, array $quotes) => $base === 'EUR' && in_array('GBP', $quotes, true) && ! in_array('EUR', $quotes, true))
        ->andReturn([]);

    $this->artisan('currencies:sync-rates', ['--base' => 'eur'])->assertSuccessful();
});

test('currency sync reports every failed pair under its own base currency', function () {
    config()->set('currencies.sync.base_currency_code', 'EUR');
    config()->set('currencies.sync.core_currency_codes', ['EUR', 'USD']);
    config()->set('currencies.sync.quote_currency_codes', []);

    $this->mock(ExchangeRateService::class)
        ->shouldReceive('sync')
        ->andReturnUsing(function (string $base, array $quotes) {
            if ($base === 'EUR') {
                throw new RuntimeException('provider down');
            }

            return collect($quotes)->map(fn (string $quote): array => [
                'quote_currency_code' => $quote,
                'status' => 'synced',
                'source' => 'frankfurter',
                'resolved_from' => 'provider',
                'rate' => '1.00000000',
                'error' => null,
            ]);
        });
    Log::spy();

    $this->artisan('currencies:sync-rates')
        ->expectsOutputToContain('Failed syncing EUR/USD: provider down')
        ->assertFailed();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []) => $message === 'Currency sync rate failed.' && $context['base_currency_code'] === 'EUR')
        ->once();
});

test('mfi bank import fails with the reason when the dataset cannot be read', function () {
    $this->artisan('banks:import-mfi', ['path' => '/nope/g1.tsv'])
        ->expectsOutputToContain('/nope/g1.tsv')
        ->assertFailed();
});

test('old failed imports that still own transactions are kept', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $withTransactions = g1Import($user, ImportStatusEnum::FAILED, 400);
    userTransaction($user, $withTransactions->account, ['import_id' => $withTransactions->id]);
    $empty = g1Import($user, ImportStatusEnum::FAILED, 400);

    $this->artisan('imports:prune-old')->assertSuccessful();

    expect(Import::query()->whereKey($withTransactions->id)->exists())->toBeTrue()
        ->and(Import::query()->whereKey($empty->id)->exists())->toBeFalse();
});
