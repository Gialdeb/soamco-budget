<?php

use App\Support\Pwa\PwaManifestData;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->g8PublicPath = sys_get_temp_dir().'/g8-pwa-'.uniqid();
    File::ensureDirectoryExists($this->g8PublicPath.'/build');
    File::ensureDirectoryExists($this->g8PublicPath.'/pwa/icons');
    $this->app->usePublicPath($this->g8PublicPath);
});

afterEach(function () {
    File::deleteDirectory($this->g8PublicPath);
});

it('exposes the firebase config only when every value is present', function () {
    config()->set('push-notifications.firebase_web', [
        'api_key' => 'k', 'auth_domain' => 'd', 'project_id' => 'p',
        'storage_bucket' => 'b', 'messaging_sender_id' => 's', 'app_id' => 'a',
    ]);

    expect(app(PwaManifestData::class)->serviceWorker()['firebase_messaging'])
        ->toMatchArray(['apiKey' => 'k', 'appId' => 'a']);
});

it('still builds a version when the payload cannot be json encoded', function () {
    config()->set('app.version', "\xB1\x31");

    expect(app(PwaManifestData::class)->version())->toHaveLength(20);
});

it('precaches no shell assets without a usable vite manifest', function (?string $contents) {
    if ($contents !== null) {
        File::put($this->g8PublicPath.'/build/manifest.json', $contents);
    }

    $urls = app(PwaManifestData::class)->precacheUrls();

    expect(collect($urls)->filter(fn (string $url) => str_starts_with($url, '/build/')))->toBeEmpty();
})->with([
    'missing' => [null],
    'invalid json' => ['{nope'],
    'not an object' => ['"text"'],
]);

it('ignores the build manifest while the vite dev server is running', function () {
    File::put($this->g8PublicPath.'/build/manifest.json', '{"resources/js/app.ts":{"file":"assets/app.js"}}');
    File::put($this->g8PublicPath.'/hot', 'http://localhost:5173');
    $this->app['env'] = 'local';

    expect(app(PwaManifestData::class)->precacheUrls())->not->toContain('/build/assets/app.js')
        ->and(app(PwaManifestData::class)->version())->toHaveLength(20);
});

it('leaves icon urls unversioned when the file is missing or unreadable', function () {
    File::put($this->g8PublicPath.'/pwa/icons/icon-64.png', 'x');
    File::put($this->g8PublicPath.'/build/manifest.json', '{}');
    chmod($this->g8PublicPath.'/pwa/icons/icon-64.png', 0000);
    chmod($this->g8PublicPath.'/build/manifest.json', 0000);

    $manifest = app(PwaManifestData::class);
    $icons = collect($manifest->icons())->pluck('src');

    expect($icons)->toContain('/pwa/icons/icon-64.png', '/pwa/icons/icon-72.png')
        ->and($manifest->version())->toHaveLength(20);
});

test('a manifest that cannot be json encoded answers with a server error', function () {
    $this->mock(PwaManifestData::class)
        ->shouldReceive('manifest')
        ->once()
        ->andReturn(['name' => "\xB1\x31"]);

    $this->get(route('pwa.manifest'))->assertInternalServerError();
});
