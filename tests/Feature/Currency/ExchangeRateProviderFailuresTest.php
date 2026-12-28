<?php

use App\Exceptions\ExchangeRateLookupException;
use App\Supports\Currency\CurrencySupport;
use App\Supports\Currency\ExchangeRateService;
use App\Supports\Currency\ExchangeRateSourceResolver;
use App\Supports\Currency\ExchangeRateSyncTelegramAlertService;
use App\Supports\Currency\Providers\FawazExchangeRateProvider;
use App\Supports\Currency\Providers\FrankfurterExchangeRateProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config()->set('currencies.providers.frankfurter.base_url', 'https://frankfurter.test/v2');
    config()->set('currencies.providers.fawaz.pages_dev_template', 'https://%s.fawaz.test');
    config()->set('currencies.providers.fawaz.jsdelivr_base_url', 'https://cdn.fawaz.test/currency-api');
});

it('identifies itself to the user', function () {
    expect(app(FrankfurterExchangeRateProvider::class)->label())->toBe('Frankfurter')
        ->and(app(FawazExchangeRateProvider::class)->label())->toBe('fawazahmed0/exchange-api')
        ->and(app(ExchangeRateSourceResolver::class)->resolve(' Identity '))->toBe(['label' => 'Identity', 'url' => null])
        ->and(app(ExchangeRateSourceResolver::class)->resolve('legacy_identity')['label'])->toBe('Identity');
});

it('rejects unusable frankfurter responses', function (array $body, int $status, string $message) {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(fn () => app(FrankfurterExchangeRateProvider::class)->fetch('EUR', 'USD', CarbonImmutable::parse('2026-04-09')))
        ->toThrow(ExchangeRateLookupException::class, $message);
})->with([
    'http error' => [[], 500, 'HTTP 500'],
    'empty payload' => [[], 200, 'Missing expected rate array'],
    'wrong day' => [[['date' => '2026-04-08', 'quote' => 'USD', 'rate' => 1.1]], 200, 'instead of requested'],
    'wrong quote' => [[['date' => '2026-04-09', 'quote' => 'GBP', 'rate' => 1.1]], 200, 'Missing expected quote'],
    'missing date' => [[['quote' => 'USD', 'rate' => 1.1]], 200, 'Missing expected response date'],
]);

it('does not accept an undated frankfurter rate as the rate of today', function () {
    Http::fake(['*' => Http::response([['quote' => 'USD', 'rate' => 1.1]])]);

    expect(fn () => app(FrankfurterExchangeRateProvider::class)->fetch('EUR', 'USD', CarbonImmutable::today()))
        ->toThrow(ExchangeRateLookupException::class, 'Missing expected response date');
});

it('tries every fawaz mirror and reports the last failure', function (array $body, int $status, string $message) {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(fn () => app(FawazExchangeRateProvider::class)->fetch('EUR', 'USD', CarbonImmutable::parse('2026-04-09')))
        ->toThrow(ExchangeRateLookupException::class, $message);

    Http::assertSentCount(2);
})->with([
    'http error' => [[], 404, 'HTTP 404'],
    'no date' => [['eur' => ['usd' => 1]], 200, 'Missing expected response date'],
    'wrong day' => [['date' => '2026-04-08', 'eur' => ['usd' => 1]], 200, 'instead of requested'],
    'no rate' => [['date' => '2026-04-09', 'eur' => []], 200, 'Missing expected quote'],
    'no base block' => [['date' => '2026-04-09'], 200, 'Missing expected quote'],
]);

it('returns an identity rate for a same currency pair without calling providers', function () {
    Http::preventStrayRequests();

    $rate = app(ExchangeRateService::class)->resolve('EUR', 'eur', Carbon::parse('2026-04-09 18:00'));

    expect($rate->rate)->toBe('1.00000000')
        ->and($rate->source)->toBe('identity')
        ->and($rate->date->toDateTimeString())->toBe('2026-04-09 00:00:00');
});

it('excludes the base currency from the configured quote currencies', function () {
    $support = app(CurrencySupport::class);

    expect($support->syncQuoteCurrencyCodes('USD'))->not->toContain('USD')->toContain('EUR')
        ->and($support->syncQuoteCurrencyCodes('???'))->not->toContain($support->default());
});

it('ignores non string currency codes', function () {
    config()->set('currencies.sync.core_currency_codes', [null, 12, 'gbp']);

    expect(app(CurrencySupport::class)->syncCoreCurrencyCodes())->toContain('GBP');
});

it('sends no alert without telegram credentials', function () {
    config()->set('currencies.alerts.telegram', ['enabled' => true, 'bot_token' => '', 'chat_id' => '1']);
    Http::fake();

    app(ExchangeRateSyncTelegramAlertService::class)->sendFailureAlert('sync', now(), 'EUR', []);

    Http::assertNothingSent();
});

it('logs instead of failing when telegram is unreachable', function () {
    config()->set('currencies.alerts.telegram', ['enabled' => true, 'bot_token' => 't', 'chat_id' => '1']);
    Http::fake(fn () => throw new ConnectionException('down'));
    Log::shouldReceive('warning')->once()->with('Exchange-rate sync telegram alert failed.', ['message' => 'down']);

    app(ExchangeRateSyncTelegramAlertService::class)->sendFailureAlert('sync', now(), 'EUR', []);
});

it('keeps every relevant currency as a quote when no base is given', function () {
    expect(app(CurrencySupport::class)->relevantSyncQuoteCurrencyCodes())->toContain('EUR');
});
