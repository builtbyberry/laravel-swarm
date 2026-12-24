# Durable Waits And Signals

Durable waits let a swarm checkpoint at an external boundary and stop until an
operator, webhook, or application process sends a matching signal. They are for
approval gates, human review, provider callbacks, document arrival, and other
workflow points where the next agent step should not run yet.

This is Swarm-native checkpointing. Provider calls are never replayed as a
coroutine. A durable run advances at agent-step boundaries, persists its state,
and can be resumed by recovery after the wait is released.

## When To Use Waits

Use a durable wait when:

- the workflow needs approval before continuing
- an external system will call back later
- an operator needs to inspect intermediate state
- a missing document, attachment, or integration result should pause the run
- the workflow needs timeout behavior around an external dependency

Do not use waits for short in-process delays. If the work can continue inside
the same provider call or queue job, keep it inside the agent or dispatch a
normal queued swarm.

## Prerequisites

Durable waits require:

- database-backed swarm persistence
- package migrations
- active context capture for durable dispatch
- a scheduled `swarm:recover` command

```env
SWARM_PERSISTENCE_DRIVER=database
SWARM_CAPTURE_ACTIVE_CONTEXT=true
```

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

The scheduler mutex is defense in depth; the command-owned finite lease also
covers manual invocation. See [Command overlap leases](maintenance.md#command-overlap-leases).

## Starting A Durable Run

Use labels and details when operators or UI surfaces need to find the run later:

```php
use App\Ai\Swarms\ApprovalSwarm;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

$response = ApprovalSwarm::make()->dispatchDurable(
    RunContext::fromTask(['document_id' => $document->id])
        ->withLabels([
            'tenant_id' => $tenant->id,
            'document_id' => $document->id,
        ])
        ->withDetails([
            'document' => [
                'id' => $document->id,
                'title' => $document->title,
            ],
        ])
);

$runId = $response->runId;
```

## Labels And Details

Use `#[DurableLabels]` and `#[DurableDetails]` when every run of a swarm should
start with the same operator metadata:

```php
use BuiltByBerry\LaravelSwarm\Attributes\DurableDetails;
use BuiltByBerry\LaravelSwarm\Attributes\DurableLabels;

#[DurableLabels(['workflow' => 'approval'])]
#[DurableDetails(['owner' => 'regulatory'])]
class ApprovalSwarm implements Swarm
{
    use Runnable;
}
```

Use `RunContext::withLabels()` and `RunContext::withDetails()` when the values
are known only for a specific run, such as tenant IDs, document IDs, user IDs,
or request-specific display data.

Runtime context values are applied to the durable run at dispatch. Attribute
values are applied while the durable run is being started. If both set the same
key, use one source consistently for that key so operator filters stay
predictable.

## Creating A Wait From Application Code

Create a wait through `DurableSwarmManager` when the boundary is owned by your
application rather than declared on the swarm:

```php
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;

app(DurableSwarmManager::class)->wait(
    runId: $runId,
    name: 'approval_received',
    reason: 'Waiting for regulatory approval',
    timeoutSeconds: 86400,
    metadata: [
        'requested_by' => $request->user()->id,
    ],
);
```

The wait is stored in the durable runtime tables. A waiting run remains active
operational state until it is signalled, times out, fails, completes, or is
cancelled.

Wait creation and branch-join release serialize on the run row. If creation
wins, the new wait holds the join. If the join has already been released,
`wait()` throws `SwarmException` before creating a wait or publishing a waiting
event. Register the obligation before releasing the join; retrying that late
call cannot retroactively stop a continuation already queued. This also applies
to a queued hierarchical continuation while its durable coordination row remains
in the released `pending` state. A running step-durable step can create its own
wait, and ordinary pending step boundaries remain supported.

A queued `multi_worker` hierarchical run can take a wait or a child swarm only once its
first parallel group is being saved. Between the creation of its durable record and the moment
the run becomes `waiting`, `wait()` and `dispatchChildSwarm()` throw `SwarmException` and
write nothing (#740). Open the wait once the run is waiting on its branches.

A signal accepted inside the database transaction that saves a parallel group, for example
from a query listener, is saved with the group. If that transaction rolls back, or its worker
dies before it commits, the signal is lost although `signal()` answered that it was accepted,
and so is the wait it closed. Open the wait again before you send the signal again; if the
run failed, dispatch it again. The worker warns when the fan-out's own transaction fails.
It cannot warn when it is killed, or when a transaction of yours around the whole job rolls
back later.

The database coordination uses committed reads. Internally, a creation epoch on
the run detects a wait committed across the join's wait scan; no wait-row lock
is taken after the run lock. An older application snapshot can conservatively
hold a join after its waits have closed. A fresh post-commit release or
`swarm:recover` attempt can release it. Stale display summaries cannot strand the
join. The epoch is internal, has no configuration, and is retained and pruned
with its run. Apply the [upgrade steps](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#wait-creation-at-branch-joins)
before replacing workers.

The package retries database concurrency failures up to three attempts for wait
creation, child-intent persistence, ordinary checkpoints, hierarchical fan-out
and join release. If you call these operations inside your own database transaction, retry that
**whole transaction** on a concurrency exception, for example with Laravel's
`DB::transaction($work, attempts: 3)`. A nested savepoint cannot retry an
InnoDB transaction that the engine has aborted. Keep retryable work free of
external side effects.

At every durable step checkpoint, including hierarchical fan-out, the framework
persists its declared wait or child intent in the checkpoint transaction. A
concurrent pause, resume or relay cannot observe a committed checkpoint without
its boundary. An entered declared boundary writes no continuation step outbox
entry; the boundary release dispatches its continuation. An already-present
outcome retains the ordinary enqueue path. The exception, here and in the next
paragraph, is a [required child swarm](durable-child-swarms.md#requiring-a-child-swarm)
that has already failed: the checkpoint then enters no boundary, and the run fails without
running another agent.

When an ordinary step checkpoint commits while one of the run's waits is still
open, the run stays `waiting` at its next step and the checkpoint dispatches
nothing. The signal, timeout or child outcome that closes the last open wait
dispatches that step once (#658). A wait with no timeout that nothing closes
therefore holds the run, so give such a wait a timeout. `current_node_id` is empty
while the run is held, and is set again when its next step starts.

This includes a wait opened by `wait()` or `dispatchChildSwarm()` while the step is
running: the step finishes, its result is saved, and the run waits before its next step
(#638). The step does not run again when the wait closes. Pausing the run while the step
is still running is different: the step's result is dropped, with or without a wait, and
the step runs again after the run is resumed. The time a run is held counts against its
deadline (`swarm.timeout`, 300 seconds by default, or `#[Timeout]`).

Holding a run needs the bundled database store. With another store, or for a queued
`multi_worker` hierarchical run, a step that opens a wait while it runs can lose its
result and be repeated after the wait. A wait opened inside the queued run's own fan-out is
saved with it (#740).

A wait opened by the run's **last** step has no next step to hold. The run completes at
once, and closing the wait later changes nothing. The exception is a
[required child swarm](durable-child-swarms.md#requiring-a-child-swarm), which the run
waits for before it completes.

A boundary persistence failure rolls
back the checkpoint, so retry/recovery can re-run the agent step and spend its
provider tokens again. `swarm.durable.job.tries` limits the attempts of one queued
job; each `swarm:recover` redispatch is a fresh job, so a failure that persists
can keep spending until the run is fixed or cancelled.
`RoutesDurableWaits::durableWaits()` and
`DispatchesChildSwarms::durableChildSwarms()` now run inside the checkpoint
transaction under the run lock and may run again when it retries. They must be
fast, deterministic and side-effect free. Persistence retries themselves do not
repeat agent execution. Notifications and child dispatch
run after commit. A notification failure leaves committed state available to `swarm:recover` and
`swarm:relay`. Inside an application transaction, these effects wait for the
swarm connection's outermost commit; a failure is reported without interrupting
the application's later commit callbacks. Rollback discards the effects.

Resume observes the wait-creation generation before its locking wait scan,
then locks the run. An observed open wait returns a paused run to `waiting`.
If the scan was empty but the generation changed, an outermost resume retries
from a fresh transaction, sharing three total attempts with database concurrency
errors. Exhaustion throws a retryable `SwarmException` with the last failure as
`previous`, saying either `waits on it kept changing; retry the resume.` or
`the database kept reporting concurrency conflicts; retry the resume.`
Inside an application transaction on any engine, a wait created between the scan
and run lock can throw `SwarmException` saying `a wait was opened on it
concurrently; retry the resume outside this transaction.` On MySQL
`REPEATABLE READ`, a wait created and closed since an older snapshot always
triggers this conservative fence. The run remains paused. This is not a database
concurrency error, so `DB::transaction(..., attempts: 3)` does not retry it;
retry resume outside the application transaction after it commits. An observed open
wait still wins over a conservative generation mismatch. SQLite relies on write
serialization and retries; real lock scheduling depends on the database engine.

Every creator, resumer (web, console and application processes) and checkpoint
executor must run this version. Mixed versions remain vulnerable; applying the
existing generation migration alone gives no protection. See
[concurrent wait creation and resume](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#concurrent-wait-creation-and-resume)
for the rollout and the existing child recovery and checkpoint/closer limits.

## Declaring Waits On A Swarm

Use `#[DurableWait]` when a swarm always enters the same wait after a checkpoint:

```php
use BuiltByBerry\LaravelSwarm\Attributes\DurableWait;

#[DurableWait('approval_received', timeout: 86400, reason: 'Waiting for approval')]
class ApprovalSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [
            new IntakeAgent,
            new RiskReviewAgent,
            new ApprovalSummaryAgent,
        ];
    }
}
```

Use `RoutesDurableWaits` when waits depend on the current run context:

```php
use BuiltByBerry\LaravelSwarm\Contracts\RoutesDurableWaits;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

class ApprovalSwarm implements Swarm, RoutesDurableWaits
{
    use Runnable;

    public function durableWaits(RunContext $context): array
    {
        if ($context->label('requires_review') !== true) {
            return [];
        }

        return [
            [
                'name' => 'approval_received',
                'timeout' => 86400,
                'reason' => 'Waiting for reviewer approval',
                'metadata' => ['queue' => 'regulatory-review'],
            ],
        ];
    }
}
```

Declared waits commit atomically with the agent-step checkpoint. Once both have
committed, recovery can resume after the wait without replaying that completed
provider call. A failure while persisting the boundary rolls back the checkpoint
and can cause the step to run again on retry/recovery.

## Sending Signals

Send a signal through the durable response:

```php
$result = $response->signal(
    'approval_received',
    ['approved' => true, 'approved_by' => $request->user()->id],
    idempotencyKey: $request->header('Idempotency-Key'),
);

if ($result->accepted) {
    // The open wait of that name closed with this signal. The run continues
    // when nothing else holds it: not while it is paused, another wait is open,
    // or it is waiting on its branches.
}
```

Signals can still be recorded with `accepted` set to `false` when the run has no
matching open wait, the signal is a duplicate, or the run cannot advance. A
paused run's signal is recorded without being accepted only in the cases listed
under [Signals While Paused](#signals-while-paused). Use
`$result->status` and `$result->duplicate` when your application needs to
distinguish those outcomes.

Or send it through the manager when you only have the run ID:

```php
use BuiltByBerry\LaravelSwarm\Runners\DurableSwarmManager;

$result = app(DurableSwarmManager::class)->signal(
    runId: $runId,
    name: 'approval_received',
    payload: ['approved' => true],
    idempotencyKey: 'approval-123',
);
```

Idempotency keys are scoped to a run, so retried webhook deliveries or button
clicks do not duplicate the same signal.

A signal closes the open wait whose name the database treats as equal to the
signal's. MySQL's default collation ignores case, so there a signal named `gate`
closes a wait opened as `Gate`; Postgres and SQLite compare names exactly, so
there it closes nothing. When the spellings differ, the payload and outcome are
published under the wait's name and also under the signal's own spelling: read
them with the wait's name, and a read with the signal's spelling keeps working.

A signal that releases a wait is recorded in the same transaction that releases
it. When `signal()` is not called inside a database transaction of your own and
that transaction fails with a concurrency error Laravel recognizes, such as a
MySQL deadlock with a step that is saving its result, `signal()` runs it again,
up to three attempts in all. If it still fails — a lock timeout, a deadlock, a
crash before it commits — nothing of the signal is kept, and sending it again
with the same idempotency key accepts it once. Such a failure reaches you only as the exception
`signal()` throws: no signal row, `SwarmSignalled` event or `signal.received`
audit record is left for it, so log the failure and send the signal again. That also holds when you send the signal inside
your own database transaction, and you catch the failure and commit. A signal
sent when no wait of that name is open is recorded without being accepted, and
sending the same key again returns it as a duplicate.

### Signals inside an older database transaction

If you send a signal inside your own database transaction after that transaction
has read, MySQL's default `REPEATABLE READ` keeps the transaction's view from that
first read. A wait created on the run since then is not in that view, so the store
cannot tell whether the wait it is closing is the run's last open one. It then
refuses rather than move the run past a wait that may still be open: `signal()`
throws `SwarmException` (with `Exceptions\DurableWaitSetChangedException` as
`previous`) and nothing of the acceptance is kept:

```text
Durable signal [<name>] for run [<run-id>] could not be accepted: a wait was opened on the run after this database transaction first read it. Nothing was recorded; send the signal again with the same idempotency key after this transaction ends.
```

Commit or roll back your transaction, then send the signal again outside it with
the same idempotency key. Retrying inside the same transaction, or relying on
`DB::transaction(..., attempts: 3)`, does not help: this is not a database
concurrency error, and the transaction's view does not refresh. A wait that was
created and has already closed since your transaction's first read is refused
the same way, once. Postgres and SQLite read each statement afresh and do not
refuse. Signals sent outside a transaction, including the webhook route,
`swarm:signal` and `SwarmOperator::signal()` called on their own, are not
affected. A timed-out wait or a finished child whose close is refused the same
way stays open, and the next `swarm:recover` sweep retries it.

When your signal closes the last open wait of a run whose open waits are counted (every
run the store creates after the #656 migration; see UPGRADING.md), the run continues even if your
transaction's older view still shows another wait open that a different process has
closed since. Each run counts its open waits on its own row, under the run lock, and
the store decides from that count, not from your transaction's view. The run is
released and its next step is queued once, unless it is paused or waiting at a branch
join, as with any last wait close (#656).

An accepted signal is written into the run's context from the latest committed
context, not from your transaction's older view: the closer reads it with a
locking read once it holds the run. Context a fan-out or another signal committed
after your first read is kept (#636).

A signal, wait timeout or child outcome that closes a wait while a durable step is
starting or running is kept for that run too. The step merges the closer's entry
into its own context before it writes that context back, so the next step reads it
from `signalPayload()`, `waitOutcome()` or `durable_child_runs`, and a declared
`#[DurableWait]` whose outcome has already arrived is not opened a second time
(#652).

Atomic acceptance is a capability of the bundled database store
(`Contracts\AcceptsDurableSignals`). A custom `DurableRunStore` without it, or a
decorating store that does not implement and forward it, records the signal
before the acceptance: if that acceptance then fails, the signal stays recorded
and the same key comes back as a duplicate. The refusal above says so for such a
store, and asks for a **new** idempotency key, or for your transaction to be
rolled back to discard the recorded signal.

### Signals sent while another wait of the run is closing

A signal, wait timeout or child outcome publishes its outcome by reading the run's
context with a locking read, adding its outcome, and writing the context back. Your code
may close another wait of the **same run** while that publish is running, in the same
database transaction (for example from a `DB::listen` callback or a `beforeExecuting`
hook that fires on those queries). That close is accepted like any other, and both
outcomes are kept: the outer write lands only while the row is still as it read it, and
otherwise reads the row again and adds its outcome to that (#733). A close nested in a
step's usage write, a child's dispatch record, a step's checkpoint, a fan-out, the run's
completion or its failure or cancellation, which write the context too, is kept the same
way. Once the run has completed, failed or been cancelled, a signal is recorded but not
accepted, as before; a child's outcome is still delivered and kept. When it arrives
while the run is failing or being cancelled, the run's history still records that it
failed or was cancelled and when it ended, and for a failure its error (#737).

The run's history keeps such a close too, along with everything the writer recorded
there. This holds for a close nested after the writer saved the context, or inside its
write of the history, and for the writers that only publish the run's status: opening a
wait, pausing, resuming, and a step's start. The history's status follows the run: a run
that the nested close released is not left `waiting` in its history (#735). One status
differs: while a run waits at its parallel branches, its history says `running`. A close is
not added to the history when it lands:

- inside the write that holds a step's retry for an open wait: the history can also stay
  `waiting` after the close has released the run;
- after the writer's last database query, for example a child's outcome delivered from a
  listener of Laravel's `TransactionCommitting` event, or from a query listener on that
  last query itself;
- through a second database connection;
- inside each of ten repairs in a row. Before each repair the writer reads the run, the
  history and the context again, and after the tenth it stops.

The context still holds the outcome in these cases, and `signalPayload()` and
`waitOutcome()` read it. The next write of the run's open history adds it there. A finished
history has no later write, so it stays without it. Other changes that your hooks make to
the context are not copied to the history.

A write that keeps missing does not write over the newer row. It fails with a
`SwarmException` naming the run, and the transaction it ran in rolls back (a signal's
caller receives the exception, a step's job fails as it would for any other error in
its checkpoint, and `swarm:recover` logs a wait timeout it could not close and tries it
again on its next sweep):

- *was written again inside each of 11 attempts*: something in the same transaction (a
  query listener, a `beforeExecuting` callback or a model hook) writes the run's context
  on every query. Make it write once.
- *the write matched no row although the row had not changed since it was read*: the
  context table's `metadata` column does not compare as the package expects (an
  unsupported database or column type), or a `DatabaseContextStore` or
  `DatabaseDurableRunStore` subclass writes the row differently from how it reads it.
  Report it with your database driver and version.
- *lost its persisted context while it was being written*: something deleted the run's
  context row inside the same transaction.

## Signals While Paused

A signal delivered to a paused run that has an open wait of that name is
accepted: the wait closes with it, its payload and outcome are written to the
run context, and the run stays paused. `accepted` is `true` and `SwarmSignalled`
and the `signal.received` audit record report it as accepted. Nothing runs
while the run is paused. When it is resumed, it has nothing left to wait on and
its next step is queued (or, at a parallel join, it returns to its branches). A
timeout that passed during the pause does not undo it: the wait is already
closed.

Opening a wait or dispatching a child swarm on a paused run does not change its status
either, and the run's history keeps saying `paused` (before v0.30.0 it said `waiting`).
Resuming sets both to `waiting` while such a wait is open (#735).

Sending the same delivery again after resume with a new idempotency key (the
workaround earlier releases needed) does not apply it twice. The wait it was
meant for is already satisfied, so the second delivery is recorded and not
accepted, and the run is not moved again. That holds for the wait the first
delivery satisfied; if the run later opens a new wait with the same name, a new
signal is needed for that one.

A paused run's signal is recorded but **not** accepted in three cases:

- **It is sent inside a database transaction.** Acceptance depends on the
  transaction level of the swarm's database connection when `signal()` is
  called. None of the package's entry points (the webhook route,
  `swarm:signal`, `SwarmOperator::signal()`, `$response->signal()`) opens a
  transaction, but they run inside yours if you call them from one: a
  transaction middleware, a job or controller using `DB::transaction()`, or
  `Artisan::call('swarm:signal')` inside one. Laravel's `RefreshDatabase` and
  `DatabaseTransactions` test traits count too, including `DB::afterCommit()`
  callbacks that run while the test's own transaction is still open. Inside a
  transaction an acceptance would read the run from your transaction's older
  snapshot and keep the run row locked until you commit.
- **The run has no open wait of that name.** As for any run, a signal sent
  before its wait opens is recorded and never satisfies that wait.
- **The store cannot accept atomically.** A custom `DurableRunStore` without
  `Contracts\AcceptsDurableSignals`, or a decorator that does not forward it,
  keeps the earlier behaviour for paused runs.

A recorded paused-run signal is not applied on resume. Send it again after the
run resumes, with a **new** idempotency key: the original key returns the
earlier delivery as a `duplicate`.

## Operator Signals

Use `swarm:signal` when an operator should continue a run from the console:

```bash
php artisan swarm:signal <run-id> approval_received --payload='{"approved":true}' --idempotency-key=approval-123
```

It prints what happened to the signal and to the run:

| Output | What to do |
| --- | --- |
| `Signal accepted and run released.` | Nothing: the next step is queued. |
| `Signal accepted. The run is paused and continues when it is resumed.` | Resume the run when you are ready (`swarm:resume`). |
| `Signal accepted. The run is still waiting ...` | Nothing: another wait is open, or the run is waiting on its branches. |
| `Duplicate signal ...` | Nothing: that idempotency key is already recorded. |
| `Signal recorded. The wait named [...] already closed ...` | Nothing: an earlier signal or outcome already satisfied it; this one is not applied. |
| `Signal recorded. The run is [completed] ...` | Nothing: the run has finished; no wait will accept it. |
| `Signal recorded. No open wait named [...] ...` | Check the signal name, or wait until the run opens that wait and send it again. |
| `Signal recorded but not accepted. The run is paused ...` | Re-send it after resume with a new idempotency key (see [Signals While Paused](#signals-while-paused)). |

Inspect the run before or after signalling. `--json` lists each wait with its
name and status:

```bash
php artisan swarm:inspect <run-id>
php artisan swarm:inspect <run-id> --json
```

## Reading Signals In Agents

Agents receive the updated `RunContext` on later durable steps. Use the context
helpers when your agent or swarm logic needs signal data:

```php
$approval = $context->signalPayload('approval_received');
$outcome = $context->waitOutcome('approval_received');
```

Pass the wait's name, as it was opened or declared. The signal's own spelling
also works when it differs (see [Sending Signals](#sending-signals)).

The signal payload is sensitive operational data. Store only the fields needed
for the next step, and avoid secrets in metadata.

## Timeouts

Wait timeouts are observed by recovery. Schedule `swarm:recover` frequently
enough for your operational expectations:

```php
Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

When recovery observes that a wait timeout elapsed, it releases the wait with a
timeout outcome and dispatches the next durable step when the run can continue.

A close that fails with a concurrency error Laravel recognizes is tried up to
three times when `recover()` is not running inside a database transaction of your
own, and so is the delivery of a child swarm's outcome. After that,
recovery normally logs a failed close and continues with the other waits. If
the close was rolled back and the wait remains open and overdue, a later sweep
can select it again. A failure to roll back the closer's own savepoint changes
how recovery handles the error.

When you call `recover()` inside your own database transaction, each close takes
its own savepoint. If the close fails and that savepoint cannot be rolled back,
`recover()` stops and rethrows the failure instead (#670). This happens after a
MySQL deadlock: MySQL has already rolled your whole transaction back, the
savepoint with it, and anything written after that would commit on its own. The
exception is the one the close failed with; for a MySQL deadlock that is
Laravel's `DeadlockException`. If the exception escapes the outermost `DB::transaction(..., attempts: 3)`
callback, Laravel retries that callback when it recognizes a concurrency error
and attempts remain. This includes a recognized lock-wait timeout that ended
the transaction. A nested transaction passes a concurrency error outward.
Laravel does not automatically retry an unrecognized error. One
warning is logged for the failed close, starting "laravel-swarm: could not roll a failed
durable wait timeout back to its savepoint", naming the run and the wait. It
carries the savepoint's own error (`exception`, `message`) and the error the
close failed with (`cause_exception`, `cause_message`). The "skipping a
timed-out durable wait" warning is not logged in this case. Do not commit that
transaction.

On a retry, events already dispatched and jobs already pushed or run in the
failed attempt can happen again. A duplicate step job normally returns when the step has advanced or another
worker holds its lease. If a step ran inside the failed transaction, for example
on the `sync` queue, rollback undoes its database checkpoint. The step can run
again and repeat external effects. A job deferred until commit does not run
from the rolled-back attempt. Make a listener of your own on
`SwarmWaitTimedOut` idempotent.

The rule is whether the close's own savepoint can still be rolled back, not
what failed. Recovery logs the failure and skips the close when rollback to that savepoint
succeeds. Typical examples are an InnoDB row-lock timeout with the default
`innodb_rollback_on_timeout=OFF` and a PostgreSQL deadlock from which the
savepoint restores the transaction. With `innodb_rollback_on_timeout=ON`,
an InnoDB row-lock timeout rolls back the whole transaction and removes the
savepoint, so recovery rethrows the close failure. Recovery also rethrows when
the savepoint is gone for another reason, such as your own code rolling back to
an older savepoint while the close fails.

The join steps, which run earlier in the same sweep (putting a stranded queued
hierarchical run back at its boundary, then releasing or failing each run that
waits at its join), stop too when the database has ended your transaction
(#739). After each step `recover()` asks the database whether the transaction is
still open; it takes no savepoint for this and changes nothing in a transaction
that is. If it has ended, recovery logs one warning, starting "laravel-swarm: the
application transaction ended while recovery was running inside it", and rethrows
the failure the step raised. Four things differ from a wait-timeout close:

- A step whose failure leaves your transaction open is logged and skipped. On
  Postgres an error in a step without its own savepoint, such as the first write
  that fails a run or recovery's own bookkeeping, leaves the transaction open but
  aborted: recovery's next query then throws SQLSTATE 25P02, which Laravel does
  not retry. Roll back and run it again.
- An error from the query that selects the waiting runs is not caught, inside a
  transaction or outside one. It reaches you directly, as the database raised it,
  and recovery logs neither warning.
- If something on the same connection hid the failure from recovery, such as a
  listener that caught it, recovery still stops after that step, but throws a
  `SwarmException` instead. Laravel does not retry that one automatically. What
  the step wrote between the loss and the check has already been committed.
- Failing a run dispatches `SwarmFailed` at once, and `SwarmChildFailed` when the
  run is a child swarm. If the transaction is lost after that, the retry fails the
  run again and dispatches them again, so make your listeners on both idempotent.

SQL Server is not checked. On any database, a transaction that is replaced by a
new one within the same step is not noticed.

## Edge Cases

- A signal delivered while the run is paused is accepted when the run has an
  open wait of that name, and the run continues once it is resumed. See
  [Signals While Paused](#signals-while-paused) for when it is recorded instead.
- A run waiting at a parallel join with an open wait is not released to its
  join until every wait is closed and every branch is done, whichever comes
  last. Under `fail_run` a failing branch still fails the run at once when the
  store implements `Contracts\ReleasesWaitingRunForFailure`, as the bundled store
  does; on a store without it, a later `swarm:recover` sweep fails the run once
  its waits have closed. See
  [Durable Hierarchical Parallel Flow](durable-execution.md#durable-hierarchical-parallel-flow).
- Accepting a signal while another wait is still open, or while the run is still
  waiting on its branches, leaves the run (and its history) `waiting`.
- A step that opens a wait and then throws a retryable exception leaves the run
  `waiting`: its retry is held until the run's last open wait closes. See
  [Durable Retries And Progress](durable-retries-and-progress.md).
- Cancelled runs ignore later signals.
- `wait()` on a run that has completed, failed or been cancelled leaves the run's
  history as it is: it keeps its ended status and finish time. See
  [Upgrading to v0.30.0](../UPGRADING.md#a-finished-runs-history-stays-finished-744).
- Duplicate signals with the same idempotency key return the stored outcome.
- Signals sent before a matching wait exists are still recorded on the run.
- Waits, signals, payloads, and metadata follow the same retention, capture, and
  redaction rules as other durable operational records.

## Testing

Use fakes for application-level intent:

```php
ApprovalSwarm::fake();

ApprovalSwarm::make()->dispatchDurable(['document_id' => 100]);

ApprovalSwarm::assertDispatchedDurably(['document_id' => 100]);
```

Use database-backed feature tests when you need to prove wait creation, signal
release, timeout recovery, paused behavior, or idempotency. `SwarmFake` does not
execute the durable runtime. A paused run accepts a signal only outside a
database transaction, so test that with `DatabaseMigrations` or
`DatabaseTruncation` rather than `RefreshDatabase` (see
[Signals While Paused](#signals-while-paused)).

## Related Documentation

- [Durable Execution](durable-execution.md)
- [Durable Webhooks](durable-webhooks.md)
- [Testing](testing.md#database-backed-durable-execution)
- [Durable Runtime Architecture](durable-runtime-architecture.md)
