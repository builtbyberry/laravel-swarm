<?php

declare(strict_types=1);

// Keep these rules scoped to one namespace. A rule over the whole source parses
// every file and needs about 190 MB on its own, which the sequential suite
// cannot spare under a 256 MB memory limit.

arch('orchestration internals inject services instead of using facades')
    ->expect('BuiltByBerry\LaravelSwarm\Runners')
    ->not->toUse(['Illuminate\Support\Facades', 'BuiltByBerry\LaravelSwarm\Facades']);

arch('contracts are interfaces')
    ->expect('BuiltByBerry\LaravelSwarm\Contracts')
    ->toBeInterfaces();
