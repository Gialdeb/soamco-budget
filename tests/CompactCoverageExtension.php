<?php

namespace Tests;

use PHPUnit\Event\EventFacadeIsSealedException;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Runner\CodeCoverage;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use ReflectionProperty;

/**
 * php-code-coverage stores, for every line, the id of each test executing it, which grows with
 * lines × tests and exhausts memory when the parallel reports are merged. When COMPACT_COVERAGE
 * is set, every test is recorded under the same one-character id: line coverage is unchanged,
 * but the HTML report no longer lists the tests covering a line.
 */
final class CompactCoverageExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        if (! getenv('COMPACT_COVERAGE')) {
            return;
        }

        try {
            $facade->registerSubscriber(new class implements PreparedSubscriber
            {
                public function notify(Prepared $event): void
                {
                    $coverage = CodeCoverage::instance();

                    if ($coverage->isActive()) {
                        (new ReflectionProperty($coverage->codeCoverage(), 'currentId'))
                            ->setValue($coverage->codeCoverage(), 't');
                    }
                }
            });
        } catch (EventFacadeIsSealedException) {
            // ParaTest's parent process boots extensions while only listing tests; it runs none.
        }
    }
}
