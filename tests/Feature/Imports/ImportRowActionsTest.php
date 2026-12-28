<?php

use App\Enums\ImportRowStatusEnum;
use App\Enums\ImportStatusEnum;
use App\Models\Category;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Merchant;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserYear;
use App\Services\Imports\ApproveDuplicateCandidateRowService;
use App\Services\Imports\DeleteImportService;
use App\Services\Imports\ImportCategorySuggestionService;
use App\Services\Imports\ImportReadyRowsService;
use App\Services\Imports\ProcessGenericCsvImportService;
use App\Services\Imports\ReviewImportRowService;
use App\Services\Imports\RollbackImportService;
use App\Services\Imports\SkipImportRowService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00'));
    config()->set('features.imports.enabled', true);
    $this->user = User::factory()->create();
    UserYear::create(['user_id' => $this->user->id, 'year' => 2026, 'is_closed' => false]);
    $this->account = createTestAccount($this->user, ['name' => 'Main', 'opening_balance' => 1000, 'current_balance' => 1000]);
});

function g6Import(User $user, ?int $accountId, array $attributes = []): Import
{
    return Import::create([
        'user_id' => $user->id, 'account_id' => $accountId, 'status' => ImportStatusEnum::REVIEW_REQUIRED,
        'original_filename' => 'g6.csv', 'stored_filename' => 'imports/g6.csv', 'mime_type' => 'text/csv', 'source_type' => 'csv',
        ...$attributes,
    ]);
}

function g6Row(Import $import, array $payload = [], string $status = 'ready', array $attributes = []): ImportRow
{
    static $index = 0;

    return ImportRow::create([
        'import_id' => $import->id, 'row_index' => ++$index, 'status' => $status, 'raw_payload' => [], 'parse_status' => 'parsed',
        'normalized_payload' => ['date' => '2026-06-10', 'type' => 'expense', 'amount' => 10, 'detail' => 'Coffee shop', ...$payload],
        ...$attributes,
    ]);
}

function g6Category(User $user, string $name, string $direction = 'expense', ?string $group = null): Category
{
    return Category::create(['user_id' => $user->id, 'name' => $name, 'slug' => str($name)->slug(), 'direction_type' => $direction, 'group_type' => $group ?? $direction, 'is_active' => true, 'is_selectable' => true]);
}

function g6ErrorKeys(Closure $callback): array
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return array_keys($exception->errors());
    }

    return [];
}

it('guards row approval, deletion and rollback', function () {
    $import = g6Import($this->user, $this->account->id);
    $foreignRow = g6Row(g6Import($this->user, $this->account->id), status: 'duplicate_candidate');

    expect(g6ErrorKeys(fn () => app(ApproveDuplicateCandidateRowService::class)->execute($import, $foreignRow)))->toBe(['row'])
        ->and($foreignRow->fresh()->status)->toBe(ImportRowStatusEnum::DUPLICATE_CANDIDATE)
        ->and(g6ErrorKeys(fn () => app(RollbackImportService::class)->execute($import)))->toBe(['import']);

    $import->update(['status' => ImportStatusEnum::ROLLED_BACK]);
    userTransaction($this->user, $this->account, ['import_id' => $import->id]);
    expect(g6ErrorKeys(fn () => app(DeleteImportService::class)->execute($import->fresh())))->toBe(['import']);
    $this->assertModelExists($import);
});

it('never skips a row that is already part of the ledger history', function (string $status) {
    $import = g6Import($this->user, $this->account->id);
    $row = g6Row($import, status: $status);

    $this->actingAs($this->user)
        ->post(route('imports.rows.skip', ['import' => $import->uuid, 'row' => $row->uuid]));
    app(SkipImportRowService::class)->execute($import, $row->fresh());

    expect($row->fresh()->status->value)->toBe($status)->and($row->fresh()->warnings)->toBeNull();
})->with(['imported', 'rolled_back']);

it('refuses to import when no row is ready', function () {
    expect(g6ErrorKeys(fn () => app(ImportReadyRowsService::class)->execute(g6Import($this->user, $this->account->id))))->toBe(['import']);
});

it('sends rows that cannot be booked back to review', function (Closure $payload, string $warning, ?array $replace = null) {
    g6Category($this->user, 'Food');
    $import = g6Import($this->user, null);
    $row = g6Row($import, $payload($this->account, $this->user));

    app(ImportReadyRowsService::class)->execute($import);

    expect($row->fresh()->status)->toBe(ImportRowStatusEnum::NEEDS_REVIEW)
        ->and($row->fresh()->warnings)->toBe([__($warning, $replace ?? [])])
        ->and(Transaction::count())->toBe(0);
})->with([
    'no account' => [fn () => [], 'imports.validation.account_missing_review'],
    'unknown category' => [fn ($account) => ['account_id' => $account->id, 'category' => 'Nope'], 'ui.unknown_import_category', ['category' => 'Nope']],
    'blank category' => [fn ($account) => ['account_id' => $account->id], 'ui.unknown_import_category', ['category' => '']],
    'transfer without destination' => [fn ($account) => ['account_id' => $account->id, 'type' => 'transfer'], 'ui.a_transfer_requires_a_destination_account_before_importing_trans_65402b09'],
    'transfer to a foreign account' => [fn ($account) => ['account_id' => $account->id, 'type' => 'transfer', 'destination_account_id' => createTestAccount(User::factory()->create())->id], 'ui.the_transfer_destination_account_is_invalid_and_this_row_require_8b263134'],
    'transfer to itself' => [fn ($account) => ['account_id' => $account->id, 'type' => 'transfer', 'destination_account_id' => $account->id], 'ui.the_transfer_destination_account_must_differ_from_its_source_0500ffe7'],
    'transfer without category' => [fn ($account, $user) => ['account_id' => $account->id, 'type' => 'transfer', 'category' => 'Nope', 'destination_account_id' => createTestAccount($user, ['name' => 'Second'])->id], 'ui.unknown_import_category', ['category' => 'Nope']],
]);

it('books each normalized type and links the known merchant', function (string $type, string $direction, string $group) {
    g6Category($this->user, 'Wanted', $direction, $group);
    $merchant = Merchant::create(['user_id' => $this->user->id, 'name' => 'Acme', 'normalized_name' => 'acme', 'is_active' => true]);
    $import = g6Import($this->user, $this->account->id);
    $row = g6Row($import, ['type' => $type, 'category' => 'Wanted', 'merchant' => 'ACME']);

    app(ImportReadyRowsService::class)->execute($import);

    $transaction = Transaction::sole();
    expect($row->fresh()->status)->toBe(ImportRowStatusEnum::IMPORTED)
        ->and($transaction->merchant_id)->toBe($merchant->id)
        ->and($transaction->direction->value)->toBe($direction);
})->with([
    ['income', 'income', 'income'], ['bill', 'expense', 'bill'], ['debt', 'expense', 'debt'], ['saving', 'expense', 'saving'],
]);

it('suggests no category without a usable history', function (array $payload) {
    userTransaction($this->user, $this->account, ['category_id' => g6Category($this->user, 'Food')->id, 'description' => null, 'bank_description_clean' => null, 'counterparty_name' => null]);

    expect(app(ImportCategorySuggestionService::class)->suggest($this->user->id, $payload))->toBeNull();
})->with([
    'nothing to match' => [['detail' => ' 123 ', 'merchant' => ['array']]],
    'unknown merchant' => [['merchant' => 'Nobody']],
    'empty history signatures' => [['detail' => 'Coffee shop']],
]);

it('prefers the category used most on the same account', function () {
    $food = g6Category($this->user, 'Food');
    $fun = g6Category($this->user, 'Fun');
    $other = createTestAccount($this->user, ['name' => 'Other']);
    foreach ([[$other, $food], [$other, $food], [$this->account, $fun]] as [$account, $category]) {
        userTransaction($this->user, $account, ['category_id' => $category->id, 'description' => 'Coffee shop']);
    }
    $service = app(ImportCategorySuggestionService::class);

    $suggestion = $service->suggest($this->user->id, ['detail' => 'coffee shop', 'account_id' => $this->account->id]);
    expect($suggestion['category_id'])->toBe($fun->id)->and($suggestion['same_account_matches'])->toBe(1)
        ->and($service->suggest($this->user->id, ['detail' => 'coffee shop'])['category_id'])->toBe($food->id);

    $food->delete();
    $fun->delete();
    expect($service->suggest($this->user->id, ['detail' => 'coffee shop']))->toBeNull();
});

it('flags a reviewed row that repeats an imported one', function (bool $stillInLedger, string $warning) {
    g6Category($this->user, 'Food');
    $input = ['date' => '10/06/2026', 'type' => 'Spesa', 'amount' => '10,00', 'detail' => 'Coffee shop', 'category' => 'Food'];
    $import = g6Import($this->user, $this->account->id, ['meta' => ['management_year' => 2026]]);
    $review = fn (ImportRow $row) => app(ReviewImportRowService::class)->execute($import, $row, $input);

    $fingerprint = $review(g6Row($import, ['account_id' => $this->account->id], 'needs_review'))->fingerprint;
    ImportRow::query()->delete();
    $earlier = g6Row(g6Import($this->user, $this->account->id), ['account_id' => $this->account->id], 'imported', ['fingerprint' => $fingerprint]);
    if ($stillInLedger) {
        userTransaction($this->user, $this->account, ['external_hash' => $fingerprint]);
    }

    $row = $review(g6Row($import, ['account_id' => $this->account->id], 'needs_review'));

    expect($row->status)->toBe(ImportRowStatusEnum::DUPLICATE_CANDIDATE)->and($row->warnings)->toContain(__($warning));
})->with([
    [true, 'imports.validation.duplicate_existing_transaction'],
    [false, 'imports.validation.duplicate_historical_import'],
]);

function g6Process(Import $import, string $csv): Import
{
    Storage::fake('local');
    Storage::disk('local')->put($import->stored_filename, $csv);

    return app(ProcessGenericCsvImportService::class)->execute($import, 2026);
}

it('resolves accounts, transfers and blank rows while parsing', function () {
    g6Category($this->user, 'Food');
    $second = createTestAccount($this->user, ['name' => 'Second']);
    $header = 'date;type;amount;detail;category;account;destination account';

    $import = g6Process(g6Import($this->user, null), implode("\n", [
        $header,
        '10/06/2026;expense;10;No account;Food;;',
        '10/06/2026;expense;11;By uuid;Food;'.$this->account->uuid.';',
        '10/06/2026;transfer;12;Move;Food;Main;Second',
        ';;;;;;',
    ]));
    $rows = $import->rows()->orderBy('row_index')->get();

    expect($rows)->toHaveCount(3)
        ->and($rows[0]->warnings)->toContain(__('imports.validation.account_missing_review'))
        ->and($rows[0]->status)->toBe(ImportRowStatusEnum::NEEDS_REVIEW)
        ->and($rows[1]->normalized_payload['account_id'])->toBe($this->account->id)
        ->and($rows[2]->status)->toBe(ImportRowStatusEnum::READY)
        ->and($rows[2]->normalized_payload['destination_account_id'])->toBe($second->id);
});

it('fails imports that contain no rows or cannot be read', function () {
    $empty = g6Process(g6Import($this->user, $this->account->id), "account;date;type;amount;detail;category\n");
    expect($empty->status)->toBe(ImportStatusEnum::FAILED)->and($empty->error_message)->toBe(__('imports.validation.file_no_rows'));

    $broken = g6Process(g6Import($this->user, $this->account->id, ['source_type' => 'xlsx', 'stored_filename' => 'imports/broken.xlsx']), 'not a zip');
    expect($broken->status)->toBe(ImportStatusEnum::FAILED)->and($broken->failed_at)->not->toBeNull()->and($broken->error_message)->not->toBeEmpty();
});

it('treats rows made only of blanks as empty and falls back to semicolons', function () {
    $service = app(ProcessGenericCsvImportService::class);
    $isEmpty = new ReflectionMethod($service, 'isEmptyRow');

    expect($isEmpty->invoke($service, ['a' => ' ', '_mapping_warnings' => []]))->toBeTrue()
        ->and($isEmpty->invoke($service, ['a' => null, '_mapping_warnings' => ['unmapped']]))->toBeFalse();

    $level = error_reporting(0);
    try {
        $delimiter = (new ReflectionMethod($service, 'detectDelimiter'))->invoke($service, '/g6/does/not/exist.csv');
    } finally {
        error_reporting($level);
    }

    expect($delimiter)->toBe(';');
});

it('marks an import whose file disappeared as failed', function () {
    Storage::fake('local');

    $import = app(ProcessGenericCsvImportService::class)->execute(g6Import($this->user, $this->account->id), 2026);

    expect($import->status)->toBe(ImportStatusEnum::FAILED)
        ->and($import->error_message)->toBe(__('ui.the_imported_file_was_not_found_on_disk_ed268c16'));
});

it('cannot compare a reviewed row without a source account', function () {
    g6Category($this->user, 'Food');
    $import = g6Import($this->user, null, ['meta' => ['management_year' => 2026]]);

    $row = app(ReviewImportRowService::class)->execute($import, g6Row($import, status: 'needs_review'), ['date' => '10/06/2026', 'type' => 'Spesa', 'amount' => '10,00', 'detail' => 'Coffee shop', 'category' => 'Food']);

    expect($row->status)->not->toBe(ImportRowStatusEnum::DUPLICATE_CANDIDATE)
        ->and($row->normalized_payload['account_id'])->toBeNull();
});
