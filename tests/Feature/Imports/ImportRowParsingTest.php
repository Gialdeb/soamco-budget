<?php

use App\Enums\CategoryDirectionTypeEnum;
use App\Enums\CategoryGroupTypeEnum;
use App\Enums\ImportRowStatusEnum;
use App\Models\Category;
use App\Models\Import;
use App\Models\User;
use App\Supports\Imports\GenericCsvRowNormalizer;
use App\Supports\Imports\ImportFormatProfile;
use App\Supports\Imports\ImportFormatRowMapper;
use App\Supports\Imports\ImportRowStatusResolver;

function g8Normalize(array $row, ?User $user = null): array
{
    return app(GenericCsvRowNormalizer::class)->normalize(
        ['date' => '10/03/2026', 'type' => 'expense', 'amount' => '10', 'detail' => 'Coffee', ...$row],
        2026,
        null,
        ($user ?? User::factory()->create())->id,
    );
}

function g8Category(User $user, string $name): Category
{
    return Category::query()->create([
        'user_id' => $user->id,
        'name' => $name,
        'slug' => str($name)->slug()->value(),
        'name_is_custom' => true,
        'direction_type' => CategoryDirectionTypeEnum::EXPENSE->value,
        'group_type' => CategoryGroupTypeEnum::EXPENSE->value,
        'is_active' => true,
        'is_selectable' => true,
    ]);
}

it('parses localized amounts', function (string $input, string $expected) {
    expect(g8Normalize(['amount' => $input])['normalized_payload']['amount'])->toBe($expected);
})->with([
    ['1.234,56', '1234.56'],
    ['1,234.56', '1234.56'],
    ['1,234,567.8', '1234567.80'],
    ['+12,5', '12.50'],
    ["1'234", '1234.00'],
    ['1.234', '1234.00'],
    ['1.234.567', '1234567.00'],
    ['42', '42.00'],
    ['12,30', '12.30'],
]);

it('rejects ambiguous or malformed amounts', function (string $input) {
    $result = g8Normalize(['amount' => $input]);

    expect($result['normalized_payload']['amount'])->toBeNull()
        ->and($result['status'])->toBe(ImportRowStatusEnum::INVALID->value);
})->with([
    "''", '12a', '+', '1,,000', ',5', '12,', '12,3456', '1234,567', '1,2,', '1.a.000', '1.234.56',
    '0,500', '0.500', '1,234.567', '1,23.4.5', '12,34.5', ',123.4', '1.,5', '-5',
]);

it('rejects dates that do not exist instead of rolling them over', function () {
    $result = g8Normalize(['date' => '31/02/2026', 'value_date' => '31/04/2026']);

    expect($result['normalized_payload']['date'])->toBeNull()
        ->and($result['normalized_payload']['value_date'])->toBeNull()
        ->and($result['warnings'])->not->toBeEmpty()
        ->and($result['status'])->toBe(ImportRowStatusEnum::INVALID->value)
        ->and(g8Normalize(['date' => '1/3/2026'])['normalized_payload']['date'])->toBe('2026-03-01');
});

it('reports missing required fields', function () {
    $result = g8Normalize(['detail' => '  ', 'type' => '', 'amount' => '']);

    expect($result['errors'])->toContain(
        __('imports.validation.required_detail'),
        __('imports.validation.required_type'),
        __('imports.validation.required_amount'),
    )->and($result['fingerprint'])->toBeNull();
});

it('maps translated type labels and rejects unknown ones', function () {
    expect(g8Normalize(['type' => __('imports.enums.type_labels.income')])['normalized_payload']['type'])->toBe('income')
        ->and(g8Normalize(['type' => 'gift'])['errors'])->toContain(__('imports.validation.invalid_type', ['value' => 'gift']));
});

it('marks rows ready only with a known category', function () {
    $user = User::factory()->create();
    g8Category($user, 'Bar');

    expect(g8Normalize(['category' => 'bar'], $user)['status'])->toBe(ImportRowStatusEnum::READY->value)
        ->and(g8Normalize(['category' => 'nope'], $user)['status'])->toBe(ImportRowStatusEnum::NEEDS_REVIEW->value)
        ->and(g8Normalize(['category' => ''], $user)['status'])->toBe(ImportRowStatusEnum::NEEDS_REVIEW->value)
        ->and(g8Normalize(['type' => 'transfer'], $user)['status'])->toBe(ImportRowStatusEnum::NEEDS_REVIEW->value);
});

it('resolves the status of reviewed rows', function () {
    $user = User::factory()->create();
    $user->years()->create(['year' => 2026, 'is_closed' => false]);
    g8Category($user, 'Bar');
    $account = createTestAccount($user);
    $destination = createTestAccount($user, ['name' => 'Savings']);
    $import = (new Import)->forceFill(['user_id' => $user->id, 'account_id' => $account->id]);
    $base = ['date' => '2026-03-10', 'type' => 'expense', 'amount' => '10.00', 'detail' => 'x', 'category' => 'Bar'];
    $resolve = fn (array $payload, ?Import $for = null, bool $duplicate = false, bool $imported = false): array => app(ImportRowStatusResolver::class)
        ->resolve($for ?? $import, $payload, null, null, $duplicate, $imported);
    $transfer = [...$base, 'type' => 'transfer'];

    $missing = $resolve([]);
    expect($missing['status'])->toBe(ImportRowStatusEnum::INVALID->value)
        ->and($missing['errors'])->toHaveCount(4)
        ->and($resolve([...$base, 'date' => '2001-01-01'])['status'])->toBe(ImportRowStatusEnum::BLOCKED_YEAR->value)
        ->and($resolve($base, (new Import)->forceFill(['user_id' => $user->id]))['status'])->toBe(ImportRowStatusEnum::NEEDS_REVIEW->value)
        ->and($resolve($base, imported: true)['status'])->toBe(ImportRowStatusEnum::ALREADY_IMPORTED->value)
        ->and($resolve($base, duplicate: true)['status'])->toBe(ImportRowStatusEnum::DUPLICATE_CANDIDATE->value)
        ->and($resolve($transfer)['warnings'])->toBe([__('imports.validation.destination_required')])
        ->and($resolve([...$transfer, 'destination_account_id' => 999999])['errors'])->toBe([__('imports.validation.destination_invalid')])
        ->and($resolve([...$transfer, 'destination_account_id' => $account->id])['errors'])->toBe([__('imports.validation.destination_same_account')])
        ->and($resolve([...$transfer, 'destination_account_id' => $destination->id])['status'])->toBe(ImportRowStatusEnum::READY->value)
        ->and($resolve([...$base, 'category' => null])['status'])->toBe(ImportRowStatusEnum::NEEDS_REVIEW->value)
        ->and($resolve([...$base, 'category' => 'nope'])['status'])->toBe(ImportRowStatusEnum::NEEDS_REVIEW->value)
        ->and($resolve($base)['status'])->toBe(ImportRowStatusEnum::READY->value);
});

it('refuses incomplete format profiles', function (?array $settings) {
    expect(ImportFormatProfile::fromSettings($settings))->toBeNull();
})->with([
    'none' => [null],
    'no header row' => [['source_types' => ['csv'], 'columns' => []]],
    'missing column' => [['source_types' => ['csv'], 'header_row' => 1, 'columns' => ['date' => 'Data']]],
    'missing credit column' => [[
        'source_types' => ['csv'], 'header_row' => 1,
        'columns' => ['date' => 'Data', 'description' => 'Causale'],
        'amount' => ['mode' => 'debit_credit', 'debit_column' => 'Dare'],
    ]],
]);

it('maps bank records using the profile rules', function () {
    $profile = ImportFormatProfile::fromSettings([
        'source_types' => ['csv'], 'header_row' => 1,
        'columns' => ['date' => 'Data', 'amount' => 'Importo', 'description' => 'Causale', 'type' => 'Tipo'],
        'date_time' => ['time_column' => 'Ora', 'format' => 'Y-m-d H:i'],
        'normalization' => ['date_format' => 'Y-m-d', 'description_cleanup' => ['uppercase' => true]],
        'metadata_columns' => ['note' => 'Note'],
    ]);
    $mapper = app(ImportFormatRowMapper::class);

    $mapped = $mapper->map(['Data' => '2026-03-10', 'Ora' => 'bad', 'Importo' => '+1.234,50', 'Causale' => ' Pos  bar ', 'Tipo' => 'income'], $profile);
    expect($mapped['date'])->toBe('10/03/2026')
        ->and($mapped['amount'])->toBe('1234.50')
        ->and($mapped['detail'])->toBe('POS BAR')
        ->and($mapped['type'])->toBe('income');

    $empty = $mapper->map(['Data' => '2026-02-31', 'Ora' => '10:00', 'Importo' => "''", 'Causale' => null], $profile);
    expect($empty['date'])->toBe('2026-02-31')
        ->and($empty['amount'])->toBeNull()
        ->and($empty['type'])->toBeNull()
        ->and($empty['detail'])->toBeNull();

    expect($mapper->map(['Data' => '2026-03-10', 'Ora' => '09:30', 'Importo' => '-1,234.5'], $profile))
        ->toMatchArray(['date' => '10/03/2026', 'amount' => '1234.50']);
});
