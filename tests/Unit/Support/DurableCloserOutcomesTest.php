<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Responses\SwarmArtifact;
use BuiltByBerry\LaravelSwarm\Support\DurableCloserOutcomes;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

/**
 * G7 (#652): the merge rule a durable step applies to the closer-owned keys of its
 * context before it writes the context back.
 */
function closerOutcomesContext(): RunContext
{
    return RunContext::from('closer-outcomes-task', 'closer-outcomes-run')
        ->mergeData(['last_output' => 'step-output', 'steps' => 2])
        ->mergeMetadata([
            'completed_steps' => 2,
            'step_marker' => 'kept-by-the-step',
            'durable_signals' => [
                'approval' => ['payload' => ['by' => 'step-copy'], 'signal_id' => 1],
                'step-only' => ['payload' => ['by' => 'step'], 'signal_id' => 2],
            ],
            'durable_wait_outcomes' => [
                'approval' => ['status' => 'signalled', 'payload' => ['by' => 'step-copy'], 'timed_out' => false],
            ],
        ])
        ->addArtifact(new SwarmArtifact(name: 'step-artifact', content: 'step-artifact-content'));
}

test('the row wins for the same wait, an entry only the step holds is kept, and a bucket only the row holds is copied whole', function (): void {
    $context = closerOutcomesContext();

    $changed = DurableCloserOutcomes::mergeInto($context, [
        'durable_signals' => [
            'approval' => ['payload' => ['by' => 'row'], 'signal_id' => 7],
            'row-only' => ['payload' => ['by' => 'row'], 'signal_id' => 8],
        ],
        'durable_wait_outcomes' => [
            'approval' => ['status' => 'signalled', 'payload' => ['by' => 'row'], 'timed_out' => false],
            'timed' => ['status' => 'timed_out', 'payload' => null, 'timed_out' => true],
        ],
        'durable_child_runs' => [
            'child-1' => ['status' => 'completed', 'child_swarm_class' => 'ChildSwarm'],
        ],
    ]);

    expect($changed)->toBeTrue()
        ->and($context->metadata['durable_signals'])->toBe([
            'approval' => ['payload' => ['by' => 'row'], 'signal_id' => 7],
            'step-only' => ['payload' => ['by' => 'step'], 'signal_id' => 2],
            'row-only' => ['payload' => ['by' => 'row'], 'signal_id' => 8],
        ])
        ->and($context->metadata['durable_wait_outcomes'])->toBe([
            'approval' => ['status' => 'signalled', 'payload' => ['by' => 'row'], 'timed_out' => false],
            'timed' => ['status' => 'timed_out', 'payload' => null, 'timed_out' => true],
        ])
        ->and($context->metadata['durable_child_runs'])->toBe([
            'child-1' => ['status' => 'completed', 'child_swarm_class' => 'ChildSwarm'],
        ]);
});

test('a child dispatched while the step ran stays recorded as dispatched (#638)', function (): void {
    $context = closerOutcomesContext();
    $context->mergeMetadata(['durable_dispatched_child_swarms' => ['before' => true]]);

    DurableCloserOutcomes::mergeInto($context, ['durable_dispatched_child_swarms' => ['before' => true, 'in-step' => true]]);

    expect($context->metadata['durable_dispatched_child_swarms'])->toBe(['before' => true, 'in-step' => true]);
});

test('nothing outside the closer keys is taken from the row', function (): void {
    $context = closerOutcomesContext();

    DurableCloserOutcomes::mergeInto($context, [
        'completed_steps' => 1,
        'step_marker' => 'from-the-row',
        'row_marker' => 'only-in-the-row',
        'durable_child_runs' => ['child-1' => ['status' => 'completed', 'child_swarm_class' => 'ChildSwarm']],
    ]);

    expect($context->metadata['completed_steps'])->toBe(2)
        ->and($context->metadata['step_marker'])->toBe('kept-by-the-step')
        ->and($context->metadata)->not->toHaveKey('row_marker')
        ->and($context->data)->toBe(['last_output' => 'step-output', 'steps' => 2])
        ->and($context->input)->toBe('closer-outcomes-task')
        ->and(array_map(fn (SwarmArtifact $artifact): string => $artifact->name, $context->artifacts))->toBe(['step-artifact']);
});

test('a persisted closer key that is not an array is ignored', function (mixed $persisted): void {
    $context = closerOutcomesContext();
    $before = $context->metadata;

    $changed = DurableCloserOutcomes::mergeInto($context, [
        'durable_signals' => $persisted,
        'durable_wait_outcomes' => $persisted,
        'durable_child_runs' => $persisted,
    ]);

    expect($changed)->toBeFalse()
        ->and($context->metadata)->toBe($before);
})->with([
    'string' => 'not-an-array',
    'integer' => 7,
    'null' => null,
    'empty array' => [[]],
]);

test('it reports whether the merge changed the context', function (): void {
    $context = closerOutcomesContext();

    expect(DurableCloserOutcomes::mergeInto($context, []))->toBeFalse()
        ->and(DurableCloserOutcomes::mergeInto($context, [
            'durable_wait_outcomes' => ['approval' => ['status' => 'signalled', 'payload' => ['by' => 'step-copy'], 'timed_out' => false]],
        ]))->toBeFalse()
        ->and(DurableCloserOutcomes::mergeInto($context, [
            'durable_wait_outcomes' => ['approval' => ['status' => 'signalled', 'payload' => ['by' => 'row'], 'timed_out' => false]],
        ]))->toBeTrue()
        ->and(DurableCloserOutcomes::mergeInto($context, [
            'durable_wait_outcomes' => ['approval' => ['status' => 'signalled', 'payload' => ['by' => 'row'], 'timed_out' => false]],
        ]))->toBeFalse();
});
