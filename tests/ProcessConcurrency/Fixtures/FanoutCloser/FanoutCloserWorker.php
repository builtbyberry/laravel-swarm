<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\FanoutCloser;

use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\ResumeOpenWaitWorker;

/**
 * Child-process bootstrap for DurableFanoutCloserLockOrderTest's workers: the package
 * configuration ResumeOpenWaitWorker repeats, and a hooked store the worker's manager
 * uses.
 */
final class FanoutCloserWorker
{
    public static function bootHooked(): HookedFanoutCloserDurableRunStore
    {
        ResumeOpenWaitWorker::boot();
        config()->set('queue.default', 'null');
        $store = app(HookedFanoutCloserDurableRunStore::class);
        app()->instance(DurableRunStore::class, $store);
        app()->forgetInstance(DurableSwarmManager::class);

        return $store;
    }
}
