<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\CheckpointCloser;

use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableRunStore;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\LockBarrier;
use Closure;
use Throwable;

/**
 * The database store with a one-shot hook at the entry of a step checkpoint's cursor write
 * — releaseForNextStep() (sequential) and checkpointHierarchicalStep() (generated and
 * static hierarchy) — which runs inside the recorder's checkpoint transaction, after
 * whatever the recorder wrote before it in that transaction. Every exception the cursor
 * write throws is kept in $failures before it is rethrown, so a deadlock the recorder's
 * transaction retry would hide is still seen.
 */
final class HookedCheckpointDurableRunStore extends DatabaseDurableRunStore
{
    public ?Closure $beforeCheckpointWrite = null;

    /** @var list<string> */
    public array $failures = [];

    public function releaseForNextStep(string $runId, string $executionToken, int $nextStepIndex): void
    {
        $this->atCheckpointWrite($runId);

        try {
            parent::releaseForNextStep($runId, $executionToken, $nextStepIndex);
        } catch (Throwable $e) {
            $this->failures[] = LockBarrier::failure($e);

            throw $e;
        }
    }

    public function checkpointHierarchicalStep(
        string $runId,
        string $executionToken,
        int $nextStepIndex,
        RunContext $context,
        int $ttlSeconds,
        array $routeCursor,
        ?array $routePlan = null,
        ?array $nodeOutput = null,
        ?int $totalSteps = null,
        array $clearBranchParentNodeIds = [],
    ): void {
        $this->atCheckpointWrite($runId);

        try {
            parent::checkpointHierarchicalStep($runId, $executionToken, $nextStepIndex, $context, $ttlSeconds, $routeCursor, $routePlan, $nodeOutput, $totalSteps, $clearBranchParentNodeIds);
        } catch (Throwable $e) {
            $this->failures[] = LockBarrier::failure($e);

            throw $e;
        }
    }

    private function atCheckpointWrite(string $runId): void
    {
        if ($this->beforeCheckpointWrite !== null) {
            $hook = $this->beforeCheckpointWrite;
            $this->beforeCheckpointWrite = null;
            $hook($runId);
        }
    }
}
