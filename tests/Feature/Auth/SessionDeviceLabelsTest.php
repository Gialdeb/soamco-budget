<?php

use App\Models\User;
use App\Services\Auth\ActiveSessionService;
use Illuminate\Support\Facades\DB;

test('sessions are labelled by browser and operating system', function (string $agent, string $browser, string $system) {
    $user = User::factory()->create();
    DB::table('sessions')->insert(['id' => 'g4-session', 'user_id' => $user->id, 'user_agent' => $agent, 'payload' => '', 'last_activity' => now()->timestamp]);

    $session = app(ActiveSessionService::class)->forUser($user, 'another')[0];

    expect($session['browser'])->toBe($browser === 'unknown' ? __('ui.unknown_browser_58c51e22') : $browser)
        ->and($session['operating_system'])->toBe($system);
})->with([
    'firefox on linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:1) Gecko Firefox/1', 'Firefox', 'Linux'],
    'safari on mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X) AppleWebKit Version/1 Safari/1', 'Safari', 'macOS'],
    'curl' => ['curl/8.0', 'cURL', 'Unknown OS'],
    'android' => ['Mozilla/5.0 (Linux; Android 14) Chrome/1 Mobile Safari/1', 'Chrome', 'Android'],
    'empty' => ['', 'unknown', 'Unknown OS'],
]);
