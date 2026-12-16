# Durable Runtime Architecture

This guide maps **how durable execution is implemented in PHP** so you can operate, test, and extend it confidently. It complements [Durable Execution](durable-execution.md), which focuses on **when and why** to use `dispatchDurable()` and how persistence behaves.

## Audience

- **Application developers** wiring operator UIs, webhooks, or admin tools against `DurableSwarmManager` and `DurableRunStore`.
- **Contributors** changing step advancement, branches, recovery, or signals—without breaking the single graph contract described below.
- **Test authors** writing database-backed feature tests that need to observe or stub durable job dispatch.

## Mental model

1. **`dispatchDurable()`** creates a `DurableSwarmResponse` with a `runId` and dispatches the first checkpoint job. Your swarm class remains the public API for starting work.
2. **`DurableSwarmManager`** is the **stable application entry point** for everything that happens *after* dispatch: pause, resume, signals, waits, inspection, child swarms, and the `advance` / `advanceBranch` hooks used by queue jobs.
3. **Collaborators** under `src/Runners/Durable/` hold focused logic. The manager delegates to them; it should not grow new monolithic behavior.
4. **`DurableManagerCollaboratorFactory`** is the **only** supported way to construct the full collaborator graph. It builds **one** `DurableRunContext` and **one** `DurablePayloadCapture` and injects those same instances into every collaborator so checkpoints, capture, and signals stay coherent.

```mermaid
flowchart TB
  R[DurableSwarmResponse / dispatchDurable]
  M[DurableSwarmManager]
  J1[AdvanceDurableSwarm]
  J2[AdvanceDurableBranch]
  F[DurableManagerCollaboratorFactory]
  subgraph collab["Runners/Durable collaborators"]
    SA[DurableStepAdvancer]
    TB[Step execution builders/checkpointers]
    TH[Terminal handler]
    TP[Top-level parallel advancer]
    BA[DurableBranchAdvancer]
    JD[DurableJobDispatcher]
    SH[DurableSignalHandler]
    LC[DurableLifecycleController]
  end
  R --> M
  J1 --> M
  J2 --> M
  M --> F
  F --> collab
  SA --> JD
  SA --> TB
  SA --> TH
  SA --> TP
  BA --> JD
```

## Stable surface: `DurableSwarmManager`

Resolve the manager from the container when your code needs to interact with a run that already exists (operators, HTTP controllers, queued application jobs):

```php
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;

$manager = app(DurableSwarmManager::class);
```

### Operations exposed on the manager

| Area | Methods |
|------|---------|
| **Start** (used when dispatching durable) | `start()` — normally reached via swarm `dispatchDurable()`, not called directly from app code. |
| **Inspection** | `find()`, `inspect()`, `inspectByLabels()`, `updateLabels()`, `updateDetails()`, `recordProgress()` |
| **Waits and signals** | `wait()`, `signal()` |
| **Child swarms** | `dispatchChildSwarm()` |
| **Lifecycle** | `pause()`, `resume()`, `cancel()`, `recover()`, `updateQueueRouting()` |
| **Queued hierarchical coordination** | `enterQueueHierarchicalParallelCoordination()` — internal coordination between `queue()` hierarchical runs and durable storage; not a general-purpose app API. |
| **Job advancement** | `advance()`, `advanceBranch()` — invoked by `AdvanceDurableSwarm` and `AdvanceDurableBranch`; treat as execution plumbing unless you are writing custom jobs. |
| **Testing hooks** | `afterStepCheckpointForTesting()`, `beforeStepCheckpointForTesting()`, `afterChildIntentForTesting()` — documented as internal in source; used by the package test suite for crash windows. |

Behavioral guarantees (leases, checkpoints, recovery, hierarchical joins) are described in [Durable Execution](durable-execution.md) and the topic guides linked from there.

## Queue jobs and job dispatch

Each durable step is processed by a normal Laravel queue job:

| Job | Invokes |
|-----|---------|
| `BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableSwarm` | `$manager->advance($runId, $stepIndex, $outboxEntryId)` |
| `BuiltByBerry\LaravelSwarm\Jobs\AdvanceDurableBranch` | `$manager->advanceBranch($runId, $branchId, $outboxEntryId)` |

**Building** the next job (correct connection, queue, and job class) is centralized in `BuiltByBerry\LaravelSwarm\Runners\Durable\DurableJobDispatcher`. `$outboxEntryId` is set only on a job pushed directly on commit (see below); relay pushes and ordinary direct recovery redispatches carry `null`. A waiting join released by recovery uses `DurableJoinRelease`: its step job carries the entry id when eager dispatch pushes it after commit, otherwise the relay delivers it. Queued-hierarchical join resumes stay relay-driven.

### From checkpoint to queue: the outbox, the relay, and eager dispatch

Collaborators never push the next job from inside a checkpoint transaction: a
queue cannot join a database transaction. Instead each checkpoint writes a row to
`swarm_durable_outbox` (`DurableOutbox`) in the same transaction as the state
change. There are two ways that row reaches the queue.

**Relay path (default).** `swarm:relay` drains the outbox: it claims rows (setting
`reserved_at`), dispatches a job for each through `DurableJobDispatcher`, and
deletes the row on success only if its reservation still matches. A row whose `reserved_at` is older than
`swarm.durable.relay.reservation_timeout_seconds` is treated as abandoned and
reclaimed by the next run. Per-step latency is bounded by the relay schedule.

**Eager path (`swarm.durable.eager_dispatch`).** The checkpoint writes the row
already reserved (`directDispatch`) and `DurableEagerDispatcher` pushes the job
once the swarm connection's outermost transaction commits; a rollback drops the
push. The job carries the row's id, and the advancer deletes (settles) the row
immediately after the job acquires its lease, before any work. On the normal path
the relay never sees the row; a lost push leaves it reserved until it goes stale,
and the relay's ordinary reclaim then dispatches it. A duplicate skips a step that
is already advanced or still leased. A job whose lease is refused while the retry
it carries was not yet due by this worker's clock (a zero-delay retry
stamped by a worker whose clock is ahead) is pushed again with the same row id,
delayed until that retry is due (#677). The cause is judged from this worker's
clock just before and after the lease attempt, at the store's whole-second
precision: a lease that had not ended before the attempt began rules it out, and
an attempt that straddled the second the retry fell due is pushed again in one
second. The job does not know which retry it was pushed for, so an old delivery
waits for whatever retry is scheduled now; it never runs one early. This happens
only with the flag on, on a connection eligible for eager dispatch (see
[Durable Eager Dispatch](configuration.md#durable-eager-dispatch)), when the retry is due within the
reservation timeout, and at most three times per job. Otherwise, or if that push
is lost, the relay's stale reclaim delivers the row as before. The bundled store
re-reads the retry gate on the write connection, since a refused lease changes no
row and so does not make a sticky connection read its own writes. A custom store,
which is re-read through `find()` / `findBranch()` and may keep its own clock or
precision, can miss the push (the relay then delivers the row) or make one
needlessly (a no-op delivery). See [Concurrent relays](configuration.md#concurrent-relays)
for the execution-lease and delivery limits. Queued hierarchical resume rows
stay on the relay path.

The checkpoint coordinator holds eager step pushes until after it has entered any
declared wait or child-swarm boundary: a step job pushed at commit could otherwise
lease the still-pending run and run past the boundary. If a boundary was entered,
it writes no step row, since every way out of the boundary queues the continuation
itself. With a required child swarm that has already failed it enters no boundary.

The released migration that creates `swarm_durable_outbox` describes only the
relay path in its docblock; this section is the description of both.

If you need to **record or stub dispatches** in tests, bind `DurableJobDispatcher` in the container before resolving `DurableSwarmManager`. A double that overrides `pushStep()`, `pushBranch()` or `pushQueuedResumeById()` sees the database relay's pushes; one that overrides `dispatchStep()` or `dispatchBranch()` sees ordinary direct recovery redispatches. With eager dispatch on, pushes on commit build the job through `makeStepJob()` / `makeBranchJob()` and go straight to the queue, so observe them with `Queue::fake()`. This includes step-durable joins released by recovery; queued-hierarchical joins released by recovery reach the dispatcher through the relay, through `pushQueuedResumeById()`. See `tests/Feature/DurableSwarmTest.php` for a `dispatch*` double and `tests/Feature/DurableOutboxTest.php` for `push*` doubles that intercept the relay.

## Collaborator responsibilities

These classes live in `BuiltByBerry\LaravelSwarm\Runners\Durable\` unless noted.

| Class | Role |
|-------|------|
| `DurableManagerCollaboratorFactory` | Builds the full graph; **@internal** — not an extension point. |
| `DurableManagerCollaborators` | Simple DTO holding factory output references for the manager constructor. |
| `DurableRunContext` | Shared reload/save helpers and run-scoped coordination for the graph. |
| `DurablePayloadCapture` | Capture/redaction helpers shared across handlers. |
| `DurableSwarmStarter` | Run row creation and initial dispatch when a durable run starts. |
| `DurableJobDispatcher` | Builds and returns `PendingDispatch` for step and branch jobs; dispatches queued hierarchical resume when configured. Relay pushes (`pushStep()`, `pushBranch()`, `pushQueuedResumeById()`) return the accepting queue's result. |
| `DurableEagerDispatcher` | Pushes step and branch jobs on commit of the swarm transaction when `swarm.durable.eager_dispatch` is on; declares the DB-then-queue boundary. |
| `DurableSignalHandler` | Signals, waits, and outcomes that release the run. |
| `DurableRetryHandler` | Retry policy evaluation and scheduling metadata. |
| `DurableRunInspector` | `find` / `inspect*` / labels / details / progress persistence. |
| `DurableLifecycleController` | Pause, resume, cancel, queue routing updates. |
| `DurableRecoveryCoordinator` | `recover()` scan and redispatch semantics. |
| `DurableBoundaryCoordinator` | Declarative waits and child-swarm intents committed with the step checkpoint. |
| `DurableChildSwarmCoordinator` | Child durable dispatch and parent wait reconciliation. |
| `DurableBranchCoordinator` / `DurableBranchAdvancer` | Durable branch lifecycle, worker execution, and branch terminal checkpointing. |
| `DurableStepAdvancer` | Lease-owned coordinator for `advance()`; delegates execution setup, topology-specific advancement, checkpoints, and terminal transitions. |
| `DurableStepExecutionBuilder` | Resolves the swarm, marks the run running, dispatches `SwarmStarted`, and builds the shared `SwarmExecutionState`. |
| `DurableSequentialStepAdvancer` | Executes one sequential durable step through `SequentialRunner`. |
| `DurableTopLevelParallelAdvancer` | Top-level parallel branch fan-out, branch-wait checkpointing, joins, partial-success policy, and terminal delegation. |
| `DurableStepCheckpointCoordinator` | Successful post-step checkpointing, testing checkpoint hooks, durable boundary entry, and next step/branch dispatch (eager pushes are held until after boundary entry). |
| `DurableRunTerminalHandler` | Durable timeout, cancel, pause, failure, branch-failure, completion, lifecycle event, and child-run terminal reconciliation paths. |
| `DurableHierarchicalCoordinator` | Waiting parent / join dispatch at hierarchical boundaries. |
| `QueuedHierarchicalDurableCoordinator` | Bridge for `multi_worker` queued hierarchical parallel coordination. |
| `DurableRunRecorder` | `src/Runners/DurableRunRecorder.php` — checkpoint persistence helper used by the advancers. |

## Container registration rules

`SwarmServiceProvider` documents rules that prevent subtle bugs (double capture, wrong `DurableRunContext` instance, stale singletons):

- **`DurableSwarmManager`** and **`DurableManagerCollaboratorFactory`** are singletons.
- **`DurableJobDispatcher`** and most collaborators are **bound transiently** — a new instance when resolved, but the **manager** always receives the graph built once per manager construction via the factory.
- **`DurableSignalHandler`**, **`DurableRetryHandler`**, and **`DurableRunInspector`** are **not** registered on the container. They must only exist as part of the factory-built graph.
- **`DurableRunRecorder`** is bound (not singleton) so tests can replace it **before** the first `DurableSwarmManager` resolution; the factory passes the shared `DurableRunContext` into `makeWith` when constructing the recorder.

When writing **unit tests** for a single collaborator, use `$this->app->makeWith(...)` with explicit constructor parameters rather than assuming a global singleton exists for types marked “built only inside the factory.”

## Persistence boundaries

- **`DurableRunStore`** (`DatabaseDurableRunStore`) is the contract for durable **rows** and related operational tables. Application dashboards often call `DurableRunStore::find()` directly for read-mostly operational JSON; writes during a run go through the manager graph.
- **Context, history, and artifacts** use `ContextStore`, `RunHistoryStore` (database implementation), and `ArtifactRepository` — the advancers and recorder coordinate updates with the durable cursor.

See [Persistence And History](persistence-and-history.md) for the inspection story across execution modes.

## Topic guides and the graph

These guides describe **behavior** from an application perspective; internally they map to the collaborators above:

- [Durable Waits And Signals](durable-waits-and-signals.md)
- [Durable Retries And Progress](durable-retries-and-progress.md)
- [Durable Child Swarms](durable-child-swarms.md)
- [Durable Webhooks](durable-webhooks.md)

## Testing

- **Fakes**: `Swarm::fake()` / `assertDispatchedDurably()` are ideal for application flow tests that do not need the database durable pipeline.
- **Real durable pipeline**: use feature-style tests with database migrations, a queue driver you control (`sync` or `Bus::fake()` with manual handling), and—when you need to assert **which** step jobs were queued—a test double for `DurableJobDispatcher` as in the package feature suite.

Full guidance lives in [Testing](testing.md#database-backed-durable-execution).

## Upgrade note: methods removed from `DurableSwarmManager`

Older releases exposed `create()`, `dispatchStepJob()`, and `dispatchBranchJob()` on the manager. Those have been **removed** in favor of internal use of `DurableRunStore::create()` at start time and `DurableJobDispatcher` for job construction. Applications should not need to create durable rows or dispatch step jobs manually; if you do, call the store or dispatcher explicitly and read [UPGRADING.md](../UPGRADING.md).

---

**Summary:** Use **`DurableSwarmManager`** from application code, **`DurableRunStore`** for direct operational reads, and the **factory-built graph** only through the manager or documented test bindings. That keeps durable execution predictable as the implementation evolves.
