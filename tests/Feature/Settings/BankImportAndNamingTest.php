<?php

use App\Models\Bank;
use App\Services\Banks\BankDisplayNameFormatter;
use App\Services\Banks\BankMfiImportService;

function g4MfiRow(array $overrides = []): string
{
    $row = [
        'RIAD_CODE' => 'IT001', 'LEI' => '', 'COUNTRY_OF_REGISTRATION' => 'IT', 'NAME' => 'Banca Uno', 'BOX' => '', 'ADDRESS' => 'Via 1',
        'POSTAL' => '00100', 'CITY' => 'Roma', 'CATEGORY' => 'Credit Institution', 'HEAD_COUNTRY_OF_REGISTRATION' => '',
        'HEAD_NAME' => '', 'HEAD_RIAD_CODE' => '', 'HEAD_LEI' => '', 'REPORT' => '', ...$overrides,
    ];

    return implode("\t", $row);
}

function g4MfiFile(array $lines): string
{
    $path = tempnam(sys_get_temp_dir(), 'g4mfi');
    file_put_contents($path, implode("\n", $lines));

    return $path;
}

function g4MfiHeader(): string
{
    return implode("\t", ['RIAD_CODE', 'LEI', 'COUNTRY_OF_REGISTRATION', 'NAME', 'BOX', 'ADDRESS', 'POSTAL', 'CITY', 'CATEGORY', 'HEAD_COUNTRY_OF_REGISTRATION', 'HEAD_NAME', 'HEAD_RIAD_CODE', 'HEAD_LEI', 'REPORT']);
}

test('an MFI import counts malformed, unusable, unchanged and failing rows separately', function () {
    $service = app(BankMfiImportService::class);
    $first = g4MfiFile([g4MfiHeader(), g4MfiRow()]);
    expect($service->importFromPath($first))->toMatchArray(['imported' => 1, 'errors' => 0]);

    Bank::creating(function (Bank $bank): void {
        if ($bank->name === 'Banca Rotta') {
            throw new RuntimeException('rejected by the database');
        }
    });
    $second = g4MfiFile([
        g4MfiHeader(), g4MfiRow(), 'too	few	columns', g4MfiRow(['NAME' => '  ', 'RIAD_CODE' => 'IT002']),
        g4MfiRow(['NAME' => 'Banca Rotta', 'RIAD_CODE' => 'IT003']),
    ]);

    expect($service->importFromPath($second))->toBe(['read' => 4, 'imported' => 0, 'updated' => 0, 'skipped' => 2, 'errors' => 2]);
    unlink($first);
    unlink($second);
});

test('an unusable MFI dataset is rejected with a reason', function (Closure $path, string $message) {
    $file = $path();

    expect(fn () => app(BankMfiImportService::class)->importFromPath($file))->toThrow(RuntimeException::class, $message)
        ->and(Bank::query()->count())->toBe(0);
})->with([
    'missing' => [fn () => '/nonexistent/g4.tsv', 'File not found'],
    'empty' => [fn () => g4MfiFile(['', '  ']), 'The dataset is empty.'],
    'header' => [fn () => g4MfiFile(['A	B', g4MfiRow()]), 'Unexpected MFI dataset header.'],
]);

test('an MFI file that cannot be read is reported', function () {
    $path = g4MfiFile(['x']);
    chmod($path, 0000);
    $level = error_reporting(error_reporting() & ~E_WARNING);

    try {
        expect(fn () => app(BankMfiImportService::class)->importFromPath($path))->toThrow(RuntimeException::class, 'Unable to read file');
    } finally {
        error_reporting($level);
        unlink($path);
    }
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root can read every file');

test('records without a name or country are dropped and slug collisions get a stable suffix without a RIAD code', function () {
    $service = app(BankMfiImportService::class);
    expect($service->normalizeRecord([]))->toBeNull();

    Bank::query()->create(['name' => 'Banca Uno', 'slug' => 'banca-uno', 'country_code' => 'IT', 'is_active' => true]);
    $slug = $service->resolveStableSlug(['name' => 'Banca Uno', 'country_code' => 'IT', 'riad_code' => null]);

    expect($slug)->toBe('banca-uno-'.substr(sha1('Banca Uno|IT'), 0, 12));
});

test('bank display names ignore blanks and never format to nothing', function () {
    $formatter = app(BankDisplayNameFormatter::class);

    expect($formatter->format(null))->toBeNull()
        ->and($formatter->format("  \t "))->toBeNull()
        ->and($formatter->format('S.P.A.'))->toBe('S.P.A.');
});
