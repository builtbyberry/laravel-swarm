## Quick Setup With `swarm:install:durable`

For native provider activity, capture, storage, replay and attempt semantics, see
[provider-tool events](provider-tool-events.md).

The fastest way to wire a fresh Laravel app for durable execution is the
package's targeted sub-installer:

```bash
php artisan swarm:install:durable
```

`swarm:install:durable` is also dispatched automatically by the broader
[`swarm:install`](./getting-started.md) entry point — if you are setting
up the package for the first time, start there and let it offer the
durable wiring as one step in the full install. Use the targeted command
directly when you are adding durable execution to an application that
already has Laravel Swarm installed.

The command verifies that `swarm.persistence.driver` is `database`, confirms
the durable runtime tables (`swarm_durable_runs`, `swarm_durable_outbox`) have
been migrated (offering to run `php artisan migrate` if they have not),
appends the required scheduler block to `routes/console.php` (`swarm:relay`
every minute, `swarm:recover` every five minutes, `swarm:prune` daily) behind
an idempotency marker so re-runs are safe, inspects `QUEUE_CONNECTION` and
refuses on `sync` (use `--allow-sync-queue` for local experiments), and
prints copy-paste worker snippets for `queue:work`, Laravel Horizon, and
Forge/Supervisor.

Useful flags:

- `--queue=<name>` — override the queue name printed in the worker snippets
  (defaults to the configured `SWARM_DURABLE_QUEUE` or `swarm-durable`).
- `--migrate` / `--skip-migrate` — explicit yes/no for the migration step
  when running non-interactively (CI, container build).
- `--allow-sync-queue` — proceed even when `QUEUE_CONNECTION=sync`. Local
  iteration only; never for production.

What this command does **not** do, by design: install Horizon
(`composer require laravel/horizon`), edit `config/queue.php`, or spawn
worker processes. Those remain explicit operator decisions.

The step-by-step walkthrough below is the same plumbing the installer
performs — read it when you want to understand the operational contract,
or follow it when you are wiring durable execution into an app the
installer cannot touch.

## Your First Durable Swarm

This section walks through the minimum setup to dispatch and monitor a durable
swarm. Read it before diving into the deeper sections below — it gives you the
full happy path in one place.

### 1. Dispatch the swarm

```php
$response = ReportGenerationSwarm::make()
    ->dispatchDurable('Generate Q4 financial report for ACME Corp');

$runId = $response->runId;
```

`dispatchDurable()` returns immediately. It registers a durable run in the
database, writes the first step to the outbox, and gives you back a run ID. The
swarm itself runs in the background through your queue worker — you do not wait
for it here.

### 2. Store the run ID

Persist `$runId` to your database or session now. It is the only handle you
have for checking status, pausing, cancelling, or retrieving output later. If
you lose it, the run continues unaffected but becomes harder to track.

```php
$report = Report::create([
    'user_id' => auth()->id(),
    'swarm_run_id' => $runId,
    'status' => 'pending',
]);
```

### 3. Schedule the relay

The relay drains the durable outbox so each completed checkpoint dispatches its
next queue job. Without it, the swarm starts but never advances past the first
step.

```php
// routes/console.php
Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

This is required — not optional. A durable run stalls permanently if the relay
is not running. See [Timeouts And Database Requirements](#timeouts-and-database-requirements)
for the full relay reference, including how to recover from a queue outage.

By default each step waits for the next relay run before it is queued, so steps
start at most once per relay interval. For real-time workflows, turn on
[eager dispatch](#eager-dispatch) rather than scheduling the relay more often.
Eager dispatch shortens step and branch latency on connections that eagerly
push them. With `sync`, `deferred`, or a failover path that can reach either
before a terminal member, relay cadence governs delivery. Queued hierarchical
join resumes also wait for the relay.

Instead of the schedule entry, the relay can run as one long-lived process under a
supervisor: `php artisan swarm:relay --daemon`. Use one or the other for a lane,
not both. See [Daemon relay](maintenance.md#daemon-relay).

### 4. Schedule recovery

The recovery command finds runs whose queue workers died after checkpointing but
before dispatching the next job — a narrow but real crash window. Schedule it
frequently so a stranded run is caught within minutes, not hours.

```php
Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

Both commands also own finite atomic leases, covering manual and supervisor
invocation (`swarm:relay` takes one per outbox lane, held only while that lane
drains a batch). Size the lease above the worst-case recovery sweep and relay
drain batch and use a shared store on multiple hosts; see [Command overlap leases](maintenance.md#command-overlap-leases).

See [Pause, Resume, Cancel, And Recover](#pause-resume-cancel-and-recover) for
what recovery covers and how it handles durable parallel branches.

### 5. Listen for completion

Durable runs are event-driven. Register a listener for `SwarmCompleted` to act
on the result — send a notification, update a database record, or kick off a
downstream job.

```php
// In EventServiceProvider
use BuiltByBerry\LaravelSwarm\Events\SwarmCompleted;

protected $listen = [
    SwarmCompleted::class => [SendReportNotification::class],
];
```

You can also listen to `SwarmFailed` to handle the failure path. Durable response
`then()` / `catch()` methods are
[opt-in terminal callbacks](error-handling.md#terminal-workflow-callbacks), default
off and enabled with `swarm.callbacks.enabled` when using the database persistence
driver. Lifecycle events remain the always-on, guaranteed path.

That is the full happy path. The rest of this document covers the mechanics,
operational surface, and production requirements in depth.

---

# Durable Execution

Use `dispatchDurable()` when a swarm needs checkpointed execution instead of a
single long-running queue job.

Durable execution is Swarm-native checkpointing at agent-step boundaries. It is
not deterministic workflow replay and does not introduce generator/yield
workflow syntax.

`queue()` remains the lightweight background mode. One queued job runs the
whole swarm.

`dispatchDurable()` is different. Laravel Swarm persists durable runtime state
and advances one step per job.

## Choosing Between `queue()` And `dispatchDurable()`

Use `queue()` when the swarm is short-lived and one job is still a comfortable
fit for your workers and queue visibility settings.

For **hierarchical** swarms only, you can opt into `swarm.queue.hierarchical_parallel.coordination = multi_worker` (or `#[QueuedHierarchicalParallelCoordination]`) so **parallel route nodes** fan out to separate queue jobs while sequential segments still run in `InvokeSwarm` / `ResumeQueuedHierarchicalSwarm` segments—without checkpointing every routed step like full `dispatchDurable()`. That path reuses durable branch tables, leases, join, cancel, and `swarm:recover`; lifecycle events keep `execution_mode: queue`. It requires database-backed persistence.

Use `dispatchDurable()` when the workflow is long-running, production-critical,
or more expensive to replay from the beginning:

```php
use App\Ai\Swarms\ArticlePipeline;

$response = ArticlePipeline::make()->dispatchDurable([
    'topic' => 'Laravel queues',
    'audience' => 'intermediate developers',
    'goal' => 'blog outline',
]);

$response->runId;
```

Durable execution supports sequential, parallel, and hierarchical swarms.

For hierarchical swarms, the coordinator runs first and returns the route plan.
Laravel Swarm validates and persists that plan, then advances one routed worker
node per durable job. Hierarchical parallel groups create durable branch jobs
with independent leases, then join before continuing to the next route node.
Top-level parallel swarms use the same branch runtime and join into the same
combined output shape as synchronous `prompt()`.

### Runtime architecture and code map

`DurableSwarmManager` is the **application-facing facade** for operator actions,
signals, waits, inspection, and the queue jobs that call `advance()` /
`advanceBranch()`. The heavy lifting lives in focused classes under
`src/Runners/Durable/`, constructed together by `DurableManagerCollaboratorFactory`
so a single run shares one `DurableRunContext` and consistent capture behavior.

For a full collaborator table, container lifetime rules, job dispatch flow, test
patterns, and upgrade notes for removed manager methods, read
[Durable Runtime Architecture](durable-runtime-architecture.md).

Durable parallel branch failures are configurable with
`swarm.durable.parallel.failure_policy` or the
`#[DurableParallelFailurePolicy]` attribute. The default is `collect_failures`,
which waits for all dispatched branches to reach a terminal state before
failing the parent run with branch diagnostics. Applications can opt into
`fail_run` or `partial_success` when that better matches the workflow.

```php
use BuiltByBerry\LaravelSwarm\Attributes\DurableParallelFailurePolicy;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\DurableParallelFailurePolicy as FailurePolicy;

#[DurableParallelFailurePolicy(FailurePolicy::PartialSuccess)]
class ResearchSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [
            //
        ];
    }
}
```

Durable response `then()` / `catch()` methods are
[opt-in terminal callbacks](error-handling.md#terminal-workflow-callbacks), default
off and enabled with `swarm.callbacks.enabled` when using the database persistence
driver. `SwarmCompleted` and `SwarmFailed` remain the always-on, guaranteed path.

`dispatchDurable()` still follows Laravel's pending-dispatch lifecycle. In
Tinker or other manual testing, holding onto the response keeps the first job
pending until the response object is released:

```php
$response = ArticlePipeline::make()->dispatchDurable([
    'topic' => 'Atomic lease test',
]);

$runId = $response->runId;

unset($response);
gc_collect_cycles();
```

## How Durable Runs Advance

Laravel Swarm persists durable execution state in the database and dispatches
one job for each durable step.

Each durable step job:

- acquires a database lease for the run
- reloads the persisted run context
- executes the next sequential agent or hierarchical routed worker
- checkpoints the updated context, artifacts, history, and durable cursor
- dispatches the next step job, or marks the run complete

That gives retries and recovery a clear boundary. A retry re-runs the current
step. It does not replay the whole workflow.

A step's output becomes the next step's input only when its checkpoint commits. A
step that finished but was not checkpointed, because the run was paused while it ran,
its worker died, or a later error led to a retry, runs again with the input it had. Its
first output is discarded; the tokens it used still count in a sequential run's total.
`SwarmStepCompleted` is dispatched before the checkpoint, so a synchronous listener that
reads `ContextStore` sees the context from before the step.

## Durable Per-Node Streaming

By default a durable step calls the agent's `prompt()` and records one response per
node. A swarm can instead **stream each node's events into the append-only causal
log** by declaring `#[DurableStreaming]` on the swarm class:

```php
use BuiltByBerry\LaravelSwarm\Attributes\DurableStreaming;
use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;

#[Topology(TopologyEnum::Sequential)]
#[DurableStreaming]
class ClaimsReviewSwarm implements Swarm { /* … */ }
```

This gives operators a live, replay-safe signal from a durable run. A node that
crashes mid-stream and re-executes on resume retracts its prior attempt with a
`node_reexecuted` void-edge before re-emitting, so a clean fold of the log shows
exactly one attempt per node. Requires the **database** persistence driver (the
causal log lives in `swarm_stream_events`); dispatch fails loud otherwise.

The opt-in is **resolved once and pinned onto the durable run row at run-start**, so
a run streams (or does not) for its whole life — adding or removing the attribute in
a deploy never changes an in-flight run. A bare `#[DurableStreaming]` opts in;
`#[DurableStreaming(false)]` explicitly opts out (e.g. to override a base class).
A swarm without the attribute never writes a stream event.

**Operator kill-switch.** Set `SWARM_DURABLE_STREAMING_ENABLED=false`
(`swarm.durable.streaming_enabled`, default `true`) to stop the per-event causal-log
write load fleet-wide at runtime without a redeploy — e.g. when `swarm_stream_events`
is hot. It gates only emission: opted-in runs fall back to the blocking `prompt()`
path, but every crashed attempt is still retracted and every committed node still
sealed, so the log stays consistent. Flipping it mid-run is safe.

Scope: sequential and parallel durable runs in v0.15.0. Parallel covers both
top-level `Topology::Parallel` branches and hierarchical fan-out branches (and so
queue-hierarchical-parallel, whose branches run through the same advancer); each
branch streams under its own node id — a fan-out branch's real node id, or, for a
top-level parallel branch, its stable `branch_id` (e.g. `parallel:2`) — and under
its own branch attempt epoch, so a branch that crashes and resumes retracts only its
own prior attempt and never a committed sibling. Seal-on-join is by topology: a
**hierarchical** fan-out's branch generation is sealed at the parent's post-join
checkpoint (never at branch commit), or, when the join completes the run, by the
seal written at completion, so its events graduate and compact. The final node of
a sequential or hierarchical run is sealed the same way when the run completes. A queued
`multi_worker` hierarchical run has no step checkpoints between joins, so all of its
fan-out generations are sealed together when the run completes. A
**top-level `Topology::Parallel`** run instead converges by completing the run with no
seal after the join or at completion, so its streamed branch events are **never sealed** — they are
retained-but-uncompacted in `swarm_stream_events` and expire with the rest of the run
at its data TTL (`swarm.context.ttl`) rather than graduating to cold storage. This is
deliberate: a top-level parallel run has no subsequent node to fence, so there is no
on-join seal point; size `swarm_stream_events` retention with that in mind for
high-fan-out top-level parallel streaming. Hierarchical main-walk node streaming
follows. Applying `#[DurableStreaming]` to a topology that does not yet stream **fails
loud at dispatch** — it never silently pins the opt-in and no-ops. Non-durable
(`run()`/`queue()`) execution is unaffected.


### Batched causal-log writes

By default every streamed event is its own `INSERT` into `swarm_stream_events`,
written the moment it is emitted. A token stream therefore costs one write per
delta. Set `SWARM_DURABLE_STREAM_BATCHING=true`
(`swarm.durable.stream_batching.enabled`, default `false`) to write text,
reasoning and tool-input deltas in batches instead, one multi-row `INSERT` per batch. Try this
before reaching for the kill switch when the table is hot.

Batching changes **when** a reader of `swarm_stream_events` (such as
`SwarmHistory::replay()` or a `CausalLogView`) can see an event. It does not change
what is written or in what order. With batching on, for each node attempt:

- **The first event is written at once**, so a reader always sees a node start.
- **Every event that is not a delta is written at once**: a node opening or
  closing, a tool call or result, a tool input's start or error, a text or reasoning end, a citation, a
  provider-tool event. It goes out in the same `INSERT` as the deltas held before
  it, so order is unchanged.
- **Text, reasoning and tool-input deltas are held**, then written together when any of these
  happens first:
  - `max_events` deltas are held (default 50, at most 100);
  - a delta arrives while the oldest held delta is `max_age_ms` old (default 250).
    The arriving delta is written with them;
  - the node's step succeeds: its stream has finished and its guardrails passed.
- **No `INSERT` carries more than `max_bytes` of encoded payload** (default
  256 KiB). When the next event would take it past that, the held deltas are
  written first. A single event larger than `max_bytes` is written on its own.
- **Everything a node attempt emitted is written before that node's seal
  barrier**, and a branch's events before the branch is marked completed.

The age limit is checked **when an event arrives**. There is no timer, so it
limits how much emission time one batch spans, not how long a reader waits. If a
provider goes quiet mid-text, the deltas it already sent wait until its next
event or the end of the node. During that pause a reader can see up to
`max_age_ms` of emitted text (at most `max_events` deltas) less than the provider
has sent. Tool calls and other structural events are never held, so long tool
runs do not hide text emitted before them.

If a node attempt fails, including a guardrail rejecting its output, any deltas
it was still holding are dropped, exactly as when the worker process dies. What was already written stays retractable: the
resumed attempt voids it with a `node_reexecuted` edge, as it does without
batching.

Batching settings are read once per node attempt, so changing them, or the kill
switch, affects the next attempt and never the one in flight. A worker reads them
from its booted configuration: after changing the environment, rebuild the config
cache and restart workers (`php artisan config:cache` then `php artisan
queue:restart`) for the change to reach them. Turning batching
off returns to one `INSERT` per event, exactly as before. Batching does not
change the table, the seal barriers, compaction or the cold archive.

Two database limits apply to durable streaming, with or without batching:

- **On PostgreSQL, keep the `swarm_stream_events` id sequence at `CACHE 1`**,
  the default. Compaction moves every row whose id is below a seal barrier to
  the cold archive, so it relies on ids rising across connections in the order
  rows are written. A sequence with a larger cache hands each connection its
  own block of ids, and a node's row can then get an id below a barrier written
  after it.
- **A node attempt keeps the table and the connection it resolved when it
  started, but not that connection's session state.** If your tenancy switches
  tenants by changing session state on a shared connection (a PostgreSQL
  `search_path`, for example), do not switch it during a durable step: the
  attempt's remaining rows would be written under the new tenant's state.

## Durable Hierarchical Parallel Flow

A hierarchical durable run can contain route-plan `parallel` nodes. Those
parallel nodes do not run inside one parent job. Laravel Swarm turns each branch
worker into a durable branch job with its own lease.

The flow is:

1. the coordinator runs as the first durable step
2. Laravel Swarm validates and persists the route plan and route cursor
3. a parallel node creates branch runtime rows for each branch worker
4. branch jobs run independently and checkpoint output, usage, attempts,
   failure details, and queue routing
5. the parent durable run enters `waiting` while branch rows are active
6. when every branch row is terminal, the parent is released to the join step
7. the next routed worker receives branch outputs through `with_outputs`
8. the route continues until a finish node completes the run

That waiting parent is active operational state, not a terminal run. Pause and
cancel operate immediately at this branch boundary. Pausing prevents the join
from dispatching while allowing already-running branch provider calls to finish.
Resuming redispatches pending or stale branches, or releases the parent to the
join when every branch is already terminal. Cancelling marks non-terminal branch
rows cancelled so stale branch workers become inert when they checkpoint.

Recovery also understands this boundary. If a branch checkpoints successfully
but the worker exits before dispatching the parent join, `swarm:recover` can
release the waiting parent once every branch row is terminal.

A parent at this boundary that also has an open wait (an application `wait()`,
or a child swarm's wait) is not released to its join until every wait is closed:
branch completion, resume and `swarm:recover` all leave it `waiting`, and
recovery does not select it. When the last wait closes, by signal, by timeout or
by the child finishing, the join is released if the branches are done, or by the
last branch to finish otherwise; if that hand-off cannot run (for example the
attempt after the closer's commit fails), `swarm:recover` releases the join on a
later sweep. A wait that is never signalled and has no timeout keeps the run
`waiting` at its join; `php artisan swarm:inspect <run-id> --json` shows it. There are two exceptions. A failed or cancelled
[required child](durable-child-swarms.md#requiring-a-child-swarm) fails the parent at
once, open wait or not, and recovery does so if that job is lost. The other is
`fail_run`: no join is released past a branch that fails. On a store that implements
`Contracts\ReleasesWaitingRunForFailure`, as the bundled `DatabaseDurableRunStore`
does, the failure fails the parent at once, open wait or not. A custom or
decorating store without it falls back: the parent is not failed while a wait is
open, and a later `swarm:recover` sweep fails it once its waits have closed. See
[Upgrading](../UPGRADING.md#a-branch-join-waits-for-open-waits). Either way, if
the failing worker dies before failing the parent, `swarm:recover` fails it (once
all open waits have closed). See
[Durable Waits And Signals](durable-waits-and-signals.md#edge-cases).

A `queue()` `multi_worker` hierarchical run is continued only by its own resume
job: an ordinary advance job delivered for one is ignored and logged. Before this
rule, closing such a run's last wait at its boundary left it `pending` with an
ordinary step job, and the run was stranded once that job was lost.
`swarm:recover` puts a run in that shape back at its boundary once it has been
quiet past `swarm.durable.recovery.grace_seconds`, then releases or fails its join
as above. See [Upgrading](../UPGRADING.md#rolling-out-the-open-wait-join-rule).

Active route plans and branch outputs can contain worker prompts and
intermediate outputs. Treat durable runtime tables as sensitive operational
storage and keep capture settings and retention windows aligned with the data
being processed.

See [Durable Hierarchical Approval](../examples/durable-hierarchical-approval/README.md)
for a copy-paste example with a coordinator, two branch reviewers, and a join
summarizer.

### Capping branch fan-out

By default every branch of a parallel node is dispatched the moment the parent
reaches it, so a wide fan-out lands on the queue — and on your provider — as one
burst. `swarm.durable.parallel.max_concurrent_branches`
(`SWARM_DURABLE_PARALLEL_MAX_CONCURRENT_BRANCHES`) caps that:

```env
SWARM_DURABLE_PARALLEL_MAX_CONCURRENT_BRANCHES=4
```

It is off by default (`null`, unlimited). With it set to `N`:

- the first `N` branches are dispatched at the fan-out, and the rest are written
  as **held** outbox rows;
- each time a branch finishes — completes, or fails for good — one held branch is
  released into its slot, on the relay or by eager dispatch, whichever applies;
- so at most `N` branches of the fan-out are **in flight**: admitted and not yet
  finished. A branch waiting for its retry still holds its slot.

Every branch row is still recorded at the fan-out, so the parent waits for all of
them at the join exactly as before. The cap governs concurrency only: the
configured failure policy (`collect_failures`, `partial_success`, `fail_run`)
decides the outcome the same way it does uncapped. Held branches are never
released by the clock — not at the run's deadline either — only into a free slot.
No job can run a held branch: a stray or duplicate job for one is refused before
its agent starts.

**Sizing.** The cap is per fan-out, not global: two capped runs can each have `N`
branches in flight. What it does is stop one wide fan-out from taking every
branch-queue worker and from dumping all its branches on the queue at once.
Choose `N` below the workers serving the branch queue
(`swarm.durable.parallel.queue.*`) so other runs keep capacity. A limit across all
runs — a provider's rate limit, for example — comes from the number of branch-queue
workers or queue rate-limiting middleware, not from this key.

Size the run timeout for the stretched fan-out: a capped fan-out takes roughly
`ceil(branches / N)` times its slowest branch. The run's deadline (`timeout_at`) is
fixed when it starts and the cap does not extend it; a run that passes its deadline
mid-fan-out still runs its remaining branches, then fails as timed out at the join.

**Cost.** With the cap unset, each branch pays two indexed reads of the run's held
rows and takes no lock. With it set, each lease and each release reads the run's held
rows (linear in how many are held), and each release takes a short lock on the run
row — about 10% more queries per branch in the package's own measurements.

**What it does not cap.** Only step-durable hierarchical fan-outs (dynamic and
static hierarchical). Top-level `parallel` durable runs, `queue()`
`multi_worker` coordination, and the streaming branch cap
(`SWARM_PARALLEL_STREAMING_MAX_BRANCHES`) are unaffected.

**Requirements.**

- The bundled database run store and outbox, on the same database connection as
  the durable runtime. A cap with a custom `DurableRunStore` or `DurableOutbox`
  binding is rejected when a durable run starts. A value that is not a positive
  integer is rejected there too.
- `swarm:recover` scheduled. Releasing happens after a finished branch commits; if
  a worker dies in between, `swarm:recover` releases the held branches into the
  free slots (never past the cap — this sweep visits every run holding branches and
  is not bounded by `--limit`). Without it, a capped run can wait until another of
  its branches finishes.
- A real commit. Held branches are released only after the finished branch's
  transaction commits. Test suites that wrap each test in a transaction that never
  commits (`RefreshDatabase`, `DatabaseTransactions`) will see capped fan-outs stall:
  leave the cap unset in those suites (for example
  `<env name="SWARM_DURABLE_PARALLEL_MAX_CONCURRENT_BRANCHES" value=""/>` in
  `phpunit.xml`) or use `DatabaseMigrations`. See [Testing](testing.md).

**Operating it.** `swarm:health --durable` shows a **Held branches** line (count,
runs, oldest). Held rows are not relay work, so they never count toward the
**Outbox relay** pending or aging warning. `swarm:recover` reports the runs whose
held branches it released together with the runs it redispatched, in its output and
in the `command.recover` audit event's `recovered_run_ids`.

**If the configuration changes under running runs.** Two cases behave differently:

- *The value becomes invalid* (say, `0`). Capped runs are not failed. Every release
  fails and is reported as *Durable branch admission failed to reconcile run […]*,
  so held branches stay held, and the next fan-out's step job fails with the
  configuration error and is retried by the queue and `swarm:recover`. Nothing is
  lost: correct the value or unset it, then run `swarm:recover`, which releases the
  held branches and lets the stalled fan-outs proceed.
- *The persistence becomes unsupported* (a custom `DurableRunStore` or
  `DurableOutbox` binding, or a different connection). Admission switches off
  without an error: held branches are no longer released, refused or excluded from
  recovery, so after its grace period `swarm:recover` redispatches them like any
  other pending branch — without the cap — and new capped fan-outs fail. Unsetting
  the cap does not undo this; restore the bundled bindings on one connection. Their
  held outbox rows stay behind in the bundled table until the run is pruned.

**Turning it on, and rolling back.**

- Set the cap only after every worker and the `swarm:recover` scheduler run this
  version. Older workers neither release held branches nor refuse to run them, and
  older `swarm:recover` runs them after its grace period, without the cap.
- Turning the cap off (`null`) is safe at any time on this version: the next
  release — when a branch finishes, on resume, or from `swarm:recover` — releases
  everything held.
- Before rolling back to a version without the cap, drain held branches: set the
  cap to `null`, resume or cancel any paused capped runs (a paused run releases
  nothing), run `swarm:recover`, and confirm `swarm:health --durable` shows none
  held.
- If you already rolled back without draining, older `swarm:recover` runs the held
  branches after its grace period, uncapped, but their outbox rows stay behind and
  older `swarm:health` and `swarm:recover` will report them as aging relay backlog.
  Release them by hand — use your configured outbox table
  (`swarm.tables.durable_outbox`) and run the statement in the same session time
  zone as the application's database connection (UTC by default):

  ```sql
  -- MySQL
  UPDATE swarm_durable_outbox
     SET available_at = UTC_TIMESTAMP()
   WHERE dispatch_type = 'branch' AND available_at = '2038-01-01 00:00:00';

  -- PostgreSQL
  UPDATE swarm_durable_outbox
     SET available_at = (now() AT TIME ZONE 'UTC')
   WHERE dispatch_type = 'branch' AND available_at = '2038-01-01 00:00:00';
  ```

  The relay then dispatches them, uncapped.

## Operational State

Durable runs persist neutral operational state in the database so applications
can build run inspectors, operator dashboards, and recovery tools without
depending only on terminal history rows.

For hierarchical durable runs, Laravel Swarm stores the route cursor, route
start node, current node, and completed node IDs on `swarm_durable_runs`, keeps
the validated route plan and run-level failure / retry policy in
`swarm_durable_run_state`, and stores per-node snapshots in
`swarm_durable_node_states` so the hot durable row stays narrow for lease and
scheduler updates. While a run is active, the validated route plan enables
recovery to continue the route. Active route plans can contain worker prompts and
should be treated as sensitive operational storage.

When a hierarchical durable run completes, fails, or is cancelled, Laravel
Swarm replaces the raw route plan with an inspection-safe projection. The
terminal projection keeps route topology such as node IDs, node type, worker
agent, selected dependencies, branch IDs, next pointers, and finish
`output_from`, but removes worker prompts, literal finish output, and node
metadata.

For durable parallel work, branch runtime rows track branch IDs, parent node IDs,
agent classes, inputs, outputs, failures, queue routing, attempts, and
branch-specific leases. The parent durable run waits while branches are active
and only advances the join after all branch rows are terminally accounted for.
That waiting state is a durable branch boundary: recovery can release it to the
join step after terminal branch checkpoints, and pause, resume, or cancel can
operate without an active parent step job.

For all durable runs, the main durable row tracks execution mode, attempts,
lease timestamps, recovery counters, pause/resume/cancel timestamps, and
timeout state; run-level failure metadata and retry policy live in
`swarm_durable_run_state` and are merged into `DurableRunStore::find()` for
inspection.

`SwarmHistory` remains the stable inspection API for run history, output,
steps, usage, timing, and terminal failure details. The durable runtime record
is the database-backed operational surface for current execution state.

Intermediate durable node outputs and branch outputs are still treated as
runtime payloads. Laravel Swarm deletes durable node-output rows when a
hierarchical durable run completes, fails, or is cancelled. Terminal history,
context, and durable failure metadata follow the normal capture and redaction
settings.

An immediate cancel writes the terminal context and history from the run's
latest committed context, read with a locking read once the run row is
cancelled, so a cancel inside an older application transaction cannot erase
what a fan-out committed since. An immediate pause publishes its paused history
from that same latest context.

## Operational query contract

This section is the **supported durable operational query surface** for
high-volume operators and integrators. It describes which fields are safe
predicates, which tables participate, how first-party commands and Pulse behave,
and what stays intentionally out of contract.

### Database persistence only

**Cache-backed persistence (`swarm.persistence.driver = cache`) is out of this
contract.** Durable execution itself requires database-backed stores; there is
no durable runtime table in cache mode. Any monitoring, recovery automation, or
dashboard that assumes queryable durable rows **must** use the `database`
driver. See [Maintenance](maintenance.md) for persistence driver notes.

### Package-maintained operational surfaces

These entry points are part of the contract: they resolve durable state through
`DurableRunStore` / `DatabaseDurableRunStore` and do **not** use broad JSON-path
`WHERE` clauses on checkpoint payloads.

| Surface | Query / data path | Primary tables / columns |
| --- | --- | --- |
| `swarm:recover` | `DurableRecoveryCoordinator` → `recoverable`, `recoverableBranches`, `dueRetries`, `dueRetryBranches`, `strandedQueuedHierarchicalJoins` (bundled store only), `recoverableWaitingJoins`, `recoverableTimedOutWaits`, `endedChildRunCandidates` (bundled store only), `waitingOnFailedRequiredChild` (bundled store only; reads the metadata of closed child waits of waiting runs for the `child_required` mark, in PHP), `parentsWaitingOnTerminalChildren`, `undispatchedChildRunCandidates` then locked reads of each child (bundled store; others use `undispatchedChildRuns`) | Typed columns on `swarm_durable_runs`, `swarm_durable_branches`, `swarm_durable_child_runs`, joins to `swarm_durable_waits`; `recovery_input` of each child recovered |
| `swarm:inspect`, `swarm:progress` | `DurableSwarmManager::inspect` → `find`, `labels`, `details`, `waits`, `signals`, `progress`, `childRuns`, `branchesFor` | Main row + satellite tables keyed by `run_id` |
| `swarm:pause` / `resume` / `cancel` | lifecycle controllers → `DurableRunStore` mutations | Typed status / lease / pause columns |
| `swarm:health --durable` | store readiness probe | Connection to configured durable tables |
| `swarm:prune` | category pruning over configured `swarm.tables.*` roles | All durable family tables (bounded batches) |
| Pulse `SwarmRuns` / `SwarmStepDurations` (companion package, v0.17.1+) | **Event-driven** aggregates on `SwarmCompleted`, `SwarmFailed`, `SwarmStepCompleted` | Laravel Pulse tables only — **no** direct durable SQL |

`swarm:status` and `swarm:history` read **run history** (`RunHistoryStore` /
`swarm_run_histories`), not durable tables. Treat history as the listing API for
terminal and step-captured runs; join to durable rows only when you need live
runtime fields for a known `run_id`.

### Supported predicates (typed and indexed)

Filter and sort list views using **typed columns** on `swarm_durable_runs` and
**satellite tables** (labels, waits, signals, progress, child runs, branches,
`swarm_durable_run_state` keys you join on, `swarm_durable_node_states` by
`node_id`). **Do not** use SQL predicates on JSON paths across large result sets.

**Approved filter shapes:** equality on `run_id`, `swarm_class`, `status`,
`topology`, `coordination_profile`, `execution_mode`; range or ordering on
`created_at`, `updated_at`, `finished_at`, `leased_until`, `next_retry_at`,
`wait_timeout_at`, `timeout_at`; `IN` / `whereIn` on small bounded status sets;
label lookups via `swarm_durable_labels` (`key` + typed `value_*` columns). Load
checkpoint JSON **after** narrowing to a small row set (detail hydration), not
as the primary `WHERE` across the fleet.

**Identity and classification:** `run_id`, `swarm_class`, `topology`,
`execution_mode`, `coordination_profile`

**Lifecycle:** `status`, `finished_at`, `created_at`, `updated_at`

**Steps and hierarchy:** `next_step_index`, `current_step_index`, `total_steps`,
`current_node_id`, `route_start_node_id`, `parent_run_id`

**Leases and retries:** `leased_until`, `lease_acquired_at`, `execution_token`,
`attempts`, `next_retry_at`, `retry_attempt`, `recovery_count`, `last_recovered_at`

**Timeouts and waits:** `timeout_at`, `step_timeout_seconds`, `timed_out_at`,
`wait_reason`, `waiting_since`, `wait_timeout_at`, `last_progress_at`

**Queue routing:** `queue_connection`, `queue_name`

**Pause and cancel:** `pause_requested_at`, `paused_at`, `resumed_at`,
`cancel_requested_at`, `cancelled_at`

**Labels:** `swarm_durable_labels` keyed by `run_id`, filter on `key` and typed
value columns (`value_string`, `value_integer`, `value_float`, `value_boolean`,
`value_type`). Prefer `DurableRunStore::runIdsForLabels()` for package-aligned
label resolution.

**Satellite operational rows:** `swarm_durable_waits`, `swarm_durable_signals`,
`swarm_durable_progress`, `swarm_durable_child_runs`, `swarm_durable_branches`,
`swarm_durable_details` (KV details), webhook idempotency — each has typed
status / name / timestamp columns suitable for predicates; keep JSON `metadata`
/ `outcome` / `progress` blobs for post-filter hydration unless you add an
**application-owned projection** (below).

### Non-queryable checkpoint JSON

The following remain **checkpoint / inspection payload**, not fleet-wide
predicates:

- `swarm_durable_run_state`: `route_plan`, `failure`, `retry_policy`
- `swarm_durable_node_states.state` per `node_id`
- `swarm_durable_runs.route_cursor`, `completed_node_ids` (JSON on the main row
  for routing joins — still avoid `WHERE` JSON-path scans; narrow by typed
  columns first)

Laravel Swarm's recovery, retry, and join helpers query only typed fields.

### Indexes the package relies on

Recovery and waiting-join scans use composite indexes on `swarm_durable_runs` and
`swarm_durable_branches` (see migration
`2026_04_24_000011_add_recovery_indexes_to_swarm_durable_tables.php`:
`swarm_durable_runs_recovery_idx`, `swarm_durable_runs_waiting_join_idx`,
`swarm_durable_branches_recovery_idx`). When adding custom reporting queries,
ensure predicates remain compatible with these indexes or add **your own**
covering indexes in application migrations.

### Pulse and the contract

The [Pulse companion package](pulse.md)'s recorders aggregate **lifecycle
events**, not durable SQL. They remain aligned with the contract because keys
are derived from typed event properties (`swarmClass`, `topology`, `status`,
`durationMs`). If you extend Pulse cards, keep the same rule: derive
aggregates from events or from **typed** durable columns — never from
JSON-path filters across durable tables.

### Application-owned projections

When you need tenant dashboards, analytics, or ad hoc filters that checkpoint
JSON cannot support at scale, **project** into an application-owned table using
swarm lifecycle events. Example pattern:

1. Create an `app_swarm_run_projections` (or similarly named) migration in your
   application with columns you control (`run_id` unique, `swarm_class`,
   `tenant_id`, `current_status`, `last_step_at`, denormalized counters, etc.)
   and the indexes your dashboards require.
2. Listen to `BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted` and
   `BuiltByBerry\LaravelSwarm\Events\SwarmCompleted` (and optionally
   `SwarmFailed`) in your application: upsert projection rows by `run_id`.
   Use `ShouldQueue` listeners if writes must not block swarm completion.
3. Treat projection writes as **at-least-once**: use `updateOrInsert` on
   `run_id` + step index (or a monotonic `step_sequence` you own) so replays are
   idempotent.
4. Own **retention and PII** on projection tables separately from Swarm prune;
   Swarm prune does not delete app tables.

The snippet below uses an **application-owned** model name for illustration only;
the package does not publish `SwarmRunProjection` or a migrations stub for it.

```php
namespace App\Listeners;

use App\Models\SwarmRunProjection;
use BuiltByBerry\LaravelSwarm\Events\SwarmCompleted;
use BuiltByBerry\LaravelSwarm\Events\SwarmStepCompleted;
use Illuminate\Contracts\Queue\ShouldQueue;

class ProjectSwarmRunToAnalyticsTable implements ShouldQueue
{
    public function handle(SwarmStepCompleted|SwarmCompleted $event): void
    {
        SwarmRunProjection::query()->updateOrInsert(
            ['run_id' => $event->runId],
            [
                'swarm_class' => $event->swarmClass,
                'topology' => $event->topology,
                'execution_mode' => $event->executionMode,
                'last_event_at' => now(),
                'last_step_index' => $event instanceof SwarmStepCompleted ? $event->index : null,
                'terminal_output' => $event instanceof SwarmCompleted ? $event->output : null,
            ],
        );
    }
}
```

Register the listener in your application `EventServiceProvider` (or Laravel
11+ `AppServiceProvider` using `Event::listen`). **Redaction:** projection code
runs in your app — respect `swarm.capture.*` and your own data policies; do not
copy sensitive prompts into analytics tables unless required.

### Anti-patterns

- `whereJsonContains` / `JSON_EXTRACT` / `json_extract` predicates across
  `swarm_durable_*` for fleet list views
- Full-table scans of `swarm_durable_run_state.route_plan` for reporting
- Calling `inspect()` per row in a high-volume list (hydrate details only after
  narrowing by typed predicates or history)

### CI static guard (non-exhaustive)

`tests/Unit/DurableOperationalQueryContractStaticTest` scans only
`src/Persistence/`, `src/Commands/`, and `src/Runners/` and fails
the build if `whereJson*`, `JSON_EXTRACT`, or `json_extract(` appears in those
trees. Under **`src/Persistence/`** it also flags common **Laravel JSON column
path** call shapes: quoted strings such as `where('col->key', …)` and
`orderBy(…'col->key'…)` / `orderByAsc` / `orderByDesc`, so JSON-path predicates
are harder to reintroduce in the store layer.

The check remains **regex-based**, not a SQL parser: it does **not** catch every
risk (`whereRaw` with hand-written JSON SQL, dynamic column names, or matches
inside comments). Those stay **code-review** discipline; extend the test
allowlist or patterns when a concrete regression appears.

For listing finished work, prefer **run history** (`SwarmHistory` /
`swarm_run_histories`) and combine it with durable tables when you need live
runtime fields for specific `run_id` values.

## Pause, Resume, Cancel, And Recover

Laravel Swarm includes operator commands for durable runs:

```bash
php artisan swarm:pause <run-id>
php artisan swarm:resume <run-id>
php artisan swarm:cancel <run-id>
php artisan swarm:recover
```

`pause()` and `cancel()` are step-boundary controls. Laravel Swarm does not try
to hard-cancel an in-flight provider request.

When a durable parallel parent is waiting for branch jobs, pause and cancel are
handled immediately at that branch boundary. Pausing a waiting run prevents the
parent join from dispatching; active branch jobs may finish their current
provider call, but the parent will not advance until the run is resumed.
Resuming a paused branch boundary redispatches pending or stale branches when
branch work remains. If every branch is already terminal, resume releases the
parent run back to `pending` and dispatches the join step. Cancelling a waiting
run marks non-terminal branches cancelled so stale branch workers become inert
when they try to checkpoint.

A run waiting on a signal or a child swarm keeps that wait open while it is
paused. Resuming it returns it to `waiting` (`$resume->isWaiting()` is `true`)
rather than queuing its next step, so it continues only when the signal arrives,
the child finishes, or `swarm:recover` releases the wait as timed out:

- `swarm:recover` does not select timed-out waits of a paused run. Once the run
  is resumed they are eligible again, so a timeout that passed during the pause
  is released by the next recovery pass.
- A child that finished while its parent was paused is honoured on resume: the
  parent resumes straight to `pending` with the child's outcome recorded.
- A paused run stays paused while its waits change; only resume moves it.
- A signal delivered while the run is paused is accepted when the run has an
  open wait of that name: the wait closes, the run stays paused, and resume
  queues its next step. Sent inside a database transaction, or to a store
  without atomic acceptance, it is recorded instead and must be sent again
  after resume with a new idempotency key. See
  [Signals While Paused](durable-waits-and-signals.md#signals-while-paused).
- Resume decides from a locked read of the run's open waits, so a wait released
  at the same moment cannot leave the run waiting on nothing. Outside an
  application transaction, it retries generation changes and database concurrency
  failures up to three total attempts. Exhaustion throws a retryable
  `SwarmException` saying `waits on it kept changing; retry the resume.` or
  `the database kept reporting concurrency conflicts; retry the resume.`
- Inside an application transaction, resume can throw the `SwarmException`
  saying `retry the resume outside this transaction` when concurrent wait
  creation changes its fence. The run stays paused. This is not a database
  concurrency error, so `DB::transaction(..., attempts: 3)` does not retry it.
  Retry resume outside that transaction after it commits. Database concurrency
  errors still require retrying the whole application transaction. See
  [concurrent wait creation and resume](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#concurrent-wait-creation-and-resume).

`swarm:recover` is the safety net for stranded durable runs. Schedule it
frequently:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

Treat recovery like workflow supervision, not like pruning. A stranded durable
run should not wait until tomorrow's maintenance window.
Recovery covers both stale parent or branch leases and the crash window after a
branch checkpoint commits but before the parent join job is dispatched.
It also releases timed-out durable run waits so a waiting run can continue with
a timeout outcome.

## Operator Control Contract

The Artisan commands above are thin wrappers over a public, container-bound
contract you can call from application code — an operator console, an HTTP
controller, an approval workflow, or scheduled maintenance. Resolve
`BuiltByBerry\LaravelSwarm\Contracts\SwarmOperator`:

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmOperator;

$operator = app(SwarmOperator::class);

$pause  = $operator->pause($runId);   // DurablePauseResult
$resume = $operator->resume($runId);  // DurableResumeResult
$cancel = $operator->cancel($runId);  // DurableCancelResult
$signal = $operator->signal($runId, 'approved', ['by' => $userId], idempotencyKey: $requestId);
$ids    = $operator->recover(runId: $runId); // array<string> of redispatched run ids
```

Every control verb returns a **rich lifecycle result**, not a bare `bool`, so
you always know what actually happened. `pause()`/`cancel()` are step-boundary
controls: a run idle at a checkpoint transitions immediately, while a run
mid-step is marked to transition at its next safe boundary. The result reports
which:

The `status` is a typed `BuiltByBerry\LaravelSwarm\Enums\DurableLifecycleStatus`
enum, and each result exposes convenience predicates:

```php
use BuiltByBerry\LaravelSwarm\Enums\DurableLifecycleStatus;

$pause->status;        // DurableLifecycleStatus::Paused or ::PauseScheduled
$pause->isImmediate(); // true when it paused now

$cancel->status;       // DurableLifecycleStatus::Cancelled or ::CancelScheduled

$resume->status;                     // DurableLifecycleStatus::Resumed or ::Waiting
$resume->isWaiting();                // true when it resumed back into a waiting boundary
$resume->waitingBoundaryDispatched;  // true when a waiting boundary was re-armed
```

The contract is **control-only**. Operational reads — status, current step,
queue routing, labels — stay on the public history path (`SwarmHistory` /
`RunHistoryStore`, and the read commands below), so a dashboard reads there and
controls here.

The contract is **authorization-agnostic**: it performs no permission checks.
Deciding whether a caller may control a given run is your application's
responsibility — put a policy, gate, or middleware in front of the call.

Control verbs **fail loud**: an unknown or foreign `runId`, or a run in a status
the verb cannot act on, throws
`BuiltByBerry\LaravelSwarm\Exceptions\SwarmException`. A verb never silently
no-ops. `resume()` also throws retryable `SwarmException` on retry exhaustion
or with `retry the resume outside this transaction` inside an application
transaction; the run stays paused. The latter is not a database concurrency
error, so `attempts:` does not retry it. Retry resume after the transaction
commits. See [concurrent wait creation and resume](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#concurrent-wait-creation-and-resume).
`signal()` is idempotent per `idempotencyKey` (a duplicate delivery is
reported as `duplicate`, not re-applied) and `recover()` is lease-guarded, so a
double dispatch is safe.
Inside an application transaction, `recover()` stops and rethrows the
wait-timeout close failure if rollback to the closer's own savepoint fails.
An InnoDB deadlock can remove the whole transaction. Application code can
also remove the savepoint while the transaction stays open. The join steps that
run earlier in the sweep stop and rethrow when the transaction itself has ended
(#739). A retry of the
outermost transaction can repeat effects that occurred before rollback. See
[Timeouts](durable-waits-and-signals.md#timeouts).

The same result objects back `DurableSwarmResponse::pause()`/`resume()`/`cancel()`
and `signal()`.

## Read-only inspection

Where `SwarmOperator` is the **control** contract, `InspectsDurableRuns` is its
**read** counterpart — the supported, container-bound seam for companion
packages and external readers (such as the [`laravel-swarm-filament`](https://github.com/builtbyberry/laravel-swarm-filament)
panel and the [`laravel-swarm-mcp`](https://github.com/builtbyberry/laravel-swarm-mcp)
server) that need to **display** a durable run's state. Resolve it instead of
reaching into the `@internal` `DurableSwarmManager` / `DurableRunInspector` or the
`@internal` `SwarmPersistenceCipher`:

```php
use BuiltByBerry\LaravelSwarm\Contracts\InspectsDurableRuns;

$inspector = app(InspectsDurableRuns::class);

$detail = $inspector->inspect($runId);           // DurableRunDetail (throws if unknown)
$row    = $inspector->find($runId);              // durable run row, or null
$byLbls = $inspector->inspectByLabels(['env' => 'prod'], limit: 50);
```

`inspect()` returns a `DurableRunDetail` — the assembled read model carrying the
run row, its run history, labels, details, waits, signals, progress, child runs,
parallel branches, and hierarchical node outputs, plus `toArray()`.

**Display-decrypt contract.** Every sealed field these reads return is opened
through the evidence path that honors `swarm.persistence.decrypt_failure_policy`
and **degrades per row**: a value that cannot be decrypted becomes `null` with an
explicit `*_available: false` flag (e.g. `input_available`, `output_available`,
`context_available`) rather than throwing or leaking `sw0:` ciphertext — so one
undecryptable row never aborts the batch and never 500s a display surface. This
is the opposite of the operational resume reads on `DurableRunStore`, which
decrypt strictly and fail loud on a rotated `APP_KEY`; the two paths never
collapse.

Like `SwarmOperator`, this contract is **authorization-agnostic** — gate access
in your own application. It is backed by the database-durable inspector (durable
state is database-only). The companion read seams for the other surfaces follow
the same display-decrypt contract: `ReadableRunHistoryStore` (run + step detail
and the runs list) and `ReadableAuditOutbox` (non-mutating audit-outbox health).
See [Public Surface — read-only inspection contracts](public-surface.md#read-only-inspection-contracts-v0190).

## Durable Operator Surfaces

Durable runs can now carry indexed labels, structured details, latest progress
records, signals, waits, and child swarm lineage. Use `swarm:inspect <run-id>
--json` for a full operator-oriented snapshot of a single run, and
`swarm:progress <run-id>` for latest progress records. List-heavy dashboards
should aggregate or cache the underlying durable tables instead of calling full
inspect for every row.

See:

- [Durable Runtime Architecture](durable-runtime-architecture.md) — code map, container rules, testing hooks
- [Durable Waits And Signals](durable-waits-and-signals.md)
- [Durable Retries And Progress](durable-retries-and-progress.md)
- [Durable Child Swarms](durable-child-swarms.md)
- [Durable Webhooks](durable-webhooks.md)

## Timeouts And Database Requirements

Durable execution keeps the existing swarm timeout as the overall workflow
deadline. Each durable step job also uses a dedicated step timeout and lease
window.

A run whose worker died during a step is picked up by `swarm:recover` once the step's
lease has expired and the recovery grace period has passed. If the run's deadline has
passed by then, it fails as timed out instead of running the step again. (A parallel branch
whose worker died is run again; the run then fails at the join.) With the default
settings it always has: the timeout, the step lease and the grace period are all 300
seconds. For a recovered run to continue, set `swarm.timeout` or `#[Timeout]` above the
time its steps need, plus the longer of the step lease and the grace period, plus the gap
between `swarm:recover` runs.

Configure the per-step lease window with `SWARM_DURABLE_STEP_TIMEOUT`. The
value must be a positive integer number of seconds:

```bash
SWARM_DURABLE_STEP_TIMEOUT=300
```

`AdvanceDurableSwarm` and `AdvanceDurableBranch` declare explicit queue
settings derived from config:

- `SWARM_DURABLE_JOB_TRIES` (`swarm.durable.job.tries`, default `3`)
- `SWARM_DURABLE_JOB_TIMEOUT_MARGIN_SECONDS` (`swarm.durable.job.timeout_margin_seconds`, default `60`) — job `timeout()` is **step timeout + this margin** so the worker survives the step lease window with headroom for dispatch bookkeeping
- `SWARM_DURABLE_JOB_BACKOFF_SECONDS` (`swarm.durable.job.backoff_seconds`) — comma-separated positive integers, default `10,30,60`

Align the queue worker `--timeout` and the connection `retry_after` with these
values and your longest provider calls; see [Maintenance](maintenance.md) for
the production checklist.

Durable execution requires the database-backed persistence stores and the
durable runtime table. It is intentionally not available with cache-backed
swarm persistence.

Before dispatching durable runs in an application, configure database
persistence and run the package migrations:

```bash
SWARM_PERSISTENCE_DRIVER=database

php artisan migrate
```

Then run a queue worker for the connection and queue used by your durable swarm
jobs:

```bash
php artisan queue:work
```

Durable jobs still obey Laravel's queue worker and connection settings. Keep
the worker timeout and queue connection `retry_after` comfortably above the
longest expected provider call for one durable step. If the queue visibility
window is shorter than the provider call, another worker may see the job as
available before the current worker finishes.

Schedule the relay so checkpointed steps are dispatched to the queue after each
checkpoint commits:

```php
use Illuminate\Support\Facades\Schedule;

// Required: drains the durable outbox so each checkpoint dispatches its next job.
Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

**Exit codes:** `swarm:relay` exits 0 only when the outbox is genuinely clean —
every claimed entry was dispatched or permanently removed. It exits 1 when entries
could not be dispatched because the queue driver was unavailable, or because a job,
queue listener or payload hook threw while the relay delivered them. Those entries
remain in the outbox and can be re-claimed once their reservation is stale
(`swarm.durable.relay.reservation_timeout_seconds`, default `60`). Alert on
non-zero exit codes and cross-reference the `command.relay` audit event
(`status: "transient_failure"`) to distinguish a failed dispatch from a hard error
(`status: "error"`).

**Which entries the relay deletes without delivering:** only those whose own row is
invalid: an unknown `dispatch_type` or `queue_connection`, or a malformed or missing
payload field. Each is reported and counted as skipped. An exception from anything
else, whatever its type, keeps the row:

- If the run has ended or its step has already advanced, the next delivery finds
  nothing to do and the row is deleted.
- If a listener, a payload hook or the queue driver always throws, or a queued
  hierarchical resume always throws before it takes its lease, the row is delivered
  again after each reservation timeout for as long as it keeps throwing. Fix the
  reported error to clear it.
- If an inline step's checkpoint rolls back, the step keeps its lease
  (`swarm.durable.step_timeout`, default `300`). A delivery while the lease is held
  finds nothing to do and the row is deleted, so the run then needs `swarm:recover`;
  with the default timeouts this is the usual case. A delivery after the lease
  expires can repeat the agent call, even when `swarm:recover` is off, until the run
  reaches its deadline.

**Clearing a backlog after a queue outage:** use `--drain-until-empty` to process
all pending rows in a single invocation. Add `--max-attempts N` to retry through
batches of transient failures — useful when the queue driver is recovering and you
want to clear the backlog without waiting for the scheduler:

```bash
# Drain everything; stop if only transient failures remain
php artisan swarm:relay --drain-until-empty

# Retry up to 10 times, including through transient failure batches
php artisan swarm:relay --drain-until-empty --max-attempts=10
```

A scheduled relay can take the durable lane between this run's batches; the
lane is then skipped for the rest of the run, the command exits 1 and lists it
in `contended_lanes`. Treat that as unfinished: pass `--type=step --type=branch
--type=queued_resume` (or pause the schedule entry that drains the lane) and
re-run until the command exits 0.

`--max-attempts` iterations run consecutively with no sleep. Size N for a short
recovery window rather than a large one-off number during a sustained outage.

**Running the relay as a daemon:** `php artisan swarm:relay --daemon` replaces the
schedule entry with one long-lived process, in the style of `queue:work`. Each
cycle drains every selected lane once, then sleeps
`swarm.durable.relay.daemon.min_sleep_ms` after moving durable or callback rows and
backs off toward `max_sleep_ms` otherwise. It stops with exit 0 on `SIGTERM`,
`queue:restart`, `--max-time` or `--memory`, so run it under a supervisor that
always restarts it, and restart it on every deploy. It pauses while the
application is in maintenance mode unless you pass `--force`, and records its
start, pauses and stop as `command.relay_daemon` audit events. Requires `pcntl`.
Do not also schedule `swarm:relay` for the same lanes. See
[Daemon relay](maintenance.md#daemon-relay).

### Eager dispatch

With `swarm.durable.eager_dispatch` (`SWARM_DURABLE_EAGER_DISPATCH`, default
`false`) enabled, the next step or branch job is pushed the moment the checkpoint
that wrote its outbox row commits, so a run no longer waits for the relay between
steps. The job deletes its own outbox row once it acquires its lease, and the relay
only picks up rows whose push was lost. Keep `swarm:relay` scheduled
`everyMinute()`: on connections that eagerly push steps and branches, it is the
recovery path, not the delivery path. Eager dispatch shortens step and branch
latency on connections that eagerly push them. With `sync`, `deferred`, or a
failover path that can reach either before a terminal member, relay cadence
governs delivery. Queued hierarchical join resumes also wait for the relay. On
`sync` and `deferred` the relay runs each step inside its own cycle; see
[Durable Eager Dispatch](configuration.md#durable-eager-dispatch). A second push of
the same step (eager plus relay) is a no-op, because a step can be leased only
once.

When a step ends at a declared wait or a child-swarm dispatch, or checkpoints while
another wait on the run is open, nothing is pushed for the next step: the run is
waiting, and the signal, the child's completion, or the wait's timeout queues the
continuation itself.

See [Durable Eager Dispatch](configuration.md#durable-eager-dispatch) for the
reservation-timeout trade-off, how lost pushes are recovered, and what
`swarm:relay` and `swarm:health` report with the flag on.

### Schedule recovery and pruning

Schedule recovery so runs that were checkpointed but whose queue job was never
dispatched are rediscovered and retried:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

Also schedule pruning so expired database persistence rows are removed:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('swarm:prune')->daily();
```

## Production Setup Checklist

Before using durable swarms in production, make the operational contract
explicit (see [Operational query contract](#operational-query-contract) above).
Durable sequential execution is the recommended default for an
enterprise pilot because each step has the simplest retry, recovery, and
inspection boundary.

- use database-backed persistence and run the package migrations
- put durable swarms on a dedicated queue when the workflow is important or
  provider calls are slow
- schedule `swarm:relay` every minute (required — dispatches jobs after checkpoint,
  or recovers lost pushes on connections that eagerly push steps and branches when
  [eager dispatch](#eager-dispatch) is on; on `sync` and `deferred`, and for queued
  hierarchical join resumes, its cadence still governs delivery)
- schedule `swarm:recover` every few minutes
- schedule `swarm:prune` daily, or more often if retention windows are short
- keep the queue worker timeout above the longest expected durable step
- keep the queue connection `retry_after` above both the worker timeout and the
  `swarm.durable.step_timeout` value
- keep retention short for high-volume workflows
- keep capture settings conservative when prompts, outputs, context, or
  artifacts may contain regulated data
- disable automatic artifact capture unless step-output artifacts are required
  for inspection
- monitor run count, step count, artifact count, table growth, and per-run
  latency from the first production run

For a narrow production pilot, prefer sequential durable swarms with
lower-sensitivity data, a dedicated queue, short retention, and database growth
monitoring from day one.

Hierarchical durable swarms are supported, including durable branch fan-out for
parallel route nodes, but they carry higher planning, prompt, and
intermediate-output storage risk than a fixed sequential chain. Treat
hierarchical durable workflows as an explicit operational choice rather than
the default enterprise rollout path.

Durable dispatch depends on the relay. If `swarm:relay` is not scheduled, durable
runs stall permanently after the first checkpoint — the outbox row is written but
never drained. With [eager dispatch](#eager-dispatch) on, runs on connections that
eagerly push steps and branches keep moving without the relay, so a missing
schedule is easy to miss there: only a lost push, the queued hierarchical resume,
and work no job settled stall, and `swarm:health --durable`
reports them only once their reservation is older than twice the reservation
timeout. The relay still delivers every later step and branch on `sync` and `deferred`
connections, so there runs stall at the next checkpoint as they do with eager
dispatch off. Run `php artisan swarm:relay` once to unblock a stalled run, then
add it to the scheduler for ongoing operation. `swarm:health --durable` warns when
unclaimed outbox rows are stale, making it easy to detect a missing relay entry.

Durable recovery depends on the scheduler. If `swarm:recover` is not scheduled,
a run can stay `running` after a worker crashes or exits between checkpointing a
step and dispatching the next job. Manual recovery is possible with
`php artisan swarm:recover`, but production durable workflows should not depend
on a human noticing a stranded run.
