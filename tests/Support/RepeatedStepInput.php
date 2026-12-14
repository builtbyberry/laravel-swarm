<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeSequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\InStepWaitRetrySequentialSwarm;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\RepeatedStepStreamingSwarm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use RuntimeException;

/**
 * #726 — a sequential step that is recorded but not checkpointed runs again with the
 * input it had. Shared by the sqlite Feature suite (DurableRepeatedStepInputTest) and the
 * real-DB suite (ProcessConcurrency/DurableRepeatedStepInputTest).
 *
 * The three agents answer R<n>, W<n>, E<n>, where n counts every agent call of the run, so
 * a discarded answer never looks like the one that replaced it. Call n costs 10^(n-1)
 * tokens, so the run's total shows which calls were counted.
 */
final class RepeatedStepInput
{
    public const TASK = 'TASK';

    /**
     * How the step at the given index is stopped between its record and its checkpoint,
     * and every prompt the run's agents then receive, in order.
     *
     * @return array<string, array{class-string, string, int, array<int, string>}>
     */
    public static function cases(): array
    {
        $first = ['R<TASK>', 'R<TASK>', 'W<R2>', 'E<W3>'];
        $middle = ['R<TASK>', 'W<R1>', 'W<R1>', 'E<W3>'];
        $last = ['R<TASK>', 'W<R1>', 'E<W2>', 'E<W2>'];

        return [
            'worker death, first step' => [FakeSequentialSwarm::class, 'death', 0, $first],
            'worker death, middle step' => [FakeSequentialSwarm::class, 'death', 1, $middle],
            'worker death, last step' => [FakeSequentialSwarm::class, 'death', 2, $last],
            'worker death, wait opened in the step' => [FakeSequentialSwarm::class, 'death after wait', 1, $middle],
            'worker death, streamed step' => [RepeatedStepStreamingSwarm::class, 'death', 1, $middle],
            'pause, then resume' => [FakeSequentialSwarm::class, 'pause', 1, $middle],
            'error once recorded, then retry' => [InStepWaitRetrySequentialSwarm::class, 'throw', 1, $middle],
        ];
    }

    /**
     * @param  class-string  $swarm
     * @param  array<int, string>  $expectedPrompts
     */
    public static function repeats(string $swarm, string $stop, int $index, array $expectedPrompts): void
    {
        $runId = null;
        $prompts = self::fakeAgents(static function (int $call) use (&$runId, $stop, $index): void {
            if ($stop === 'death after wait' && $call === $index + 1) {
                app(DurableSwarmManager::class)->wait((string) $runId, 'in-step');
            }
        });
        $runId = $swarm::make()->dispatchDurable(self::TASK)->runId;
        $manager = app(DurableSwarmManager::class);
        $stopped = false;

        // Dispatched by the step recorder: the step is recorded and not yet checkpointed.
        Event::listen(SwarmStepCompleted::class, static function (SwarmStepCompleted $event) use ($runId, $stop, $index, $manager, &$stopped): void {
            if ($stopped || $event->runId !== $runId || $event->index !== $index) {
                return;
            }

            $stopped = true;

            match ($stop) {
                'pause' => $manager->pause($runId),
                'throw' => throw new RuntimeException('failed after the step was recorded'),
                // The worker's lease is gone, so its checkpoint is refused.
                default => DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['execution_token' => 'lost']),
            };
        });

        for ($step = 0; $step < $index; $step++) {
            StepCloserOutcomes::advance($runId, $step);
        }

        StepCloserOutcomes::advance($runId, $index);

        expect($stopped)->toBeTrue()
            ->and($manager->find($runId)['next_step_index'])->toBe($index);

        self::makeAvailable($runId, $stop);

        for ($step = $index; $step < 3; $step++) {
            StepCloserOutcomes::advance($runId, $step);
        }

        $history = app(RunHistoryStore::class)->find($runId);

        expect($prompts->getArrayCopy())->toBe($expectedPrompts)
            ->and($manager->find($runId)['status'])->toBe('completed')
            ->and($history['output'])->toBe('E4')
            // The discarded attempt was paid for: all four calls are counted, once each.
            ->and($history['usage']['input_tokens'])->toBe(1111);
    }

    /**
     * @return \ArrayObject<int, string> every prompt the agents receive, in order
     */
    public static function fakeAgents(?\Closure $duringCall = null): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $prompts */
        $prompts = new \ArrayObject;

        foreach ([FakeResearcher::class => 'R', FakeWriter::class => 'W', FakeEditor::class => 'E'] as $agent => $tag) {
            $agent::fake(static function (string $prompt) use ($prompts, $tag, $duringCall): TextResponse {
                $prompts[] = "{$tag}<{$prompt}>";
                $call = count($prompts);

                if ($duringCall !== null) {
                    $duringCall($call);
                }

                return new TextResponse($tag.$call, new TextUsage(10 ** ($call - 1), 0), new Meta('fake', 'fake'));
            });
        }

        return $prompts;
    }

    /** Let the stopped step run again: resume the pause, or expire what holds the run. */
    private static function makeAvailable(string $runId, string $stop): void
    {
        $manager = app(DurableSwarmManager::class);

        if ($stop === 'pause') {
            expect($manager->find($runId)['status'])->toBe('paused');
            $manager->resume($runId);

            return;
        }

        if ($stop === 'throw') {
            DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['next_retry_at' => now('UTC')->subMinute()]);

            return;
        }

        $past = now('UTC')->subHour();
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['leased_until' => $past]);
        DB::table('swarm_run_histories')->where('run_id', $runId)->update(['leased_until' => $past]);

        if ($stop === 'death after wait') {
            // The dead worker left the run on its wait; the signal lets the step run again.
            StepCloserOutcomes::advance($runId, (int) $manager->find($runId)['next_step_index']);
            expect($manager->signal($runId, 'in-step', ['ok' => true])->accepted)->toBeTrue();
        }
    }
}
