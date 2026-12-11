<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Upgrade\UpgradeAssistant;
use BuiltByBerry\LaravelSwarm\Upgrade\UpgradeRecipe;
use Illuminate\Filesystem\Filesystem;

/*
 * The upgrade assistant's Laravel framework floor belongs to the selected recipe
 * (#679). The 0.25 to 0.28 recipes target Swarm lines whose floor was 13.16, so
 * their pre-flight is unchanged. The 0.28-to-0.29 recipe targets the 13.46.0
 * floor (#703), so a lock Composer would refuse is blocked in the preview.
 */

beforeEach(function (): void {
    $this->floorRoot = sys_get_temp_dir().'/swarm-upgrade-floor-'.bin2hex(random_bytes(8));
    mkdir($this->floorRoot, 0700);
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->floorRoot);
});

dataset('shipped upgrade recipes', [
    '0.25-to-0.26' => [UpgradeRecipe::DEFAULT, '0.25.0'],
    '0.26-to-0.27' => [UpgradeRecipe::NATIVE_ONE, '0.26.0'],
    '0.27-to-0.28' => [UpgradeRecipe::NATIVE_FEATURES, '0.27.0'],
]);

/** @return list<array{id: string, level: string, message: string}> */
function upgradeFloorFindings(string $root, string $recipe, string $source, string $framework): array
{
    file_put_contents($root.'/composer.json', json_encode(['require' => ['builtbyberry/laravel-swarm' => '^'.$source]]));
    file_put_contents($root.'/composer.lock', json_encode(['packages' => [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v'.$source],
        ['name' => 'laravel/framework', 'version' => $framework],
    ]]));

    return array_values(array_filter(
        (new UpgradeAssistant(new UpgradeRecipe($recipe)))->inspect($root)['findings'],
        static fn (array $finding): bool => $finding['id'] === 'framework-version',
    ));
}

test('each shipped recipe declares the Laravel 13.16 floor of the line it targets', function (string $recipe): void {
    expect((new UpgradeRecipe($recipe))->frameworkMinimum)->toBe('13.16.0');
})->with('shipped upgrade recipes');

test('each shipped recipe blocks a lock below its framework floor with the unchanged message, and passes one at it', function (string $recipe, string $source): void {
    expect(upgradeFloorFindings($this->floorRoot, $recipe, $source, 'v13.15.9'))->toBe([[
        'id' => 'framework-version',
        'level' => 'blocker',
        'message' => 'The locked Laravel framework is outside the supported 13.x line or below 13.16. Review framework requirements manually.',
    ]])
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, $source, 'v13.16.0'))->toBe([])
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, $source, 'v13.45.0'))->toBe([])
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, $source, 'v13.47.0'))->toBe([])
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, $source, 'v12.40.0'))->toHaveCount(1);
})->with('shipped upgrade recipes');

test('the assistant reads the framework floor from the recipe, not a version of its own', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/src/Upgrade/UpgradeAssistant.php');

    expect(preg_match('/[\'"]13\.\d+(\.\d+)?[\'"]/', $source))->toBe(0)
        ->and($source)->not->toContain('below 13.16');
});

test('the 0.28-to-0.29 recipe blocks a lock below Laravel 13.46.0 and passes one at it', function (): void {
    $recipe = UpgradeRecipe::REALTIME_DISPATCH;
    $blocker = [[
        'id' => 'framework-version',
        'level' => 'blocker',
        'message' => 'The locked Laravel framework is outside the supported 13.x line or below 13.46.0. Review framework requirements manually.',
    ]];

    expect((new UpgradeRecipe($recipe))->frameworkMinimum)->toBe('13.46.0')
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, '0.28.1', 'v13.16.0'))->toBe($blocker)
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, '0.28.1', 'v13.45.0'))->toBe($blocker)
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, '0.28.1', 'v13.46.0'))->toBe([])
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, '0.28.1', 'v13.47.0'))->toBe([])
        ->and(upgradeFloorFindings($this->floorRoot, $recipe, '0.28.1', 'v12.50.0'))->toBe($blocker);
});

test('with no laravel/framework locked, the 0.28-to-0.29 recipe holds illuminate/concurrency to the floor and older recipes ignore it', function (): void {
    $findings = function (string $recipe, string $source, string $concurrency): array {
        file_put_contents($this->floorRoot.'/composer.json', json_encode(['require' => ['builtbyberry/laravel-swarm' => '^'.$source]]));
        file_put_contents($this->floorRoot.'/composer.lock', json_encode(['packages' => [
            ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v'.$source],
            ['name' => 'illuminate/concurrency', 'version' => $concurrency],
        ]]));

        return array_column(array_values(array_filter(
            (new UpgradeAssistant(new UpgradeRecipe($recipe)))->inspect($this->floorRoot)['findings'],
            static fn (array $finding): bool => $finding['id'] === 'framework-version',
        )), 'level');
    };

    expect($findings(UpgradeRecipe::REALTIME_DISPATCH, '0.28.1', 'v13.45.0'))->toBe(['blocker'])
        ->and($findings(UpgradeRecipe::REALTIME_DISPATCH, '0.28.1', 'v13.46.0'))->toBe([])
        ->and($findings(UpgradeRecipe::NATIVE_FEATURES, '0.27.0', 'v13.10.0'))->toBe([])
        ->and((new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES))->frameworkComponent)->toBeNull();
});
