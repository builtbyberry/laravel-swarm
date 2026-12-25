<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepStarted;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Support\RepeatedStepInput;
use BuiltByBerry\LaravelSwarm\Tests\Support\StepCloserOutcomes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

/**
 * #726: a sequential durable step's output becomes the next input only with the checkpoint
 * that moves the run past the step. A step that was recorded and then runs again, because
 * its checkpoint did not commit, receives the input it had, never its own earlier output.
 */
beforeEach(function (): void {
    StepCloserOutcomes::setUp();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

test('a recorded step that runs again receives its original input (#726)', function (string $swarm, string $stop, int $index, array $prompts): void {
    RepeatedStepInput::repeats($swarm, $stop, $index, $prompts);
})->with(RepeatedStepInput::cases());

/*
 * The whole stored context and history metadata of a run nothing interrupts, so that a
 * change in what the checkpoint writes shows up here.
 */
test('an uninterrupted run stores each step once and hands its output on (#726)', function (): void {
    $prompts = RepeatedStepInput::fakeAgents();
    $runId = FakeSequentialSwarm::make()->dispatchDurable(RepeatedStepInput::TASK)->runId;
    $completedSteps = [];
    Event::listen(SwarmStepStarted::class, function (SwarmStepStarted $event) use (&$completedSteps): void {
        $completedSteps[] = $event->metadata['completed_steps'] ?? null;
    });

    foreach ([0, 1, 2] as $step) {
        StepCloserOutcomes::advance($runId, $step);
    }

    $row = StepCloserOutcomes::row($runId);
    $history = app(RunHistoryStore::class)->find($runId);

    expect($prompts->getArrayCopy())->toBe(['R<TASK>', 'W<R1>', 'E<W2>'])
        ->and($row['input'])->toBe('TASK')
        ->and($row['data'])->toBe(['last_output' => 'E3', 'steps' => 3])
        ->and(array_column($row['artifacts'], 'content'))->toBe(['R1', 'W2', 'E3'])
        ->and($history['output'])->toBe('E3')
        ->and($history['usage']['input_tokens'])->toBe(111)
        ->and($history['metadata'])->toEqual([...$row['metadata'], 'run_id' => $runId])
        ->and($row['metadata']['usage']['input_tokens'])->toBe(111)
        // The steps checkpointed so far; the last step completes the run instead.
        ->and($completedSteps)->toBe([0, 1, 2])
        ->and($row['metadata']['completed_steps'])->toBe(2);
});
