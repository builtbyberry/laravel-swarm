# Durable Child Swarms

Durable child swarms let a parent durable run start another durable swarm and
retain lineage for inspection. The child is a normal durable run with its own
run ID, history, labels, details, progress, waits, signals, and terminal state.

Use child swarms when one durable workflow needs to delegate a separately
observable unit of work without copying all child output back into the parent
context.

## When To Use Child Swarms

Use a child swarm when:

- a parent workflow needs to start a reusable durable workflow
- the child should have its own operator controls and history
- parent and child retention or inspection should be separate
- the parent should wait for the child terminal state before continuing
- the child may be cancelled with the parent

Do not use a child swarm just to split one sequential workflow into smaller
files. If the work is always part of one durable run and does not need separate
lineage, keep it as agents inside the same swarm.

## Prerequisites

Child swarms require durable execution:

```env
SWARM_PERSISTENCE_DRIVER=database
SWARM_CAPTURE_ACTIVE_CONTEXT=true
```

Schedule recovery so child dispatch intent and terminal reconciliation are
processed:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

The scheduler mutex is defense in depth; the command-owned finite lease also
covers manual invocation. See [Command overlap leases](maintenance.md#command-overlap-leases).

## Dispatching A Child Swarm

Dispatch a child through `DurableSwarmManager` when the parent run ID is known:

```php
use App\Ai\Swarms\ReviewSwarm;
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;

$child = app(DurableSwarmManager::class)->dispatchChildSwarm(
    parentRunId: $parentRunId,
    childSwarmClass: ReviewSwarm::class,
    task: ['document_id' => $documentId],
    dedupeKey: 'review:'.$documentId,
);

$child->parentRunId;
$child->childRunId;
$child->childSwarmClass;
```

`dedupeKey` is optional. Use it when retried parent work might request the same
child intent again.

A queued `multi_worker` hierarchical parent refuses a child with a `SwarmException` until its
first parallel group is being saved (#740). See
[Creating a wait from application code](durable-waits-and-signals.md#creating-a-wait-from-application-code).

Dispatching again with a child run ID that already exists does not start a second
run. A child that is already claimed, running or completed is left as it is, and
the parent waits for that child's outcome; if the child has already completed,
the next `swarm:recover` delivers it. A child whose dispatch failed before it
started is dispatched again with the new task. Use a new run ID to run the work
again.

The parent-child relation is stored in `swarm_durable_child_runs`. UI surfaces
should use that lineage instead of inferring relationships from prompt text,
metadata, or labels.

## Declaring Child Swarms From A Parent

Use `DispatchesChildSwarms` when the parent swarm should declare child work from
its current context:

```php
use App\Ai\Swarms\ReviewSwarm;
use BuiltByBerry\LaravelSwarm\Contracts\DispatchesChildSwarms;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

class ComplianceParentSwarm implements Swarm, DispatchesChildSwarms
{
    use Runnable;

    public function durableChildSwarms(RunContext $context): array
    {
        $documentId = $context->data['document_id'] ?? null;

        if ($documentId === null) {
            return [];
        }

        return [
            [
                'swarm' => ReviewSwarm::class,
                'task' => ['document_id' => $documentId],
            ],
        ];
    }
}
```

The declared child intent is committed with the step checkpoint, so the parent
can recover a committed intent without replaying the provider call that created
it. Child dispatch runs after commit.

## Requiring A Child Swarm

By default a parent continues when its child fails or is cancelled, and its next agent
is **not** told: nothing about the failure is added to the agent's prompt. Mark the
child as required when the parent's remaining work makes no sense without it:

```php
return [
    [
        'swarm' => ReviewSwarm::class,
        'task' => ['document_id' => $documentId],
        'required' => true,
    ],
];
```

or, when you dispatch it yourself:

```php
app(DurableSwarmManager::class)->dispatchChildSwarm(
    parentRunId: $parentRunId,
    childSwarmClass: ReviewSwarm::class,
    task: ['document_id' => $documentId],
    required: true,
);
```

If a required child fails or is cancelled, for any reason, the parent fails with
`RequiredChildSwarmFailedException` and runs no later step. Its failure record holds
`child_run_id` and `child_swarm_class`, also when capture settings redact its message. The
failure is recorded and announced (`SwarmFailed`) like any other, and is never retried.
A required child that completes changes nothing.

| The parent, when its required child ends badly | What happens |
|---|---|
| Waits on this child, alone or with other waits | Fails without waiting for the others. |
| Waits at a parallel join | Fails. A branch already running may finish; the others are cancelled without running. |
| Is paused | Stays paused, and fails when it is resumed. |
| Waits to retry a step | Fails when the retry is due, before an agent runs. |
| Is running a step | That step may finish. Nothing after it runs. If the step throws, the parent's failure still names the child. |
| Is past its deadline | Fails naming the child, not as timed out. |
| Has been asked to cancel | Is cancelled, or timed out if it is also past its deadline. |
| Is itself a required child | Its own parent fails too. |

The parent's other children keep running when it fails. Cancel them yourself if they are
no longer needed.

If the parent's **last** step dispatches a required child, that step's result is saved and
the parent waits for the child before it completes. When the child completes, so does the
parent, with the result it already had: no agent runs again. A top-level parallel parent
waits the same way. While it waits for the child, the parent also waits for any other wait
still open on it, and the time counts against its deadline (`swarm.timeout`, 300 seconds by
default, or `#[Timeout]`): set a deadline long enough for the child.
In a sequential or hierarchical parent, the job that then completes it adds its own
`step:<n>` entry to `completed_node_ids` and the node states, and a hierarchical parent's
finish node is listed in `completed_node_ids` too; no agent ran for either.
A child that is not required does not hold a parent that has no step left. If the
child was recorded and not started, `swarm:recover` still starts it after the parent has
completed, or [fails it](#a-worker-that-dies-before-starting-the-child) when its input was
not kept. A child recorded before v0.30.0 is left as it is once its parent has completed.

A child dispatched more than once under one run ID is required if any of those dispatches
said so. A required child that could not be started has failed: dispatching it again does
not save the parent. Sending the signal `child:<child-run-id>` to the parent by hand closes the wait
before the child ends: the parent then continues whatever becomes of the child. Use it
only to override the requirement on purpose.

If a parallel branch fails the parent first, the parent's failure names that branch.

`dispatchChildSwarm()` refuses a required child with a `SwarmException`, before anything
is written for it, when the durable store is not the bundled database store (or a subclass
of it), and when the parent is a queued hierarchical run. A required child declared in
`durableChildSwarms()` on another store is refused the same way, which rolls back the
checkpoint: recovery then
[repeats the step](durable-waits-and-signals.md), and its provider cost, until you fix the
declaration or cancel the run.

Only a child the parent has dispatched can fail it. Declared children are started one at a
time, between two steps of the parent, and the parent waits for each before it starts the
next. A parent with no step left completes without starting the rest, required or not, and
top-level parallel and queued hierarchical parents start none. Use `dispatchChildSwarm()`
when the child must run.

## What Happens At Runtime

Dispatching a child checkpoints the parent into a durable child wait. The child
durable run is dispatched with its own run ID and runtime state.

The child is recorded into the parent's latest committed context, read once the
parent run is locked, not from an earlier read or your transaction's older view.
A signal, child outcome or fan-out committed on the parent before that lock is
kept (#650).

When the child's run ends (completed, failed, or cancelled, even while it was idle),
Swarm records the outcome on the child row, writes the terminal status to parent
metadata at `durable_child_runs.{childRunId}`, releases the parent wait, and
dispatches the parent next step.

The worker that ends the child does this right away. If it dies first, or the parent
cannot be updated at that moment, `swarm:recover` does it once the child's run has been
over for `swarm.durable.recovery.grace_seconds`. The parent is told once either way. If
the child's output cannot be decrypted, the outcome is delivered without it. An error on
one parent or child is logged and does not stop the others. `swarm:prune` keeps the
child's run until its parent has been told or has ended, and keeps a completed parent while
one of its children is still to be started.

The parent's deadline (`swarm.timeout` or `#[Timeout]`) counts from its start, time spent
waiting on a child included. A parent told after its deadline fails as timed out at its
next step instead of running it (or names the child, if a [required](#requiring-a-child-swarm) one failed), so set the timeout above the longest child plus, if a
parent should survive a lost worker, the grace period and one recovery interval.

Child output and failure details stay on the child lineage row and child run
history. They are not copied wholesale into the parent runtime context.

### A worker that dies before starting the child

The child's intent and the parent's wait commit together, and the child is started
right after. If the worker dies before it has claimed the child, `swarm:recover` starts
the child on its next sweep. What it starts the child with depends on what was kept when the child was
dispatched:

| When the child was dispatched | What recovery does |
|---|---|
| `swarm.durable.child_swarms.retain_input` on (the default) and active context allowed | Starts the child with the input its parent gave it, whatever `swarm.capture.inputs` says. |
| `retain_input` off, or a capture policy refused active context for that child | Never starts it. Once the child has been idle for `swarm.durable.recovery.grace_seconds`, fails it and continues the parent. |
| The input could not be kept (it is over a `swarm.limits` size, or is not plain data), or the kept copy is damaged | The same: fails the child after the grace period. |
| Dispatched by a version before v0.30.0 | Starts it from the recorded evidence if capture did not redact it; otherwise fails it after the grace period. |
| The kept input cannot be decrypted (`APP_KEY` changed) | Skips it with a warning and leaves it `pending`. The next sweep after the key is corrected starts it. |

A child is never started on `[redacted]` or on a missing input in place of the real
one. A child recovery fails this way has
`BuiltByBerry\LaravelSwarm\Exceptions\UnrecoverableChildIntentException` as its
failure class (recorded even when failure messages are redacted), writes an error to
the log, closes the parent's wait as `child_failed`, and dispatches
`SwarmChildFailed`. Dispatch the work again from your application if it is still
needed.

The grace period gives a live worker time to start the child itself. It runs from the
last write to the child's record, so it also counts time spent inside your own
database transaction: if you dispatch a child inside a transaction that stays open
longer than the grace period, or a `SwarmWaiting` listener runs that long, with
retention off, a sweep can fail the child before your worker starts it. Keep retention on, or
raise the grace period, for such code.

For children dispatched before v0.30.0, two things cannot be told apart from the
record: an input that really was the text `[redacted]` is treated as redacted, and
artifacts left out because `swarm.capture.artifacts` was off are missing from the
recovered child.

### Uncatchable death before child start

A worker claims a child before starting it, and hands the claim back after ordinary
exceptions, validation failures, and PHP-level timeouts. A worker killed uncatchably
(SIGKILL, out of memory) after claiming the child and before its durable run commits
leaves a `pending` child that is claimed and has no run.

With the bundled database store, `swarm:recover` fails such a child once its claim is
older than `swarm.durable.recovery.grace_seconds`, and continues the parent. It never
starts the child: the worker could be slow rather than dead, and the child would run
twice. The failure is recorded and announced as described above, with
`UnrecoverableChildIntentException` as its class.

To run the work, dispatch it again from your application **under a new run id**. The
failed child keeps its claim, so a dispatch that repeats its run id does not start it.

A child is started or failed, never both. If the worker was only slow and recovery has
failed the child, the worker's start is refused and leaves no run. Keep the grace period
longer than starting a child takes, including resolving the swarm from the container and
its input guardrails; with a grace period of 0, a sweep can fail a child whose worker is
just starting it.

In one other case a child has a claim and no run: its run finished, the worker died
before recording the outcome on the child, and a version before v0.30.0 pruned the run
since. That child is failed too, although its work was done.

A custom `DurableRunStore` that does not extend the bundled one, including one that wraps
it, does not get this recovery, or the recovery and prune protection of a child whose run
ended without its parent being told. There, cancel the waiting parent with
`php artisan swarm:cancel <parent-run-id>` and dispatch a replacement from your
application.

## Inspecting Parent And Child Runs

Inspect the parent:

```bash
php artisan swarm:inspect <parent-run-id> --json
```

Inspect the child:

```bash
php artisan swarm:inspect <child-run-id> --json
```

Use `SwarmHistory` or the run inspector example to combine parent history,
child lineage, progress, and operator state for application dashboards.

## Cancellation And Failure

Parent cancellation cancels active child durable runs by default, and dispatches
`SwarmChildFailed` for each one it cancels. With the bundled database store, a child whose
run has already ended keeps its own outcome. Cancelling a child that is not running a step tells its parent right away,
and the parent continues. Child failures are recorded on the child run and
lineage row; the parent observes the terminal child state through reconciliation.

A parent continues after a failed child unless that child was
[required](#requiring-a-child-swarm). Use application code or a later agent step to
decide how it should interpret failed child work: the agent is not told by itself.

## Capture And Privacy

Child outputs and failures can contain sensitive data. They follow the same
capture, encryption, redaction, and pruning rules as other durable operational
records.

Two copies of a child's input are involved, and each has its own setting:

- **Evidence**, shown by `swarm:inspect` and the companion dashboards, follows
  `swarm.capture.inputs`. Off, it holds `[redacted]`.
- **The input kept for recovery** follows `swarm.durable.child_swarms.retain_input`
  (`SWARM_DURABLE_RETAIN_CHILD_INPUT`, on by default) and `swarm.capture.active_context`.
  It is stored in `swarm_durable_child_runs.recovery_input`, is not part of
  Swarm's inspection output, events or log messages, and is encrypted when
  `swarm.persistence.encrypt_at_rest` is on. With encryption at rest off it is plain
  text in the database, as the running child's own context is.
  Laravel's own query log and `QueryExecuted` event carry whatever is written to the
  database, this included. A custom `CapturePolicy` is asked with the child's context and
  the actor bound to it with `withActor()`; an actor found later, in Laravel Context or
  the authenticated user, is not known yet.

The kept input is erased when the child completes, fails or is cancelled. A child that
never finishes keeps it until its record is pruned with its parent run. To store no
copy at all, set `SWARM_DURABLE_RETAIN_CHILD_INPUT=false`; children whose worker dies
before starting them are then failed instead of recovered.

Keep child task payloads plain and minimal:

```php
['document_id' => $document->id]
```

Avoid sending full documents, secrets, or unbounded arrays unless your
application has explicitly configured capture and retention for that data.

## Testing

Use fake assertions for intent:

```php
ComplianceParentSwarm::fake()
    ->recordDurableChildSwarm(ReviewSwarm::class, ['document_id' => 100]);

ComplianceParentSwarm::assertDurableChildSwarmDispatched(ReviewSwarm::class);
```

Use database-backed feature tests for child dispatch rows, parent wait release,
terminal reconciliation, dedupe behavior, recovery, and parent cancellation.

## Related Documentation

- [Durable Execution](durable-execution.md)
- [Durable Waits And Signals](durable-waits-and-signals.md)
- [Run Inspector example](../examples/run-inspector/README.md)
- [Durable Runtime Architecture](durable-runtime-architecture.md)
