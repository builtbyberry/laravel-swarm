<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Upgrade\UpgradeAssistant;
use BuiltByBerry\LaravelSwarm\Upgrade\UpgradeRecipe;
use Illuminate\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->nativeUpgradeRoot = sys_get_temp_dir().'/swarm-native-upgrade-'.bin2hex(random_bytes(8));
    mkdir($this->nativeUpgradeRoot.'/vendor/composer', 0700, true);
    $this->nativeManifest = "{\r\n\t\"require\": {\"builtbyberry/laravel-swarm\": \"^0.26.3\", \"laravel/ai\": \"0.11.2\"},\r\n\t\"description\": \"Unrelated ^0.26.3 café\"\r\n}\r\n";
    $this->nativePackages = [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.26.3', 'source' => ['type' => 'git', 'url' => 'https://github.com/builtbyberry/laravel-swarm.git', 'reference' => str_repeat('a', 40)]],
        ['name' => 'laravel/ai', 'version' => 'v0.11.2', 'source' => ['type' => 'git', 'url' => 'https://github.com/laravel/ai.git', 'reference' => str_repeat('b', 40)]],
    ];
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', $this->nativeManifest);
    $this->writeNativeMetadata = function (): void {
        $metadata = json_encode(['packages' => $this->nativePackages], JSON_THROW_ON_ERROR);
        file_put_contents($this->nativeUpgradeRoot.'/composer.lock', $metadata);
        file_put_contents($this->nativeUpgradeRoot.'/vendor/composer/installed.json', $metadata);
    };
    ($this->writeNativeMetadata)();
    $this->nativeAssistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::NATIVE_ONE));
    $this->nativeFiles = fn (): array => array_map(fn (string $path): string => file_get_contents($this->nativeUpgradeRoot.'/'.$path), ['composer.json', 'composer.lock', 'vendor/composer/installed.json']);
    $this->writeV028Fixture = function (array $require, array $packages): string {
        $manifest = json_encode(['require' => $require], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $metadata = json_encode(['packages' => $packages], JSON_THROW_ON_ERROR);
        file_put_contents($this->nativeUpgradeRoot.'/composer.json', $manifest);
        file_put_contents($this->nativeUpgradeRoot.'/composer.lock', $metadata);
        file_put_contents($this->nativeUpgradeRoot.'/vendor/composer/installed.json', $metadata);

        return $manifest;
    };
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->nativeUpgradeRoot);
});

test('explicit native recipe changes only selected bytes and keeps default recipe unchanged', function (): void {
    $before = ($this->nativeFiles)();
    $default = (new UpgradeAssistant)->inspect($this->nativeUpgradeRoot);
    $explicitOld = (new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::DEFAULT)))->inspect($this->nativeUpgradeRoot);
    expect($default)->toBe($explicitOld)->toMatchArray(['recipe' => '0.25-to-0.26', 'target' => '0.26.1', 'actions' => []]);
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    expect($report)->toMatchArray(['recipe' => '0.26-to-0.27', 'target' => '0.27.0', 'can_apply' => true, 'runtime_verified' => false])
        ->and($report['actions'])->toBe([
            ['id' => 'dependency:builtbyberry/laravel-swarm', 'package' => 'builtbyberry/laravel-swarm', 'section' => 'require', 'from' => '^0.26.3', 'to' => '^0.27.0'],
            ['id' => 'dependency:laravel/ai', 'package' => 'laravel/ai', 'section' => 'require', 'from' => '0.11.2', 'to' => '1.0.0'],
        ])
        ->and(array_column($report['findings'], 'id'))->toContain('candidate-target', 'native-schema', 'native-privacy', 'native-authorization', 'rollback-reader', 'approval-effects')
        ->and(($this->nativeFiles)())->toBe($before);
    $applied = $this->nativeAssistant->apply($this->nativeUpgradeRoot, ['dependency:laravel/ai'], $report['preview_digest']);
    expect(($this->nativeFiles)())->toBe([str_replace('"0.11.2"', '"1.0.0"', $before[0]), $before[1], $before[2]])
        ->and($applied)->toMatchArray(['recipe' => '0.26-to-0.27', 'target' => '0.27.0', 'status' => 'applied', 'runtime_verified' => false]);
    $restored = $this->nativeAssistant->restore($this->nativeUpgradeRoot, $applied['backup_id']);
    expect(($this->nativeFiles)())->toBe($before)
        ->and($restored)->toMatchArray(['recipe' => '0.26-to-0.27', 'target' => '0.27.0', 'status' => 'restored', 'runtime_verified' => false]);
});

test('native recipe preserves already supported native major versions without lowering constraints', function (string $version, string $style): void {
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    $manifest['require']['laravel/ai'] = $style.$version;
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $this->nativePackages[1]['version'] = 'v'.$version;
    ($this->writeNativeMetadata)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    expect($report['can_apply'])->toBeTrue()
        ->and(array_column($report['actions'], 'package'))->toBe(['builtbyberry/laravel-swarm'])
        ->and(array_column($report['findings'], 'id'))->not->toContain('constraint-line:laravel/ai');
    $before = ($this->nativeFiles)();
    $this->nativeAssistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']);
    $after = ($this->nativeFiles)();
    expect(json_decode($after[0], true, flags: JSON_THROW_ON_ERROR)['require']['laravel/ai'])->toBe($style.$version)
        ->and(array_slice($after, 1))->toBe(array_slice($before, 1));
})->with(['1.0.0', '1.1.0', '1.12.3'])->with(['', '^']);

test('already target core receives verification only even when manifest constraints lag', function (string $version): void {
    $this->nativePackages[0]['version'] = $version;
    ($this->writeNativeMetadata)();
    $before = ($this->nativeFiles)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    expect($report['actions'])->toBe([])->and($report['can_apply'])->toBeFalse()
        ->and(array_column($report['findings'], 'id'))->toContain('already-target')->not->toContain('unsupported-source');
    expect(fn () => $this->nativeAssistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))->toThrow(RuntimeException::class, 'does not permit')
        ->and(($this->nativeFiles)())->toBe($before);
})->with(['v0.27.0', '0.27.9']);

test('native recipe refuses unsupported source lines without changing any input files', function (string $version): void {
    $this->nativePackages[0]['version'] = $version;
    ($this->writeNativeMetadata)();
    $before = ($this->nativeFiles)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    expect($report['can_apply'])->toBeFalse()->and(array_column($report['findings'], 'id'))->toContain('unsupported-source');
    expect(fn () => $this->nativeAssistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))->toThrow(RuntimeException::class, 'does not permit')
        ->and(($this->nativeFiles)())->toBe($before);
})->with(['v0.25.9', 'v0.28.0', '0.26.x-dev', 'dev-main', 'unknown']);

dataset('native companion versions', [
    'Pulse' => ['builtbyberry/laravel-swarm-pulse', '0.1.7', '0.1.8'],
    'Filament' => ['builtbyberry/laravel-swarm-filament', '0.2.3', '0.3.0'],
    'MCP' => ['builtbyberry/laravel-swarm-mcp', '0.1.2', '0.2.0'],
    'vector' => ['builtbyberry/laravel-swarm-memory-vector', '0.1.4', '0.2.0'],
]);

test('native companion targets preserve section style selection and exact backup bytes', function (string $package, string $source, string $target, string $section, string $style): void {
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    $manifest[$section][$package] = $style.$source;
    $manifest['description'] = 'Keep '.$style.$source.' café';
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\r\n");
    $this->nativePackages[] = ['name' => $package, 'version' => 'v'.$source];
    ($this->writeNativeMetadata)();
    $before = ($this->nativeFiles)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    $action = collect($report['actions'])->firstWhere('package', $package);
    $caretAlreadyPermitsTarget = $package === 'builtbyberry/laravel-swarm-pulse' && $style === '^';
    expect($report['can_apply'])->toBeTrue()
        ->and($report['runtime_verified'])->toBeFalse()
        ->and($report['inventory'][$package])->toMatchArray(['constraint' => $style.$source, 'locked' => 'v'.$source, 'installed' => 'v'.$source, 'recommended_minimum' => $target])
        ->and(array_column($report['findings'], 'id'))->toContain('resolve:'.$package)->not->toContain('companion-target-unresolved:'.$package)
        ->and(($this->nativeFiles)())->toBe($before);
    if ($caretAlreadyPermitsTarget) {
        expect($action)->toBeNull();
        $id = 'dependency:builtbyberry/laravel-swarm';
        $expected = str_replace('"^0.26.3"', '"^0.27.0"', $before[0]);
    } else {
        expect($action)->toBe(['id' => 'dependency:'.$package, 'package' => $package, 'section' => $section, 'from' => $style.$source, 'to' => $style.$target]);
        $id = $action['id'];
        $expected = str_replace('"'.$package.'": "'.$style.$source.'"', '"'.$package.'": "'.$style.$target.'"', $before[0]);
    }
    $applied = $this->nativeAssistant->apply($this->nativeUpgradeRoot, [$id], $report['preview_digest']);
    expect(($this->nativeFiles)())->toBe([$expected, $before[1], $before[2]])
        ->and($applied['runtime_verified'])->toBeFalse();
    $this->nativeAssistant->restore($this->nativeUpgradeRoot, $applied['backup_id']);
    expect(($this->nativeFiles)())->toBe($before);
})->with('native companion versions')->with(['require', 'require-dev'])->with(['', '^']);

test('native transitive companions receive inventory and Composer advice without direct addition', function (string $package, string $source, string $target): void {
    $this->nativePackages[] = ['name' => $package, 'version' => 'v'.$source];
    ($this->writeNativeMetadata)();
    $before = ($this->nativeFiles)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    expect($report['can_apply'])->toBeTrue()
        ->and($report['inventory'][$package])->toMatchArray(['constraint' => null, 'locked' => 'v'.$source, 'installed' => 'v'.$source, 'recommended_minimum' => $target])
        ->and(array_column($report['actions'], 'package'))->toBe(['builtbyberry/laravel-swarm', 'laravel/ai'])
        ->and(array_column($report['findings'], 'id'))->toContain('resolve:'.$package, 'composer-resolution');
    $this->nativeAssistant->apply($this->nativeUpgradeRoot, array_column($report['actions'], 'id'), $report['preview_digest']);
    expect(($this->nativeFiles)())->toBe([str_replace(['"^0.26.3"', '"0.11.2"'], ['"^0.27.0"', '"1.0.0"'], $before[0]), $before[1], $before[2]]);
})->with('native companion versions');

test('native companions preserve current and newer supported target patches', function (string $package, string $source, string $target, bool $newer, string $style): void {
    $version = $newer ? substr($target, 0, strrpos($target, '.') + 1).'99' : $target;
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    $manifest['require-dev'][$package] = $style.$version;
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $this->nativePackages[] = ['name' => $package, 'version' => 'v'.$version];
    ($this->writeNativeMetadata)();
    $before = ($this->nativeFiles)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    expect($report['can_apply'])->toBeTrue()
        ->and(array_column($report['actions'], 'package'))->toBe(['builtbyberry/laravel-swarm', 'laravel/ai'])
        ->and(array_column($report['findings'], 'level'))->not->toContain('blocker');
    $this->nativeAssistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']);
    expect(($this->nativeFiles)())->toBe([str_replace('"^0.26.3"', '"^0.27.0"', $before[0]), $before[1], $before[2]]);
})->with('native companion versions')->with([false, true])->with(['', '^']);

test('native companion unsupported constraints and source lines refuse without changed bytes', function (string $package, string $source, string $target, string $case): void {
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    $constraint = match ($case) {
        'complex' => '^'.$source.' || ^'.$target,
        'constraint-line' => '^0.9.0',
        default => '^'.$source,
    };
    if ($case !== 'transitive-source') {
        $manifest['require-dev'][$package] = $constraint;
    }
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $this->nativePackages[] = ['name' => $package, 'version' => in_array($case, ['source', 'transitive-source'], true) ? 'v0.9.0' : 'v'.$source];
    ($this->writeNativeMetadata)();
    $before = ($this->nativeFiles)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    $finding = match ($case) {
        'complex' => 'constraint:',
        'constraint-line' => 'constraint-line:',
        default => 'source-line:',
    };
    expect($report['can_apply'])->toBeFalse()
        ->and(array_column($report['findings'], 'id'))->toContain($finding.$package);
    expect(fn () => $this->nativeAssistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))->toThrow(RuntimeException::class, 'does not permit')
        ->and(($this->nativeFiles)())->toBe($before);
})->with('native companion versions')->with(['complex', 'constraint-line', 'source', 'transitive-source']);

test('native recipe never adds missing direct native or companion requirements', function (): void {
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    unset($manifest['require']['laravel/ai']);
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    expect(array_column($report['actions'], 'package'))->toBe(['builtbyberry/laravel-swarm']);
    $this->nativeAssistant->apply($this->nativeUpgradeRoot, array_column($report['actions'], 'id'), $report['preview_digest']);
    expect(array_keys(json_decode(file_get_contents($this->nativeUpgradeRoot.'/composer.json'), true, flags: JSON_THROW_ON_ERROR)['require']))->toBe(['builtbyberry/laravel-swarm']);
});

test('new recipe rejects stale and cross recipe digests before changing manifest bytes', function (string $case): void {
    $report = $case === 'recipe' ? (new UpgradeAssistant)->inspect($this->nativeUpgradeRoot) : $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    if ($case !== 'recipe') {
        file_put_contents($this->nativeUpgradeRoot.'/'.$case, "\n", FILE_APPEND);
    }
    $before = ($this->nativeFiles)();
    expect(fn () => $this->nativeAssistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))->toThrow(RuntimeException::class, 'stale')
        ->and(($this->nativeFiles)())->toBe($before)
        ->and(glob($this->nativeUpgradeRoot.'/.swarm-upgrade/*.json'))->toBe([]);
})->with(['recipe', 'composer.json', 'composer.lock', 'vendor/composer/installed.json']);

test('digest explicitly includes the selected recipe and target identity', function (): void {
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    $expected = hash('sha256', json_encode([
        '0.26-to-0.27', '0.27.0', realpath($this->nativeUpgradeRoot), ...($this->nativeFiles)(), $report['actions'], $report['findings'],
    ], JSON_THROW_ON_ERROR));
    expect($report['preview_digest'])->toBe($expected);
});

test('new recipe retains unsafe metadata and policy refusals with exact unchanged bytes', function (string $case): void {
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    $lock = json_decode(file_get_contents($this->nativeUpgradeRoot.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
    $installed = $lock;
    match ($case) {
        'repository' => $manifest['repositories'] = [['type' => 'path', 'url' => '../fork']],
        'replace' => $manifest['replace'] = ['vendor/fork' => '*'],
        'provide' => $manifest['provide'] = ['vendor/fork' => '*'],
        'aliases' => $lock['aliases'] = [['package' => 'laravel/ai', 'alias' => '1.0.0']],
        'version-mismatch' => $installed['packages'][1]['version'] = '1.0.0',
        'source-mismatch' => $installed['packages'][1]['source']['reference'] = str_repeat('c', 40),
        'invalid-lock' => $lock['packages'][1]['source'] = null,
        'invalid-installed' => $installed['packages'] = (object) $installed['packages'],
        'constraint' => $manifest['require']['laravel/ai'] = '^0.11 || ^1.0',
        'constraint-line' => $manifest['require']['laravel/ai'] = '^2.0.0',
        'platform' => $manifest['config']['platform']['php'] = '8.3.0',
    };
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    file_put_contents($this->nativeUpgradeRoot.'/composer.lock', json_encode($lock, JSON_THROW_ON_ERROR));
    file_put_contents($this->nativeUpgradeRoot.'/vendor/composer/installed.json', json_encode($installed, JSON_THROW_ON_ERROR));
    $before = ($this->nativeFiles)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    expect($report['can_apply'])->toBeFalse();
    expect(fn () => $this->nativeAssistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))->toThrow(RuntimeException::class, 'does not permit')
        ->and(($this->nativeFiles)())->toBe($before);
})->with(['repository', 'replace', 'provide', 'aliases', 'version-mismatch', 'source-mismatch', 'invalid-lock', 'invalid-installed', 'constraint', 'constraint-line', 'platform']);

test('resolved native map leaves the default recipe target policy unchanged', function (): void {
    $default = new UpgradeRecipe;
    expect($default->target)->toBe('0.26.1')->and($default->packages)->toBe([
        'builtbyberry/laravel-swarm' => '0.26.1',
        'laravel/ai' => '0.11.2',
        'builtbyberry/laravel-swarm-pulse' => '0.1.7',
        'builtbyberry/laravel-swarm-filament' => '0.2.3',
        'builtbyberry/laravel-swarm-mcp' => '0.1.2',
        'builtbyberry/laravel-swarm-memory-vector' => '0.1.4',
    ]);
    expect($default->acceptsConstraint('builtbyberry/laravel-swarm-filament', '0.3.0'))->toBeFalse()
        ->and($default->acceptsConstraint('builtbyberry/laravel-swarm-mcp', '0.2.0'))->toBeFalse()
        ->and($default->acceptsConstraint('builtbyberry/laravel-swarm-memory-vector', '0.2.0'))->toBeFalse();
});

test('v028 recipe declares exact core companion and Laravel AI policy', function (): void {
    $recipe = new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES);

    expect($recipe->target)->toBe('0.28.0')
        ->and($recipe->packages)->toBe([
            'builtbyberry/laravel-swarm' => '0.28.0',
            'laravel/ai' => '1.0.0',
            'builtbyberry/laravel-swarm-pulse' => '0.2.0',
            'builtbyberry/laravel-swarm-filament' => '0.4.0',
            'builtbyberry/laravel-swarm-mcp' => '0.3.0',
            'builtbyberry/laravel-swarm-memory-vector' => '0.3.0',
        ])
        ->and($recipe->acceptsSource('v0.27.0'))->toBeTrue()
        ->and($recipe->acceptsSource('0.27.99'))->toBeTrue()
        ->and($recipe->acceptsSource('v0.28.0'))->toBeTrue()
        ->and($recipe->acceptsSource('0.26.9'))->toBeFalse()
        ->and($recipe->acceptsSource('0.29.0'))->toBeFalse()
        ->and($recipe->verificationOnly('v0.28.4'))->toBeTrue()
        ->and($recipe->verificationOnly('v0.27.4'))->toBeFalse()
        ->and($recipe->acceptsConstraint('laravel/ai', '1.0.0'))->toBeTrue()
        ->and($recipe->acceptsConstraint('laravel/ai', '1.17.2'))->toBeTrue()
        ->and($recipe->acceptsConstraint('laravel/ai', '0.11.2'))->toBeFalse();
});

dataset('v028 companion versions', [
    'Pulse' => ['builtbyberry/laravel-swarm-pulse', '0.1.9', '0.2.0'],
    'Filament' => ['builtbyberry/laravel-swarm-filament', '0.3.7', '0.4.0'],
    'MCP' => ['builtbyberry/laravel-swarm-mcp', '0.2.5', '0.3.0'],
    'vector' => ['builtbyberry/laravel-swarm-memory-vector', '0.2.8', '0.3.0'],
]);

dataset('v028 core constraint forms', [
    'two-component source caret' => ['^0.27', '^0.28.0'],
    'three-component source caret' => ['^0.27.0', '^0.28.0'],
    'source patch caret' => ['^0.27.3', '^0.28.0'],
    'exact source pin' => ['0.27.0', '0.28.0'],
    'two-component target caret' => ['^0.28', null],
    'three-component target caret' => ['^0.28.0', null],
]);

test('v028 core constraints accept only the supported exact and caret forms and apply exact bytes', function (string $constraint, ?string $target): void {
    $before = ($this->writeV028Fixture)([
        'builtbyberry/laravel-swarm' => $constraint,
        'laravel/ai' => '^1.0',
        'builtbyberry/laravel-swarm-pulse' => '0.1.8',
    ], [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.27.3'],
        ['name' => 'laravel/ai', 'version' => 'v1.0.1'],
        ['name' => 'builtbyberry/laravel-swarm-pulse', 'version' => 'v0.1.8'],
    ]);
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES));
    $report = $assistant->inspect($this->nativeUpgradeRoot);
    $actions = collect($report['actions'])->keyBy('package');

    expect(array_column($report['findings'], 'level'))->not->toContain('blocker')
        ->and($actions->get('builtbyberry/laravel-swarm'))->toBe($target === null ? null : [
            'id' => 'dependency:builtbyberry/laravel-swarm',
            'package' => 'builtbyberry/laravel-swarm',
            'section' => 'require',
            'from' => $constraint,
            'to' => $target,
        ]);

    $selectedPackage = $target === null ? 'builtbyberry/laravel-swarm-pulse' : 'builtbyberry/laravel-swarm';
    $selectedConstraint = $target === null ? '0.1.8' : $constraint;
    $selectedTarget = $target ?? '0.2.0';
    $assistant->apply($this->nativeUpgradeRoot, ['dependency:'.$selectedPackage], $report['preview_digest']);

    expect(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe(
        str_replace('"'.$selectedConstraint.'"', '"'.$selectedTarget.'"', $before)
    );
})->with('v028 core constraint forms');

dataset('v028 laravel ai constraint forms', [
    'two-component caret' => ['^1.0', false],
    'three-component caret' => ['^1.0.1', false],
    'newer two-component caret' => ['^1.1', false],
    'exact pin' => ['1.0.0', false],
    'wildcard' => ['1.0.*', true],
    'tilde' => ['~1.0', true],
    'comparison' => ['>=1.0', true],
    'range' => ['^1.0 || ^2.0', true],
    'development branch' => ['dev-main', true],
    'bare two-component version' => ['1.0', true],
    'branch alias' => ['dev-main as 1.0.0', true],
    'stability flag' => ['^1.0@beta', true],
]);

test('v028 laravel ai constraints preserve accepted forms and block every other form without changing bytes', function (string $constraint, bool $blocked): void {
    $before = ($this->writeV028Fixture)([
        'builtbyberry/laravel-swarm' => '^0.27',
        'laravel/ai' => $constraint,
    ], [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.27.3'],
        ['name' => 'laravel/ai', 'version' => 'v1.0.1'],
    ]);
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES));
    $report = $assistant->inspect($this->nativeUpgradeRoot);
    $findingIds = array_column($report['findings'], 'id');

    if ($blocked) {
        expect($findingIds)->toContain('constraint:laravel/ai')
            ->and($report['can_apply'])->toBeFalse();
        expect(fn () => $assistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))
            ->toThrow(RuntimeException::class, 'does not permit')
            ->and(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe($before);

        return;
    }

    expect($findingIds)->not->toContain('constraint:laravel/ai')
        ->and(array_column($report['findings'], 'level'))->not->toContain('blocker')
        ->and(array_column($report['actions'], 'package'))->toBe(['builtbyberry/laravel-swarm']);
    $assistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']);
    expect(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe(str_replace('"^0.27"', '"^0.28.0"', $before));
})->with('v028 laravel ai constraint forms');

dataset('v028 companion constraint forms', [
    'Pulse two components' => ['builtbyberry/laravel-swarm-pulse', '^0.1', '^0.2.0', 'v0.1.8'],
    'Pulse three components' => ['builtbyberry/laravel-swarm-pulse', '^0.1.8', '^0.2.0', 'v0.1.8'],
    'Filament two components' => ['builtbyberry/laravel-swarm-filament', '^0.3', '^0.4.0', 'v0.3.7'],
    'Filament three components' => ['builtbyberry/laravel-swarm-filament', '^0.3.7', '^0.4.0', 'v0.3.7'],
    'MCP two components' => ['builtbyberry/laravel-swarm-mcp', '^0.2', '^0.3.0', 'v0.2.5'],
    'MCP three components' => ['builtbyberry/laravel-swarm-mcp', '^0.2.5', '^0.3.0', 'v0.2.5'],
    'vector two components' => ['builtbyberry/laravel-swarm-memory-vector', '^0.2', '^0.3.0', 'v0.2.8'],
    'vector three components' => ['builtbyberry/laravel-swarm-memory-vector', '^0.2.8', '^0.3.0', 'v0.2.8'],
]);

test('v028 companion caret forms produce the same target rewrite and exact applied bytes', function (string $package, string $constraint, string $target, string $locked): void {
    $before = ($this->writeV028Fixture)([
        'builtbyberry/laravel-swarm' => '^0.28',
        'laravel/ai' => '^1.0',
        $package => $constraint,
    ], [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.27.3'],
        ['name' => 'laravel/ai', 'version' => 'v1.0.1'],
        ['name' => $package, 'version' => $locked],
    ]);
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES));
    $report = $assistant->inspect($this->nativeUpgradeRoot);

    expect(array_column($report['findings'], 'level'))->not->toContain('blocker')
        ->and($report['actions'])->toBe([[
            'id' => 'dependency:'.$package,
            'package' => $package,
            'section' => 'require',
            'from' => $constraint,
            'to' => $target,
        ]]);

    $assistant->apply($this->nativeUpgradeRoot, ['dependency:'.$package], $report['preview_digest']);
    expect(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe(str_replace('"'.$constraint.'"', '"'.$target.'"', $before));
})->with('v028 companion constraint forms');

test('default recipe accepts a two-component caret with the same rewrite as its three-component form', function (): void {
    $packages = [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.25.0'],
        ['name' => 'laravel/ai', 'version' => 'v0.10.0'],
    ];
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::DEFAULT));
    $actions = [];

    foreach (['^0.25', '^0.25.0'] as $constraint) {
        ($this->writeV028Fixture)(['builtbyberry/laravel-swarm' => $constraint, 'laravel/ai' => '^0.11.2'], $packages);
        $report = $assistant->inspect($this->nativeUpgradeRoot);
        $actions[] = collect($report['actions'])->firstWhere('package', 'builtbyberry/laravel-swarm');
    }

    expect($actions[0])->toMatchArray(['from' => '^0.25', 'to' => '^0.26.1'])
        ->and($actions[1])->toMatchArray(['from' => '^0.25.0', 'to' => '^0.26.1']);
});

test('native one recipe accepts a two-component caret with the same rewrite as its three-component form', function (): void {
    $actions = [];

    foreach (['^0.26', '^0.26.0'] as $constraint) {
        ($this->writeV028Fixture)([
            'builtbyberry/laravel-swarm' => $constraint,
            'laravel/ai' => '0.11.2',
        ], [
            ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.26.3'],
            ['name' => 'laravel/ai', 'version' => 'v0.11.2'],
        ]);
        $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
        $actions[] = collect($report['actions'])->firstWhere('package', 'builtbyberry/laravel-swarm');
    }

    expect($actions[0])->toMatchArray(['from' => '^0.26', 'to' => '^0.27.0'])
        ->and($actions[1])->toMatchArray(['from' => '^0.26.0', 'to' => '^0.27.0']);
});

test('native one verification-only finding retains its native schema wording exactly', function (): void {
    $this->nativePackages[0]['version'] = 'v0.27.0';
    ($this->writeNativeMetadata)();
    $report = $this->nativeAssistant->inspect($this->nativeUpgradeRoot);
    $finding = collect($report['findings'])->firstWhere('id', 'already-target');

    expect($finding['message'])->toBe('Swarm is already on the target 0.27.x line. Verify dependencies, native schema and application behavior manually; this recipe will not rewrite or downgrade the manifest.');
});

dataset('v028 unstable core sources', [
    'pre-release' => ['0.28.0-RC1', false, ['unsupported-source', 'unstable:builtbyberry/laravel-swarm']],
    'branch alias' => ['dev-release/v0.28.0', true, ['lock-aliases', 'unsupported-source', 'unstable:builtbyberry/laravel-swarm']],
]);

test('v028 pre-release and aliased core sources remain blocked with unchanged bytes', function (string $version, bool $aliased, array $expectedFindings): void {
    $before = ($this->writeV028Fixture)([
        'builtbyberry/laravel-swarm' => '^0.27',
        'laravel/ai' => '^1.0',
    ], [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => $version],
        ['name' => 'laravel/ai', 'version' => 'v1.0.1'],
    ]);
    if ($aliased) {
        $lock = json_decode(file_get_contents($this->nativeUpgradeRoot.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $lock['aliases'] = [['package' => 'builtbyberry/laravel-swarm', 'version' => $version, 'alias' => '0.28.0']];
        file_put_contents($this->nativeUpgradeRoot.'/composer.lock', json_encode($lock, JSON_THROW_ON_ERROR));
    }
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES));
    $report = $assistant->inspect($this->nativeUpgradeRoot);

    expect($report['can_apply'])->toBeFalse()
        ->and(array_column($report['findings'], 'id'))->toContain(...$expectedFindings);
    expect(fn () => $assistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))
        ->toThrow(RuntimeException::class, 'does not permit')
        ->and(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe($before);
})->with('v028 unstable core sources');

test('v028 recipe accepts only previous and target companion minors', function (string $package, string $source, string $target): void {
    $recipe = new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES);

    expect($recipe->acceptsConstraint($package, $source))->toBeTrue()
        ->and($recipe->acceptsConstraint($package, $target))->toBeTrue()
        ->and($recipe->acceptsConstraint($package, '0.0.1'))->toBeFalse();
})->with('v028 companion versions');

test('v028 recipe previews and selectively applies exact dependency edits with short migration guidance', function (): void {
    $manifest = [
        'require' => [
            'builtbyberry/laravel-swarm' => '^0.27.0',
            'laravel/ai' => '^1.0.0',
            'builtbyberry/laravel-swarm-pulse' => '^0.1.9',
            'builtbyberry/laravel-swarm-mcp' => '^0.2.5',
        ],
        'require-dev' => [
            'builtbyberry/laravel-swarm-filament' => '^0.3.7',
            'builtbyberry/laravel-swarm-memory-vector' => '^0.2.8',
        ],
    ];
    $packages = [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.27.0'],
        ['name' => 'laravel/ai', 'version' => 'v1.1.0'],
        ['name' => 'builtbyberry/laravel-swarm-pulse', 'version' => 'v0.1.9'],
        ['name' => 'builtbyberry/laravel-swarm-filament', 'version' => 'v0.3.7'],
        ['name' => 'builtbyberry/laravel-swarm-mcp', 'version' => 'v0.2.5'],
        ['name' => 'builtbyberry/laravel-swarm-memory-vector', 'version' => 'v0.2.8'],
    ];
    $before = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', $before);
    file_put_contents($this->nativeUpgradeRoot.'/composer.lock', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
    file_put_contents($this->nativeUpgradeRoot.'/vendor/composer/installed.json', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES));
    $report = $assistant->inspect($this->nativeUpgradeRoot);
    $findingIds = array_column($report['findings'], 'id');

    expect($report)->toMatchArray(['recipe' => '0.27-to-0.28', 'target' => '0.28.0', 'can_apply' => true, 'runtime_verified' => false])
        ->and(array_column($report['actions'], 'package'))->toBe([
            'builtbyberry/laravel-swarm',
            'builtbyberry/laravel-swarm-pulse',
            'builtbyberry/laravel-swarm-filament',
            'builtbyberry/laravel-swarm-mcp',
            'builtbyberry/laravel-swarm-memory-vector',
        ])
        ->and(array_column($report['actions'], 'package'))->not->toContain('laravel/ai')
        ->and($findingIds)->toContain('v028-breaking-checklist', 'v028-callbacks-experimental', 'v028-companion-publication');

    $applied = $assistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']);
    expect(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe(str_replace('^0.27.0', '^0.28.0', $before))
        ->and($applied)->toMatchArray(['recipe' => '0.27-to-0.28', 'target' => '0.28.0', 'status' => 'applied']);
    $restored = $assistant->restore($this->nativeUpgradeRoot, $applied['backup_id']);
    expect(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe($before)
        ->and($restored)->toMatchArray(['recipe' => '0.27-to-0.28', 'target' => '0.28.0', 'status' => 'restored']);
});

test('v028 target applications are verification only and unsupported selectors list every recipe', function (): void {
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    $manifest['require']['builtbyberry/laravel-swarm'] = '^0.28.0';
    $manifest['require']['laravel/ai'] = '^1.1.0';
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $this->nativePackages[0]['version'] = 'v0.28.0';
    $this->nativePackages[1]['version'] = 'v1.1.0';
    ($this->writeNativeMetadata)();
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES));
    $report = $assistant->inspect($this->nativeUpgradeRoot);

    expect($report['actions'])->toBe([])
        ->and($report['can_apply'])->toBeFalse()
        ->and(array_column($report['findings'], 'id'))->toContain('already-target')->not->toContain('unsupported-source');
    expect(fn () => new UpgradeRecipe('unknown'))->toThrow(RuntimeException::class, 'Select 0.25-to-0.26, 0.26-to-0.27, 0.27-to-0.28, or 0.28-to-0.29.');
});

test('v028 recipe refuses unsupported core sources without changing files', function (string $version): void {
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    $manifest['require']['builtbyberry/laravel-swarm'] = '^'.ltrim($version, 'v');
    $manifest['require']['laravel/ai'] = '^1.0.0';
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $this->nativePackages[0]['version'] = $version;
    $this->nativePackages[1]['version'] = 'v1.0.0';
    ($this->writeNativeMetadata)();
    $before = ($this->nativeFiles)();
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::NATIVE_FEATURES));
    $report = $assistant->inspect($this->nativeUpgradeRoot);

    expect($report['can_apply'])->toBeFalse()
        ->and(array_column($report['findings'], 'id'))->toContain('unsupported-source');
    expect(fn () => $assistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))
        ->toThrow(RuntimeException::class, 'does not permit')
        ->and(($this->nativeFiles)())->toBe($before);
})->with(['v0.26.9', 'v0.29.0']);

test('v029 recipe declares exact core companion and Laravel AI policy', function (): void {
    $recipe = new UpgradeRecipe(UpgradeRecipe::REALTIME_DISPATCH);

    expect($recipe->target)->toBe('0.29.0')
        ->and($recipe->frameworkMinimum)->toBe('13.46.0')
        ->and($recipe->packages)->toBe([
            'builtbyberry/laravel-swarm' => '0.29.0',
            'laravel/ai' => '1.0.0',
            'builtbyberry/laravel-swarm-pulse' => '0.3.0',
            'builtbyberry/laravel-swarm-filament' => '0.5.0',
            'builtbyberry/laravel-swarm-mcp' => '0.4.0',
            'builtbyberry/laravel-swarm-memory-vector' => '0.4.0',
        ])
        ->and($recipe->acceptsSource('v0.28.0'))->toBeTrue()
        ->and($recipe->acceptsSource('0.28.1'))->toBeTrue()
        ->and($recipe->acceptsSource('v0.29.0'))->toBeTrue()
        ->and($recipe->acceptsSource('0.27.9'))->toBeFalse()
        ->and($recipe->acceptsSource('0.30.0'))->toBeFalse()
        ->and($recipe->verificationOnly('v0.29.2'))->toBeTrue()
        ->and($recipe->verificationOnly('v0.28.1'))->toBeFalse()
        ->and($recipe->acceptsConstraint('laravel/ai', '1.0.0'))->toBeTrue()
        ->and($recipe->acceptsConstraint('laravel/ai', '1.5.0'))->toBeTrue()
        ->and($recipe->acceptsConstraint('laravel/ai', '0.11.2'))->toBeFalse()
        ->and($recipe->acceptsConstraint('builtbyberry/laravel-swarm', '0.27.0'))->toBeFalse();
});

test('v029 recipe accepts only previous and target companion minors', function (string $package, string $source, string $target, string $older): void {
    $recipe = new UpgradeRecipe(UpgradeRecipe::REALTIME_DISPATCH);

    expect($recipe->acceptsConstraint($package, $source))->toBeTrue()
        ->and($recipe->acceptsConstraint($package, $target))->toBeTrue()
        ->and($recipe->acceptsConstraint($package, $older))->toBeFalse();
})->with([
    'Pulse' => ['builtbyberry/laravel-swarm-pulse', '0.2.0', '0.3.0', '0.1.8'],
    'Filament' => ['builtbyberry/laravel-swarm-filament', '0.4.0', '0.5.0', '0.3.0'],
    'MCP' => ['builtbyberry/laravel-swarm-mcp', '0.3.0', '0.4.0', '0.2.0'],
    'vector' => ['builtbyberry/laravel-swarm-memory-vector', '0.3.0', '0.4.0', '0.2.0'],
]);

test('v029 recipe previews and selectively applies exact dependency edits with short migration guidance', function (): void {
    $manifest = [
        'require' => [
            'builtbyberry/laravel-swarm' => '^0.28.0',
            'laravel/ai' => '^1.0.0',
            'builtbyberry/laravel-swarm-pulse' => '^0.2.0',
            'builtbyberry/laravel-swarm-mcp' => '^0.3.0',
        ],
        'require-dev' => [
            'builtbyberry/laravel-swarm-filament' => '^0.4.0',
            'builtbyberry/laravel-swarm-memory-vector' => '^0.3.0',
        ],
    ];
    $packages = [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.28.1'],
        ['name' => 'laravel/ai', 'version' => 'v1.4.1'],
        ['name' => 'laravel/framework', 'version' => 'v13.46.0'],
        ['name' => 'builtbyberry/laravel-swarm-pulse', 'version' => 'v0.2.0'],
        ['name' => 'builtbyberry/laravel-swarm-filament', 'version' => 'v0.4.0'],
        ['name' => 'builtbyberry/laravel-swarm-mcp', 'version' => 'v0.3.0'],
        ['name' => 'builtbyberry/laravel-swarm-memory-vector', 'version' => 'v0.3.0'],
    ];
    $before = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', $before);
    file_put_contents($this->nativeUpgradeRoot.'/composer.lock', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
    file_put_contents($this->nativeUpgradeRoot.'/vendor/composer/installed.json', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::REALTIME_DISPATCH));
    $report = $assistant->inspect($this->nativeUpgradeRoot);
    $findingIds = array_column($report['findings'], 'id');

    expect($report)->toMatchArray(['recipe' => '0.28-to-0.29', 'target' => '0.29.0', 'can_apply' => true, 'runtime_verified' => false])
        ->and(array_column($report['actions'], 'package'))->toBe([
            'builtbyberry/laravel-swarm',
            'builtbyberry/laravel-swarm-pulse',
            'builtbyberry/laravel-swarm-filament',
            'builtbyberry/laravel-swarm-mcp',
            'builtbyberry/laravel-swarm-memory-vector',
        ])
        ->and($findingIds)->toContain('v029-breaking-checklist', 'v029-companion-publication')
        ->and($findingIds)->not->toContain('framework-version', 'v028-breaking-checklist', 'v028-companion-publication');
    $checklist = collect($report['findings'])->firstWhere('id', 'v029-breaking-checklist')['message'];
    expect($checklist)->toContain('13.46.0', 'let their transactions finish', 'three v0.29 migrations', 'start only the new version', 'open_wait_count', 'DurableOutbox', 'UPGRADING.md#upgrading-to-v0290')
        ->and($checklist)->toContain('LaravelSwarm::ignoreMigrations()', 'LaravelSwarm::$runsMigrations = false', 'php artisan vendor:publish --tag=swarm-migrations', 'from the staged v0.29 application', 'keep the file you already have for each migration', 'add only the v0.29 migrations you do not yet have', 'must not publish them as well');

    $applied = $assistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']);
    expect(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe(str_replace('^0.28.0', '^0.29.0', $before))
        ->and($applied)->toMatchArray(['recipe' => '0.28-to-0.29', 'target' => '0.29.0', 'status' => 'applied']);
    $restored = $assistant->restore($this->nativeUpgradeRoot, $applied['backup_id']);
    expect(file_get_contents($this->nativeUpgradeRoot.'/composer.json'))->toBe($before)
        ->and($restored)->toMatchArray(['recipe' => '0.28-to-0.29', 'target' => '0.29.0', 'status' => 'restored']);
});

test('v029 target applications are verification only', function (): void {
    ($this->writeV028Fixture)([
        'builtbyberry/laravel-swarm' => '^0.29.0',
        'laravel/ai' => '^1.4.0',
        'builtbyberry/laravel-swarm-pulse' => '^0.2.0',
    ], [
        ['name' => 'builtbyberry/laravel-swarm', 'version' => 'v0.29.0'],
        ['name' => 'laravel/ai', 'version' => 'v1.4.1'],
        ['name' => 'builtbyberry/laravel-swarm-pulse', 'version' => 'v0.2.0'],
    ]);
    $report = (new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::REALTIME_DISPATCH)))->inspect($this->nativeUpgradeRoot);

    expect($report['actions'])->toBe([])
        ->and($report['can_apply'])->toBeFalse()
        ->and(array_column($report['findings'], 'id'))->toContain('already-target')->not->toContain('unsupported-source');
});

test('v029 recipe refuses unsupported core sources without changing files', function (string $version): void {
    $manifest = json_decode($this->nativeManifest, true, flags: JSON_THROW_ON_ERROR);
    $manifest['require']['builtbyberry/laravel-swarm'] = '^'.ltrim($version, 'v');
    $manifest['require']['laravel/ai'] = '^1.0.0';
    file_put_contents($this->nativeUpgradeRoot.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $this->nativePackages[0]['version'] = $version;
    $this->nativePackages[1]['version'] = 'v1.0.0';
    ($this->writeNativeMetadata)();
    $before = ($this->nativeFiles)();
    $assistant = new UpgradeAssistant(new UpgradeRecipe(UpgradeRecipe::REALTIME_DISPATCH));
    $report = $assistant->inspect($this->nativeUpgradeRoot);

    expect($report['can_apply'])->toBeFalse()
        ->and(array_column($report['findings'], 'id'))->toContain('unsupported-source');
    expect(fn () => $assistant->apply($this->nativeUpgradeRoot, ['dependency:builtbyberry/laravel-swarm'], $report['preview_digest']))
        ->toThrow(RuntimeException::class, 'does not permit')
        ->and(($this->nativeFiles)())->toBe($before);
})->with(['v0.27.9', 'v0.30.0']);
