<?php

namespace Tests;

use Carbon\Carbon;
use Carbon\Translator;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config()->set('recaptcha.enabled', false);
        config()->set('features.imports.enabled', true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Carbon's static translator keeps a new copy of the fallback messages on every application boot.
        $translator = Carbon::getTranslator();

        if ($translator instanceof Translator) {
            $translator->resetMessages();
        }
    }

    protected function skipUnlessFortifyFeature(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
