<?php

/**
 * Alpha of the top-left pixel (0 opaque, 127 transparent) and its colour.
 *
 * @return array{alpha: int, red: int, green: int, blue: int}
 */
function pwaIconCorner(string $path): array
{
    $image = imagecreatefrompng(public_path($path));

    return imagecolorsforindex($image, imagecolorat($image, 0, 0));
}

it('keeps the corners of rounded icons transparent', function (int $size) {
    expect(pwaIconCorner("pwa/icons/icon-{$size}.png")['alpha'])->toBe(127);
})->with([64, 72, 96, 128, 144, 192, 256, 384, 512]);

it('fills touch and maskable icons up to the edges', function (string $path) {
    $corner = pwaIconCorner($path);

    expect($corner['alpha'])->toBe(0)
        ->and($corner['green'])->toBeLessThan(200);
})->with([
    'apple-touch-icon.png',
    'pwa/icons/icon-152.png',
    'pwa/icons/icon-167.png',
    'pwa/icons/icon-180.png',
    'pwa/icons/icon-maskable-192.png',
    'pwa/icons/icon-maskable-512.png',
]);
