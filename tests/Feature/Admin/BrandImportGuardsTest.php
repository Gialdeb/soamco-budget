<?php

use App\Models\Brand;
use App\Models\WebsiteIdentity;
use App\Services\Brands\BrandImportService;
use App\Services\Brands\BrandLogoService;
use App\Services\TrackedItems\WebsiteLogoService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Storage::fake('public');
});

test('a domain already in the catalog cannot be imported again', function () {
    $path = 'tracked-item-logos/g4.png';
    Storage::disk('public')->put($path, 'png');
    $identity = WebsiteIdentity::create(['domain' => 'www.example.com', 'canonical_url' => 'https://www.example.com/', 'status' => 'ready', 'logo_path' => $path, 'logo_mime_type' => 'image/png']);
    Brand::factory()->create(['domain' => 'example.com']);

    expect(fn () => app(BrandImportService::class)->import($identity->uuid, ['name' => 'Copy', 'domain' => 'example.com']))
        ->toThrow(ValidationException::class, __('form_errors.this_domain_is_already_in_the_catalog'))
        ->and(Brand::query()->count())->toBe(1);
});

test('unsupported logo formats are refused', function () {
    expect(fn () => app(BrandLogoService::class)->upload(UploadedFile::fake()->createWithContent('logo.txt', 'plain text')))
        ->toThrow(ValidationException::class, __('form_errors.invalid_logo_format_or_size'));
});

test('a logo that cannot be written is reported', function () {
    $this->mock(WebsiteLogoService::class)->shouldReceive('preview')->andReturn(['domain' => 'g4.example', 'logo_url' => 'data:image/png;base64,'.base64_encode('png')]);
    $disk = Mockery::mock();
    $disk->shouldReceive('exists')->andReturnFalse();
    $disk->shouldReceive('put')->once()->andReturnFalse();
    Storage::shouldReceive('disk')->with('public')->andReturn($disk);

    app(BrandLogoService::class)->fromWebsite('g4.example');
})->throws(ValidationException::class);
