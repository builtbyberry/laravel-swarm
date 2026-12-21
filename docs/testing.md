# Testing

Laravel Swarm includes two complementary testing styles:

- faking swarm execution
- asserting against real persisted or dispatched runtime behavior

Most tests should start with fakes. Model-agent tests should use the native
agent class's `fake()` method so its `Promptable` tool loop and streaming surface
are exercised:

```php
use App\Ai\Agents\ReleaseNoteWriter;
use App\Ai\Swarms\ReleaseNotesSwarm;
use Laravel\Ai\Responses\Data\ToolCall;

ReleaseNoteWriter::fake([
    new ToolCall('call-1', 'lookup_release_notes', ['release' => 'v0.28.0']),
    'Release notes are ready.',
])->preventStrayPrompts();

$events = iterator_to_array(ReleaseNotesSwarm::make()->stream('Draft notes'));
```

This path needs no API key and makes no external provider request. See the
executable [Native Agent Onboarding](native-agent-onboarding.md) example.

For deterministic non-model example agents, extend
[`ScriptedAgent`](../src/Testing/ScriptedAgent.php) and implement `reply(string)`.
Its native-compatible prompt signature rejects `AgentInput`, `UserMessage` and
`Decisions` before invoking that string reply; use a native `Promptable` agent
when testing richer inputs. Direct native implementations and narrower overrides
must match all six released Laravel AI 1.0 verb signatures. Construct text
response fixtures with native `TextUsage` and explicitly choose optional counts
when a test needs known zero rather than unknown accounting.

Native middleware runs on `PendingStep` for each model generation. Verify copied
messages/options in captured HTTP requests, and distinguish them from the
original prompt in native events. Native generation counts do not replace Swarm
workflow guardrail/effect assertions. Use mocked provider HTTP for this proof;
ordinary fakes do not exercise the native wire path.

**Tool failures and fakes:** a bare `Event::fake()` stops Swarm's tool-failure propagation on `laravel/ai` >= 1.4, so a swarm whose tool throws completes instead of failing. When you assert tool-failure behavior, fake an explicit list that omits `ToolFailed`, or do not fake events at all; see [Error Handling](error-handling.md#when-propagate-does-not-apply).

**Guardrails and fakes:** `SwarmFake` records dispatch intent and bypasses the runner entirely. Guardrails do not fire when a swarm is faked. Test guardrail classes directly as plain PHP units using `RunContext::from()` and `GuardrailStepContext`; see [Guardrails Policy](../examples/guardrails-policy/README.md) for examples.

## Faking A Swarm

Use `fake()` to intercept execution:

```php
use App\Ai\Swarms\ArticlePipeline;

ArticlePipeline::fake(['first', 'second']);

expect((string) ArticlePipeline::make()->prompt('Draft a blog outline about Laravel queues.'))->toBe('first');
```

## Fake Dispatch Limits

`Swarm::fake()` and `YourSwarm::fake()` record queue and durable dispatch intent.
Their responses use the Swarm-owned internal
[FakePendingDispatch](../src/Testing/FakePendingDispatch.php), with an inert
job-shaped object and no dispatch on destruction. Fluent queue configuration
returns the same response without scheduling work or updating durable routing.
Condition callbacks passed to `when()` / `unless()` still run normally; deferred
chain and deduplicator callbacks do not. With `swarm.callbacks.enabled` off (the
default), queued `then()` / `catch()` throw. With it on and the database persistence
driver configured, `SwarmFake::queue()` returns a real `QueuedSwarmResponse` whose
[`then()` / `catch()`](error-handling.md#terminal-workflow-callbacks) register against
the real callback outbox. Lifecycle events remain the always-on, guaranteed path.

Fake intent does not prove provider calls, queue serialization, worker execution,
durable coordination, database writes, or audit effects. Execute real Swarm jobs
in separate feature tests with native `Agent::fake()` (or controlled HTTP
responses) at the provider boundary. See
[QueuedSwarmTest](../tests/Feature/QueuedSwarmTest.php) and
[VendorAgentCompatibilityTest](../tests/Feature/VendorAgentCompatibilityTest.php).
Streams stay lazy: assertions record consumption, not construction;
`broadcast()` / `broadcastNow()` use the streamed assertion bucket and
`broadcastOnQueue()` uses the queued bucket.

## Building A `RunContext` For Tests

`RunContext::fake()` is a named constructor for ad-hoc test setup. It returns a
context with a deterministic run id (`fake-run-id`), empty input, no actor, no
data, no metadata, and no artifacts. Pass an array of overrides for the slots
you want to populate, and compose with the existing fluent builders
(`withActor()`, `mergeData()`, `mergeMetadata()`, `withLabels()`,
`withDetails()`, `addArtifact()`) for everything else:

```php
use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

$context = RunContext::fake([
    'input' => 'Draft a blog outline about Laravel queues.',
    'actor' => 'user:42',
])
    ->mergeData(['draft_id' => 7])
    ->withLabels(['tenant' => 'acme']);

ArticlePipeline::fake();
ArticlePipeline::make()->run($context);

ArticlePipeline::assertDispatchedWithActor(new Actor(id: '42', type: 'user'));
ArticlePipeline::assertPrompted(['draft_id' => 7]);
```

The `actor` override accepts anything `RunContext::withActor()` accepts (an
`Actor`, an `Authenticatable`, a `"type:id"` or bare-id string, or `null`).
Pass it through `RunContext::fake()` when actor binding is the only thing you
need, and reach for `withActor()` directly when chaining with other builders.

`RunContext::fake()` is a test helper. Production code should construct
contexts with `RunContext::from()`, `::fromTask()`, or `::fromPayload()`.

## Asserting Basic Interaction

You can assert against synchronous, queued, durable, and streamed execution:

```php
ArticlePipeline::assertPrompted('Draft a blog outline about Laravel queues.');
ArticlePipeline::assertQueued('Draft a blog outline about Laravel queues.');
ArticlePipeline::assertStreamed('Draft a blog outline about Laravel queues.');
ArticlePipeline::assertDispatchedDurably('Draft a blog outline about Laravel queues.');
```

These assertions normalize a message-bearing Laravel AI `AgentInput`, then compare
native `UserMessage` values by message content and
attachment values rather than PHP object identity. Native messages are recorded
consistently in prompt, queue, durable, and consumed stream/broadcast buckets.
Fakes still prove dispatch intent only; use mocked provider HTTP for wire-shape
parity and the process-concurrency lane for cross-process reconstruction.

Durable operator features should be tested through the manager or response
helpers:

```php
$response = ApprovalSwarm::make()->dispatchDurable('review document');

app(DurableSwarmManager::class)->wait($response->runId, 'approval_received');

$result = $response->signal('approval_received', ['approved' => true], 'approval-1');

expect($result->accepted)->toBeTrue();
expect($response->inspect()->waits[0]['status'])->toBe('signalled');
```

## Database-backed durable execution

`SwarmFake` records dispatch intent for `dispatchDurable()`; it does **not**
execute `DurableSwarmManager`, simulate hierarchical coordination rows, or run
durable jobs. When you need to prove leases, checkpoints, retries, branch joins,
or job redispatch behavior, use **feature-style tests** with database
persistence and migrations loaded (see the package `TestCase` and
`tests/Feature/DurableSwarmTest.php`).

Common patterns:

- Bind a test double for `BuiltByBerry\LaravelSwarm\Runners\Durable\DurableJobDispatcher`
  **before** resolving `DurableSwarmManager` so you can assert how many
  `AdvanceDurableSwarm` / `AdvanceDurableBranch` dispatches occurred or inject
  controlled failures. Override `pushStep()`, `pushBranch()` or `pushQueuedResumeById()` to intercept the database relay. Ordinary direct recovery still uses `dispatch*`. Observe eager on-commit pushes with `Queue::fake()`.
- Bind `BuiltByBerry\LaravelSwarm\Runners\DurableRunRecorder` if you need to spy
  checkpoint writes; the service provider documents `makeWith` parameters.
- With `swarm.durable.parallel.max_concurrent_branches` set, held branches are
  released only after a finished branch's transaction really commits. Suites that
  wrap each test in a transaction that never commits (`RefreshDatabase`,
  `DatabaseTransactions`) will see capped fan-outs stall: leave the cap unset there
  (`<env name="SWARM_DURABLE_PARALLEL_MAX_CONCURRENT_BRANCHES" value=""/>` in
  `phpunit.xml`) or use `DatabaseMigrations`. See
  [Capping branch fan-out](durable-execution.md#capping-branch-fan-out).
- A signal sent to a paused run is accepted only outside a database transaction.
  Under `RefreshDatabase` or `DatabaseTransactions` every test runs inside one, so
  a paused run's signal is recorded and not accepted. Test paused-run signals with
  `DatabaseMigrations` or `DatabaseTruncation`. See
  [Signals While Paused](durable-waits-and-signals.md#signals-while-paused).

For the full collaborator graph, container singleton rules, and which types
must not be registered globally, read
[Durable Runtime Architecture](durable-runtime-architecture.md).

Webhook tests should sign the exact raw request body with
`hash_hmac('sha256', $timestamp.'.'.$body, $secret)` and assert unsigned
requests are rejected.

Streaming behavior and event types are documented in [Streaming](streaming.md).

Faked streams are lazy, so `assertStreamed()` records after the stream response
is iterated, returned from a controller response, or consumed by `broadcast()` /
`broadcastNow()`. `broadcastOnQueue()` records in the queued bucket, so use
`assertQueued()` for queued stream-broadcast jobs. There is intentionally no
separate broadcast assertion family.

## Asserting A Swarm Was Not Prompted

```php
ArticlePipeline::assertNeverPrompted();
ArticlePipeline::assertNeverQueued();
ArticlePipeline::assertNeverStreamed();
ArticlePipeline::assertNeverDispatchedDurably();
```

## Asserting Actor Binding

`SwarmFake` can assert that a dispatch carried an `Actor` bound via
`RunContext::withActor()`. Bare-string tasks and structured-array tasks
carry no actor — the assertion only sees actors on `RunContext` instances.

```php
use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

ArticlePipeline::fake();

$context = RunContext::fromTask('draft the post')
    ->withActor(new Actor(id: 'u-42', type: 'user'));

ArticlePipeline::make()->run($context);

ArticlePipeline::assertDispatchedWithActor(new Actor(id: 'u-42', type: 'user'));
ArticlePipeline::assertDispatchedWithActor('user:u-42');
ArticlePipeline::assertDispatchedWithActor(
    fn (Actor $actor): bool => $actor->type === 'user',
);
```

Use `assertDispatchedWithAnyActor()` when you only need to confirm that an
actor was bound, and `assertNeverDispatchedWithActor()` to assert the
opposite. All three helpers inspect every dispatch bucket (run, queue,
durable, stream).

If your application code uses `Context::add('swarm:actor', $actor)` instead
of an explicit `withActor()`, pass an explicit `RunContext` to the swarm
dispatch under test so the actor is visible to `SwarmFake`:

```php
Context::add('swarm:actor', $user);

ArticlePipeline::make()->run(
    RunContext::fromTask($task)->withActor($user),
);
```

The `Context` facade binding still flows to the real runner via
`DefaultActorResolver`; the explicit `withActor()` call is just the
SwarmFake-visible mirror.

## Testing Audit Extension Points

The four v0.4 audit extension contracts — `CapturePolicy`,
`SinkFailureHandler`, `SwarmAuditSigner`, and `ActorResolver` — are
invoked inside `SwarmRunner` and the audit dispatcher. `SwarmFake`
intentionally skips that code path for `prompt()` / `run()` / `queue()` /
`stream()` / `dispatchDurable()`, so the three patterns below cover what
the fake cannot observe directly.

### Use `SwarmFake` intercepts for the audit contracts (v0.7+)

`SwarmFake` ships intercept helpers for `CapturePolicy`,
`SinkFailureHandler`, `SwarmAuditSigner`, and — since v0.22 — the
`SwarmAuditSink` itself. Each helper swaps the container binding for the
corresponding contract to a recording decorator and returns a recorder you
can assert against. The decorators wrap an optional delegate, so existing
policy / handler / signer / sink logic still drives behavior — the recorder
only captures inputs, the routed decision, and the resulting payload.

`SwarmFake::interceptSwarmAuditSink()` is the ergonomic way to assert the
**audit trail a run emitted**, replacing a hand-rolled recording sink:

```php
use BuiltByBerry\LaravelSwarm\Testing\SwarmFake;

test('article pipeline emits the full audit chain', function () {
    $audit = SwarmFake::interceptSwarmAuditSink();

    ArticlePipeline::make()->run('draft a launch post');

    $audit->assertAuditChain(['run.started', 'step.started', 'step.completed', 'run.completed']);
    $audit->assertEmittedAudit('run.completed');
    $audit->assertStepCount(3);
    $audit->assertNotEmittedAudit('run.failed');
});
```

`assertAuditChain()` matches its categories as an ordered subsequence, so you
can assert the backbone without enumerating every step event. It works the
same for a single agent (`Swarm::agent($a)->prompt(...)`), an inline or
class-based multi-agent swarm, and queued runs.

Intercepts work during real (non-faked) swarm runs, since the
recording happens when the real audit dispatcher resolves the contract
from the container. `SwarmFake` itself never constructs or invokes the
dispatcher — installing an intercept only mutates the container
binding and flushes the `SwarmAuditDispatcher` singleton so the next
resolution picks up the recorder.

```php
use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Audit\SinkFailureDecision;
use BuiltByBerry\LaravelSwarm\Testing\SwarmFake;

test('article pipeline captures inputs and signs run.started', function () {
    $capturePolicy = SwarmFake::interceptCapturePolicy();
    $signer = SwarmFake::interceptSwarmAuditSigner(new MyEcdsaSigner);

    ArticlePipeline::make()->run('draft a launch post');

    $capturePolicy->assertCapturedDecision('inputs', CaptureDecision::Full);
    $signer->assertSigned('run.started');
});

test('article pipeline routes a flaky sink to the outbox', function () {
    // Bind a sink that fails the first emit.
    app()->instance(SwarmAuditSink::class, new FlakySink);

    $handler = SwarmFake::interceptSinkFailureHandler();

    ArticlePipeline::make()->run('task');

    $handler->assertSinkFailureRouted();
    $handler->assertSinkFailureRoutedAs(SinkFailureDecision::Swallow);
});
```

Each recorder exposes:

- `assertCaptured(string $category, ?callable $matcher = null)`,
  `assertCapturedDecision(string $category, CaptureDecision $decision)`,
  `assertCapturedWith(callable $matcher)`,
  `assertNeverCaptured(?string $category = null)` on
  `RecordingCapturePolicy`.
- `assertSinkFailureRouted(?callable $matcher = null)`,
  `assertSinkFailureRoutedAs(SinkFailureDecision $decision, ?string $category = null)`,
  `assertNeverSinkFailure(?string $category = null)` on
  `RecordingSinkFailureHandler`.
- `assertSigned(?string $category = null, ?callable $matcher = null)`,
  `assertNeverSigned(?string $category = null)` on
  `RecordingSwarmAuditSigner`.
- `assertAuditChain(array $categories)`,
  `assertEmittedAudit(string $category, ?callable $matcher = null)`,
  `assertNotEmittedAudit(string $category)`,
  `assertStepCount(int $expected)` on `RecordingSwarmAuditSink`.

All four recorders also expose `records()` and `recordsFor(string $category)`
for raw inspection when you need shape assertions richer than what the
helpers cover (`RecordingSwarmAuditSink` adds `categories()` and
`hasCategory()`).

The intercepts cover the dispatch-time signal: was the contract invoked,
with what category, and what did it decide. They do not replace the two
patterns below, which remain the right tool for unit-testing the contract
in isolation or for asserting on the fully enriched envelope a sink sees.
`ActorResolver` still has no dispatch-time intercept; cover it with the
patterns below or with `SwarmFake::assertDispatchedWithActor()` (see
[Asserting Actor Binding](#asserting-actor-binding)).

### Unit-test the contract directly

Custom implementations are plain PHP classes. Construct one with the
inputs you want to exercise and assert on the decision or output:

```php
use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

test('redacts outputs for unauthenticated runs', function () {
    $policy = new MyCapturePolicy;
    $context = RunContext::fromTask('task');

    expect($policy->outputs($context, actor: null))
        ->toBe(CaptureDecision::Redact);

    expect($policy->outputs($context, actor: new Actor(id: 'u-1', type: 'user')))
        ->toBe(CaptureDecision::Full);
});
```

This pattern works for all four contracts. Worked examples live in
`tests/Unit/Audit/` (`CapturePolicyTest`, `SinkFailureHandlerTest`,
`SwarmAuditSignerTest`, `DefaultActorResolverTest`).

### Inspect the enriched envelope a sink saw

When you need to assert on the fully enriched, signed-and-actor-bound
payload — beyond the category-level helpers above — use the same
`interceptSwarmAuditSink()` recorder and read the raw records:

```php
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use BuiltByBerry\LaravelSwarm\Testing\SwarmFake;

$audit = SwarmFake::interceptSwarmAuditSink();

ArticlePipeline::make()->run(
    RunContext::fromTask('task')->withActor('user:42'),
);

$audit->assertEmittedAudit(
    'run.started',
    fn (array $payload): bool => ($payload['metadata']['actor']['id'] ?? null) === '42',
);

// Or inspect the raw payloads directly:
expect($audit->recordsFor('run.started')[0]['metadata']['actor']['id'])->toBe('42');
```

Pass a delegate to `interceptSwarmAuditSink($realSink)` to keep a real sink
in the loop behind the recorder.

### Use `'halt'` failure policy to assert run-level halt behavior

When you want to verify that a signing or sink failure halts the run,
bind a sink that throws, set `swarm.audit.failure_policy=halt`, and
catch the `AuditSinkHaltedException`:

```php
use BuiltByBerry\LaravelSwarm\Exceptions\AuditSinkHaltedException;

config()->set('swarm.audit.failure_policy', 'halt');
app()->instance(SwarmAuditSink::class, new class implements SwarmAuditSink {
    public function emit(string $category, array $payload): void
    {
        throw new RuntimeException('sink down');
    }
});

expect(fn () => ArticlePipeline::make()->run('task'))
    ->toThrow(AuditSinkHaltedException::class);
```

See [Audit Evidence Contract](audit-evidence-contract.md) for the full
extension-point reference.

## Asserting Structured Input

Array assertions use subset matching, so you only need to assert on the keys
you care about:

```php
ArticlePipeline::make()->prompt([
    'draft_id' => 42,
    'mode' => 'outline',
    'topic' => 'Laravel queues',
]);

ArticlePipeline::assertPrompted(['draft_id' => 42]);
```

The same pattern works for `assertQueued()`, `assertStreamed()`, and
`assertDispatchedDurably()`.

## Using Callable Assertions

Use a callable when you need more control over the recorded task value:

```php
ArticlePipeline::assertPrompted(function ($task) {
    return is_array($task)
        && ($task['topic'] ?? null) === 'Laravel queues';
});
```

When the swarm was called with a string, the callback receives a string. When
it was called with an array or `RunContext`, the callback receives the original
structured value.

## Asserting Persisted Runs

When you want to verify real execution rather than fake interaction, use
`assertPersisted()`:

```php
$response = ArticlePipeline::make()->prompt([
    'draft_id' => 42,
    'topic' => 'Laravel queues',
]);

ArticlePipeline::assertPersisted($response->metadata['run_id'], 'completed');
ArticlePipeline::assertPersisted(['draft_id' => 42]);
```

Array assertions on `assertPersisted()` match against the persisted task/context
shape only:

- `input`
- `data`
- `metadata`

## Asserting Lifecycle Events

Use `assertEventFired()` when you want to verify that a swarm lifecycle event
was recorded during a test.

To activate the recorder in your test case, use the package's
`InteractsWithSwarmEvents` trait:

```php
use BuiltByBerry\LaravelSwarm\Testing\InteractsWithSwarmEvents;

class ArticlePipelineTest extends TestCase
{
    use InteractsWithSwarmEvents;
}
```

The recorder resets automatically between tests.

Once the trait is in place, assert lifecycle events after a real prompt:

```php
use BuiltByBerry\LaravelSwarm\Events\SwarmStarted;

ArticlePipeline::make()->prompt('Draft a blog outline about Laravel queues.');

ArticlePipeline::assertEventFired(SwarmStarted::class);
```

You may also pass a callback to inspect the event payload:

```php
ArticlePipeline::assertEventFired(
    SwarmStarted::class,
    fn ($event) => $event->executionMode === 'run',
);
```

Synchronous `prompt()` calls use the existing `run` execution mode value for
compatibility.

`assertEventFired()` is test-scoped and will fail with a clear message if the
recorder has not been activated.

## Choosing Between The Two Styles

Use fakes when you want to test how your application interacts with a swarm.

Use persisted and lifecycle assertions when you want to verify what a real
swarm execution produced.
