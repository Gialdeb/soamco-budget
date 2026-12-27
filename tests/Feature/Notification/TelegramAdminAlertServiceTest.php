<?php

use App\Models\User;
use App\Services\Notifications\TelegramAdminAlertService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('services.telegram', ['enabled' => true, 'bot_token' => 'token', 'chat_id' => 'chat']);
});

it('stays silent without complete credentials', function (string $key) {
    Http::fake();
    config()->set('services.telegram.'.$key, '');

    app(TelegramAdminAlertService::class)->sendVerifiedUserAlert(User::factory()->create());

    Http::assertNothingSent();
})->with(['bot_token', 'chat_id']);

it('reports delivery failures without breaking verification', function () {
    Exceptions::fake();
    Http::fake(fn () => throw new ConnectionException('unreachable'));

    app(TelegramAdminAlertService::class)->sendVerifiedUserAlert(User::factory()->create());

    Exceptions::assertReported(ConnectionException::class);
});

it('marks missing dates as unavailable', function () {
    Http::fake();

    app(TelegramAdminAlertService::class)->sendVerifiedUserAlert(User::factory()->unverified()->create());

    Http::assertSent(fn ($request) => str_contains($request['text'], '<b>Email verificata:</b> N/D'));
});
