<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

pest()->group('process-concurrency');

function swarmUpgradeProcess(string $root, array $options = []): Process
{
    return new Process([PHP_BINARY, dirname(__DIR__, 2).'/bin/swarm-upgrade', '--path='.$root, '--json', ...$options], timeout: 10);
}

function swarmUpgradeProcessPreview(string $root, string $recipe): array
{
    $process = swarmUpgradeProcess($root, ['--recipe='.$recipe]);
    $process->run();
    expect($process->getExitCode())->toBe(1);

    return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
}

beforeEach(function (): void {
    $this->upgradeProcessRoot = sys_get_temp_dir().'/swarm-upgrade-process-'.bin2hex(random_bytes(8));
    mkdir($this->upgradeProcessRoot, 0700);
    $this->upgradeProcessManifest = "{\n  \"require\": {\"builtbyberry/laravel-swarm\": \"^0.25.0\"}\n}\n";
    file_put_contents($this->upgradeProcessRoot.'/composer.json', $this->upgradeProcessManifest);
    file_put_contents($this->upgradeProcessRoot.'/composer.lock', json_encode([
        'packages' => [
            ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.25.0', 'source' => ['type' => 'git', 'url' => 'https://github.com/builtbyberry/laravel-swarm.git', 'reference' => str_repeat('a', 40)]],
            ['name' => 'laravel/ai', 'version' => 'v0.10.3', 'source' => ['type' => 'git', 'url' => 'https://github.com/laravel/ai.git', 'reference' => str_repeat('b', 40)]],
        ],
        'packages-dev' => [],
    ], JSON_THROW_ON_ERROR));
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->upgradeProcessRoot);
});

test('a real process holding the upgrade sidecar lock prevents another CLI writer', function (string $recipe): void {
    swarmUpgradeProcessRecipe($this, $recipe);
    $preview = swarmUpgradeProcessPreview($this->upgradeProcessRoot, $recipe);
    mkdir($this->upgradeProcessRoot.'/.swarm-upgrade', 0700);
    $lockPath = $this->upgradeProcessRoot.'/.swarm-upgrade/lock';
    touch($lockPath);
    chmod($lockPath, 0600);
    $holder = new Process([PHP_BINARY, '-r', <<<'PHP'
$lock = fopen($argv[1], 'r+');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(3);
echo "LOCKED\n";
flush();
while (!file_exists($argv[2])) usleep(10000);
flock($lock, LOCK_UN);
fclose($lock);
PHP, $lockPath, $this->upgradeProcessRoot.'/release-lock'], timeout: 10);
    $holder->start();

    try {
        expect($holder->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'LOCKED')))->toBeTrue();
        $contender = swarmUpgradeProcess($this->upgradeProcessRoot, ['--recipe='.$recipe, '--apply='.$preview['actions'][0]['id'], '--expect='.$preview['preview_digest'], '--yes']);
        $contender->run();

        expect($contender->getExitCode())->toBe(2)
            ->and(json_decode($contender->getOutput(), true, 512, JSON_THROW_ON_ERROR)['status'])->toBe('error')
            ->and(file_get_contents($this->upgradeProcessRoot.'/composer.json'))->toBe($this->upgradeProcessManifest)
            ->and(glob($this->upgradeProcessRoot.'/.swarm-upgrade/*.json'))->toBe([]);
    } finally {
        file_put_contents($this->upgradeProcessRoot.'/release-lock', 'release');
        $holder->wait();
        $holder->stop();
    }

    $writer = swarmUpgradeProcess($this->upgradeProcessRoot, ['--recipe='.$recipe, '--apply='.$preview['actions'][0]['id'], '--expect='.$preview['preview_digest'], '--yes']);
    $writer->run();
    expect($holder->getExitCode())->toBe(0)
        ->and($writer->getExitCode())->toBe(0)
        ->and(json_decode($writer->getOutput(), true, 512, JSON_THROW_ON_ERROR)['status'])->toBe('applied');
})->with(['0.25-to-0.26', '0.26-to-0.27', '0.27-to-0.28', '0.28-to-0.29']);

test('two real same-digest CLI writers apply once and reject the second busy or stale writer', function (string $recipe): void {
    swarmUpgradeProcessRecipe($this, $recipe);
    $preview = swarmUpgradeProcessPreview($this->upgradeProcessRoot, $recipe);
    $options = ['--recipe='.$recipe, '--apply='.$preview['actions'][0]['id'], '--expect='.$preview['preview_digest'], '--yes'];
    $first = swarmUpgradeProcess($this->upgradeProcessRoot, $options);
    $second = swarmUpgradeProcess($this->upgradeProcessRoot, $options);
    $first->start();
    $second->start();

    try {
        $first->wait();
        $second->wait();
        $exits = [$first->getExitCode(), $second->getExitCode()];
        sort($exits);
        $statuses = [json_decode($first->getOutput(), true, 512, JSON_THROW_ON_ERROR)['status'], json_decode($second->getOutput(), true, 512, JSON_THROW_ON_ERROR)['status']];
        sort($statuses);

        expect($exits)->toBe([0, 2])
            ->and($statuses)->toBe(['applied', 'error'])
            ->and(json_decode(file_get_contents($this->upgradeProcessRoot.'/composer.json'), true, 512, JSON_THROW_ON_ERROR)['require']['builtbyberry/laravel-swarm'])->toBe(match ($recipe) {
                '0.26-to-0.27' => '^0.27.0',
                '0.27-to-0.28' => '^0.28.0',
                '0.28-to-0.29' => '^0.29.0',
                default => '^0.26.1',
            })
            ->and(glob($this->upgradeProcessRoot.'/.swarm-upgrade/*.json'))->toHaveCount(1)
            ->and(fileperms($this->upgradeProcessRoot.'/.swarm-upgrade') & 0777)->toBe(0700)
            ->and(fileperms($this->upgradeProcessRoot.'/.swarm-upgrade/lock') & 0777)->toBe(0600);

        $manifest = file_get_contents($this->upgradeProcessRoot.'/composer.json');
        $stale = swarmUpgradeProcess($this->upgradeProcessRoot, $options);
        $stale->run();
        expect($stale->getExitCode())->toBe(2)
            ->and(file_get_contents($this->upgradeProcessRoot.'/composer.json'))->toBe($manifest)
            ->and(glob($this->upgradeProcessRoot.'/.swarm-upgrade/*.json'))->toHaveCount(1);
    } finally {
        $first->stop();
        $second->stop();
    }
})->with(['0.25-to-0.26', '0.26-to-0.27', '0.27-to-0.28', '0.28-to-0.29']);

function swarmUpgradeProcessRecipe(object $test, string $recipe): void
{
    if ($recipe === '0.26-to-0.27') {
        $test->upgradeProcessManifest = str_replace('^0.25.0', '^0.26.3', $test->upgradeProcessManifest);
        file_put_contents($test->upgradeProcessRoot.'/composer.json', $test->upgradeProcessManifest);
        $lock = file_get_contents($test->upgradeProcessRoot.'/composer.lock');
        file_put_contents($test->upgradeProcessRoot.'/composer.lock', str_replace(['v0.25.0', 'v0.10.3'], ['v0.26.3', 'v0.11.2'], $lock));
    } elseif ($recipe === '0.27-to-0.28') {
        $test->upgradeProcessManifest = str_replace('^0.25.0', '^0.27.0', $test->upgradeProcessManifest);
        file_put_contents($test->upgradeProcessRoot.'/composer.json', $test->upgradeProcessManifest);
        $lock = file_get_contents($test->upgradeProcessRoot.'/composer.lock');
        file_put_contents($test->upgradeProcessRoot.'/composer.lock', str_replace(['v0.25.0', 'v0.10.3'], ['v0.27.0', 'v1.0.0'], $lock));
    } elseif ($recipe === '0.28-to-0.29') {
        $test->upgradeProcessManifest = str_replace('^0.25.0', '^0.28.0', $test->upgradeProcessManifest);
        file_put_contents($test->upgradeProcessRoot.'/composer.json', $test->upgradeProcessManifest);
        $lock = file_get_contents($test->upgradeProcessRoot.'/composer.lock');
        file_put_contents($test->upgradeProcessRoot.'/composer.lock', str_replace(['v0.25.0', 'v0.10.3'], ['v0.28.1', 'v1.4.1'], $lock));
    }
}
