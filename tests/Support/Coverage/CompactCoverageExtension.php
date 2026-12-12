<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support\Coverage;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Runner\CodeCoverage as CoverageRunner;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;

/**
 * Keeps the coverage gate's memory proportional to the size of the source
 * instead of to the number of tests.
 *
 * Coverage data lists, for every line, each test that executed it. The line
 * percentage only needs to know whether that list is empty, so when
 * SWARM_COVERAGE_COMPACT=1 each parallel worker reduces every non-empty list to
 * one shared entry before it writes its coverage file. Executable, executed and
 * ignored lines are unchanged.
 *
 * Leave it off for anything that reads which test covered a line, such as
 * mutation testing or an HTML report.
 */
final class CompactCoverageExtension implements Extension
{
    public const string ENABLED_BY = 'SWARM_COVERAGE_COMPACT';

    private const string COVERED = 'covered';

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        // ParaTest sets PARATEST in its workers, which collect the coverage. The
        // parent process only merges, and no longer accepts subscribers here.
        if (getenv(self::ENABLED_BY) !== '1' || getenv('PARATEST') !== '1') {
            return;
        }

        $facade->registerSubscriber(new class implements ExecutionFinishedSubscriber
        {
            public function notify(ExecutionFinished $event): void
            {
                if (CoverageRunner::instance()->isActive()) {
                    CompactCoverageExtension::compact(CoverageRunner::instance()->codeCoverage());
                }
            }
        });
    }

    public static function compact(CodeCoverage $coverage): void
    {
        $data = $coverage->getData(raw: true);

        // Branch and path coverage refer to the same test ids as the lines, so
        // data that has any is left as it is.
        if ($coverage->getTests() === [] || $data->functionCoverage() !== []) {
            return;
        }

        self::compactData($data);
        $coverage->setTests([self::COVERED => ['size' => 'unknown', 'status' => 'success', 'time' => 0.0]]);
    }

    public static function compactData(ProcessedCodeCoverageData $data): void
    {
        $lineCoverage = $data->lineCoverage();

        foreach ($lineCoverage as $file => $lines) {
            foreach ($lines as $line => $tests) {
                // Null marks a line that cannot be executed, and an empty list
                // a line no test executed. Both must survive as they are.
                if ($tests !== null && $tests !== []) {
                    $lineCoverage[$file][$line] = [0 => 1];
                }
            }
        }

        $data->setLineCoverage($lineCoverage);
        $data->setTestIds([0 => self::COVERED]);
    }
}
