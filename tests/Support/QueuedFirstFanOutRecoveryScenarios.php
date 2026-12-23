<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Tests\Support;

use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Exceptions\LostSwarmLeaseException;
use BuiltByBerry\LaravelSwarm\Jobs\InvokeSwarm;
use BuiltByBerry\LaravelSwarm\Runners\SwarmRunner;
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeEditor;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeHierarchicalCoordinator;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeResearcher;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Agents\FakeWriter;
use BuiltByBerry\LaravelSwarm\Tests\Fixtures\Swarms\FakeRoutedHierarchicalSwarm;
use BuiltByBerry\LaravelSwarm\Tests\ProcessConcurrency\Fixtures\ResumeOpenWait\ResumeOpenWaitWorker;
use BuiltByBerry\LaravelSwarm\Tests\Support\QueuedFanOutWaitScenarios as FanOuts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Laravel\Ai\Responses\TextResponse;

/**
 * #756: a queued hierarchical run whose first fan-out was never saved is recovered from
 * its stored route plan. Shared by the sqlite Feature suite and the real-DB suite, so
 * every query is scoped to the run a case creates.
 *
 * Every agent is faked. Each call is written to a file as "agent|prompt", so that a call
 * made by a killed process is counted too.
 */
final class QueuedFirstFanOutRecoveryScenarios
{
    private static string $log = '';

    public static function setUp(): void
    {
        FanOuts::setUp();
        FakeRoutedHierarchicalSwarm::$onRoute = null;
        self::$log = (string) tempnam(sys_get_temp_dir(), 'swarm-756-');
    }

    public static function tearDown(): void
    {
        FanOuts::tearDown();
        FakeRoutedHierarchicalSwarm::$onRoute = null;

        if (is_file(self::$log)) {
            unlink(self::$log);
        }
    }

    /**
     * A plan with one worker before its parallel group, whose output the group's branches
     * use, or a plan that starts at the group. Every agent reports its own usage, and the
     * worker before the group answers differently each time it is called.
     */
    public static function plan(bool $prefix = true): string
    {
        $runId = FanOuts::plan();
        self::fakes($prefix, self::$log);

        return $runId;
    }

    public static function invoke(string $runId): void
    {
        (new InvokeSwarm(FakeRoutedHierarchicalSwarm::class, RunContext::from('first-fan-out-756', $runId)->toQueuePayload()))->handle(app(SwarmRunner::class));
    }

    /**
     * The first fan-out rolled back and its worker is gone: nothing was recorded for it.
     */
    public static function strand(string $runId): void
    {
        $probe = FanOuts::insideFanOut($runId, static fn () => throw new LostSwarmLeaseException('the worker is gone'));
        self::invoke($runId);
        $probe->armed = false;

        expect($probe->fired)->toBe(1, 'the fan-out was cut off');
        self::assertStranded($runId);
    }

    public static function assertStranded(string $runId): void
    {
        expect(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('running')
            ->and(FanOuts::row('swarm_durable_runs', $runId)->status)->toBe('pending')
            ->and((int) FanOuts::row('swarm_durable_runs', $runId)->next_step_index)->toBe(0)
            ->and(DB::table('swarm_durable_branches')->where('run_id', $runId)->count())->toBe(0);
    }

    /**
     * Run swarm:recover once every lease of the run has expired. Returns whether it sent the
     * run's resume job.
     */
    public static function recover(string $runId, int $seconds = 3600): bool
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
        $count = static fn (): int => (int) FanOuts::row('swarm_durable_runs', $runId)->recovery_count;
        $before = $count();
        Artisan::call('swarm:recover', ['--run-id' => $runId]);

        return $count() > $before;
    }

    /**
     * @return list<string>
     */
    public static function calls(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents(self::$log))));
    }

    /**
     * What the run ended with. A recovered run and one that was never interrupted agree on it.
     *
     * @return array<string, mixed>
     */
    public static function outcome(string $runId): array
    {
        $context = (array) app(ContextStore::class)->find($runId);
        $history = FanOuts::metadata($runId)['history'];

        return [
            'status' => FanOuts::row('swarm_run_histories', $runId)->status,
            'usage' => $history['usage'] ?? null,
            'executed_steps' => $history['executed_steps'] ?? null,
            'steps' => $context['data']['steps'] ?? null,
            'agents' => $history['executed_agent_classes'] ?? null,
            'nodes' => $history['executed_node_ids'] ?? null,
            'step_rows' => DB::table('swarm_run_steps')->where('run_id', $runId)->orderBy('step_index')->pluck('agent_class', 'step_index')->all(),
        ];
    }

    public static function finish(string $runId): void
    {
        FanOuts::runBranches($runId);
        FanOuts::resume($runId);
    }

    /**
     * Recover a stranded run and take it to its end: the coordinator is called once in all,
     * the workers before the group twice, the branches once with the replay's output, and
     * what the run records equals an uninterrupted run's.
     */
    public static function assertRecovered(string $runId, bool $prefix = true): void
    {
        expect(self::recover($runId))->toBeTrue('swarm:recover picked the run');
        $coordinatorStep = self::step($runId, 0);
        FanOuts::resume($runId);

        $waiting = self::outcome($runId);
        $branches = DB::table('swarm_durable_branches')->where('run_id', $runId)->orderBy('step_index')->get();
        $first = $prefix ? 2 : 1;

        expect($waiting['status'])->toBe('waiting')
            ->and($waiting['steps'])->toBe($first)
            ->and($waiting['executed_steps'])->toBe($first)
            ->and($branches->pluck('step_index')->map(intval(...))->all())->toBe([$first, $first + 1])
            ->and((int) FanOuts::row('swarm_durable_runs', $runId)->next_step_index)->toBe($first + 2)
            ->and(self::step($runId, 0))->toBe($coordinatorStep, 'the coordinator step is untouched');

        self::finish($runId);

        $calls = self::calls();
        $draft = $prefix ? "\n\nNamed outputs:\n[draft]\ngathered 2" : '';
        expect(array_filter($calls, static fn (string $call): bool => $call === 'coordinator'))->toHaveCount(1)
            ->and(array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'researcher')))->toHaveCount($prefix ? 2 : 0)
            ->and(array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'writer')))->toHaveCount(1)
            ->and(array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'editor')))->toHaveCount(1)
            ->and(array_values(array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'writer'))))->toBe([self::entry('writer', 'write'.$draft)]);

        $recovered = self::outcome($runId);
        self::reset();
        $control = self::plan($prefix);
        self::invoke($control);
        self::finish($control);

        expect($recovered)->toBe(self::outcome($control))
            ->and($recovered['status'])->toBe('completed')
            ->and($recovered['usage']['input_tokens'] ?? $recovered['usage']['prompt_tokens'] ?? null)->toBe($prefix ? 1111 : 1101);
    }

    /**
     * While the durable lease is live the first worker may still be saving its fan-out: the
     * run is not selected, and a resume that is delivered anyway writes nothing.
     */
    public static function assertLeftAloneUnderLiveLease(): void
    {
        $runId = self::plan();
        self::strand($runId);
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['leased_until' => Carbon::now('UTC')->addHours(3)]);
        $calls = self::calls();

        expect(self::recover($runId))->toBeFalse('not selected');

        $rows = static fn (): string => (string) json_encode([FanOuts::row('swarm_run_histories', $runId), FanOuts::row('swarm_durable_runs', $runId)]);
        $before = $rows();
        FanOuts::resume($runId);

        expect($rows())->toBe($before, 'nothing written')
            ->and(self::calls())->toBe($calls);
    }

    /**
     * An application transaction on MySQL holds a snapshot older than the saved fan-out: the
     * claim reads the row as it is, the continuation reads it at index 0. No worker is
     * called. On Postgres every statement reads the current row, and the join goes on.
     */
    public static function assertOldSnapshotReplaysNothing(): void
    {
        $runId = self::plan();
        self::invoke($runId);
        FanOuts::runBranches($runId);
        $index = (int) FanOuts::row('swarm_durable_runs', $runId)->next_step_index;

        // The join is released and its worker died: claimable history.
        DB::table('swarm_run_histories')->where('run_id', $runId)->update(['status' => 'running', 'execution_token' => 'dead', 'leased_until' => Carbon::now('UTC')->subHour()]);
        expect(FanOuts::row('swarm_durable_runs', $runId)->status)->toBe('pending');
        DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['next_step_index' => 0]);

        config()->set('database.connections.other-756', config('database.connections.'.DB::getDefaultConnection()));
        $before = self::calls();
        DB::beginTransaction();

        try {
            FanOuts::row('swarm_durable_runs', $runId);
            DB::connection('other-756')->table('swarm_durable_runs')->where('run_id', $runId)->update(['next_step_index' => $index]);
            $thrown = FanOuts::thrownBy(static fn () => FanOuts::resume($runId));
        } finally {
            DB::commit();
            DB::purge('other-756');
        }

        expect(self::calls())->toBe($before, 'no worker was called');

        if (DB::connection()->getDriverName() === 'pgsql') {
            expect($thrown)->toBeNull()
                ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('completed');

            return;
        }

        expect($thrown?->getMessage())->toContain('is not the state its continuation lease was taken in')
            ->and(FanOuts::row('swarm_run_histories', $runId)->status)->toBe('running');
    }

    /**
     * The child process of the killed-worker case: SIGKILL inside the fan-out's transaction,
     * after the branches were written and before the commit.
     */
    public static function invokeAndDie(string $runId, string $log): string
    {
        ResumeOpenWaitWorker::boot();
        config()->set('queue.default', 'null');
        config()->set('swarm.queue.hierarchical_parallel.coordination', 'multi_worker');
        FanOuts::rebuild();
        self::fakes(true, $log);
        FanOuts::insideFanOut($runId, static function () use ($runId, $log): void {
            file_put_contents($log.'.branches', (string) DB::table('swarm_durable_branches')->where('run_id', $runId)->count());
            posix_kill((int) getmypid(), SIGKILL);
        });
        self::invoke($runId);

        return 'not killed';
    }

    public static function log(): string
    {
        return self::$log;
    }

    public static function reset(): void
    {
        file_put_contents(self::$log, '');
    }

    /**
     * @return array<string, mixed>
     */
    public static function step(string $runId, int $index): array
    {
        return (array) DB::table('swarm_run_steps')->where('run_id', $runId)->where('step_index', $index)->first();
    }

    private static function fakes(bool $prefix, string $log): void
    {
        $outputs = $prefix ? ['with_outputs' => ['draft' => 'gather_node']] : [];
        $plan = [
            'start_at' => $prefix ? 'gather_node' : 'parallel_node',
            'nodes' => [
                ...($prefix ? ['gather_node' => ['type' => 'worker', 'agent' => FakeResearcher::class, 'prompt' => 'gather', 'next' => 'parallel_node']] : []),
                'parallel_node' => ['type' => 'parallel', 'branches' => ['writer_node', 'editor_node'], 'next' => 'finish_node'],
                'writer_node' => ['type' => 'worker', 'agent' => FakeWriter::class, 'prompt' => 'write', ...$outputs],
                'editor_node' => ['type' => 'worker', 'agent' => FakeEditor::class, 'prompt' => 'edit'],
                'finish_node' => ['type' => 'finish', 'output_from' => 'editor_node'],
            ],
        ];
        $call = static function (string $agent, string $prompt = '') use ($log): int {
            file_put_contents($log, ($prompt === '' ? $agent : self::entry($agent, $prompt))."\n", FILE_APPEND);

            return substr_count((string) file_get_contents($log), $agent);
        };

        FakeHierarchicalCoordinator::fake(static function () use ($call, $plan): StructuredTextResponse {
            $call('coordinator');

            return new StructuredTextResponse($plan, json_encode($plan, JSON_THROW_ON_ERROR), new TextUsage(1000, 1), new Meta('fake', 'fake'));
        });
        FakeResearcher::fake(static fn (string $prompt): TextResponse => new TextResponse('gathered '.$call('researcher', $prompt), new TextUsage(10, 1), new Meta('fake', 'fake')));
        FakeWriter::fake(static fn (string $prompt): TextResponse => new TextResponse('written '.$call('writer', $prompt), new TextUsage(100, 1), new Meta('fake', 'fake')));
        FakeEditor::fake(static fn (string $prompt): TextResponse => new TextResponse('edited '.$call('editor', $prompt), new TextUsage(1, 1), new Meta('fake', 'fake')));
    }

    private static function entry(string $agent, string $prompt): string
    {
        return $agent.'|'.json_encode($prompt, JSON_THROW_ON_ERROR);
    }
}
