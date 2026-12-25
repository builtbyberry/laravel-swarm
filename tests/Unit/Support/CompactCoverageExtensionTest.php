<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Tests\Support\Coverage\CompactCoverageExtension;
use PHPUnit\Event\Subscriber;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\Tracer\Tracer;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;

function coverageDataFor(array $testIds, array $lines): ProcessedCodeCoverageData
{
    $data = new ProcessedCodeCoverageData;
    $data->setTestIds($testIds);
    $data->setLineCoverage(['src/Example.php' => $lines]);

    return $data;
}

it('keeps covered, uncovered and non-executable lines distinct while dropping the list of tests', function () {
    $data = coverageDataFor([0 => 'first', 1 => 'second', 2 => 'third'], [
        10 => [0 => 1, 1 => 4, 2 => 1],
        11 => [2 => 1],
        12 => [],
        13 => null,
    ]);

    CompactCoverageExtension::compactData($data);

    expect($data->lineCoverage())->toBe(['src/Example.php' => [
        10 => [0 => 1],
        11 => [0 => 1],
        12 => [],
        13 => null,
    ]])->and($data->testIds())->toHaveCount(1);
});

it('merges compacted workers without growing and without losing a covered line', function () {
    $first = coverageDataFor([0 => 'first'], [10 => [0 => 1], 11 => [], 12 => []]);
    $second = coverageDataFor([0 => 'second', 1 => 'third'], [10 => [0 => 1, 1 => 1], 11 => [1 => 1], 12 => []]);

    CompactCoverageExtension::compactData($first);
    CompactCoverageExtension::compactData($second);
    $first->merge($second);

    expect($first->lineCoverage())->toBe(['src/Example.php' => [
        10 => [0 => 1],
        11 => [0 => 1],
        12 => [],
    ]])->and($first->testIds())->toHaveCount(1);
});

it('compacts a collected report but leaves one with branch or path data alone', function (array $functionCoverage, array $expected) {
    $data = coverageDataFor([0 => 'first', 1 => 'second'], [10 => [0 => 1, 1 => 1]]);
    $data->setFunctionCoverage($functionCoverage);

    $coverage = (new ReflectionClass(CodeCoverage::class))->newInstanceWithoutConstructor();
    $coverage->setData($data);
    $coverage->setTests(array_fill_keys(['first', 'second'], ['size' => 'unknown', 'status' => 'success', 'time' => 0.1]));

    CompactCoverageExtension::compact($coverage);

    expect($data->lineCoverage())->toBe(['src/Example.php' => [10 => $expected]])
        ->and($coverage->getTests())->toHaveCount(count($expected))
        ->and($data->testIds())->toHaveCount(count($expected));
})->with([
    'line data only' => [[], [0 => 1]],
    'branch or path data present' => [['src/Example.php' => ['example' => []]], [0 => 1, 1 => 1]],
]);

it('subscribes only in a parallel worker that asked for it', function (?string $enabled, ?string $worker, int $subscribers) {
    $facade = new class implements Facade
    {
        /** @var list<Subscriber> */
        public array $subscribers = [];

        public function registerSubscribers(Subscriber ...$subscribers): void
        {
            array_push($this->subscribers, ...array_values($subscribers));
        }

        public function registerSubscriber(Subscriber $subscriber): void
        {
            $this->subscribers[] = $subscriber;
        }

        public function registerTracer(Tracer $tracer): void {}

        public function replaceOutput(): void {}

        public function replaceProgressOutput(): void {}

        public function replaceResultOutput(): void {}

        public function requireCodeCoverageCollection(): void {}
    };
    $set = fn (string $name, string|false|null $value): bool => putenv(is_string($value) ? "{$name}={$value}" : $name);
    $original = [CompactCoverageExtension::ENABLED_BY => getenv(CompactCoverageExtension::ENABLED_BY), 'PARATEST' => getenv('PARATEST')];

    try {
        $set(CompactCoverageExtension::ENABLED_BY, $enabled);
        $set('PARATEST', $worker);

        (new CompactCoverageExtension)->bootstrap(
            (new ReflectionClass(Configuration::class))->newInstanceWithoutConstructor(),
            $facade,
            ParameterCollection::fromArray([]),
        );
    } finally {
        array_walk($original, fn (string|false $value, string $name): bool => $set($name, $value));
    }

    expect($facade->subscribers)->toHaveCount($subscribers)->each->toBeInstanceOf(ExecutionFinishedSubscriber::class);
})->with([
    'coverage gate worker' => ['1', '1', 1],
    'coverage gate parent' => ['1', null, 0],
    'ordinary parallel worker' => [null, '1', 0],
    'ordinary sequential run' => [null, null, 0],
]);

it('is switched on for the coverage gate only, so mutation testing keeps its list of covering tests', function () {
    $root = dirname(__DIR__, 3);
    $scripts = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR)['scripts'];
    $enabled = array_filter($scripts, fn (string|array $script): bool => str_contains(implode("\n", (array) $script), CompactCoverageExtension::ENABLED_BY));

    expect(array_keys($enabled))->toBe(['test:coverage:ci'])
        ->and($scripts['test:coverage:ci'][0])->toStartWith(CompactCoverageExtension::ENABLED_BY.'=1 ')
        ->and((string) file_get_contents($root.'/phpunit.xml'))->toContain(CompactCoverageExtension::class);
});
