<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\Outbox;

use Illuminate\Database\Query\Builder;

trait ScopesOutboxRun
{
    public string $runId;

    protected function table(): Builder
    {
        return parent::table()->where('run_id', $this->runId);
    }
}
