<?php

use App\Models\TrackedItem;
use App\Models\User;
use App\Models\WebsiteIdentity;
use App\Services\TrackedItems\WebsiteLogoService;
use GuzzleHttp\Psr7\BufferStream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Storage::fake('public');
    Http::preventStrayRequests();
});

function g8LogoService(): WebsiteLogoService
{
    return new class extends WebsiteLogoService
    {
        protected function publicAddressesForHost(string $host): array
        {
            return ['203.0.113.10'];
        }
    };
}

function g8Png(int $width = 4, int $height = 4): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);
    imagedestroy($image);

    return (string) ob_get_clean();
}

/** A PNG header declaring far more pixels than are accepted. */
function g8OversizedPng(): string
{
    return "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNCCCCC', 10000, 10000, 8, 6, 0, 0, 0).pack('N', 0);
}

/** Invoke a protected method of the service. */
function g8Call(WebsiteLogoService $service, string $method, mixed ...$arguments): mixed
{
    return (fn () => $this->{$method}(...$arguments))->call($service);
}

it('rejects blank and foreign scheme addresses', function (string $input) {
    expect(fn () => g8LogoService()->normalizeUrl($input))->toThrow(ValidationException::class);
})->with(['   ', 'gopher://example.com']);

it('only allows public addresses', function () {
    $service = new WebsiteLogoService;

    expect(g8Call($service, 'publicAddressesForHost', '93.184.216.34'))->toBe(['93.184.216.34'])
        ->and(fn () => g8Call($service, 'publicAddressesForHost', '10.0.0.1'))->toThrow(ValidationException::class);
});

it('reports the site as unreachable when every address refuses the connection', function () {
    Http::fake(fn () => throw new ConnectionException('refused'));

    expect(fn () => g8Call(g8LogoService(), 'request', 'https://example.com/'))->toThrow(ConnectionException::class);
});

it('gives up on redirect loops and redirects without a target', function (array $headers) {
    Http::fake(['*' => Http::response('', 302, $headers)]);

    expect(g8Call(g8LogoService(), 'fetchFollowingRedirects', 'https://example.com/', 100))->toBeNull();
})->with([
    'no location' => [[]],
    'loop' => [['Location' => '/again']],
]);

it('refuses responses larger than the limit', function (string $body, array $headers) {
    $response = new Response(new GuzzleHttp\Psr7\Response(200, $headers, $body));

    expect(fn () => g8Call(g8LogoService(), 'readResponseBytes', $response, 10))
        ->toThrow(ValidationException::class, __('tracked_items.logo.validation.too_large'));
})->with([
    'declared length' => ['x', ['Content-Length' => '11']],
    'one byte over' => [str_repeat('x', 11), []],
    'far over' => [str_repeat('x', 40), []],
]);

it('ranks icon candidates and resolves relative addresses', function () {
    $html = '<html><head>'
        .'<link rel="stylesheet" href="/a.css"><link rel="icon" href="data:image/png;base64,x"><link rel="icon" href="">'
        .'<link rel="icon" sizes="32x32" href="img/small.png"><link rel="apple-touch-icon" href="//cdn.example.com/touch.png">'
        .'<link rel="shortcut icon" href="https://other.example.com/i.ico">'
        .'</head></html>';

    expect(g8Call(g8LogoService(), 'iconCandidates', $html, 'https://example.com/shop/page'))->toBe([
        'https://cdn.example.com/touch.png',
        'https://example.com/shop/img/small.png',
        'https://other.example.com/i.ico',
    ]);
});

it('skips unreachable, empty and non image candidates', function () {
    Http::fake(fn ($request) => match ($request->url()) {
        'https://example.com/' => Http::response('', 200),
        'https://example.com/favicon.ico' => Http::response('plain text', 200),
        'https://example.com/apple-touch-icon.png' => throw new ConnectionException('down'),
        'https://example.com/apple-touch-icon-precomposed.png' => Http::response(g8OversizedPng(), 200),
        'https://example.com/favicon.png' => Http::response(g8Png(), 200),
        default => Http::response('', 404),
    });

    $identity = g8LogoService()->resolve('example.com');

    expect($identity->status)->toBe('ready')
        ->and($identity->logo_source_url)->toBe('https://example.com/favicon.png');
});

it('refuses a body that ends exactly one byte over the limit', function () {
    $stream = new BufferStream;
    $stream->write(str_repeat('x', 11));
    $response = new Response(new GuzzleHttp\Psr7\Response(200, [], $stream));

    expect(fn () => g8Call(g8LogoService(), 'readResponseBytes', $response, 10))->toThrow(ValidationException::class);
});

it('rejects source images that are too heavy or have too many pixels', function () {
    expect(g8Call(g8LogoService(), 'optimizeLogo', str_repeat('x', 8_388_609), 'image/png'))->toBeNull()
        ->and(g8Call(g8LogoService(), 'optimizeLogo', g8OversizedPng(), 'image/png'))->toBeNull();
});

it('falls back to png when webp is not supported', function () {
    $service = new class extends WebsiteLogoService
    {
        protected function supportsWebp(): bool
        {
            return false;
        }
    };

    expect(g8Call($service, 'optimizeLogo', g8Png(), 'image/png')['mime_type'])->toBe('image/png');
});

it('marks the website as failed when the logo cannot be stored', function () {
    Http::fake(fn () => Http::response(g8Png(), 200));
    $disk = Mockery::mock();
    $disk->shouldReceive('put')->andReturnFalse();
    Storage::shouldReceive('disk')->andReturn($disk);

    $identity = g8LogoService()->resolve('example.com');

    expect($identity->status)->toBe('failed')
        ->and($identity->logo_path)->toBeNull()
        ->and($identity->retry_after->isFuture())->toBeTrue();
});

it('keeps a previously stored logo when a refresh finds nothing', function () {
    Storage::disk('public')->put('tracked-item-logos/old.png', 'bytes');
    $identity = WebsiteIdentity::factory()->create([
        'domain' => 'example.com',
        'canonical_url' => 'https://example.com',
        'logo_path' => 'tracked-item-logos/old.png',
        'status' => 'ready',
        'fetched_at' => now()->subDays(40),
    ]);
    Http::fake(['*' => Http::response('', 404)]);

    $resolved = g8LogoService()->resolve('example.com');

    expect($resolved->status)->toBe('ready')
        ->and($resolved->logo_path)->toBe($identity->logo_path)
        ->and($resolved->retry_after->isFuture())->toBeTrue();
});

it('skips the deferred lookup when the website changed before commit', function () {
    $service = $this->partialMock(WebsiteLogoService::class);
    $service->shouldNotReceive('resolve');
    $item = TrackedItem::create(['user_id' => User::factory()->create()->id, 'name' => 'A', 'slug' => 'a', 'website_url' => 'https://example.com/']);
    $stale = clone $item;
    $stale->website_url = 'https://old.example.com/';

    $service->afterReferenceSaved($stale);

    expect($item->fresh()->website_identity_id)->toBeNull();
});

it('reports failures of the deferred lookup without breaking the save', function () {
    Exceptions::fake();
    $service = $this->partialMock(WebsiteLogoService::class);
    $service->shouldReceive('resolve')->andThrow(new RuntimeException('boom'));
    $item = TrackedItem::create(['user_id' => User::factory()->create()->id, 'name' => 'B', 'slug' => 'b', 'website_url' => 'https://example.com/']);

    $service->afterReferenceSaved($item);

    Exceptions::assertReported(RuntimeException::class);
});
