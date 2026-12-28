<?php

use App\Enums\ImportFormatStatusEnum;
use App\Enums\ImportFormatTypeEnum;
use App\Models\Import;
use App\Models\ImportFormat;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->withoutMiddleware(PreventRequestForgery::class);
    config(['features.imports.enabled' => true]);
    Storage::fake('local');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actor = User::factory()->create();
    $this->actor->assignRole('admin');
    $this->account = createTestAccount($this->actor);
    $this->actingAs($this->actor);
});

function g2ImportFormat(?array $settings): ImportFormat
{
    return ImportFormat::query()->create([
        'code' => 'g2-bank-'.str()->random(6), 'name' => 'Banca di prova', 'version' => 'v1', 'type' => ImportFormatTypeEnum::BANK_CSV,
        'status' => ImportFormatStatusEnum::ACTIVE, 'is_generic' => false, 'settings' => $settings,
    ]);
}

function g2CsvProfile(): array
{
    return [
        'source_types' => ['csv'], 'header_row' => 1, 'skip_rows' => [],
        'columns' => ['date' => 'Data', 'amount' => 'Importo', 'description' => 'Descrizione'],
        'amount' => ['mode' => 'signed_amount', 'debit_column' => null, 'credit_column' => null, 'debit_sign' => 'negative'],
        'normalization' => ['date_format' => 'd/m/Y', 'decimal_separator' => ',', 'thousands_separator' => '.', 'description_cleanup' => ['collapse_spaces' => true, 'uppercase' => false]],
    ];
}

function g2CsvFile(string $name = 'movimenti.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "Data;Importo;Descrizione\n01/03/2026;-12,50;Spesa\n");
}

test('an unknown format is reported as unavailable', function () {
    $this->post(route('imports.store'), ['import_format_uuid' => fake()->uuid(), 'file' => g2CsvFile()])
        ->assertSessionHasErrors(['import_format_uuid' => __('imports.validation.format_unavailable')]);

    expect(Import::count())->toBe(0);
});

test('a bank format without a usable profile is rejected', function () {
    $format = g2ImportFormat(null);

    $this->post(route('imports.store'), ['import_format_uuid' => $format->uuid, 'account_uuid' => $this->account->uuid, 'file' => g2CsvFile()])
        ->assertSessionHasErrors(['import_format_uuid' => __('imports.validation.format_profile_invalid')]);

    expect(Import::count())->toBe(0);
});

test('a bank format rejects unsupported file types and requires an account', function () {
    $format = g2ImportFormat(g2CsvProfile());

    $this->post(route('imports.store'), ['import_format_uuid' => $format->uuid, 'file' => g2CsvFile('movimenti.xlsx')])
        ->assertSessionHasErrors([
            'file' => __('imports.validation.format_source_unsupported'),
            'account_uuid' => __('imports.validation.account_required'),
        ]);

    expect(Import::count())->toBe(0);
});
