# Upgrading Laravel Swarm

## Upgrading to swarm-does-what-you-set

### A swarm with more agents than its step limit now fails (#767)

A sequential or parallel swarm used to skip every agent past its step limit and still finish as
successful. It now throws a `SwarmException` before its first agent runs:
`<Swarm>: swarm has 11 agents but its step limit allows 10. Increase #[MaxAgentSteps] or [swarm.max_agent_steps], or remove agents.`

**Who is affected.** Any swarm whose `agents()` returns more agents than its limit. The default
limit is 10, so a swarm with 11 agents is affected without ever setting a limit. This includes
inline `Swarm::sequential()` and `Swarm::parallel()`. Hierarchical swarms are unchanged.

**What to do.** Raise the limit with `#[MaxAgentSteps]` on the swarm or `SWARM_MAX_AGENT_STEPS`,
on the web servers and on every queue worker, or remove agents. The agents that were being
skipped will now run and cost tokens once you raise the limit. To keep the result you get today,
remove the agents that are skipped.

**What changes at runtime.**

- `prompt()`, `stream()` and queue workers record the run as failed and dispatch `SwarmFailed`.
  The stored error text follows your capture settings, so it is redacted by default; the thrown
  exception has the numbers.
- `queue()`, `broadcastOnQueue()` and `dispatchDurable()` throw before anything is dispatched
  or written.
- A job queued before the upgrade fails when a worker picks it up.
- A required child swarm over the limit fails its parent.
- A durable run that started before the upgrade finishes on its stored step count.

### A swarm with `guardrails()` must implement `DefinesGuardrails` (#768)

A swarm with a public `guardrails()` method that does not implement `DefinesGuardrails` used to run with none of those guardrails. It is now refused with a `SwarmException` that names the swarm class and the interface, before any agent runs. `queue()` and `dispatchDurable()` throw when the swarm is dispatched.

```php
// Before: guardrails() was ignored
class ReviewSwarm implements Swarm { public function guardrails(): array { /* ... */ } }

// After
class ReviewSwarm implements DefinesGuardrails, Swarm { public function guardrails(): array { /* ... */ } }
```

- Adding the interface makes those guardrails start running, so they may now block runs that used to pass.
- If `guardrails()` is not for guardrails, rename it. A protected or private method is not refused.
- Fix the class before deploying: a job queued by the old version for such a swarm fails in the new worker.
- Durable runs already started are not refused; they continue without those guardrails until the class is fixed.
- A faked swarm (`YourSwarm::fake()`) does not reach the check.

## Upgrading to v0.30.0

### Order of the upgrade

This release has a migration. With database persistence:

1. Let running steps finish. A sequential run left between a recorded step and its
   checkpoint repeats that step once on the wrong input
   ([#726](#a-repeated-step-receives-its-original-input-726)).
2. Stop everything that runs the old code: the `swarm:recover` schedule, the queue workers,
   `swarm:relay` (its schedule or its daemon) and any process that starts runs. Stop a relay
   daemon with `SIGTERM` or `php artisan queue:restart`, not `SIGKILL`.
3. Run the two queries below that list affected runs, and cancel any run that must not
   continue: [parents that were never told their child ended](#a-child-swarms-input-is-kept-for-recovery-455)
   and [runs that would repeat a step](#a-repeated-step-receives-its-original-input-726).
4. If you do not want child inputs kept, set `SWARM_DURABLE_RETAIN_CHILD_INPUT=false`, and
   rebuild the configuration cache if you use one.
5. Update the package and run `php artisan migrate`.
6. Start only the new version, all workers together: old and new workers must not share
   runs ([#756](#a-queued-hierarchical-run-is-recovered-when-its-first-fan-out-was-not-saved-756)).
7. Run `php artisan swarm:health --durable`, then start the `swarm:recover` schedule. Its
   first sweeps can continue or fail runs that earlier versions left stuck, so expect
   `SwarmFailed`, `SwarmChildFailed` and `catch` callbacks for old runs.

**Companion packages.** The Pulse, Filament, MCP and memory-vector releases made for v0.29
require core `^0.29`, so Composer does not install them beside v0.30. Update each one you
use to a release that allows `^0.30` in the same `composer update`.

### `laravel/ai` 1.3.0 is now the minimum

Swarm now requires `laravel/ai` `^1.3.0`. It was `^1.0` (#722). Check what you have
installed:

```bash
composer show laravel/ai
```

If it is below 1.3.0, set your Swarm constraint to `^0.30.0` and update both together:

```bash
composer update laravel/ai builtbyberry/laravel-swarm
```

Updating Swarm alone is refused while your `composer.lock` holds an older
`laravel/ai`. If your own `composer.json` limits `laravel/ai` to a release below 1.3.0,
raise that too. The command installs the newest 1.x release your application allows.

**Why.** Two published advisories cover the older releases, so Composer's default
advisory policy refuses to install them:

- `PKSA-vfs7-5xz6-7srf` (medium): server-side request forgery via client-supplied file
  URLs, in 1.0.0.
- `PKSA-q4kk-fdbg-szk2` (low): remote attachment downloads have no size limit, in 1.0.0
  through 1.2.3.

1.3.0 is the first 1.x release outside both. Swarm's CI never ignores an advisory, so the
declared minimum is the oldest release Composer will install. See the
[Packagist advisory list](https://packagist.org/packages/laravel/ai/advisories).

**What you may notice.** Swarm needs no migration, config key or code change for this.
`laravel/ai` itself changed between 1.0 and 1.3:

- **Default models are newer (1.1.0 and 1.2.0).** An agent that names no model now uses
  its provider's new default, which can change its output and cost. To keep a model,
  name it on the agent, or set that provider's `models.text.default` in `config/ai.php`
  (for Azure, `deployment`).
- **A provider tool the provider does not support is skipped (1.1.0).** Most providers
  used to throw before sending the request; now the request goes out without that tool.
  If you need it refused, check it in your own code; see
  [native capabilities](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-capabilities.md).
- **A file attached by URL is refused if it is on a private or internal address
  (1.0.1).** This applies when your application downloads the file. List hosts you trust
  in `ai.remote_files.allowed_hosts`.
- **A file attached by URL is refused above 100 MB (1.3.0),** again when your application
  downloads it. Change the limit, in kilobytes, with `ai.remote_files.max_size`.
- **Custom classification providers and gateways need a new parameter (1.2.0).** See the
  [Laravel AI upgrade guide](https://github.com/laravel/ai/blob/v1.3.0/UPGRADE.md#upgrading-to-12-from-10).

If the update takes you to 1.4 or later, also read
[Native tool failures on `laravel/ai` 1.4](#native-tool-failures-on-laravelai-14) and
[Anthropic web-search citations on `laravel/ai` 1.4.1](#anthropic-web-search-citations-on-laravelai-141).

### A child swarm's input is kept for recovery (#455)

A new migration,
`2026_12_12_000001_add_recovery_input_to_swarm_durable_child_runs`, adds a nullable
`recovery_input` column to `swarm_durable_child_runs` (the table named by
`swarm.tables.durable_child_runs`). It changes no existing rows. With database
persistence, stop the workers and the `swarm:recover` schedule, run
`php artisan migrate`, then start only the new version: durable runs refuse to start
without the column. If your application turned off the package's own migration loading
(`LaravelSwarm::ignoreMigrations()` or `LaravelSwarm::$runsMigrations = false`) and runs
published copies, copy this one migration first with
`php artisan vendor:publish --tag=swarm-migrations`; step 5 of the v0.29 checklist below
says how to avoid duplicate copies. An older worker left running still recovers a child from its
redacted record, as it did before.

**What is stored.** By default Swarm now keeps the input a parent gives a child swarm,
in that column, until the child finishes, even when `swarm.capture.inputs` is off. It
is encrypted when `swarm.persistence.encrypt_at_rest` is on (the default), is never
shown by `swarm:inspect` or the companion dashboards, and is erased when the child
completes, fails or is cancelled. It holds what the running child's own context
already holds, but exists from the moment the child is recorded. To keep no copy, set
`SWARM_DURABLE_RETAIN_CHILD_INPUT=false` before you start the new version.

**What recovery does differently.** A child whose worker died before starting it is
started with its real input. If that input is not available (retention off, or the
child was recorded by an earlier version with input capture off), recovery fails the
child with `UnrecoverableChildIntentException` after
`swarm.durable.recovery.grace_seconds` and continues its parent. Before, it ran the child on the
text `[redacted]`. See
[Durable child swarms](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-child-swarms.md#a-worker-that-dies-before-starting-the-child).

**Children whose worker was killed while starting them.** `swarm:recover` now also fails a
child that a worker claimed more than `swarm.durable.recovery.grace_seconds` ago and that
has no run, and continues its parent. Before, the parent waited forever. The first sweep
after upgrading does this for children already in that state. If you run with a grace
period of 0, raise it above the time your application needs to start a child.

**Parents that were never told their child ended (#717).** If a child swarm was cancelled
while idle, or its worker died between ending the child's run and telling the parent, the
parent waited forever. `swarm:recover` on the new version delivers those outcomes in batches
sized by `--limit` (50 by default), so a large backlog takes several sweeps, and **the stuck
parents continue**. A run's deadline
(`swarm.timeout`, 300 seconds by default, or `#[Timeout]`) counts from its start, waiting
included, so:

- a parent past its deadline fails as timed out at its next step and dispatches
  `SwarmFailed`. With the default timeout and the default
  `swarm.durable.recovery.grace_seconds` (300), that is every parent stuck this way;
- a parent still inside its deadline runs its next agents.

To find the stuck parents before you start `swarm:recover` on the new version (with the
default table names):

```sql
SELECT children.parent_run_id, children.child_run_id, child_runs.status
FROM swarm_durable_child_runs AS children
JOIN swarm_durable_runs AS child_runs ON child_runs.run_id = children.child_run_id
JOIN swarm_durable_runs AS parents ON parents.run_id = children.parent_run_id
WHERE children.status IN ('pending', 'running')
  AND child_runs.status IN ('completed', 'failed', 'cancelled')
  AND parents.finished_at IS NULL;
```

It also lists a parent whose child ended only moments ago. It leaves out a parent whose
child's outcome is already on the child's row: earlier versions deliver those too.

To stop one from continuing, cancel it with `php artisan swarm:cancel <parent-run-id>`
first. If the child's run was already pruned, its outcome is lost and the child is recorded
as failed.

Cancelling an idle child now continues its parent at once and dispatches `SwarmChildFailed`
with a null `failure`. Cancelling a parent dispatches it for its idle children too, not only
for the running ones.

**Runs that could not be ended after their deadline (#720).** Three kinds of run could stay
unfinished forever: one whose worker was killed during a step and that was recovered after
its deadline, a parallel run whose branches finished after its deadline, and a parallel run
under the `fail_run` policy whose branch failed more than `swarm.durable.step_timeout` after
the fan-out. `swarm:recover` on the new version fails them, once their last lease and the
grace period have passed, so expect `SwarmFailed`, and any registered `catch` callback, for
old runs after upgrading. A parent waiting on one as a child swarm is told and continues, or
fails if it is past its own deadline.

**Custom stores.** The `DurableRunStore` method signatures are unchanged, but a store you
wrote yourself must change what some of them do to get this release's fixes:

- `recoverable()` and `recoverableBranches()` also return a retry whose deadline has passed
  and whose lease has expired (#657).
- `createChildRun()` leaves a claimed or completed child as it is (#713).
- `waits()` returns each wait's `name` and the `signal_id` that closed it (#665).
- `createWait()` refuses, before it writes, a wait on a queued hierarchical run whose first
  parallel group is not saved (#740).
- `recoverableQueuedResumes()` returns a run still at step index 0 only once its own durable
  lease is null or past (#756).

A `waitForBranches()` that
merges the metadata written by wait closers itself must now also keep
`durable_dispatched_child_swarms` (#638). A subclass of the
bundled database store that overrides `createChildRun()` should call the parent.
A subclass that overrides `undispatchedChildRuns()`, `childRuns()`,
`childRunForChild()` or `parentsWaitingOnTerminalChildren()` should know that recovery,
child completion, parent cancellation and parent reconciliation no longer call them. If you overrode `childRunForChild()` to give recovery
a child's real input, remove that override: recovery now uses the kept input.

`DurableSwarmManager::dispatchChildSwarm()` has a new last parameter, `bool $required = false`
(#716). Calls need no change. A subclass that overrides the method must add it.

**Rolling back.** Let pending children start or finish first, then stop the workers, the
`swarm:recover` schedule and `swarm:relay`, and roll back only this migration with the v0.30
package still installed:
`php artisan migrate:rollback --batch=<its batch> --path=vendor/builtbyberry/laravel-swarm/database/migrations/2026_12_12_000001_add_recovery_input_to_swarm_durable_child_runs.php`
(`php artisan migrate:status` shows the batch; pass your copy's path if you published it).
Dropping the column erases the kept inputs, and an earlier version recovers any child still pending from
its capture view. An earlier version also ignores `required` (#716): let parents with a
required child end first.

### A run waits at its checkpoint while a wait is open (#658)

A step checkpoint that commits while one of the run's waits is open now leaves the run
`waiting`. Earlier versions queued the next step anyway. There is no migration and no
setting.

**A wait with no timeout that nothing closes now holds the run**, where the run used to
go on. Give such a wait a timeout, or make sure something closes it.

This can hold a run that was already in flight. If an earlier version moved it past an
open wait, it stops at its next checkpoint until that wait closes. A timeout or a child
outcome closes it as usual. A signal sent before the upgrade was recorded but not
accepted. Once the run is `waiting`, send it again, with a **new idempotency key** if you
use one: the old key is answered as a duplicate. If the wait no longer matters, cancel
the run with `php artisan swarm:cancel <run-id>`.

The run's deadline (`swarm.timeout`, 300 seconds by default, or `#[Timeout]`) counts from
its start, time held included. A run released after its deadline fails as timed out at its
next step.

A wait opened by `wait()` or `dispatchChildSwarm()` while a step is running now holds the
run the same way, after the step's result is saved (#638). Earlier versions dropped that
result and ran the step again. If a step opened a wait only because it would be run again
afterwards, move the work that follows the wait into the next step.

**A wait or an ordinary child opened by the run's last step does not hold it.** The run
completes at once, and `SwarmCompleted` is dispatched before the wait closes. Earlier
versions left such a run `waiting` and repeated the step later. If the run must not
complete before an approval, open the wait in an earlier step. For a child, dispatch it
with `required: true` (#716): the run then waits for it.

Only the bundled database store and its subclasses hold the run. Nothing changes with a
custom or decorating `DurableRunStore`: a checkpoint still queues the next step while an
earlier wait is open, and a step that opens a wait while it runs is still repeated after
it. A run whose `open_wait_count` is `NULL`, which the package no longer counts, is held for
a wait opened by `wait()` or `dispatchChildSwarm()` while its step runs. A wait opened
before the step does not hold it by itself: the checkpoint still queues the next step,
except after the last step, when the run waits for a required child.

To find these runs after upgrading, list the unfinished runs that have an open wait with
no timeout (adjust the table names to your configuration). One that is `pending` or
`running` has not reached its next checkpoint yet. Runs that are waiting as intended are
listed too, and a wait named `child:...` closes when that child ends.

```sql
SELECT r.run_id, r.status, w.name, w.created_at
FROM swarm_durable_runs r
JOIN swarm_durable_waits w ON w.run_id = r.run_id AND w.status = 'waiting'
WHERE r.finished_at IS NULL AND w.timeout_at IS NULL;
```

### A repeated step receives its original input (#726)

A sequential durable step's output is now saved to the run's stored context with the
checkpoint that moves the run past the step. Earlier versions saved it just before, so a
step that ran again after a pause, a dead worker or a retried error could receive its own
earlier output as its prompt. There is no migration and no setting.

**A synchronous `SwarmStepCompleted` listener that reads `ContextStore`** now finds the
context as it was before that step: `data['last_output']`, `data['steps']` and the
context's artifacts do not include the step yet. Hierarchical runs already worked this way. Use the
event's `$output`, or, when output capture is off and you need the real text, the run's
memory:

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmMemory;
use BuiltByBerry\LaravelSwarm\Enums\MemoryScope;

$output = app(SwarmMemory::class)->get(MemoryScope::Run, $event->runId, 'last_output');
```

**A synchronous `SwarmStepCompleted` listener that writes `ContextStore`** during a
sequential run no longer changes what the next agent receives. When the step's checkpoint
commits, it saves the step's own context over what the listener wrote, with no error, so an
edited `last_output` and any added data or metadata are lost. If the checkpoint does not
commit, the listener's change stays, and the repeated step can see it.

**A run that ends before the step runs again**, because it was cancelled or timed out,
no longer has the discarded attempt's output in its final `ContextStore` row. The attempt
stays in the run's recorded steps, and its tokens stay in that row's `usage` metadata. The
run's history can still show the discarded output after a timeout, as before.

**`completed_steps`** in a sequential run's stored context, and in the metadata of its later
events, now counts the steps checkpointed so far. It stayed 0 before. The last step
completes the run instead of checkpointing, so a finished three-step run shows 2.

A run that an earlier version already left between a recorded step and its checkpoint
still repeats that step once with the wrong input: the original was overwritten. This is a
run that was paused while a step ran, is waiting to retry a step that was recorded, or lost
its worker at that point. Let running steps finish before you stop the old workers. Then,
before you start the new ones or resume anything, list the runs in this state (adjust the
table names to your configuration). If a run's result matters, cancel it and start it again.
A run whose worker died stays `running` until a new worker picks it up; it is then
cancelled without calling an agent.

```sql
SELECT r.run_id, r.status
FROM swarm_durable_runs r
JOIN swarm_run_steps s ON s.run_id = r.run_id AND s.step_index = r.next_step_index
WHERE r.topology = 'sequential' AND r.finished_at IS NULL;
```

### A context write nested inside another one is kept (#667, #733)

Every writer of a durable run's stored context that another write of the run can run
inside (a signal, a wait timeout, a child's outcome, a child's dispatch record, a step's
usage, a sequential or hierarchical step checkpoint, a fan-out, the run's completion, and
its failure or cancellation) reads the context with a locking read, changes it and writes it back. Earlier versions
lost a write of the **same run** that your code made in between, in the same database
transaction, for example from a `DB::listen` callback, a `beforeExecuting` hook or a model
hook: the outer write put the older context back with no error. Now the outer write lands
only while the row's metadata is still what it read. If it is not, it reads the row again,
applies only its own change to it and writes that, so both writes are kept. A signal, wait
timeout or child outcome sent this way is accepted like any other; once a run has failed or
been cancelled, a signal or timeout is refused as before, but a child's outcome can still be
delivered and is kept. There is no migration and no setting.

**Capture.** A wait closer, a child's dispatch record and a step's usage now write only the
context's metadata. If `swarm.capture.active_context` is turned off while a run is open,
they no longer replace the input, data and artifacts stored before with the redacted form.
The run's next write of its whole context does: its next step checkpoint or fan-out, its
completion, or its failure or cancellation. A run that makes none of these writes again
keeps them as they were until its context expires.

**Custom context stores.** `DatabaseContextStore` is `@internal`; if you subclass it
(unsupported):

- On a row that exists, the durable writers no longer write through `put()`. A closer, a
  dispatch record and a step's usage use `putMetadataIfUnchanged()`; a sequential step
  checkpoint, a queued hierarchical fan-out, the completion, a failure and a cancellation
  use `putIfMetadataUnchanged()`. `put()` is still used to write a row that does not exist
  yet. A subclass that overrides `put()` to change how a row is written must also cover
  these two methods:
  - `contextRowValues()`, the protected method `put()` and `putIfMetadataUnchanged()` build
    the whole row in; overriding it instead of `put()` covers both.
  - `putMetadataIfUnchanged()`, which writes the metadata alone and does not build the row
    in `contextRowValues()`.

  A hierarchical checkpoint and the other fan-outs write the row from
  `DatabaseDurableRunStore` (below).
- The durable writers read the row through `findForWrite()` and `findMetadataForWrite()`,
  and so does `DatabaseDurableRunStore` for a hierarchical checkpoint and a fan-out, when
  the bound context store is a `DatabaseContextStore` on the same connection. An override
  of `findForUpdate()` or `findMetadataForUpdate()`, as the v0.29.0 notes describe, still
  applies: those two read through it. An override that returns `null` for a row that
  exists now fails with a `SwarmException` naming it.
- A subclass that already declares a method named `findForWrite()`,
  `findMetadataForWrite()`, `putMetadataIfUnchanged()`, `putIfMetadataUnchanged()` or
  `contextRowValues()` must match the new signatures, or PHP refuses to load it.

**Custom durable run stores.** A subclass of `DatabaseDurableRunStore` that replaces
`waitForBranches()`, `checkpointHierarchicalStep()` or
`checkpointHierarchicalStepWithNativeResult()` should keep their context write: merge the
keys wait closers write (`durable_signals`, `durable_wait_outcomes`, `durable_child_runs`
and `durable_dispatched_child_swarms`) from a locking read of the row into the context,
then write only while the row's metadata is still what that read returned, reading it
again and merging again otherwise. An implementation of `DurableRunStore` written from
scratch carries the same obligation, stated on those methods.

**If a write cannot land.** A durable context write that keeps missing fails with a
`SwarmException` naming the run rather than writing over a newer row; see
[Durable Waits And Signals](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#signals-sent-while-another-wait-of-the-run-is-closing).

### A wait closed inside another close no longer leaves the run waiting (#729)

A wait closer (a signal, a wait timeout or a child's outcome) closes its wait and then
describes the run from its open waits. Earlier versions could leave a run stuck when your
code closed the run's **last** other open wait in the same database transaction right after
that read, for example from a `DB::listen` callback: the run stayed `waiting` with no open
wait, its `open_wait_count` read 0 (or `NULL`), and nothing moved it again. That close now
releases the run, and the next step runs once. Its job may be queued twice, once by each
close; the second finds the step already taken and does nothing. Nothing changes for a run
with another wait still open, or for closes that are not nested this way.

**Custom stores.** A subclass of the bundled store that replaces `syncRunWaitSummary()`, or a
custom store with its own write of the run's wait summary after a close, should make that
last write conditional on the run row as it is then: for a run that counts its waits, that
`open_wait_count` is still above 0; for one that does not, that its status is still the one
it was locked with. Otherwise a close nested before that write can leave the run waiting.

**Runs already stuck this way.** The upgrade does not release them. This lists every
unfinished run that is `waiting` with no open wait and no branch at its node, which is how
such a run looks (adjust the table names to your configuration):

```sql
SELECT runs.run_id, runs.open_wait_count, runs.current_node_id, runs.updated_at
FROM swarm_durable_runs AS runs
WHERE runs.status = 'waiting'
  AND runs.finished_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM swarm_durable_waits AS waits
                  WHERE waits.run_id = runs.run_id AND waits.status = 'waiting')
  AND NOT EXISTS (SELECT 1 FROM swarm_durable_branches AS branches
                  WHERE branches.run_id = runs.run_id
                    AND branches.parent_node_id = runs.current_node_id);
```

It has the same conditions as the query for the runs [an earlier version left stranded](#the-last-wait-close-always-continues-the-run-656),
so it lists those too. Decide for each one whether to cancel it (`swarm:cancel`) or start
it again from your application. The package has no supported command that releases such a
run. There is no migration and no setting.

### A finished run's history stays finished (#744)

No action is needed unless you extend `DatabaseRunHistoryStore`. On database persistence,
a status write that `DatabaseRunHistoryStore::update()` makes without an execution token
now writes nothing once the stored status is `completed`, `failed` or `cancelled`. Before,
only a write of one of those three statuses was refused, so `wait()` on a finished run set
its history back to `waiting`. The check is part of the same UPDATE, so a write nested on
the same connection between a check and the write cannot get past it.

This covers status writes made through `update()` without a token, including the `running`
write `syncDurableState()` makes when a step starts. It does not cover:

- `start()`, which still resets the history of a reused run ID for the new run (a run ID
  that belongs to a durable run is now refused before `start()`; see
  [#748](#a-run-id-that-belongs-to-a-durable-run-is-refused-748));
- writes made with an execution token, which are guarded by the lease as before;
- writes that change no status, except the crash-recovery reclaim of a queued
  continuation's lease below and the context a child's outcome writes while its parent
  fails or is cancelled (#737, below).

Two writers that check the stored status with a locking read and then write decide it in
their own write too (#745), so a cancel or failure nested on the same connection between
the read and the write is kept:

- **The continuation lease of a queued hierarchical run.** It is taken only while the
  history is still `waiting`, and a crash-recovery reclaim only while the row still has the
  status, execution token and lease the read saw. Over a nested cancel the continuation
  takes no lease and does not run. A lease that expired less than a second ago is still
  reclaimed.
- **`recordPreflightFailure()`.** The failure is written only to an open history, or as a
  new row when the run has none. A row another write creates before that check keeps its
  ended status; if another writer inserts the row after the check, the insert error is
  raised, as in v0.28. A preflight
  failure that loses keeps the run's ended history and does not arm `catch` callbacks. The
  caller can still dispatch `SwarmFailed` for the rejected attempt.

Histories that an earlier version already set back to an open status are not repaired.
The cache history store is unchanged.

**Subclasses.** `DatabaseRunHistoryStore` is `@internal`. A subclass that inherits
`update()`, `syncDurableState()`, `acquireQueuedRunContinuationLease()` and
`recordPreflightFailure()` needs no change.

- A subclass that overrides `update()` must keep sending a status write without a token
  through the new protected `updateOpenHistory(string $runId, array $values): int`, or put
  the same condition on the stored status into its own UPDATE.
- A subclass that overrides `updateOpenHistory()` must keep that condition in the same
  statement. It returns the affected-row count: 0 for a finished or missing history, and
  on MySQL also for an open row the write did not change.
- A subclass that replaces `syncDurableState()` must route its status writes without a
  guard token the same way, including the `running` write that installs a step's new
  token and lease. A call that asks for `failed` or `cancelled` without finishing the
  history writes no status at all (#737, below).
- A subclass that overrides `acquireQueuedRunContinuationLease()` must keep the status
  condition (and, for a reclaim, the token and lease it read) in its UPDATE and return the
  lease only when that UPDATE took the row.
- A subclass that overrides `recordPreflightFailure()` must write an existing history
  through `updateOpenHistory()` and settle `catch` callbacks only when its write recorded
  the failure. The bundled store inserts a missing row through the new protected
  `insertPreflightFailure(string $runId, array $values): bool`.
- A subclass that already declares a method named `updateOpenHistory()` or
  `insertPreflightFailure()` must give it a compatible visibility and signature, or rename
  it.

A `RunHistoryStore` implementation that does not extend `DatabaseRunHistoryStore` gains
no new method and is unaffected.

### A child's outcome delivered while its parent fails or is cancelled keeps the parent's history finished (#737)

No action is needed unless you extend `DatabaseRunHistoryStore`. A `syncDurableState()`
call made without an execution token, with `$finished` false, that asks for `failed` or
`cancelled` now writes only the run's context, metadata, artifacts and expiry, through
`updateOpenHistory()`, and only while the history is still open. It leaves the status,
the finish time, the error and the callbacks to the run's own failure or cancellation.
Such a call comes from a child's outcome delivered while its parent fails or is
cancelled. Before, it wrote the terminal status with no finish time, and for `cancelled`
discarded the callbacks, so the parent's own failure or cancellation then found an ended
history and wrote nothing. Calls that ask for `completed`, carry an execution token or
finish the history are unchanged.

- A subclass that overrides `update()` no longer sees this write. One that overrides
  `updateOpenHistory()` does.
- A subclass that replaces `syncDurableState()` must not write `failed` or `cancelled`
  from such a call.

Histories already left `failed` or `cancelled` with no finish time are not repaired. The
cache history store is unchanged. There is no migration and no setting.

### A run's history keeps a nested close, and a paused run's history says paused (#735)

No action is needed unless you read a paused run's history status or extend
`DatabaseRunHistoryStore`.

**A close nested late in a writer's transaction.** The stored context already kept a signal,
wait timeout or child outcome that your code delivered inside another write of the same run
([#667, #733](#a-context-write-nested-inside-another-one-is-kept-667-733)). The run's history
did not when the close came after that writer had saved the context: the writer then put its
older copy in the history, which could also stay `waiting` or `running` for a run that the
close had released. A child's outcome delivered while its parent finished could be missing
from the parent's history for good. The history now holds both, and its status follows the
run. The history of a run waiting at its parallel branches still says `running`, as before.
[Durable Waits And Signals](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#signals-sent-while-another-wait-of-the-run-is-closing)
lists the closes this does not cover.

**A paused run.** `wait()` and `dispatchChildSwarm()` on a paused run set its history to
`waiting` while the run itself stayed `paused`. The history now says `paused` too, whether or
not anything is nested. If a dashboard or query counts such runs by history status, they move
from `waiting` to `paused`. Resuming sets both to `waiting` while the wait is open.

**Extra queries.** Each durable write of the history is followed, in the same transaction, by
a read of the run, history and context rows. A matching history incurs reads only. A history
that lacks a signal, wait outcome or child entry its context holds, for example one written by
an earlier version, gains it at the run's next durable write. Finished histories are not
repaired. When your own metadata has a key that begins with a NUL byte, such a repair can store
an empty JSON object elsewhere in that history as an empty list.

**Subclasses and custom stores.** `DatabaseRunHistoryStore` is `@internal`; if you subclass it
(unsupported):

- The check is the new `keepNestedCloses()`, which `syncDurableState()` calls after its write.
  An override of `syncDurableState()` that does not call the parent must call it after a
  write that leaves the history open, inside the same transaction: with `followRun: true`
  when it was given no execution token, and otherwise with the run ID alone.
- The run's completion, failure, cancellation and step checkpoints call it themselves, so
  those writes, and an override of `complete()` or `fail()`, need no change.
- A subclass that already declares `isOpen()`, `keepNestedCloses()`,
  `statusAfterNestedClose()`, `lockedRunStatus()`, `closerKeysMissingFrom()`,
  `boundContextStore()` or another method of the same name as a new one must rename it or
  match its signature.
- The check needs the bound `ContextStore` to be a `DatabaseContextStore` on the same
  connection, as durable runs do. With any other store it does nothing, and the history is
  written as before.

The `RunHistoryStore` contract gains no method, and the cache history store is unchanged. There
is no migration and no setting.

### A run ID that belongs to a durable run is refused (#748)

No action is needed unless you start ordinary runs under run IDs you also give to
`dispatchDurable()`, for example an idempotency key shared between the two.

`prompt()`, `run()`, `stream()`, `broadcast()`, `broadcastNow()`, `queue()` and
`broadcastOnQueue()` now throw `DurableRunIdInUseException` when given a `RunContext` whose
run ID belongs to a durable run, live or ended. They throw before the call's own
validation, before input guardrails, before any agent runs and before anything is
written. Before, these calls ran under the durable run's ID and wrote over its history,
stored context and callbacks. `stream()` throws when it is called, not when the stream is
read. Give each run its own run ID; `RunContext::from()` without `runId:` always does.

**Queued jobs.** A queued `InvokeSwarm` or `BroadcastSwarm` job (and their native-input
variants) handled under such an ID now throws from `handle()`. With valid input, an
`InvokeSwarm` job used to do nothing. It can only collide when the job was queued before
`dispatchDurable()` took the ID. With `swarm.queue.tries` above 1, Laravel retries the job
before marking it failed.

**`dispatchDurable()`.** Valid input under an existing ID is refused by the durable row, as
before. Input that an input guardrail rejects still throws `GuardrailViolation` and still
dispatches `SwarmFailed` and the `run.failed` audit for the rejected attempt. It no longer
writes the durable run's history. Both of those still carry the durable run's ID, so a
listener keyed on run ID sees `SwarmFailed` for a run that may still be running.

**What it costs.** One indexed `exists` query on `swarm_durable_runs` per call given a
`RunContext`, when any of `swarm.persistence.driver`, `swarm.history.driver` or
`swarm.context.driver` is `database`. A process with all three on `cache` makes no query.
A missing durable table owns nothing.

**What it does not cover.**

- A custom `DurableRunStore` binding: the check reads the bundled
  `DatabaseDurableRunStore` and its subclasses only.
- A run ID whose durable row was pruned.
- A durable run created after the check, including one committed while the caller's own
  transaction holds an older snapshot (MySQL, MariaDB or PostgreSQL `REPEATABLE READ`).
- A stream obtained before the ID became durable and read after.
- A multi-worker queued hierarchical run's own durable record, which belongs to an ordinary
  queued run and is not counted.

### The relay runs `deferred` steps in its own cycle (#705)

`swarm:relay` now runs a step, branch or queued hierarchical resume routed to a
`deferred` queue connection inside its drain, apart from your application's other
`defer()` callbacks, and deletes the outbox row only after the job has run. Before, it
deleted the row as soon as the callback was registered, and the job usually ran only when
the command completed successfully: at daemon exit, never after a failing one-shot run,
and not at all if the process was killed. The relay and `swarm:health` now read stored
connection names as Laravel reads them: `''` and `'0'` store no name (Laravel routes such a
job when the relay pushes it), `'null'` is the null driver, and a connection the queue
manager has already resolved is used after its configuration is removed. The `background`
driver is unchanged (#738).

**Eager dispatch no longer pushes steps and branches on `deferred`.** With
`swarm.durable.eager_dispatch` on, steps and branches on a `deferred` connection (or a
failover chain that can reach it before a terminal member) now wait for `swarm:relay`
instead of being pushed when their transaction commits. There is no setting to restore the eager push. It registered a process-local callback whose execution depended on a later Laravel flush. If the process exited before an eligible flush, the callback was lost.
If you use eager dispatch on `deferred` and need sub-minute delivery, run
`swarm:relay --daemon` under a supervisor (see
[Daemon relay](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#daemon-relay)) or move durable steps to a
worker-backed connection. The relay runs each `deferred` step inside its drain, so keep
`swarm.durable.relay.reservation_timeout_seconds` (default `60`) above `--limit` times
the slowest step, or lower `--limit`.

If the installed `DeferredCallbackCollection` does not keep its callbacks the way the
relay isolates them with, the relay stops the batch without running the job's deferred callback and throws
`DeferredIsolationUnsupportedException`, which names the framework version and
identifies the accepting queue connection when the push exposes it. The run drains the other selected lanes before it fails.
Earlier successes of the batch are deleted while the relay still owns their reservations
(an earlier transient failure stays reserved, as usual); the affected and later rows are
reclaimed after `swarm.durable.relay.reservation_timeout_seconds`, and the relay stops again
on the same row until the cause is removed. The exception is public: catch it around
`DurableOutbox::drain()` to read `result`, `entryId` and `connection`. See
[When the relay stops on a deferred row](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#when-the-relay-stops-on-a-deferred-row) for the
recovery steps.

**A subclass of `DatabaseDurableOutbox` that overrides `dispatchEntry()`.**
`DatabaseDurableOutbox` is `@internal`; if you subclass it (unsupported), the protected
signature is now

```php
protected function dispatchEntry(object $entry, DurableJobDispatcher $jobs, ?QueueManager $queues): mixed
```

(it was `dispatchEntry(object $entry, array $knownConnections, DurableJobDispatcher $jobs): void`).
Validate a stored connection name the way the relay does, with the `@internal`
`BuiltByBerry\LaravelSwarm\Support\QueueConnectionName::unresolvable()`, instead of
the removed list of known connections, or leave validation to `parent::dispatchEntry()`. An override must return the bus push result of the
accepting queue (a `DeferredCallback` on `deferred`); otherwise the relay cannot run that
step in its cycle, and on `deferred` the job waits for the end of the command as before.
A plain `UnexpectedValueException` thrown from an override of `dispatchEntry()`,
`extractStepIndex()` or `extractBranchId()` no longer deletes the row: the relay keeps it
and retries it (#741). Throw the `@internal`
`BuiltByBerry\LaravelSwarm\Persistence\Exceptions\InvalidOutboxEntryException` for a row
that can never be delivered.

**A custom `DurableJobDispatcher` that intercepted relay pushes.** `DurableJobDispatcher`
is `@internal`; if you extend it (unsupported), note that the relay now calls
`pushStep()`, `pushBranch()` and `pushQueuedResumeById()`, which return the push result,
instead of `dispatchStep()`, `dispatchBranch()` and `dispatchQueuedResumeById()`. Move a
relay override to the `push*` method; ordinary direct recovery still uses `dispatch*`.
Observe eager on-commit pushes with `Queue::fake()`.

No migration and no new setting.

### `swarm:relay` can exit 1 where it exited 0 (#741)

When a queue listener, a payload hook or the queue driver throws an
`UnexpectedValueException` while the relay delivers a valid row, the relay now counts the row
as `failed` and keeps it. Before, it counted it as `skipped` and deleted it. A single-batch
`swarm:relay` that meets this exits 1 and records `transient_failure`. Check a scheduler or
monitor that alerts on that exit code. The row is delivered again after
`swarm.durable.relay.reservation_timeout_seconds`, and again after each further timeout until
the cause is fixed.

### `recover()` inside your own transaction can throw after a deadlock (#670, #739)

This affects recovery inside an application transaction on the database connection Swarm
uses. That includes calling `recover()` directly or calling `Artisan::call('swarm:recover')`
on that connection. A normal standalone or scheduled `swarm:recover` invocation starts
without an application transaction, so it does not rethrow; a close there is now retried
first ([#662](#a-signal-wait-timeout-or-child-outcome-is-retried-after-a-deadlock-662)).

Before, when closing a timed-out wait failed, `recover()` always logged a warning and went
on. After a MySQL deadlock that was wrong: MySQL had already rolled your whole transaction
back, so every wait recovery closed after it was written outside any transaction, and your
transaction's own writes were gone. Now, when a close fails and its savepoint cannot be
rolled back, `recover()` stops and rethrows the failure (for a MySQL deadlock, Laravel's
`DeadlockException`). If the exception escapes the outermost `DB::transaction(..., attempts: 3)` callback,
Laravel retries that callback while attempts remain and it recognizes the exception as
a concurrency error. An InnoDB deadlock and a lock-wait timeout that ended the transaction
are examples. Laravel passes a nested concurrency error outward and does not automatically
retry an unrecognized error. Each retry selects the waits that are eligible at that time.
If you manage the outermost transaction yourself, roll it back through Laravel before
retrying or leaving eligible waits for a later `swarm:recover`.

On a retry, events already dispatched and jobs already pushed or run in the failed attempt
can happen again. A duplicate step job normally returns when the step has advanced or another worker holds
its lease. If a step ran inside the failed transaction, for example on the `sync` queue,
rollback undoes its database checkpoint. The step can run again and repeat an external
effect. A job deferred until commit does not run from the rolled-back attempt. Make a listener of your own on `SwarmWaitTimedOut` idempotent.

**Logs.** In this case one warning is logged, starting "laravel-swarm: could not roll a failed
durable wait timeout back to its savepoint" as before; its text now ends "recovery stops and
rethrows the failure: do not commit that transaction.", and it carries the error the close
failed with as `cause_exception` and `cause_message`. The "skipping a timed-out durable wait during
recovery" warning, which earlier versions also logged here, is not. Adjust a log alert that
matched either full message.

The rule is whether the close's own savepoint can still be rolled back. When rollback to that savepoint succeeds, recovery logs the close failure and continues.
Typical examples are an InnoDB row-lock timeout with `innodb_rollback_on_timeout=OFF`
(the default) and a PostgreSQL deadlock from which the savepoint restores the transaction.
With `innodb_rollback_on_timeout=ON`, an InnoDB row-lock timeout rolls back the whole
transaction and removes the savepoint. Recovery also rethrows if application code removed
the closer's savepoint, for example by rolling back to an older one. Outside a
transaction, a close that still fails after its retries is logged and skipped.

**The join steps stop too (#739).** Earlier in the same sweep, recovery puts stranded queued
hierarchical runs back at their boundary and releases or fails runs that wait at their join.
When one of those steps loses your transaction, as a MySQL deadlock does, `recover()` now
stops and rethrows the failure instead of logging it and going on. One warning is logged,
starting "laravel-swarm: the application transaction ended while recovery was running inside
it", with the rethrown failure as `exception` and `message`; the "it is retried on the next
sweep" warning for that step is not.

A failure that leaves your transaction open is logged and skipped as before. On Postgres an
error in a step without its own savepoint, such as the first write that fails a run or
recovery's own bookkeeping, leaves the transaction open but aborted: recovery logs the step,
and its next query throws SQLSTATE 25P02, which Laravel does not retry. Roll back and run it
again. This is also as before.

An error from the query that selects the waiting runs still reaches you directly, as the
database raised it, with neither warning logged.

Failing a run dispatches `SwarmFailed` at once, and `SwarmChildFailed` when the run is a child
swarm. When the transaction is lost after that, your retry fails the run again and dispatches
them again. The next sweep did the same before. Make your own listeners on both idempotent.

If a listener or logger on the same connection hid the failure, recovery throws a
`SwarmException` instead, which Laravel does not retry automatically. Inside a transaction on
MySQL and MariaDB, `recover()` runs a few extra `DO 1` statements to read the transaction's
state: a few on a sweep with nothing to recover, and one or two more for each join it handles.
A subclass of the internal `DurableRecoveryCoordinator` that overrides
`repairStrandedQueuedHierarchicalJoins()` or `settleWaitingJoin()` must add the new last
parameter, `bool $inTransaction = false`. See
[Timeouts](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#timeouts).

There is no migration and no setting.

### A queued hierarchical run is recovered when its first fan-out was not saved (#756)

This applies to `queue()` runs with hierarchical `multi_worker` coordination. When the
worker died, or lost its lease, while the run's first parallel group was being saved,
`swarm:recover` used to fail the run. It now continues it from the stored route plan.

- **Which workers run again.** The workers before the first parallel group, once more for
  each recovery at this point. A plan with one worker before the group calls it twice when
  the first fan-out is lost once. The coordinator is not called again, and this recovery
  does not repeat the branches. If a tool of a worker before the group has side effects, make it idempotent.
- **What still fails.** An ordinary error that rolls the first fan-out back, such as a
  lock-wait timeout or an exception from your branch routing, fails the run with that error,
  as before. A recovery that hits one fails the run too, and so does an error from a worker
  that runs again, such as a provider error or the swarm timeout.
- **When it is recovered.** After the run's queue lease and
  `swarm.durable.recovery.grace_seconds`, and not before the durable lease taken to save the
  group (`swarm.durable.step_timeout`) has passed. There is no limit on these recoveries: if
  the workers before the group need longer than the resume job's timeout
  (`swarm.durable.step_timeout` plus `swarm.durable.job.timeout_margin_seconds`), raise the
  first. `php artisan swarm:cancel <run-id>` stops a run that keeps being recovered.
- **Runs stranded before you upgraded** are recovered as well. One whose durable record has
  no route plan, because its worker died between writing the two, still fails; the two are
  now written together.
- **A custom run history store** that extends `DatabaseRunHistoryStore` and builds its own
  `QueuedRunAcquisition` must pass `reclaimed($token, replaysFirstFanOut: true)` to allow
  this, as `ClaimsQueuedRunExecution` describes. Without it no worker is called and the
  resume job throws. The run stays `running` and is tried again on later sweeps until you
  fix the store or cancel the run.
- **During a rolling deploy** a resume handled by a worker still on the old code fails such a
  run, as before. Replace all workers together.

### A wait opened too early on a queued hierarchical run is refused (#740)

This concerns a hierarchical swarm run with `queue()` while
`swarm.queue.hierarchical_parallel.coordination` is `multi_worker`, on the bundled
database store.

**A new exception.** `DurableSwarmManager::wait()` and `dispatchChildSwarm()` now throw a
`SwarmException` when they are called on such a run after its durable record is created and
before its first parallel group is saved. The message says that the run's `first parallel
group has not been saved yet, so nothing was written`. Before, the wait was created and the
run then never moved again. Open the wait once the run is waiting on its branches. If your
code makes the call from inside the run's own worker, such as in a query listener or a
database hook, and does not catch the exception, the run fails.

**A write inside the fan-out is kept.** A wait, signal, wait timeout or child swarm that your
code makes in the same database transaction as the fan-out, once that transaction has put the
run in `waiting`, is now saved with it. Before, the fan-out was rolled back and the accepted
signal was lost. A wait opened earlier in that transaction is refused.

**An accepted signal can still be lost in one case.** A signal accepted inside the fan-out's
transaction goes with it if that transaction rolls back or its worker is killed before it
commits, and so does the wait it closed. Sending the signal again is not enough: it is not
accepted until the wait is open again. If the run failed, dispatch it again. If it is still
active, open the wait again once the run is waiting on its branches, then send the signal. The
worker warns when the fan-out's own transaction fails. It cannot warn when it is killed, or
when a transaction of yours around the whole job rolls back later. A signal sent from anywhere else is not
affected.

**New warnings.** These were silent. If you alert on warnings, expect:

- `a queued swarm worker lost the execution lease of its run and stopped`, from a run
  started with `queue()`. `failure`, when present, names the error the worker could not record.
  Expect it too when you cancel a run while its worker is running.
- `a queued hierarchical fan-out failed and was rolled back`. The exception is still thrown.
- `a queued hierarchical fan-out reported an error after its writes were made`. Check the run
  before you repeat a wait or a signal.

Each carries `run_id`, `swarm_class` and the exception's class. There is no migration and no
setting. A custom `DurableRunStore` should refuse the early wait in `createWait()` as well. A
subclass of the bundled store that overrides `lockRunRow()` must also return
`coordination_profile` from it.

### A signal, wait timeout or child outcome is retried after a deadlock (#662)

No configuration, migration or signature change. When `signal()`, a wait timeout
closed by `recover()`, or a child swarm's outcome fails with a database concurrency
error that Laravel recognizes, such as a deadlock, the package now runs that
transaction again, up to three attempts in all. Before, a step that reached a declared
`#[DurableWait]` boundary could deadlock on MySQL with one of these closing another wait
of the same run: `signal()` threw SQLSTATE 40001, and a timeout or child outcome was left
for a later `swarm:recover` sweep. When the attempts run out the failure is reported as
before: `signal()` throws, and recovery logs the timeout or child outcome it could not
deliver, goes on, and tries it again on a later sweep.

Inside a database transaction of your own on the swarm connection the close still gets one
attempt. `signal()` throws its failure to you, as before. After a MySQL deadlock there,
`recover()` now stops and rethrows
([#670](#recover-inside-your-own-transaction-can-throw-after-a-deadlock-670-739)); it logs a
failed timeout whose savepoint it could roll back and goes on, so your transaction can
commit with that wait still open, and a later sweep closes it.

Check these if they apply to you:

- **A lock-wait timeout is retried too, where Laravel recognizes it** (MySQL and MariaDB
  by default). A call blocked on one stuck row can wait for up to three timeouts before
  it throws, not one.
- **Code of yours that runs inside the close runs again on each attempt**, for example a
  query listener. The rolled-back attempt's database writes are undone, but an event,
  audit record or external call it made is not. If a listener signals another wait there
  and is written to fire only once, that signal is rolled back with the failed attempt
  and is not sent again, although its call returned accepted. Send such a signal after
  the transaction commits, or call the outer `signal()` inside your own
  `DB::transaction()` and decide there what to retry.
- **A custom `DurableRunStore`** must write on the swarm database connection when it
  closes a wait, so that a failed attempt is undone before the next one. If yours commits
  a close elsewhere, the next attempt finds the wait closed and reports it as not
  accepted, instead of throwing the first error.

## Upgrading to v0.29.0

### Required for every upgrade to v0.29.0

Do these in order.

1. **Stage the v0.29 release.** Require `builtbyberry/laravel-swarm` `^0.29.0`
   and Laravel 13.46.0 or a later 13.x release. The
   [upgrade assistant](#upgrade-assistant)'s dependency action edits the Swarm
   constraint, keeping an exact pin exact, but it blocks its edits while your lock
   holds a Laravel below 13.46.0: update Laravel first
   (`composer update laravel/framework`) and preview again, or edit `composer.json`
   by hand and run one combined Composer update. Composer refuses this release on
   an older lock. See
   [Laravel 13.46.0 is now the minimum](#laravel-13460-is-now-the-minimum). Install
   the result where it does not serve traffic yet, together with the code changes
   in steps 2 and 3, before anything boots it (a Composer script that runs Artisan
   boots the application). Run steps 4, 5 and 7 from that staged release; it goes
   live at step 8.
2. **Update code that implements or extends the durable stores.** An
   application-bound `DurableOutbox` must take the new signatures before it is
   deployed, whether or not eager dispatch is on: PHP rejects the old ones when the
   class loads ([Custom `DurableOutbox` implementations](#custom-durableoutbox-implementations)).
   Custom or extending `DurableRunStore` and `ClaimsQueuedRunExecution` stores have
   new rules ([A branch join waits for open waits](#a-branch-join-waits-for-open-waits),
   [A queued-hierarchical resume runs only once its join is released](#a-queued-hierarchical-resume-runs-only-once-its-join-is-released),
   [The last wait close always continues the run](#the-last-wait-close-always-continues-the-run-656)),
   and subclasses of the internal database stores have signature changes
   ([v0.29.0 outbox changes](#v0290-outbox-changes-676)).
3. **Review code that calls `resume()`, `wait()` or `signal()`,** which throw
   `SwarmException` in new cases, and `durableWaits()` / `durableChildSwarms()` implementations,
   which now run inside the checkpoint transaction and may run again. See
   [Concurrent wait creation and resume](#concurrent-wait-creation-and-resume),
   [Wait creation at branch joins](#wait-creation-at-branch-joins) and
   [A wait closed inside an older application transaction](#a-wait-closed-inside-an-older-application-transaction).
4. **Rebuild the configuration cache** from the staged release if you cache it.
   Keys missing from a published `config/swarm.php` are filled from the package
   defaults; compare a published copy with the package config for values you
   override. See [Published Config And Migrations](#published-config-and-migrations).
5. **On database persistence, if you turned off the package's own migration
   loading with `LaravelSwarm::ignoreMigrations()` or
   `LaravelSwarm::$runsMigrations = false` and run published copies instead,** copy
   the three new v0.29 migrations into your application before migrating:
   `php artisan vendor:publish --tag=swarm-migrations`. If the package still loads
   its own migrations, do not publish them as well: keep one source, or a re-dated
   copy and the package's original are found under two names. With Laravel's
   `database.migrations.update_date_on_publish` on (the Laravel application
   skeleton's `config/database.php` sets it to `true`), the command renames each copy to the
   current date and also copies again every package migration whose original file
   name is not in `database/migrations`, so your earlier, renamed copies are copied
   a second time. For each migration keep the file you already have, and add only
   those of `add_wait_generation_to_swarm_durable_runs`,
   `add_creation_generation_to_swarm_durable_waits` and
   `add_open_wait_count_to_swarm_durable_runs` you do not yet have (a re-upgrade
   after a rollback may already have some). Delete every other new copy before you
   run `php artisan migrate`.
6. **Drain (database persistence).** Stop every process that creates or closes durable waits (web,
   console, queue workers, `swarm:relay`, the `swarm:recover` schedule,
   application processes) and let their transactions finish.
7. **Migrate (database persistence):** `php artisan migrate`. It adds `wait_generation` and
   `open_wait_count` to `swarm_durable_runs` and `creation_generation` to
   `swarm_durable_waits`, and counts the open waits of every unfinished run. If your
   database ran an untagged v0.29.0 pre-release build, run the diagnostic query in
   [A wait closed inside an older application transaction](#a-wait-closed-inside-an-older-application-transaction)
   before starting the new version. A non-empty result is to be reconciled run by
   run, for the affected unfinished runs only, while still drained. Caution: that
   section's reset statement changes every run with a nonzero generation, including
   runs whose stamped waits are counted correctly.
8. **Go live with the new version.** On database persistence, start it for every
   process you stopped in step 6: web, console and application processes, the
   queue workers, then `swarm:relay` and the `swarm:recover` schedule. Do not run
   old and new versions side by side.
9. **After the deploy (database persistence),** look for runs an earlier version left stranded
   ([The last wait close always continues the run](#the-last-wait-close-always-continues-the-run-656),
   [Rolling out the open-wait join rule](#rolling-out-the-open-wait-join-rule)).
   Turn on `swarm.durable.parallel.max_concurrent_branches` only after every worker
   and `swarm:recover` run this version.

**The drained cutover wins.** Some sections below were written for a rolling deploy,
or say to run the migration and then replace the workers. For this release the
`open_wait_count` migration (#656) needs the drained cutover in steps 6 to 8: a
wait an older process creates after its backfill is not counted, and a newer close
can then release the run past it. Where a section below gives another order, use
this one. To go back, see [Rolling back to v0.28.x](#rolling-back-to-v028x).

### Upgrade assistant

Use the explicit `0.28-to-0.29` upgrade-assistant recipe. The installed v0.28.x
`swarm:upgrade` does not contain it, so run the standalone script from the v0.29.0
source archive. Preview first, select only action IDs from that report, then apply
them with the same recipe and digest:

```bash
php /path/to/laravel-swarm-v0.29.0/bin/swarm-upgrade \
  --path=/path/to/application --recipe=0.28-to-0.29 --json
php /path/to/laravel-swarm-v0.29.0/bin/swarm-upgrade \
  --path=/path/to/application --recipe=0.28-to-0.29 \
  --apply=dependency:builtbyberry/laravel-swarm \
  --expect=THE_64_CHARACTER_PREVIEW_DIGEST --yes
```

The recipe targets core 0.29.0 and keeps `laravel/ai ^1.0` with a 1.0.0 minimum.
It blocks a lock below [Laravel 13.46.0](#laravel-13460-is-now-the-minimum), which
Composer would refuse. It targets Pulse 0.3.0, Filament 0.5.0, MCP 0.4.0, and
memory-vector 0.4.0, the companion releases that add `^0.29` support and ship
with core v0.29.0. Until those versions are published, the companion targets
cannot be installed. The assistant is offline: it does not verify publication or
resolve Composer, so keep the Composer dry-run and package-availability checks
manual. See the
[upgrade-assistant guide](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md#swarm-v029-recipe).

### v0.29.0 outbox changes (#676)

If you pass a run ID to `DurableOutbox::settle()`, pass the run that owns the
entry. A mismatched ID leaves the row in the outbox for the relay to redispatch
once it becomes eligible. Omitting the run ID still settles by entry ID alone.

If you subclass the internal `DatabaseCallbackDeliveryOutbox` and override
`releaseClaimAfterDispatchFailure()`, add `?\Illuminate\Support\Carbon $reservedAt = null`
as the fourth parameter.
Pass the stamp through to the parent to preserve a newer claim after a late push
failure. Existing three-argument calls still work.

If you subclass the internal `DatabaseAuditOutbox`: its protected
`writeFailedGroup()`, `writeDeadLetterGroup()`, `logDeadLetter()` and
`upsertBatch()` are removed, and a relay drain now writes a failed or dead-lettered
entry through
`recordFailure(object $entry, Carbon $reservedAt, string $error, bool $deadLetter): int`.
A dead-letter row written when the event is first enqueued still goes through
`enqueue()`. An override of a removed method is no longer called.

### Anthropic web-search citations on `laravel/ai` 1.4.1

Swarm reports the citations `laravel/ai` reports. `laravel/ai` v1.4.1 changed two
things about Anthropic web search, so what you see depends on which `laravel/ai`
you resolve, not on this Swarm release. Swarm's own code did not change. Check
which one you have:

```bash
composer show laravel/ai
```

Measured on `laravel/ai` 1.0.0, 1.4.0 and 1.4.1:

- **`prompt()`: a search result the answer does not cite.** On 1.0.0 and
  1.4.0 it was reported as a citation when the response carried it under a
  `search_results` key; on 1.4.1 it is not. If your code reads citations by
  position, the cited source can move to an earlier index. `laravel/ai`'s own
  tests put search results under a `content` list instead, and a result there was
  never reported, on any of the three versions.
- **`stream()`: a source the answer cites more than once.** On 1.0.0 and 1.4.0 a
  streamed turn reported the URL once per mention, with one `swarm_citation` event
  each. On 1.4.1 it reports the URL once. `prompt()` reported it once on all
  three.

A fetched page is still reported on all three. Review code that depends on which
Anthropic sources are reported, their positions, or how many times each occurs.
See
[Anthropic web search](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/citations.md#anthropic-web-search).

### Laravel 13.46.0 is now the minimum

Swarm now requires `illuminate/concurrency` `^13.46.0`, so the minimum Laravel is
**13.46.0**. It was 13.16. Check what you have installed:

```bash
composer show laravel/framework
```

If it is below 13.46.0, update Laravel before or together with Swarm:

```bash
composer update laravel/framework builtbyberry/laravel-swarm
```

If your `composer.lock` holds a Laravel below 13.46.0, Composer refuses to install
this release until you do. Nothing else changes: there is no migration, config
key or code change tied to this.

**Why.** As of 2026-12-10, Laravel 13.46.0 is the first Laravel 13 release
outside every published `laravel/framework` advisory range. Six advisories
reported on 2026-12-09 affect every Laravel 13 release before 13.46.0:

- `PKSA-t3j2-z489-s8s7` covers operator injection in two-argument relationship queries.
- `PKSA-3hwq-8887-7jyg` and `PKSA-wc5q-4dzj-9kcd` cover trusted proxy prefixes that can change generated URLs.
- `PKSA-5dj2-fd25-jhbd` covers memory exhaustion when formatting wildcard validation messages.
- `PKSA-xdzw-wz88-g4fr` covers unescaped attributes in Vite asset tags.
- `PKSA-h3t8-9js4-fnmt` covers a bypass of same-origin redirect enforcement.

Earlier fixes included the empty array key validation bypass in Laravel 13.43.0
(`PKSA-nbbk-znnv-3y2b`) and numeric validation resource exhaustion in 13.44.1
(`PKSA-7567-ypy7-f3yn`). Laravel 13.45.0 fixed the IP spoofing and distinct
validation issues reported on 2026-12-02. See the
[Packagist framework advisory list](https://packagist.org/packages/laravel/framework/advisories).
Composer's default advisory policy refuses every affected release, so an
earlier floor can no longer be installed with default settings. We have not
assessed whether Swarm's own code reaches the affected code paths; the floor
moves so the declared minimum is one Composer will install and carries no
known framework advisory.

Laravel 13.0 through 13.39 are also affected by `PKSA-yxbx-3c9s-cjt9` /
CVE-2026-128083, "Task Output Injection - Concurrency Process", fixed in Laravel
13.40.0. Before 13.40, Laravel's `process` concurrency driver read everything a
worker process wrote to standard output as that worker's result. `process` is
Laravel's default concurrency driver, and Swarm runs your agents and their tools
inside those workers for parallel swarms and for the parallel groups of
hierarchical swarms.

We ran each of Swarm's concurrent paths against Laravel 13.16.0 with real worker
processes:

- **Swarm itself writes nothing to a worker's standard output**, and text an
  agent *returns* travels as data. A model cannot affect the result through its
  answer alone.
- **A stray byte on the worker's standard output broke the run.** One
  byte from an `echo` in an agent failed the swarm with
  `ErrorException: Trying to access array offset on null`. With PHP's
  `display_errors` set to standard output, a PHP deprecation notice alone did
  the same before any agent ran.
- **A crafted write replaced the result.** We ran two, each a complete result
  envelope followed by the bytes `\x1f\x8b`, written by code running in the
  worker. One carried a serialized object: the parent process built that object
  from the worker's output, then the run failed with a `TypeError`. The other
  carried a result row: a parallel swarm returned its forged text as both
  agents' output. We wrote those bytes from
  agent code; we did not test whether a model's input can make a tool write
  them, so treat any agent or tool code that writes to standard output as
  enough.
- **Live parallel streaming was not open to the replacement.** Its results
  travel over an authenticated loopback socket; the stray byte and the object
  envelope each ended the stream with a `SwarmException` ("returned an invalid
  process result envelope") and no object was built.

On Laravel 13.43.0 each of those runs returned its real result and built no
object. A test now holds the parallel-swarm path at the floor
itself: the lowest-dependency CI jobs run it on exactly 13.46.0. The
hierarchical and streaming paths were measured by hand on 13.43.0 and are not
pinned by that test.

Composer's default advisory policy excludes affected versions. After the
2026-12-09 advisories reached Composer, resolving Swarm's requirements at their
lowest selects Laravel 13.46.0. Applications with an older lock must update
Laravel to install Swarm v0.29.0.

### Wait creation at branch joins

Run `php artisan migrate` before starting the new workers, with the old ones
stopped: this release needs the
[drained cutover](#required-for-every-upgrade-to-v0290). The additive
`wait_generation` column starts existing runs at zero; it tracks creations, not
open-wait counts, so no wait-count backfill is needed. Plan the table alteration
for your database version and table size; older engines may copy or lock the
table. Replace all queue and recovery workers before relying on the guarantee.
Code rollback can leave this column in place; do not drop it while new workers
still run. The counter is removed with its run by existing retention.

**BREAKING (#614):** an explicit `DurableSwarmManager::wait()` in the released `pending` window before
the next durable step starts now throws `SwarmException`, with no new wait
persisted. Register obligations before join release. Queued hierarchical
continuations retain the released
`pending` coordination state, so the same rejection applies there. Framework
declared waits and child intents at durable hierarchical fan-out are persisted
atomically with that fan-out. Store extenders overriding `createWait()` must
advance the generation in SQL under the run lock, atomically with insertion.
An override of `releaseWaitingRunForJoin()` must observe the generation before
its open-wait scan and compare it with the current locked run, refusing if it
changed. It must not take another wait-row lock after locking the run.
See [wait creation and transaction retries](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#creating-a-wait-from-application-code).

### Concurrent wait creation and resume

The database store now fences resume against wait creation using the existing
`wait_generation` column. A resume outside an application transaction shares a
budget of three attempts across generation changes and database concurrency
errors. After that budget, outermost resume concurrency errors now surface as
`SwarmException` with the original exception as `previous`. Exhaustion selects
its retryable message from the last failure:

```text
Durable run [<run-id>] could not be resumed: waits on it kept changing; retry the resume.
Durable run [<run-id>] could not be resumed: the database kept reporting concurrency conflicts; retry the resume.
```

**BREAKING (#621):** `resume()` throws `SwarmException` in these new cases. The failed attempts leave the run paused. Retry resume. Inside an application
transaction on any database engine, a wait created between resume's scan and
its run lock can trigger the fence. On MySQL `REPEATABLE READ`, a wait created
and closed since an older snapshot triggers the conservative fence when the locking
scan finds no other open wait, because that snapshot cannot refresh. Resume throws `SwarmException` without
changing the paused run:

```text
Durable run [<run-id>] could not be resumed: a wait was opened on it concurrently; retry the resume outside this transaction.
```

This is not a database concurrency error: Laravel's `DB::transaction(...,
attempts: 3)` does not retry it. Finish or roll back the application transaction
and retry resume outside it after commit or rollback. An open wait found by the
current locking scan still returns the run to `waiting`, including inside an
older application snapshot. Database concurrency
errors inside application transactions still propagate for the application to
handle by retrying its whole transaction.

**BREAKING (#621):** ordinary declared waits and child-swarm intents now persist inside the step
checkpoint transaction. A boundary persistence failure rolls back that step's
checkpoint; retry/recovery can re-run the completed agent step, so application
side effects must tolerate that repetition. Re-running the step spends its
provider tokens again. `swarm.durable.job.tries` limits the attempts of one queued
job; each `swarm:recover` redispatch is a fresh job, so a failure that persists
can keep spending until the run is fixed or cancelled.
`RoutesDurableWaits::durableWaits()` and
`DispatchesChildSwarms::durableChildSwarms()` now run inside the checkpoint
transaction under the run lock and may run again when it retries. They must be
fast, deterministic and side-effect free. Persistence transactions retry
concurrency errors up to three attempts without re-running the agent between
those attempts. An entered declared boundary writes **no continuation step
outbox entry**; its release dispatches the continuation. A boundary whose outcome
is already present retains the ordinary enqueue path. Notifications and child
dispatch execute after commit; inside an application transaction they wait for
its outermost commit. A notification failure leaves the checkpoint and boundary
committed.

A committed child intent is recovered by `swarm:recover` from its persisted
capture payload, which can be redacted when input capture is off. That known
limit, and the window in which an intent is stamped dispatched before its child
run exists, are unchanged by this fix. A step's checkpoint now takes the run row
before its context and history rows, the order a wait closer takes them, so the two
no longer deadlock (#655; see
[A wait closing while its run fans out](#a-wait-closing-while-its-run-fans-out)).

**Rollout:** migrate first, then replace every wait creator, resumer (including
web, console and application processes) and checkpoint executor with this
version before relying on this guarantee. For this release, do it as the
[drained cutover](#required-for-every-upgrade-to-v0290). Mixed-version operation stays
vulnerable. The existing `wait_generation` migration alone gives no protection;
there is no additional migration in this fix. Store extenders overriding
`resume()` must observe the generation before the wait scan and compare it with
the locked run only when that scan found no open waits; on a mismatch, throw
`DurableWaitSetChangedException` without writing anything so the lifecycle
controller can retry from a fresh transaction. Never acquire a wait-row lock
after the run lock. See [durable waits](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#creating-a-wait-from-application-code).

### A wait closed inside an older application transaction

A new migration adds a nullable `creation_generation` column to
`swarm_durable_waits` (the table named by `swarm.tables.durable_waits`). Each new
wait records the run's `wait_generation` it created. Until the migration has run,
the database store's readiness check fails with `Database-backed durable swarms
require the [swarm_durable_waits] table for durable run inspection.` When a wait closer releases the run's last visible wait, the database
store now checks that its transaction can see every wait created on the run.
Waits created before the migration are not stamped and are not counted.

**BREAKING (#635): signals inside your own transaction (MySQL).** A `signal()` sent inside an
application transaction that has already read can no longer close the run's last
visible wait and move the run past a wait created since that read. It throws `SwarmException`, with
`Exceptions\DurableWaitSetChangedException` as `previous`, and nothing of the
acceptance is kept:

```text
Durable signal [<name>] for run [<run-id>] could not be accepted: a wait was opened on the run after this database transaction first read it. Nothing was recorded; send the signal again with the same idempotency key after this transaction ends.
```

Finish or roll back the transaction, then send the signal again outside it with
the same idempotency key. `DB::transaction(..., attempts: 3)` does not retry it:
it is not a database concurrency error. A wait that was created and has already
closed since the first read triggers the same refusal once. Postgres and SQLite
are not affected. A timed-out wait or a finished child whose close is refused
stays open, and the next `swarm:recover` sweep retries it; a warning names the
run. With a custom store that does not implement
`Contracts\AcceptsDurableSignals`, the signal row was recorded before the
acceptance and survives your commit, so the message asks you to resend with a
**new** idempotency key, or to roll your transaction back to discard it.

**Custom stores.** A `DurableRunStore` that implements the wait closers
(`releaseWaitWithSignal()`, `releaseWaitWithOutcome()`, `releaseTimedOutWait()`,
`AcceptsDurableSignals::acceptSignal()`) or overrides `syncRunWaitSummary()` should
apply the same rule: when the last visible wait closes and the transaction cannot
prove it sees every wait created on the run, throw
`DurableWaitSetChangedException` without persisting anything. A store that
overrides `createWait()` must keep stamping `creation_generation`.

**Rollout:** run the migration, then replace every process that creates or
closes waits (web, console, queue workers and application processes) before
relying on this guarantee. For this release, do it as the
[drained cutover](#required-for-every-upgrade-to-v0290). A wait created by an older version is neither counted
in `wait_generation` nor stamped, so the store cannot see it as missing; mixed
versions stay vulnerable.

**Databases that ran an untagged v0.29.0 pre-release build.** A run that had a
wait created by a build carrying the `wait_generation` column but not
`creation_generation` has a generation higher than its stamped waits, and its last
wait close is then refused every time. A database upgrading from a tagged release
has `wait_generation = 0` everywhere and is not affected. To list the affected
runs (adjust the table names to your configuration):

```sql
SELECT runs.run_id, runs.wait_generation, COUNT(waits.id) AS stamped_waits
FROM swarm_durable_runs AS runs
LEFT JOIN swarm_durable_waits AS waits
  ON waits.run_id = runs.run_id AND waits.creation_generation IS NOT NULL
WHERE runs.finished_at IS NULL
GROUP BY runs.run_id, runs.wait_generation
HAVING COUNT(waits.id) < runs.wait_generation;
```

The refusal's own message says the same thing for one run: it names how many of
the run's created waits the transaction saw. If yours ran such a build: stop every worker, web and console process that touches durable runs, let
their transactions finish, run the migration, run
`UPDATE swarm_durable_runs SET wait_generation = 0 WHERE wait_generation <> 0`
(use your configured table name), and only then start the new version. Do not
run that reset once the new version has created any wait.

### The last wait close always continues the run (#656)

A new migration, `2026_11_27_000001_add_open_wait_count_to_swarm_durable_runs`, adds a
nullable `open_wait_count` column to `swarm_durable_runs` (the table named by
`swarm.tables.durable`). It counts the open waits in `swarm_durable_waits` (the table
named by `swarm.tables.durable_waits`) for every run that has not finished. Finished runs
are left `NULL`. Until the migration has run, the database store's readiness check fails
with `Database-backed durable swarms require runtime columns on [swarm_durable_runs] for
lease ownership and recovery. Run php artisan migrate before starting workers.` The bug
only appeared on MySQL, but the column and the rollout below apply to every database.

**Rollout: a drained cutover is required.** Stop every process that creates or closes
waits (web, console, queue workers, `swarm:recover`, application processes) and let
their transactions finish. Run the migration, then start only the new version. Do not
run old and new versions side by side: a wait an older process creates after the
backfill is not counted, and a newer close can then release the run past it, a failure
the previous version does not have. The migration can be re-run: it always recounts the
unfinished runs, so a retry after a failed backfill completes it.

**Recounting.** If an older process did run against the new column (a missed worker, or
a downgrade that left the column in place), drain again and recount before starting the
new version (adjust the table names to your configuration):

```sql
UPDATE swarm_durable_runs
SET open_wait_count = (
        SELECT COUNT(*) FROM swarm_durable_waits
        WHERE swarm_durable_waits.run_id = swarm_durable_runs.run_id
          AND swarm_durable_waits.status = 'waiting'
    )
WHERE finished_at IS NULL;
```

**Rolling back.** Roll this migration back *before* you downgrade the package: once the
package is downgraded its file is gone and it cannot be rolled back. Find its batch with
`SELECT batch FROM migrations WHERE migration =
'2026_11_27_000001_add_open_wait_count_to_swarm_durable_runs'`, then run both options
together, so only this migration is rolled back:
`php artisan migrate:rollback --batch=<that batch> --path=vendor/builtbyberry/laravel-swarm/database/migrations/2026_11_27_000001_add_open_wait_count_to_swarm_durable_runs.php`
(use the path of your published copy if you published the package's migrations). A
published copy was usually renamed to the date you published it, and the `migrations`
table records that name, so the lookup above finds nothing unless your copy kept the
original file name: find the row with
`WHERE migration LIKE '%_add_open_wait_count_to_swarm_durable_runs'` instead, and pass
your copy's path to `--path`. Check
that `open_wait_count` is gone from the runs table before you downgrade. `--batch` alone
would also roll back any other migration recorded in that batch, and `--path` alone may
pick a later batch that does not contain this migration. If the column was left in
place, run the recount above during the drained re-upgrade, after `php artisan migrate`.

**Runs an earlier version already left stranded.** A run hit by the bug before this
upgrade is `waiting` with no open wait and no branch at its node, and no closer will touch
it again. The upgrade does not release it. To list them:

```sql
SELECT runs.run_id, runs.current_node_id, runs.updated_at
FROM swarm_durable_runs AS runs
WHERE runs.status = 'waiting'
  AND runs.finished_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM swarm_durable_waits AS waits
                  WHERE waits.run_id = runs.run_id AND waits.status = 'waiting')
  AND NOT EXISTS (SELECT 1 FROM swarm_durable_branches AS branches
                  WHERE branches.run_id = runs.run_id
                    AND branches.parent_node_id = runs.current_node_id);
```

Decide for each one whether to cancel it (`swarm:cancel`) or start it again from your
application. The package has no supported command yet that releases such a run.

**Custom stores and callers.** A store that overrides `createWait()` or a wait closer
without calling the parent keeps `open_wait_count` itself: add one under the run lock
when a wait is created, subtract the waits a close moved out of `waiting`. It can also
set the run's count to `NULL`. A run with a `NULL` count is decided from its wait rows
alone, as before this release, including on the close that sets it. Calling
`releaseWaitWithOutcome()` with a status that does not start with `child_` sets that
run's count to `NULL` whenever its update reports at least one row, because such a status
may leave the wait open. The method still
returns `true` exactly when its update reports at least one affected row, now also
when that update reaches several open waits of the name (see
[Closing several waits of one name](#closing-several-waits-of-one-name-664)). The run-row write the count makes
(`NULL` or a decrement) means later ordinary reads in the same transaction see the
current run row, for example `cancelled` instead of a stale `waiting`.

This rollout replaces the "run the migration, then replace" order in
[A wait closed inside an older application transaction](#a-wait-closed-inside-an-older-application-transaction)
for this release: drain first.

### Closing several waits of one name (#664)

`releaseWaitWithSignal()`, `releaseTimedOutWait()` and `releaseWaitWithOutcome()` close
every open wait of the given name. A timeout closes only those whose deadline has passed.
When the call closes more than one, it now returns `true` and decides the run as a
single close does. A waiting run with no open wait left moves to `pending`, unless it is
at a branch boundary, where it stays `waiting` for its join. A paused run stays paused
until it is resumed. A run with another wait still open stays `waiting`. The package's
own callers queue the next step only for a run that moved to `pending` with no retry
deadline still ahead of it. A run that holds one (#653) is queued by recovery once the
deadline is due. Before, it returned `false` and left the run as it was. A caller that reads
`false` as "this close did not happen" now gets `true` for a close that did.

What `true` means for each method:

- `releaseWaitWithSignal()`: at least one open wait of the name was closed, and the
  signal was consumed and linked to each closed wait.
- `releaseTimedOutWait()`: at least one open wait of the name whose deadline had passed
  was closed. Waits of that name still within their deadline stay open.
- `releaseWaitWithOutcome()`: the update reported at least one affected row among the
  open waits of the name. A status that leaves the row `waiting` can report none: on
  MySQL, a repeat of the same outcome within the same second changes no value, so it
  returns `false` unless the connection reports matched rows
  (`PDO::MYSQL_ATTR_FOUND_ROWS`), in which case it returns `true`. Only a status that moves the row out of `waiting` (every `child_*` status the
  package writes) closes it. As before, any other status sets the run's open-wait count
  to `NULL`.

A store that overrides one of these methods keeps its own behaviour. A run that an
earlier version left `waiting` this way is found by the query in
[The last wait close always continues the run](#the-last-wait-close-always-continues-the-run-656),
and is handled the same way.

### A step that fails over its own open wait holds its retry (#653)

No migration and no configuration. A durable step that opened a wait (`wait()` or a
child swarm) and then threw a retryable exception now leaves the run `waiting`, with
`retry_attempt` and `next_retry_at` recorded and the step's lease released, until the
run's last open wait closes. A run in that state is a held retry, not a stuck one:
`swarm:inspect --json` shows `waiting` with `retry_attempt` and `next_retry_at` set,
and the log says `Durable swarm step retry held until the run's open wait closes.`

Custom and decorating stores:

- The runtime reads the status `DurableRunStore::scheduleRetry()` leaves. A store that
  writes `pending`, as before, keeps the earlier behaviour and does not get the hold.
- A store that leaves a run with an open wait `waiting` must, when that run's last wait
  closes, make it `pending` and clear a `next_retry_at` that has passed, in the same
  transaction and under the run row lock, so no reader sees the run `pending` with
  the passed `next_retry_at` still set. A wait closer queues the step only for a pending run with no `next_retry_at`;
  one still ahead is dispatched by `swarm:recover`'s due-retry sweep. A subclass of the
  bundled store that overrides `syncRunWaitSummary()` without calling the parent takes
  on the same rule.

### Tool input streaming and an opt-in live FinalAgent projection

No migration. Two changes reach stream consumers (#651).

**New, opt-in stream event types.** Nothing changes unless you set
`SWARM_STREAMING_TOOL_INPUT=true` (`swarm.streaming.tool_input.enabled`). With it
on and `laravel/ai` v1.4.2 or later, streams carry `swarm_tool_input_start`,
`swarm_tool_input_delta` and `swarm_tool_input_error`. A consumer that switches on the event `type` should handle or ignore them; the
broadcast channel carries them too (drop the deltas with
`#[WithoutBroadcasting(SwarmToolInputDelta::class)]`). Under Full output capture
the partial arguments of a tool that never ran are persisted with the run's
stream events.

Each tool-input fragment is a streamed event like a text delta: one more replay
row, one more broadcast, and one more event counted toward
`swarm.context_growth.budget_events` and `hard_cap_events`. A tool call's
fragment count grows with its arguments, so if you set a hard cap, re-size it
for swarms whose tools take large arguments before turning tool input on, or
such a run can be refused at its cap.

Upgrade readers with writers:

- **Rolling Swarm back** after runs wrote these events (only with tool input
  on): an older Swarm reading a
  database stream log skips the types it does not know, hot and cold, so a replay
  shows the run without the tool input, including a cut-off call. The cache store
  returns them as `SwarmUnknownEvent`, whose `toArray()` keeps the original
  payload.
- **Rolling `laravel/ai` back** below v1.4.2 while keeping this Swarm: no new
  events are produced, and replaying a log that holds them still decodes them;
  the native chat protocols send them as custom frames, since the standard
  tool-input frames do not exist there.

**Live `FinalAgent` answers are opt-in.** Nothing changes for an existing
`NativeProtocolProjection::FinalAgent` client: its answer is still buffered until
the workflow succeeds. Setting `SWARM_NATIVE_CHAT_PROTOCOLS_FINAL_AGENT_LIVE=true`
streams a live sequential run's final step as it arrives when no step or output
guardrail applies; a failure after frames were sent then ends the stream with an
error after them, as a plain Laravel AI agent stream does.

### Wait closers read the context with a locking read

A signal, wait timeout or child outcome now reads the run's context through
`DatabaseContextStore::findForUpdate()`, a locking read (`SELECT ... FOR UPDATE`)
inside the closer's transaction, after the run row is locked. It then merges its
outcome into that context and writes it back with `put()`. Before, it used
`find()`. On MySQL, `find()` inside an application transaction that had already
read returned that transaction's older snapshot, and writing it back could erase
context a fan-out had committed since (#636). No migration or configuration is
needed, and code that only uses the package's public contracts needs no change.

An immediate cancel and an immediate pause read the context the same way, once the
run row is written: a cancel writes it back as the terminal context, and both publish
history from it (#649).

**`DatabaseContextStore` subclasses.** `DatabaseContextStore` is `@internal`; if you
subclass it (unsupported), two things changed:

- `find()` and `findForUpdate()` now decode a row through one protected method,
  `hydrateContextRow(object $record, string $runId): array`. A subclass that
  changed how `find()` decodes a row must move that change into
  `hydrateContextRow()`: the closers, an immediate cancel and an immediate pause
  read through `findForUpdate()`, not `find()`, so an override of `find()` alone no
  longer applies to them. A subclass that overrides `findForUpdate()` must keep it a
  locking read on the caller's connection.
- A subclass that already declares a method named `findForUpdate()` or
  `hydrateContextRow()` must match the new signatures, or PHP refuses to load it.
- **#652:** a durable step now also reads `findMetadataForUpdate(string $runId): ?array`,
  which reads and decodes only the `metadata` column with a locking read. It does
  not go through `hydrateContextRow()`. A subclass whose `hydrateContextRow()`
  changes how metadata is decoded (or maps its keys) must make the same change in
  `findMetadataForUpdate()`, keeping it a locking read on the caller's connection,
  so the step merges the same `durable_signals`, `durable_wait_outcomes` and
  `durable_child_runs` that a full read returns. A subclass that already declares
  a method of that name must match the signature.

### Durable branch fan-out cap (`swarm.durable.parallel.max_concurrent_branches`)

Off by default; nothing changes until you set it. If you do:

- **Turn it on last.** Set the cap only after every queue worker and the
  `swarm:recover` scheduler run this version. Older workers neither release held
  branches nor refuse to run them.
- **Drain before rolling back.** Set the cap to `null`, resume or cancel any paused
  capped runs, run `swarm:recover`, and confirm `swarm:health --durable` shows no
  held branches before deploying a version without the cap.

See [Capping branch fan-out](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md#capping-branch-fan-out),
including how to release held branches by hand after a rollback.

### Custom `DurableOutbox` implementations

The `DurableOutbox` contract changed to support eager durable dispatch
(`swarm.durable.eager_dispatch`). The bundled `DatabaseDurableOutbox` is updated
for you; applications that only *inject* `DurableOutbox` need no changes.

If your application binds its **own `DurableOutbox` implementation**, update it
before upgrading, whether or not you turn eager dispatch on: PHP rejects the old
signatures when the class loads.

- `enqueueStep()` and `enqueueBranch()` take a trailing
  `bool $directDispatch = false` parameter and return `int`, the id of the row
  written. When `$directDispatch` is `true`, write the row already reserved
  (`reserved_at` set to now) so your relay leaves it alone until the reservation
  goes stale.
- Add `settle(int $entryId, ?string $runId = null): void`. Delete by entry ID.
  When `$runId` is non-null, include it in the delete predicate so only that
  run's entry can be removed. Report and swallow any storage error.

`enqueueQueuedResume()` is unchanged.

If you subclass the internal `DatabaseDurableOutbox`, two protected signatures
changed, and an override with the old signature is refused when the class loads:
`dispatchEntry(object $entry, array $knownConnections, DurableJobDispatcher $jobs): void`
and
`insert(DurableDispatchType $type, string $runId, array $payload, ?string $connection, ?string $queue, bool $directDispatch): int`.

### `swarm:relay` takes one overlap lease per lane

`swarm:relay` now holds a separate lease for each outbox lane (durable, audit,
callback), only while that lane drains a batch. Nothing needs changing for a
single bare `swarm:relay` schedule entry, but monitoring may:

- `status: skipped_overlap` on the `command.relay` audit event now means every
  selected lane was held by another invocation. A run that found only some lanes
  held drains the rest, reports its normal status, lists the held lanes in the
  new always-present `contended_lanes` field, and exits 1. Alert on a non-empty
  `contended_lanes` or the exit code rather than on `skipped_overlap` alone.
- During a rolling deploy an old relay (one lease for everything) and a new
  relay (lane leases) can drain the same lane at the same time. The bundled
  database outboxes claim with `FOR UPDATE SKIP LOCKED` on MySQL and PostgreSQL,
  so they take disjoint batches. A custom `DurableOutbox` (or audit/callback
  outbox) must claim in a way that two concurrent drains cannot both take the
  same row.
- Relays can now be split by lane on separate cadences. See
  [Command overlap leases](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#command-overlap-leases) for the
  split-cadence schedule and the health thresholds a slower lane needs.

### Resuming a run that was paused while waiting

`resume()` on a durable run paused in a signal or child-swarm wait now returns it
to `waiting` instead of `pending`, and no step is queued. Code that resumed such a
run and expected its next step to run must now let the wait be released: deliver
the signal, let the child finish, or let `swarm:recover` time the wait out.
`DurableResumeResult::$status` is `DurableLifecycleStatus::Waiting` for these
runs. A run whose wait was released while it was paused (for example its child
finished) has nothing left to wait on and resumes to `pending` as before.

- **Signals delivered while paused (#601).** A signal sent to a paused run that
  has an open wait of that name is now accepted at delivery: the wait closes, the
  run stays paused, and resume queues its next step. `accepted` is `true` while the
  run is still paused, so code that treated `accepted` as "the run is moving now"
  should also check the run's status. A paused run's signal is still only recorded
  when it is sent inside a database transaction (including transaction
  middleware and the `RefreshDatabase` / `DatabaseTransactions` test traits) or
  with a custom store that does not implement `AcceptsDurableSignals`; send those
  again after resume with a **new** idempotency key, as before. See
  [Signals While Paused](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#signals-while-paused).
  - Signals that older code recorded while a run was paused are not recovered:
    send them again after resume with a new key.
  - If you already re-send paused-time signals after resume with a new key, that
    second delivery is now recorded and not applied twice; you can stop re-sending.
  - During a rolling deploy, any process that delivers signals and still runs the
    old code records a paused run's signal without accepting it. Signals are
    accepted where `signal()` is called (web nodes serving the signal webhook, hosts
    running `swarm:signal`, application code calling `SwarmOperator::signal()`), not
    in queue workers. Keep the re-send rule until every one of those runs the new
    code.
  - Rolling back is safe for data. A wait closed by a signal while the run was
    paused is an ordinary signalled wait: older code resumes such a run to `pending`
    and runs its next step with the signal applied. There is no schema change. After
    a rollback, though, signals delivered while a run is paused are again only
    recorded, so go back to re-sending them after resume with a new idempotency key.
  - A custom store that implements `AcceptsDurableSignals` now has `acceptSignal()`
    called for paused runs as well as waiting ones. It must close the wait without
    moving a paused run out of `paused`; the bundled database store does.
  - An application transaction that signals a paused run and then resumes it can
    deadlock on MySQL with another process signalling the same run. The database
    aborts one side completely; retry it, for example with
    `DB::transaction(..., attempts: 3)`.
- **Runs that already advanced past an open wait.** Under the old behaviour a run
  resumed past its open wait kept that wait row open (`status = 'waiting'`) while
  it moved on. If such a run is still in flight and is paused again after you
  upgrade, resume now holds it in `waiting` on that stale wait. A child wait clears
  when the child finishes and a timed wait clears through `swarm:recover`, but an
  untimed signal wait does not clear by itself. Before or right after deploying,
  find those rows:

  ```sql
  select w.id, w.run_id, w.name, r.status
  from swarm_durable_waits w
  join swarm_durable_runs r on r.run_id = w.run_id
  where w.status = 'waiting'
    and r.finished_at is null
    and r.status in ('pending', 'running');
  ```

  A run in `pending` or `running` with an open wait is one that went past it. If
  its workflow no longer needs that wait, deliver the signal it is waiting for
  once the run is `waiting` again, or cancel the run; if your table names are
  configured (`swarm.tables.durable_waits`, `swarm.tables.durable`), use those.
- **Custom `DurableRunStore` implementations**, and classes extending
  `DatabaseDurableRunStore` that override `resume()` or `syncRunWaitSummary()`,
  must follow the same rules or keep the old behaviour silently: `resume()` sets
  `waiting` when the run has an open wait row or branch work under its current
  node and `pending` otherwise, deciding from a locked read of the open waits
  taken before the run row is written; a wait release must not change a `paused`
  run's status.
- An application transaction that already holds the run (for example one that
  paused it) and then resumes it can deadlock with a worker releasing one of the
  run's waits at that moment. The database aborts one side and rolls it back;
  retry it.
- During a rolling deploy, workers still on the old code keep the old behaviour
  until they are replaced.

### A branch join waits for open waits

A durable run waiting at a parallel join is no longer released to its join while
it has an open wait (an application `wait()`, or a child swarm's `child:<id>`
wait); the join runs once every wait is closed and every branch is done.

- **Waits nobody closes now hold the run.** Code that opened a wait at a branch
  boundary and relied on the branches finishing to move the run on must now
  close it: deliver the signal, let the child finish, or give the wait a timeout
  so `swarm:recover` times it out. Find runs held this way with:

  ```sql
  select w.run_id, w.name, w.created_at
  from swarm_durable_waits w
  join swarm_durable_runs r on r.run_id = w.run_id
  where w.status = 'waiting'
    and r.status = 'waiting'
    and r.finished_at is null
    and exists (
      select 1 from swarm_durable_branches b
      where b.run_id = r.run_id and b.parent_node_id = r.current_node_id
    );
  ```

  Use your configured table names (`swarm.tables.durable_waits`,
  `swarm.tables.durable`, `swarm.tables.durable_branches`) if you changed them.
  For one run, `php artisan swarm:inspect <run-id> --json` lists its waits and
  their status.
- **`fail_run` is unchanged on the bundled store:** a branch failure fails the
  parent at once even while a wait is open, because `DatabaseDurableRunStore`
  implements `Contracts\ReleasesWaitingRunForFailure`. If the worker that failed
  the branch dies before failing the parent, `swarm:recover` now fails the
  parent instead of releasing it to its join. With an open wait, that happens
  once the wait closes.
- **History status.** After a signal is accepted, a child swarm finishes, or a
  wait times out while another wait is still open, or while the run is still at
  its branch boundary, the run's history status stays `waiting` instead of
  `pending`. Monitoring that keyed on `pending` after one of these should read
  the durable run status instead.
- **BREAKING for custom `DurableRunStore` implementations**, and classes extending
  `DatabaseDurableRunStore` that override `releaseWaitingRunForJoin()`,
  `recoverableWaitingJoins()` or `syncRunWaitSummary()`, must follow the same
  rules or keep the old behaviour silently: `releaseWaitingRunForJoin()` refuses
  while the run has an open wait, deciding from a shared-lock read of its open
  waits taken before the run row is written; `recoverableWaitingJoins()` excludes
  runs with an open wait before its limit; closing a run's last wait leaves it
  `waiting` when it has branch rows under its current node. That last decision
  must not rest on an ordinary read of the branch rows alone (#617): inside an
  application transaction that already read on MySQL, that read can miss a
  fan-out committed since. `DatabaseDurableRunStore` also decides from the run
  row it has just locked — a row a fan-out wrote, with no step run since. An
  override of `syncRunWaitSummary()` that keeps its own branch read keeps the
  old MySQL behaviour, and an override of `lockRunRow()` must also return
  `route_cursor`. The durable manager
  is still built on `DatabaseDurableRunStore`, so wherever it runs a `fail_run`
  branch failure fails the parent at once even with an open wait.
- **Failing a `fail_run` parent at once is an optional store capability (#616).**
  A store gets it by implementing `Contracts\ReleasesWaitingRunForFailure`:
  `releaseWaitingRunForFailure()` moves a run from `waiting` at the given step
  index, unfinished, to `pending` in one conditional write whatever waits are
  open, returns true only when that call moved it, and takes no wait-row lock
  after writing the run row. A store without it falls back to
  `releaseWaitingRunForJoin()`, which refuses while a wait is open: the parent is
  not failed then, and a later `swarm:recover` sweep fails it once its waits have
  closed. A decorating store keeps the capability only if it implements the
  interface and forwards `releaseWaitingRunForFailure()`. Subclasses of
  `DatabaseDurableRunStore` inherit it.
- During a rolling deploy, workers still on the old code keep the old behaviour
  until they are replaced. See
  [Rolling out the open-wait join rule](#rolling-out-the-open-wait-join-rule) for
  the order to replace them in and for runs the old code left stranded.

### A wait closing while its run fans out

The wait-generation migration above is required for this release. These two
lock-order rules also apply to code that implements or extends the durable store:

- **`waitForBranches()` takes the run row first.** A fan-out now locks the run
  row before it writes the context, branch or run-state rows, the order the wait
  releases take. A custom `DurableRunStore`, or a class extending
  `DatabaseDurableRunStore` that overrides `waitForBranches()`, must do the same,
  and code that calls `waitForBranches()` inside its own transaction must not
  write the run's context or history row before the call. Otherwise a signal,
  wait timeout or child outcome arriving mid-fan-out can deadlock with it.
- **`waitForBranches()` keeps what a wait closer committed (#652).** Before it
  writes the context, the bundled store merges `durable_signals`,
  `durable_wait_outcomes` and `durable_child_runs` from a locking read of the
  context row into the payload's context, and its callers read those keys back
  from the payload. An override that writes the payload's context as it came
  in, without calling the parent, erases a signal, wait timeout or child
  outcome that closed a wait after the step loaded its context.
- **Atomic signal acceptance is an optional store capability.**
  `DatabaseDurableRunStore` implements the new `Contracts\AcceptsDurableSignals`
  and records a signal in the transaction that accepts it. A custom
  `DurableRunStore` without the interface keeps the earlier behaviour: the signal
  is recorded first, and if its acceptance fails the same idempotency key is a
  duplicate. A decorating store keeps atomic acceptance only if it implements the
  interface and forwards `acceptSignal()` and `signalForIdempotencyKey()`. Subclasses of `DatabaseDurableRunStore`
  inherit it. `acceptSignal()` calls your `recordSignal()` and
  `syncRunWaitSummary()`, but it closes the wait itself: an override of
  `releaseWaitWithSignal()` no longer runs when a signal is accepted, so move that
  logic into an `acceptSignal()` override.
- **Signals already stranded stay stranded.** A signal whose acceptance failed
  before you upgrade is still recorded under its idempotency key, and its wait is
  still open: sending the same key again still returns a duplicate. Send it again
  with a new idempotency key, or let the wait time out (`swarm:recover`).
- **A step's checkpoint takes the run row first (#655).** The sequential and
  hierarchical checkpoints now write the run row before the context and history
  rows. Before, a checkpoint could deadlock with a signal, wait timeout or child
  outcome closing a wait on the same run, and one side was rolled back. On MySQL it
  was the checkpoint: it was rolled back (SQLSTATE 40001) and again on its automatic
  retry, and the step job ended without an error but without its checkpoint. On
  Postgres it was the closer (SQLSTATE 40P01): `signal()` threw `deadlock detected`
  and recorded nothing, and a wait timeout closed by `swarm:recover` was logged as
  `Deadlock detected` and left open. What a run looks like after either case
  depends on what else it did, so a run that hit one is worth checking by hand. The
  fix holds once every step worker runs this version: a checkpoint on an old worker
  still takes the history row first. A closer that arrives mid-checkpoint now waits
  for the checkpoint to commit. No migration and no configuration.
- **During a rolling deploy** both failures this fixes can still happen until
  every worker runs the new code: a fan-out on an old worker takes the context and
  history rows before the run row and can deadlock with a wait closer, and a
  signal accepted on an old worker is recorded before its acceptance, so if that
  acceptance fails its key is a duplicate. A deadlocked signal is sent again (with
  a new key if it was accepted by an old worker); a timed-out wait is closed by the
  next `swarm:recover` sweep. An old and a new worker accepting signals for two
  different waits of one run with the same idempotency key can also deadlock.
  Replace all workers together to avoid these.

### A queued-hierarchical resume runs only once its join is released

No configuration or schema change. A `ResumeQueuedHierarchicalSwarm` job now runs
the continuation only while the run's durable coordination row is `pending`
(released to its join); a stray or duplicate delivery is acknowledged and does
nothing (#610).

- **BREAKING for custom `ClaimsQueuedRunExecution` history stores**, and classes extending
  `DatabaseRunHistoryStore` that override `acquireQueuedRunContinuationLease()`,
  must follow the same rule or keep letting a stray resume run the continuation
  early: take the continuation lease, fresh or as a crash reclaim, only while the
  durable row is `pending`, and otherwise return a non-acquired outcome without
  touching the history row. Read the durable row with an exclusive lock, before
  the history row, inside the acquisition transaction; that is the order the
  fan-out and the wait closers take, and the other order can deadlock with a
  fan-out.
- **`DatabaseRunHistoryStore::isQueueHierarchicalParallelRun()` is removed.** Its
  scope check is now part of the locked read in
  `lockQueueHierarchicalRunReleasedToJoin()`. A subclass that called or overrode
  it must move that logic; an override of the old method is no longer called.
- **During a rolling deploy** a resume handled by a worker still on the old code
  can still run early. Replace all workers together.

### A queued-hierarchical join applies the parallel failure policy (#612)

No configuration or schema change. A `queue()` `multi_worker` hierarchical run now
applies `swarm.durable.parallel.failure_policy` (or `#[DurableParallelFailurePolicy]`)
at its join, as a `dispatchDurable()` hierarchical run always has. Before, it
continued with whichever branches completed and ignored the failed ones.

- **Under `collect_failures` (the default)** a run with any failed branch now
  fails once all its branches have finished, instead of completing. **Under
  `partial_success`** a run whose every branch failed now fails; with at least one
  completed branch it still continues with their outputs. `fail_run` is unchanged.
- **The failure matches the step-durable one:** history and durable row `failed`
  with "Durable parallel branches failed:" and the failed branch ids,
  `durable_parallel_branches` in the context, a `durable.failed` audit event, and
  `SwarmFailed` dispatched once with execution mode `queue`. The resume job returns
  normally, so the failure is not retried.
- **Runs already waiting at a join when you deploy** follow the new rule: one with
  a failed branch fails when its resume arrives.
- **If you relied on these runs completing,** handle `SwarmFailed`, or use
  `partial_success` to keep going whenever at least one branch completed.
- **During a rolling deploy** the policy is applied by the worker that handles the
  join's resume job: a resume taken by a worker still on the old code completes the
  run past its failed branches. Replace all workers together.

### Rolling out the open-wait join rule

No configuration or schema change (#615). Read this before replacing workers that
ran a release without the rule in [A branch join waits for open waits](#a-branch-join-waits-for-open-waits).

- **Replace every participant together.** That means queue workers, `swarm:relay`,
  the `swarm:recover` scheduler, and every process that accepts signals: web nodes,
  `swarm:signal`, and application code that calls the signal API. Until a process
  runs the new code it keeps the old behaviour: it releases joins past open waits,
  and it closes a run's last wait the old way (below).
- **Do not run the new `swarm:recover` while an old worker can still take durable
  jobs.** The repair below, and the rule that an ordinary advance job never runs a
  `queue()` `multi_worker` hierarchical run, hold only once no old worker remains:
  an old worker given a delayed advance job for a repaired run still takes its
  durable lease, and can run it beside its own continuation. Stop the old workers
  and let their in-flight jobs finish, deploy every participant, then start the
  workers, `swarm:relay` and the `swarm:recover` schedule.
- **Runs the old code stranded are repaired by `swarm:recover`.** When the old code
  closed the last wait (a signal, a wait timeout, a child finishing) of a
  `queue()` `multi_worker` hierarchical run still at its parallel boundary, it moved
  the run to durable and history `pending` and pushed an ordinary advance job. That
  job ran the run on the step-durable path, pushing itself again until the
  branches finished; if it was lost (dropped, failed past its tries, flushed during
  the deploy) the run never finished. `swarm:recover` now puts a run in that shape
  back at its boundary once it has been quiet past
  `swarm.durable.recovery.grace_seconds`, then releases its join through its own
  continuation, fails it for a `fail_run` branch failure, or leaves it for its last
  branch, logging `recovery put a queued-hierarchical run stranded by a pre-upgrade
  wait closer back at its parallel boundary`. Each sweep repairs at most `--limit`
  runs, so let the schedule run for a few sweeps after the deploy, and keep
  `swarm:relay` running: the released join's continuation is delivered by the
  relay.
- **An ordinary advance job for such a run is ignored.** On the new code it settles
  its own outbox entry, logs `ignored an ordinary advance job delivered for a
  queued-hierarchical run`, and does nothing else. A run whose old job was still
  re-queuing itself therefore stops at that job's next delivery and is repaired by
  `swarm:recover` after the grace period. Before, it finished on the step-durable
  path.
- **Finding candidates.** This lists the runs the repair takes: the stranded shape
  with no retry due, no live lease and no open wait. A run in this list is repaired
  once it has been quiet past the grace period; one whose old job is still being
  delivered keeps moving `updated_at` and is taken when it stops. A run that matches
  everything but a retry, a lease or an open wait is outside the automatic repair
  (see below).

  ```sql
  select r.run_id, r.current_node_id, r.updated_at
  from swarm_durable_runs r
  join swarm_run_histories h on h.run_id = r.run_id
  where r.coordination_profile = 'queue_hierarchical_parallel'
    and r.status = 'pending'
    and r.finished_at is null
    and r.next_retry_at is null
    and (r.leased_until is null or r.leased_until < current_timestamp)
    and h.status = 'pending'
    and exists (
      select 1 from swarm_durable_branches b
      where b.run_id = r.run_id and b.parent_node_id = r.current_node_id
    )
    and not exists (
      select 1 from swarm_durable_waits w
      where w.run_id = r.run_id and w.status = 'waiting'
    );
  ```

  Use your configured table names (`swarm.tables.durable`, `swarm.tables.history`,
  `swarm.tables.durable_branches`, `swarm.tables.durable_waits`) if you changed
  them. The timestamps are stored in UTC. For one run,
  `php artisan swarm:inspect <run-id> --json` shows the durable `run` status,
  the `history` status and metadata (`queue_hierarchical_waiting_parallel`), the
  `branches` under its current node, and its `waits`.
- **What is not repaired automatically.** Only that shape is. An old advance job
  that got past the join and was then lost (its current node is no longer the
  boundary), one that scheduled a retry, one whose worker died mid-step (durable
  and history `running`), or one that hit the run's timeout leave other shapes:
  inspect them with `swarm:inspect`, and cancel (`swarm:cancel`) and start again any
  that cannot finish. A custom `DurableRunStore`, or a store that decorates
  `DatabaseDurableRunStore`, gets no repair; the ignored advance job applies to
  every store.
- **Custom `DurableRunStore` implementations: `parentsWaitingOnTerminalChildren()`.**
  It still returns one waiting parent record per terminal child, but now only for a
  child whose wait on that parent (the child's `wait_name`) is still open, applied
  before the limit. Before, a parent still at its
  branch boundary was returned again on every sweep once its child outcome was in,
  taking a place under `--limit` from a parent that needed its outcome. A custom
  store, or a class extending `DatabaseDurableRunStore` that overrides the method,
  keeps that behaviour until it applies the same filter.
- **Transactions your application opens.** The lock order the open-wait rule relies
  on covers only the transactions the package opens. An application transaction
  that already holds a run's row (pausing and resuming a run in one transaction, or
  a job transaction left open around branch completion) keeps its old locking and
  can still deadlock with a wait closer. Retry the whole aborted transaction, and
  avoid holding a run's row across branch completion or resume.

### Native tool failures on `laravel/ai` 1.4

`laravel/ai` v1.4.0 ([laravel/ai#1191](https://github.com/laravel/ai/pull/1191))
changed what a throwing tool does: instead of ending the run, the exception is
wrapped internally, reported, and returned to the model as
`The tool call failed: <message>` so the agent can recover. Swarm's documented
contract is the pre-1.4 one — a tool call failure surfaces at the
agent-execution boundary — so **Swarm preserves propagation by default**, scoped
to swarm runs.

**Whether anything changes for you depends on which `laravel/ai` you resolve.**
The constraint has been `^1.0` since before v0.28.1, so both populations exist:

- **On `laravel/ai` 1.0–1.3, nothing changes.** A failing tool failed the run
  before and still does.
- **On `laravel/ai` >= 1.4, behaviour changes back.** If you were already running
  Swarm v0.28.1 with 1.4 installed, swarm runs whose tool threw have been
  *completing successfully* — the model was handed the failure and answered
  around it. After this upgrade those runs fail again. To find out whether this
  affects you before upgrading, look in your error tracker for reported tool
  exceptions on runs your history records as `completed`: `laravel/ai` reports
  each recovered tool failure, so those are the runs that will now fail.

If you want to upgrade first and change behaviour second, set
`SWARM_NATIVE_TOOL_FAILURE_POLICY=recover`, which keeps `laravel/ai`'s behaviour
for swarm runs, then remove it when you are ready.

**Scope.** The policy governs tool failures inside a swarm run. Agents your
application prompts directly, outside any swarm, keep `laravel/ai`'s own
behaviour — installing Swarm does not change how the rest of your application
handles tool failures.

**On `laravel/ai` >= 1.4.1, a sub-agent held directly as a tool of your swarm's
agent now fails the swarm run when its own run fails.** Up to and including
v1.4.0, `AgentTool` caught that failure and returned `Agent failed: <message>` as
the tool's result, so the run continued regardless of this policy. v1.4.1 removed
that catch, which makes the child's exception an ordinary tool failure of the
swarm-invoked agent's own call — so `propagate` now ends the run. This is
upstream's change, not Swarm's, and Swarm follows it rather than re-creating the
old degradation. If you rely on a failing sub-agent leaving the run alive, set
`SWARM_NATIVE_TOOL_FAILURE_POLICY=recover` or hold `laravel/ai` at `1.4.0`;
`recover` restores only that, so the tool result reads
`The tool call failed: <message>` rather than `Agent failed: ...`.

**Only the first level is affected.** With a sub-agent nested inside another
sub-agent, a failing innermost run surfaces as a tool failure carrying the
intermediate agent, which Swarm is not invoking, so `laravel/ai` recovers it
there and the swarm run still completes — on 1.4.0 and 1.4.1 alike. If your
sub-agents are nested more than one level deep, this upgrade changes no run
outcome for them, and neither `recover` nor pinning is needed on their account.
It does change what the intermediate agent's model is shown:
`The tool call failed: <message>` instead of `Agent failed: <message>`.

**This is not the same as a tool throwing *inside* a sub-agent**, which v1.4.1
did not change: that `ToolFailed` carries the child agent, which Swarm is not
invoking, so `laravel/ai` recovers it inside the child and the parent receives
the child's text as a successful result.

**Two things to know if you listen to `ToolFailed` or defer events.** Propagation
is implemented with a wildcard `ToolFailed` listener, so a `'*'` catch-all or a
wildcard `ToolFailed` listener registered after Swarm's does not run for swarm
runs, on every supported version — register `ToolFailed` listeners by exact name
and they always fire. A bare `Event::fake()`, or a listener reached before
Swarm's that returns `false`, leaves `laravel/ai`'s recovery in place.

**If you run `config:cache`,** rebuild the cache with v0.29 installed. A published
`config/swarm.php` without `native_tool_failure_policy` gets the package default,
`env('SWARM_NATIVE_TOOL_FAILURE_POLICY', 'propagate')`, when the configuration is
built; add the key to your copy only to change it there.

Full reference, including what `recover` changes for exception-message handling,
audit evidence and durable retry:
[Error Handling](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/error-handling.md#native-tool-failures) and
[Configuration](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/configuration.md#native-tool-failures).

### Completed durable streaming runs reach the cold archive (#678)

No migration and no configuration. A durable streaming run's final node, and every
branch of a fan-out whose join completes the run, is now sealed when the run
completes. Wherever `swarm:compact` is scheduled, they reach `swarm_cold_archives`
(`swarm.tables.cold_archives`) when the window that holds them graduates; a
scheduled run picks a bounded number of runs and skips quarantined ones. Before,
they stayed in `swarm_stream_events`, where `swarm:prune` could remove them after
the run's data TTL. A
top-level `Topology::Parallel` run's branch events are still left unsealed. Cold
rows have no `expires_at` and no history foreign key, and `swarm:prune` does not
remove them, so cold rows added this way stay until your application deletes them. Give it an explicit retention
policy; see
[the retention horizon](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/operator-runbook-streaming-substrate.md#4-the-retention-horizon).

### Rolling back to v0.28.x

These steps come from the sections above. Steps 1 to 5 apply on database
persistence; run them with the v0.29 application still installed and intact:

1. **Release held branches** if you set
   `swarm.durable.parallel.max_concurrent_branches`: set it to `null`, resume or
   cancel any paused capped runs, run `swarm:recover`, and confirm
   `swarm:health --durable` shows no held branches
   ([Durable branch fan-out cap](#durable-branch-fan-out-cap-swarmdurableparallelmax_concurrent_branches)).
2. **Settle waits on paused runs.** v0.28.x resumes a run paused in a signal or
   child-swarm wait, outside a branch boundary, to `pending` and runs its next step
   without the signal or the child's outcome (#592). Delivering a signal is not
   enough on its own: a paused run's signal can be recorded without being accepted
   (inside a database transaction, or with a custom store without
   `AcceptsDurableSignals`). For each such run, check with
   `php artisan swarm:inspect <run-id> --json` that its waits are closed (the signal
   accepted, the child finished), or cancel the run.
3. **Stop the new version** the way step 6 of the upgrade does: every process that
   creates or closes durable waits. Then check again, since work can change until
   the drain completes: for held branches (`swarm:health --durable`), and for open
   waits on paused runs (adjust the table names to your configuration):

   ```sql
   select w.run_id, w.name
   from swarm_durable_waits w
   join swarm_durable_runs r on r.run_id = w.run_id
   where w.status = 'waiting'
     and r.status = 'paused'
     and r.finished_at is null;
   ```

   and for open waits on runs waiting at a branch join, which v0.28.x releases to
   the join without checking its waits once every branch is done (the query from
   [A branch join waits for open waits](#a-branch-join-waits-for-open-waits)):

   ```sql
   select w.run_id, w.name
   from swarm_durable_waits w
   join swarm_durable_runs r on r.run_id = w.run_id
   where w.status = 'waiting'
     and r.status = 'waiting'
     and r.finished_at is null
     and exists (
       select 1 from swarm_durable_branches b
       where b.run_id = r.run_id and b.parent_node_id = r.current_node_id
     );
   ```

   Settle or cancel any run either query lists with the v0.29 application, and run
   both again, before you switch.
4. **Roll back the `open_wait_count` migration** with the v0.29 package still
   installed, as [Rolling back](#the-last-wait-close-always-continues-the-run-656)
   in that section describes. Once the package is downgraded the migration file is
   gone. If you published the package's migrations, find the row by its suffix
   (`WHERE migration LIKE '%_add_open_wait_count_to_swarm_durable_runs'`) and pass
   your copy's path, because a published copy usually carries the date you published
   it, not `2026_11_27_000001`. Downgrading removes only the package's own file, so
   remove your published copy yourself, in the same deployment as the downgrade: rolling back deletes its `migrations` row, so the next
   `php artisan migrate` would run it again. If you leave the column in place
   instead, run that section's recount during the drained re-upgrade, after
   `php artisan migrate`.
5. **Leave `wait_generation` and `creation_generation` in place.** v0.28.x does not
   read or write either column. Do not drop `wait_generation` while a v0.29 worker
   still runs.
6. **Switch the application and its dependencies together.** Deploy v0.28.x with
   application code that matches it. Only code written against v0.29's signatures
   needs restoring: an application-bound `DurableOutbox` (v0.28.x's `enqueueStep()`
   and `enqueueBranch()` return `void`, and it has no `settle()`), a store that
   implements `AcceptsDurableSignals` or `ReleasesWaitingRunForFailure` (neither
   exists in v0.28.x), a store override that writes `open_wait_count` (step 4 drops
   the column), and an override in a subclass of the internal stores. A published
   `config/swarm.php` copied from v0.29 references `NativeToolFailurePolicy`, which
   v0.28.x does not have: restore your v0.28 copy, and rebuild any configuration
   cache.
7. **Replace `swarm:relay --daemon`** with a scheduled `swarm:relay` if you ran the
   daemon: v0.28.x has no `--daemon` option.
8. **Start v0.28.x.**

What changes after the rollback, as the sections above describe:

- Eager dispatch: jobs queued by v0.29 that run under v0.28 never delete their outbox
  row; the relay reclaims it after the reservation timeout and dispatches a duplicate,
  which does nothing while the first job holds its lease or once the run has moved
  past that step.
- Tool input events a run wrote are skipped when v0.28 replays a database stream log,
  and come back as `SwarmUnknownEvent` from the cache store
  ([Tool input streaming](#tool-input-streaming-and-an-opt-in-live-finalagent-projection)).
- Signals delivered while a run is paused are again only recorded
  ([Resuming a run that was paused while waiting](#resuming-a-run-that-was-paused-while-waiting)).
- On `laravel/ai` 1.4 and later, a native tool that throws no longer fails the swarm
  run by itself: `laravel/ai` hands the failure to the model, and the run can complete ([Native tool failures](#native-tool-failures-on-laravelai-14)).

## Upgrading to v0.28.1

This patch deliberately departs from the additive-only patch policy stated
under [Semver pre-1.0](#semver-pre-10): it changes reported tool-call outcomes
and the persistence of retry memory mutations to correct false success reports
and discarded writes.

### `RoutePlanSchema::worker()` schema

`RoutePlanSchema::worker()` now requires `with_outputs`, which may be an empty
list, and requires `next`, whose type is now string-or-null. Callers that
snapshot-test this schema or hand-validate model route plans must accept the
new required fields and the nullable `next`. PHP-authored plans need no change.

### Agent-scoped memory tools

`Recall::forAgent()` and `Remember::forAgent()` bind a tool to an agent. The
binding takes effect only when `swarm.memory.tools.agent_scope`
(`SWARM_MEMORY_TOOLS_AGENT_SCOPE`, default `false`) is enabled. A bound
`Recall` also needs a propagation policy whose scopes include `agent` before it
can return agent-scoped entries.

A tool generated before v0.28.1 may still contain a null-returning `agent()`
placeholder, and an application-published `stubs/swarm.memory-tool.stub` or
`stubs/swarm.memory-tool.vector.stub` may still generate it. That override wins
over a `forAgent()` binding. Remove it from an existing generated class. For a
published stub, remove it or republish the package stubs with
`php artisan vendor:publish --tag=swarm-stubs --force` before generating again.

Subclass authors should also check for these new member-name collisions:

- `Recall`: `protected ?Agent $boundAgent = null`, `public function forAgent(Agent $agent): static`, and `protected function agentScopeEnabled(): bool`.
- `Remember`: `protected ?Agent $boundAgent = null`, `public function forAgent(Agent $agent): static`, `protected function declined(Request $request, string $message): string`, and `protected function agentScopeEnabled(): bool`.

### Memory writes that store nothing now read as failed

A `Remember` call that stored nothing is now reported as failed in
`nativeResult->tools` and as an unsuccessful `SwarmToolResult` event, where it
previously read as succeeded. This covers a write the tool declines (empty
key, reserved `swarm:` prefix, unknown scope, or a scope the run cannot
address) and a write your `MemoryCapturePolicy` skips. Nothing more or less is
stored than before; only the reported outcome changes.

If your application counts failed tool calls, alerts on them, or branches on
`SwarmToolResult`, expect these calls to move from succeeded to failed after
upgrading. This applies in particular to an application whose capture policy
returns `Skip`. The run itself continues.

### Frozen-view retry memory writes

The default `frozen_view` replay mode now saves any Run-scope `SwarmMemory` put
or forget made through the retry's replay view, including a `Remember` write,
once the retried step's invocation, guardrails, and step recording succeed.
Previously those mutations were discarded. There is no compatibility switch.

A retry that fails before that point saves nothing. The save itself is not
atomic: if it fails part-way through, mutations already saved remain in place.
A durable checkpoint failure after the save also leaves the saved mutations in
place. When either failure leads to another retry, that retry saves its complete
mutation sequence again.

The save is not fenced by the durable lease. A retry worker that loses its
lease after step recording and before the checkpoint still saves its mutations,
and those writes are not rolled back. The lost worker exits without scheduling
another retry. If the replacement worker has already checkpointed the step, no
further retry re-saves those mutations.

A successful retry now emits the ordinary `MemoryWritten`, `MemoryRedacted`,
and `MemoryForgotten` events when it saves applicable mutations; previously it
emitted none for the buffered mutations. One logical write can emit these
events once per attempt that reaches the save. The events carry no attempt or
replay marker.

During a mixed-version rollout, a run that crashed on v0.28.0 and is retried by
a v0.28.1 worker saves its retry writes. Rolling back this change is a plain
code revert with no schema or configuration change.

The capture policy is evaluated again at save time. If it returns `Skip` for a
write accepted during the retry, the step throws
`BuiltByBerry\LaravelSwarm\Exceptions\SwarmException` after it was already
recorded as completed. The message is `Memory capture policy skipped, at save
time, write [<key>] for run [<run-id>] after accepting it during the retry. The
retried step was already recorded as completed.`

There is no option that restores the old discard behavior. A
`MemoryCapturePolicy` that returns `Skip` for a key does stop a retry from
saving it, but the policy sees only the scope and key, so it also drops
first-attempt writes to that key and `Remember` reports them as not stored.

## Upgrading to v0.28.0

Use the explicit `0.27-to-0.28` upgrade-assistant recipe. Preview first, select
only action IDs from that report, then apply them with the same recipe and digest:

```bash
php artisan swarm:upgrade --recipe=0.27-to-0.28 --json
php artisan swarm:upgrade --recipe=0.27-to-0.28 \
  --apply=dependency:builtbyberry/laravel-swarm \
  --expect=THE_64_CHARACTER_PREVIEW_DIGEST --yes
```

The recipe targets core 0.28.0 while retaining the supported `laravel/ai ^1.0`
line (its minimum remains 1.0.0 rather than forcing v1.1.0). It targets Pulse
0.2.0, Filament 0.4.0, MCP 0.3.0, and memory-vector 0.3.0, the companion releases
that add `^0.28` support and ship with core v0.28.0. Until those versions are
published, the companion targets cannot be installed. The assistant is offline:
it does not verify publication or resolve Composer, so keep the Composer dry-run
and package-availability checks manual. See the
[upgrade-assistant guide](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md#swarm-v028-recipe).

### Required for every upgrade

- **Migrate before the code swap on database persistence.** Make the v0.28
  migrations available, then run `php artisan migrate` before any v0.28 process
  serves traffic; execution fails closed until the
  [native step-result migration](#native-step-result-readers-and-storage) is
  present. Applications with published migrations, or with
  `LaravelSwarm::$runsMigrations = false`, must copy the new package migrations
  into the application first.
- **Restart long-lived HTTP and queue workers** after the
  [migration and deploy](#native-step-result-readers-and-storage).
- **Configure a valid `APP_KEY` before queueing a swarm.** See
  [Encrypted queued swarm payloads](#encrypted-queued-swarm-payloads).
- **Clear and rebuild the configuration cache** so the new defaults and
  environment values are loaded. See
  [Native chat protocol adapters](#native-chat-protocol-adapters).

After the first v0.28 native step result is written, a code rollback requires
the [drain procedure](#native-step-result-readers-and-storage) before old code is
deployed.

### Authored parallel and hierarchical swarms

In v0.27, every parallel **agent class** already had to be container-resolvable:
the runner resolved each class inside its worker callback. An agent with a
runtime constructor argument the container could not supply therefore already
failed with `parallel agent [...] must be container-resolvable because Laravel
Concurrency serializes worker callbacks.` That agent rule is not new in v0.28.

v0.28 additionally requires an authored parallel **swarm class** to be
container-resolvable. Each worker resolves a fresh swarm and selects the same
slot from that reconstructed swarm's `agents()` result; the slot must still be a
Laravel AI agent. This applies with every v0.28 feature flag off and also to
authored hierarchical parallel groups. If the parent-selected agent class differs
from the reconstructed slot's class, that selected class must be independently
container-resolvable as the fallback.

The authored-parallel preflight exceptions are:

- `{$swarmClass}: authored parallel swarms must be container-resolvable so worker slots can be reconstructed.`
- `{$swarmClass}: authored parallel agent slot [{$index}] must reconstruct to a Laravel AI agent.`

Affected applications are those whose authored swarm constructor needs runtime
values, or whose `agents()` list/classes depend on mutable instance state. Bind
ordinary service dependencies in the container, make `agents()` return a stable
slot layout when the swarm is freshly resolved, and carry request- or run-specific
values in task input or `RunContext`, not mutable swarm or agent instances.

### Laravel security advisory

Laravel 13.16 through 13.29 are affected by advisory
`PKSA-d5tc-s1qs-h781` / CVE-2026-102279, fixed in Laravel 13.30.0. Laravel
Swarm's declared floor remains `^13.16`; applications should run Laravel 13.30
or later.

> This describes v0.28.0. The minimum has since moved to Laravel 13.46.0; see
> [Laravel 13.46.0 is now the minimum](#laravel-13460-is-now-the-minimum).

### Companion packages

`laravel-swarm-pulse`, `laravel-swarm-filament`, `laravel-swarm-mcp`, and
`laravel-swarm-memory-vector` add `^0.28` core compatibility in their own
releases. If an application uses a companion, upgrade core only after the
companion release that permits `^0.28` is available.

### Laravel AI provider-tool filtering

Laravel AI v1.1.0 and later expose
`Laravel\Ai\Gateway\TextGenerationLoop::toolsSupportedBy()` and skip a provider tool
the selected provider does not support and send the request without it, so
provider failover continues. Laravel AI v1.0.1 and earlier throw before any
request is sent. Swarm inherits whichever behavior is installed: it adds no
compatibility check and emits no event for a skipped tool. If an application
needs strict rejection, validate provider and tool compatibility in application
code. Detect the installed behavior with
`method_exists(\Laravel\Ai\Gateway\TextGenerationLoop::class, 'toolsSupportedBy')`.
Both behaviors are within Swarm's supported `laravel/ai ^1.0` dependency range,
so do not infer the behavior from the Swarm version alone.

### Native ownership, limits, and legacy retirement

No action is required. This release records the native-first ownership contract in
[Native Ownership and Limits](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-ownership-and-limits.md): what Swarm
delegates to native Laravel AI, the limits it keeps on purpose, and the deprecation
schedule. Two points to be aware of:

- Structured-output agents still cannot be streamed — upstream `laravel/ai` v1.0.1
  rejects it. Swarm fails loud early with `StructuredOutputStreamingException`; run
  those agents with `prompt()` / `run()`, `queue()`, or durable non-streaming
  execution. Nothing changes unless you stream a structured-output worker today.
- Native conversation storage, authorization, retention, and encryption are owned by
  your application and Laravel AI — Swarm capture and sealing do not cover native
  rows. See [Native Conversation Upgrade](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-conversation-upgrade.md).

`BuiltByBerry\LaravelSwarm\Contracts\Agent`, deprecated since v0.23.0, remains
available and unchanged; it is now tracked for removal in v1.0
([#547](https://github.com/builtbyberry/laravel-swarm/issues/547)). New code should
type-hint `Laravel\Ai\Contracts\Agent` directly. No symbol is removed in this release.

### Encrypted queued swarm payloads

The jobs behind `queue()` and `broadcastOnQueue()` carry the run's input, data,
metadata, and artifacts inline. They now implement Laravel's `ShouldBeEncrypted`,
so that payload is encrypted with your `APP_KEY` in the queue backend and in
`failed_jobs`, matching the at-rest sealing of `swarm_*` rows. Durable, resume,
compaction, and callback jobs are unchanged: they carry only identifiers.
There is no opt-out for queued swarm encryption. The queue carries the same
regulated payload, and broker-level encryption does not cover a database queue
or `failed_jobs`.

- **An application key is now required to queue a swarm.** Applications that use
  the default cache persistence may not have needed one for Swarm before. Without
  a valid `APP_KEY`, `queue()` and `broadcastOnQueue()` throw
  `NonQueueableSwarmException` at the call site, before input is admitted or a job
  is queued. The message names the swarm class and `APP_KEY`; for a missing key,
  the previous exception is Laravel's `MissingAppKeyException`. This also applies
  to sync queues and tests because `SyncQueue` builds the encrypted payload.
- **Every dispatcher and worker must share the same `APP_KEY`.** When you rotate it,
  keep the old key in `APP_PREVIOUS_KEYS` until queued and failed swarm jobs written
  under it have run or been flushed. A job that no configured key can decrypt fails
  before its handler, logs a warning, and emits a degraded `job.failed` with a null
  `run_id`. Add the old key to `APP_PREVIOUS_KEYS` before `queue:retry`, or remove
  the row with `queue:forget` / `queue:flush`. See
  [APP_KEY Rotation](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/app-key-rotation.md).
- **No queue drain is needed for encryption.** Laravel decides per job whether a
  stored command is encrypted, not per class. A v0.28 worker runs plaintext jobs
  queued by v0.27, and a v0.27 worker runs encrypted `InvokeSwarm` and
  `BroadcastSwarm` jobs. `queue:retry` works for both. The native-input and
  native-settings job classes exist only in v0.28, so keep the existing rule:
  upgrade every worker before enabling those writers.
- **Encryption only covers jobs queued after the upgrade.** Jobs already waiting in
  the queue and existing `failed_jobs` rows stay plaintext, including through
  `queue:retry`, until they complete or are removed with `queue:forget` /
  `queue:flush`.
- **Payloads grow.** An encrypted command is about 1.8x the size of the plaintext
  one. If you queue large inline inputs, check your queue backend's maximum job
  size. `swarm.limits.max_input_bytes` bounds the plaintext input before encryption,
  not the stored queue payload.
- **Rollback** is safe for job execution while the old worker has a matching key.
  A rolled-back worker has none of the new encrypted fallback telemetry code, so a
  failure before the handler produces no warning or degraded `job.failed` while
  encrypted jobs remain.
- Anything that read the run from a stored job's `data.command` now sees ciphertext.
  `displayName` (the swarm class) and `data.commandName` stay readable. See
  [Observability: logging and tracing](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/observability-logging-tracing.md) for
  safe payload correlation.
- `Queue::createPayloadUsing()` hooks and `JobQueueing` / `JobQueued` listeners,
  including Telescope, still receive the plaintext job object. Hook-added payload
  keys are stored in plaintext and are not sealed by this change.
- **Post-upgrade smoke check:** queue one swarm and confirm `job.completed` and
  `run.completed`; a key mismatch should fail with `DecryptException`.

### Terminal workflow callbacks

Terminal workflow callbacks are **experimental** in v0.28: the feature, its
settings, and its contracts may change or be removed in a later `0.x` release
without a deprecation cycle (see [Experimental surfaces](#experimental-surfaces)).
Lifecycle events remain the stable path.

Terminal workflow callbacks are default-off behind
`swarm.callbacks.enabled` / `SWARM_CALLBACKS_ENABLED`. Registration requires the
database persistence driver, and every process that registers or delivers a
callback must have the same valid `APP_KEY`.

Package migration `2026_09_26_000001` creates
`swarm_callback_deliveries` for every consumer that runs the package
migrations. Roll out callbacks in this order:

1. Run `php artisan migrate`.
2. Deploy v0.28 to every application and worker process.
3. Schedule `swarm:relay`.
4. Enable `SWARM_CALLBACKS_ENABLED=true`.

A plain `queue()` application that did not previously use durable execution or
the audit outbox must newly schedule the relay before enabling callbacks. A bare
`swarm:relay` drains the durable, audit, and callback lanes;
`swarm:relay --type=callback` selects only callback deliveries. Code that
matches `RelayLane` exhaustively must handle the new `RelayLane::Callback` case.

This fix adds four callback delivery settings:

- `swarm.callbacks.queue.connection` /
  `SWARM_CALLBACKS_QUEUE_CONNECTION` (default `null`) routes delivery jobs to a
  queue connection.
- `swarm.callbacks.queue.name` / `SWARM_CALLBACKS_QUEUE` (default `null`) routes
  delivery jobs to a queue; null routing uses the application's defaults.
- `swarm.callbacks.retry_backoff_seconds` /
  `SWARM_CALLBACKS_RETRY_BACKOFF_SECONDS` (default `60`) delays a retry after a
  callback or queue-dispatch failure and is clamped to at least one second.
- `swarm.callbacks.stale_warning_threshold_seconds` /
  `SWARM_CALLBACKS_STALE_WARNING_THRESHOLD_SECONDS` (default `0`) controls when
  eligible work warns in `swarm:health`; zero means twice the effective
  reservation timeout.

Size `swarm.callbacks.reservation_timeout_seconds` /
`SWARM_CALLBACKS_RESERVATION_TIMEOUT_SECONDS` above the longest expected
callback execution, including queue delay. Delivery is at-least-once, and an
expired lease can overlap a still-running callback, so callbacks must be
idempotent. A worker must consume the configured callback queue/connection;
`swarm:health` fails when an enabled configured connection is absent from
`queue.connections` and reports a note while callbacks are disabled. The
`swarm.callbacks.enabled` kill switch stops registration and
deliveries that have not started; rows registered earlier still settle with
their run and resume after re-enablement. A delivery already executing is not
interrupted.

A callback exception is reported through the application's exception handler
before the outbox retries or dead-letters it. The stored `last_error` reason is
sealed; the package's dead-letter log line includes identifiers, attempts, a
static reason, and the exception class, but never the exception message.
`swarm:health` warns on aged eligible work, stale reservations/deliveries, and
dead letters. `swarm:prune` removes eligible callback rows before their expired
run history and never prunes a `delivering` row. A positive
`swarm.callbacks.dead_letter_retention_days` may remove dead letters sooner;
null disables age-based dead-letter pruning but does not preserve a row after its
run history expires. Only positive callback readiness is cached per process;
missing or transiently unreadable schema is re-probed so workers can recover
after the migration appears.

Before rolling back the callback migration, stop new callback registration and
run:

```bash
php artisan swarm:relay --type=callback --drain-until-empty
```

Wait for the dispatched callback deliveries to finish, then stop or restart all
long-lived workers. `swarm:health` reports only aggregate callback counts and a
dead-letter warning; there is currently no callback list or requeue command. If
dead letters remain, inspect them with database tooling in the table configured
by `swarm.tables.callback_deliveries` (default
`swarm_callback_deliveries`), filtering `status = 'dead_letter'` and reviewing
the id, run id, slot, attempts, and timestamps. The stored `last_error` is sealed.
Reconcile the callback's intended side effect by hand before disposing of the row.

For a rollback that can wait, let `swarm:prune` remove the row after the positive
`swarm.callbacks.dead_letter_retention_days` window (measured from
`last_attempted_at`), or when the associated terminal run history has expired.
If rollback cannot wait, delete the reconciled dead-letter rows directly from
the configured callback-delivery table before the down migration. That deletion
is irreversible and discards the sealed failure reason, so record the identifiers
and any required incident evidence first. Do not run the down migration until no
callback rows remain. See
[Terminal workflow callbacks](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/error-handling.md#terminal-workflow-callbacks)
for the runtime contract and operating guidance.

#### Run history is write-once on database persistence

No configuration action is required. A stored database terminal outcome is now
write-once for terminal writers: without an execution token, they cannot change
a run already marked `completed`, `failed`, or `cancelled`.
`failWithMetadata()` and `recordPreflightFailure()` also leave the finished row
and its metadata untouched. In v0.28, `recordPreflightFailure()` checked with a locking
read and then wrote by run ID, so a write nested on the same connection between the two
was not covered. v0.30.0 extends the guarantee to every status write without a token, and
to `recordPreflightFailure()` and the queued continuation lease (#745); see
[A finished run's history stays finished](#a-finished-runs-history-stays-finished-744).
The cache history store is unchanged.

This protects stored history only. A failure event can still follow a completed
run when an exception occurs after completion, unchanged from v0.27 and tracked
for a later release. Even with callbacks disabled, each finished database run
performs one indexed callback-existence check. Callback-free terminal writes add
no transaction except `recordPreflightFailure()`, which now always opens one
transaction for its write-once check and its write (an `updateOrInsert()` in v0.28): the
history write and callback settlement share it. In v0.28 a write nested on the same
connection was not covered; from v0.30.0 an update preserves a finished row (#745). If
another writer inserts the row after the existence check, the insert error is raised.

### Native chat protocol adapters

Vercel and AG-UI projection is default-off. Applications with a published
`config/swarm.php` do not need to republish the file: v0.28 recursively supplies
the missing `streaming.native_protocols.enabled` default while preserving every
published override. Associative configuration sections receive missing defaults;
application-defined lists, such as `durable.job.backoff_seconds`, remain atomic
and are not extended with package defaults. Set
`SWARM_NATIVE_CHAT_PROTOCOLS_ENABLED=true` only after the endpoint has selected
its projection and enforces tenant authorization around persisted replay.

If configuration is cached, clear and rebuild it after deploying v0.28 so the
new package default and environment value are present in the cached array:

```bash
php artisan config:clear
php artisan config:cache
```

Changing the environment variable without rebuilding cached configuration does
not activate or deactivate the adapter. Restart long-lived HTTP and queue
workers after rebuilding the cache. Rollback remains revert-safe after active
protocol streams drain.

### Native agent authoring

Use Laravel AI's `php artisan make:agent <Name>` command for new model-backed
agents. Pass `--structured` when the agent returns schema-backed output, and add
the generated class directly to a swarm. See
[Native Agent Onboarding](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-agent-onboarding.md) for the tool and
streaming tutorial that uses `Agent::fake()` without an external provider
request.

This transition is non-breaking. `make:swarm:agent` and deprecated
`make:swarm --single` keep their existing command names, arguments, namespaces,
`ScriptedAgent` inheritance, and published-stub precedence. The upgrade does not
rewrite existing agent classes or application-published `stubs/swarm.agent.stub`
and `stubs/swarm.single-agent.stub` files. Those commands now describe their
actual supported purpose: deterministic offline helpers and compatibility
scaffolds.

Laravel AI and Swarm stubs remain independent. Publish Swarm generator stubs with
`vendor:publish --tag=swarm-stubs`; publish Laravel AI's native agent and
structured-agent stubs with `vendor:publish --tag=ai-stubs`. If replacing an
offline helper with a model agent, generate a new native class and port only the
application-owned instructions, tools, and schema before changing callers.

No migration, feature flag, config key, persistence, pruning, transaction,
recovery, or operational command change is introduced by this authoring update.
Rollback is a code revert; consumer files remain untouched.

### Native messages and attachments

Native Laravel AI `UserMessage` and message-bearing `AgentInput` workflow input is
additive and default-off. An `AgentInput` carrying approval decisions is rejected
before its message is read; approval continuation remains a separate workflow. Run
the package migration and deploy v0.28 readers to every queue and durable worker
before setting `SWARM_NATIVE_INPUTS_ENABLED=true`. Configure database persistence,
application-layer sealing, and a private `SWARM_NATIVE_INPUTS_DISK`; bind
`AuthorizesNativeInputAttachment` before admitting application-owned stored or
provider-file references. See [Native messages and attachments](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-inputs.md)
for the complete deployment and drain-before-rollback procedure.

Recoverable native input must be admitted outside an open database transaction.
The staged sealed envelope is the failure-recovery locator for promoted files;
an outer rollback after a filesystem write would destroy that invariant.

Before rotating `APP_KEY`, drain or re-encrypt active `swarm_native_inputs.payload`
values along with the existing sealed operational inventory. These envelopes use
strict decryption and cannot be reconstructed with the wrong key.

### Top-level parallel live streaming

No migration is required. The capability is default-off. Deploy v0.28 code to
every HTTP and queue worker, configure Laravel's concurrency driver as `process`,
run `php artisan swarm:health --parallel-streaming` in the serving environment,
require the `Parallel live streaming` row to report `ok`, and only then set
`SWARM_PARALLEL_STREAMING_ENABLED=true` for endpoints that use a top-level
parallel swarm's `stream()` or broadcast helpers.

Laravel Swarm recursively backfills newly shipped nested defaults into an
existing published `config/swarm.php` while preserving application overrides.
You do not need to republish or manually copy the `streaming.parallel` block.
Confirm `config('swarm.streaming.parallel.enabled')` reflects the environment
after clearing and rebuilding the application's configuration cache.

Parallel branch events add optional wire keys. Existing replay rows and
non-parallel events omit them; branch-scoped events contain string `branch_id`,
string `attempt_id`, and integer `branch_sequence`. The PHP object properties
remain nullable for compatibility. Update exhaustive event consumers before
enabling the writer. Order only within one `(branch_id, attempt_id)` by
`branch_sequence`; arrival order across branches is not a causal order. Native
IDs remain unchanged and can repeat across branches.

Text and function-tool stream events also add an optional `payload_status` wire
key by default, without a feature flag; text events include `message_id` when the
native event supplies one. Older replay rows can omit these additive keys.

The live path requires the `process` driver. `sync`, `fork`, and custom drivers
fail before agent invocation because their public result is buffered. Use
`prompt()` where process streaming is unavailable. There is no automatic
buffered fallback. Tune `max_branches`, `max_frame_bytes`, and cancellation grace
for the worker's process and memory budgets; a frame is one atomic event and is
never split. `max_branches` is a per-stream branch-process admission limit, not a
raw file-descriptor or application-wide ceiling. Each branch owns several
descriptors, so budget aggregate capacity as concurrent live streams times
`max_branches` and enforce that capacity through application HTTP/queue
concurrency controls or a rate limiter.

On a branch failure, protocol failure, deadline, or client disconnect, partial
events may already have reached the consumer. The run fails and active siblings
are canceled/reaped. Retry only under the application's normal effect/idempotency
policy. Broadcast transport retry remains Laravel/application-owned. Existing
stream replay retention and `swarm:prune` ownership apply; this feature adds no
new persistent table, retention hook, or standalone command. It extends the
existing `swarm:health` command with `--parallel-streaming`; after the feature is
enabled, bare `swarm:health` runs the same provider-free transport check.

Stream responses add advisory `Cache-Control: no-cache, no-transform` and
`X-Accel-Buffering: no` headers. Verify application-server, FastCGI/proxy, and
CDN flushing end to end before treating browser delivery as live.

Rollback is safe only after active live streams drain. Disable
`SWARM_PARALLEL_STREAMING_ENABLED`, restart long-lived workers so no new parallel
streams begin, stop or drain the queue that owns queued broadcasts, and wait for
the serving layer to report zero active streaming requests and the broadcast
queue to report zero active/reserved jobs before deploying old readers.
`swarm:history --status=running` can identify known persisted runs, but it is
advisory rather than an authoritative active-connection count; use the HTTP
server/load balancer and queue worker as the rollback stop condition. Retaining
replay rows with the optional identity keys is schema-safe, but older consumers
may discard the optional keys and cannot reconstruct cross-branch provenance.

### Widened method signatures

The `Runnable`, inline pending-run, and `SwarmFake` execution verbs now accept
`AgentInput|UserMessage` in addition to string, array, and `RunContext`.
The `Runnable` static assertion helpers and `SwarmFake` instance assertions
also widen the task parameters on `assertPrompted()`, `assertRan()`,
`assertQueued()`, `assertDispatchedDurably()`, and `assertStreamed()`.
Subclasses of `SwarmFake` must also widen overrides of the protected
`resolveResponse()`, `matchesStructuredTask()`, and `actorFromTask()` helpers.
`RunContext::from()` and
`RunContext::fromTask()` accept the native input types as well.

Applications that override these methods with the old narrower parameter union
must add both types to remain PHP-signature-compatible. Subclasses overriding
`SwarmRelayCommand::handle()` must also add its new
`CallbackDeliveryOutbox $callbackOutbox` parameter. Only subclasses that
override one of these methods need to change; `SwarmPruneCommand::handle()`
retains its existing public signature.

### Native per-run agent settings

Deploy this release's v2 readers and restart every queue, durable and concurrency
worker before setting `SWARM_NATIVE_AGENT_SETTINGS_ENABLED=true`. The v2 flag is a
layered writer: `SWARM_NATIVE_INPUTS_ENABLED=true` is required first because v2
settings use the base sealed native-input envelope. Disabling only the v2 writer
does not stop already-admitted v2 references from draining. Roll out in this order:

1. Run the v0.28 native-input migration and deploy v1/v2-capable readers with both writer flags off.
2. Enable `SWARM_NATIVE_INPUTS_ENABLED=true` before admitting native input or settings.
3. After every worker is on v0.28, enable `SWARM_NATIVE_AGENT_SETTINGS_ENABLED=true`.
4. Before rollback, disable the settings writer, restart long-lived workers, drain
   active v2 envelopes, wait through retention, run `swarm:prune`, and confirm
   `swarm:health` reports zero total v2 envelopes before removing v2 readers.

`RunContext::withAgentConfiguration()` accepts topology-stable
`NativeInputRecipient` values. Laravel AI `withTools()` configuration persists for
each recipient invocation; `withMessages()` is one-shot and is consumed only with
the owning successful step/checkpoint transaction. Recoverable message attachments
use the same private-disk promotion, content verification and prune path as direct
native input. Operational settings stay in the cipher-sealed native-input envelope
even when capture is disabled; they are not history or audit evidence.

Do not pass closures, resolved container services or runtime tool objects. Use
`NativeAgentToolReference`, or register a `NativeAgentToolFactory` under
`swarm.native_agent_settings.tool_factories` and pass a
`NativeAgentToolFactoryReference`. Factory output is expanded once at admission
and the resulting class/argument descriptors are sealed.

An explicit empty override remains meaningful: `withTools([])` disables declared
agent tools and `withMessages([])` applies empty ad-hoc history. Recoverable
non-empty messages require `swarm.history.driver=database`; otherwise admission
fails because terminal history and one-shot consumption cannot commit atomically.
Custom `NativeInputStore` implementations that support these messages must also
implement `ConsumesNativeInputMessages`, including the same-connection transaction
callback. Legacy/custom readers may omit `format_version` from `find()` while
upgrading; v0.28 derives it from the sealed payload.

Authored concurrent swarms reconstruct the swarm definition and select the same
stable slot/node. With the settings writer enabled, ad-hoc concurrent builders must
declare settings for every reconstructed recipient; otherwise dispatch fails with
guidance instead of dropping live instance state. This may expose unsafe ad-hoc
parallel construction that previously happened to work. Keep the writer disabled
until those call sites use explicit recipient settings or an authored swarm.

Native conversation continuation is denied by default. Bind
`AuthorizesNativeAgentConversation`; recoverable execution also requires an existing
conversation ID, an Eloquent participant and a Laravel AI conversation store that
verifies ownership. New conversations remain request-local. A recipient cannot
combine `withMessages()` and a native conversation, and Laravel AI
`Conversational` agents cannot receive `withMessages()` at all.

Request-local message attachments now enforce the same authorization and size/count
limits as background work. Recoverable message attachments with headers or provider
options fail before dispatch; move those files to top-level native input when their
invocation profile must be frozen. The complete encoded operational envelope is
also bounded by `swarm.limits.max_input_bytes` before persistence or file promotion.

Seeded `withMessages()` history is bounded per recipient: 100 messages and 1 MiB
encoded by default, on both request-local and recoverable admission. Raise
`SWARM_NATIVE_AGENT_SETTINGS_MAX_MESSAGES` or
`SWARM_NATIVE_AGENT_SETTINGS_MAX_MESSAGE_BYTES` before enabling the writer when
larger bounded histories are required; configured values are capped at 1,000
messages and 16 MiB. For durable runs, keep every per-recipient provider timeout
below `SWARM_DURABLE_STEP_TIMEOUT` (300 seconds by default) so the step lease
cannot expire mid-call.

Recovery re-applies the current seeded-message limits to stored envelopes. Drain
in-flight runs before lowering either limit, or a run admitted under the earlier
higher value can fail when a worker reconstructs it.

Before removing native-input v2 readers, `swarm:health` must report zero active,
zero total v2, and zero expired-unpruned envelopes. If `swarm:prune` retains an
envelope, restore its disk and delete permissions or its encryption key
(`APP_PREVIOUS_KEYS` is honored) and rerun prune; there is no force-discard
option.

These settings do not propagate into durable child swarms. Child recovery and
inheritance remain v0.29 work; configure a child explicitly rather than depending
on parent state.

### Native step result readers and storage

Completed `SwarmStep` values now expose a bounded, versioned
`NativeStepResult`. On database persistence, every run in every process —
including inline `prompt()`, `run()`, and `stream()` calls — fails closed with
`SwarmException` until migration `2026_09_25_000001` has run. Cache persistence
is unaffected. The migration adds nullable native-result status/payload columns
to history steps, durable branches, durable node outputs, and stream step
checkpoints. Restart long-lived workers after the migration. Existing rows read
as `unavailable` / `legacy`; custom stores that do not adopt the optional
native-result capabilities also degrade explicitly rather than fabricating data.

Live result access does not override capture. Full output capture stores the
bounded projection; Redact removes content and native conversation/message IDs.
The shipped `SWARM_CAPTURE_OUTPUTS=false` path is Redact, not Skip. Only a custom
capture policy returning Skip stores an `omitted` status without a payload.
Database envelopes are sealed when encryption at rest is enabled. Owning history,
durable, checkpoint, and hot replay rows are pruned normally; application-owned
cold archives require their own deletion and legal-hold policy.

Code rollback is unsafe after native results have been written while an affected
identity can resume or retry. An old writer can update output/usage while leaving
the new nullable native-result columns stale. Stop intake; drain or terminate
active queued, durable, and streamed work; preserve or deliberately clean the
evidence; deploy old code everywhere; and restart every long-lived worker before
resuming. Retaining the columns only makes old readers schema-tolerant. Dropping
them remains destructive: verify retention and evidence obligations before the
migration down. Include direct and nested native-result envelopes in APP_KEY
rotation. See [Native Step Results](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-step-results.md)
for the field inventory, usage/citation ownership, privacy, bounds, and complete
rollout/rollback procedure.

## Upgrading to v0.27.0

The [adoption evidence index](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-release-evidence.md) records the reviewed
candidate sources and migration proof; publication and your own application
rehearsal remain separate requirements.

**Breaking dependency change:** require official `laravel/ai ^1.0` together with
Swarm `^0.27.0`. PHP remains `^8.4`; Laravel remains `^13.16`. Keep stable
Composer resolution for applications. Development branch canaries are CI proof,
not application dependency recommendations.

Review application-owned Laravel AI conversation tables and custom conversation
stores before upgrading. Swarm's package migrations do not migrate native
conversation data. Custom stores must implement the installed native
`ConversationStore` interface, including agent identity and native message/step
objects. Back up both stores, drain workers, upgrade readers and workers together,
and exercise the native conversation paths used by your application before
restarting production work.

### Explicit recipe and native conversation conversion

The [upgrade assistant](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md#laravel-ai-10-recipe) retains
its old default. Select `--recipe=0.26-to-0.27` explicitly for this transition.
Its static report cannot certify native database safety. The [reviewed companion source map](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-companion-evidence.md) selects
Pulse 0.1.8, Filament 0.3.0, MCP 0.2.0 and memory-vector 0.2.0. The recipe handles
present supported optional requirements without adding absent companions. Verify
the [combined application proof](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-ecosystem-evidence.md) and actual package
availability before resolving production dependencies; candidate proof is not
publication.

Follow the [native conversation upgrade procedure](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-conversation-upgrade.md)
for the application-owned executable migration, pending-turn disposition,
configured connection/tables, custom-store signatures, authorization and tested
backup/restore boundary. Stop all writers and stage the new autoload environment
before running the migration; restart only after semantic verification. Do not
run the migration on real data merely because dependency checks are green.

See [persisted-state upgrade evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-upgrade-evidence.md) for the
representative old-worker/job/replay boundary, and the [preservation ledger](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-preservation-evidence.md)
for retained workflow guarantees and explicit exclusions.

### Native agent inputs and test agents

Native agents accept `AgentInput|UserMessage|Decisions|string` on their six prompt,
queue, stream and broadcast verbs. Update direct implementations and narrower
overrides to the released native signatures. Text responses use native
`TextUsage`, rather than the general `Usage` base class. Middleware receives a native
`PendingStep` and can copy its messages/options for each generation; the original
prompt event remains the original input. Test outgoing generation messages when
asserting middleware transformations.

Swarm's `ScriptedAgent` remains a string-only `reply(string)` test helper. It
accepts the wider native method signature for interface compatibility but rejects
rich input objects before calling `reply`; it does not stringify away attachments
or decisions. Its unsupported execution modes remain unsupported. The deprecated
Swarm `Contracts\Agent` marker remains until Swarm 1.0; Laravel AI 1.0 does not
remove that compatibility marker.

### Usage accounting and stored evidence

Read the counter names supplied by the original invocation. Native reports use
`input_tokens` and `output_tokens`; historical reports may use `prompt_tokens`
and `completion_tokens`. Totals are inclusive: do not add cache or reasoning
subsets to input/output totals. Raw step/checkpoint reports retain their original
keys and values.

Swarm aggregates compatible reports category by category. Missing, null or
malformed counts remain unknown (`null`), including after persistence and joins;
zero is a known count. A mixed legacy/native aggregate, unclassifiable report, or
real invocation with an empty report makes all seven supported counter keys null.
An empty structural subtree contributes no invocation and leaves the aggregate
unchanged. Displays should show unknown accounting explicitly rather than zero.

A native invocation can already contain a numeric subtotal across multiple model
generations, even when an optional category was absent in one generation. Swarm
preserves the supplied subtotal; it cannot infer generation-level completeness.
Across separate Swarm-visible invocation reports, an unknown category propagates.
This conservative policy is chosen over relabeling historical counters or treating
missing accounting as zero. Unknown accounting does not block valid workflow
outputs or rerun already completed work.

### Preliminary tool results and reader rollback

`swarm_tool_result` adds top-level boolean `preliminary` and `denied` fields.
Treat cumulative preliminary results as progress updates, not extra completed
tool calls. Only a final result consumes its pending call and enters the memory
snapshot. A duplicate final cannot append another snapshot entry. Interleaved
tool IDs remain independent; ordinary stream cleanup retains unpaired-call
behavior without fabricating successful results. A hard process kill does not
guarantee cleanup.

Durable tool-event storage now scopes causal identities by node and attempt while
retaining native public IDs. The existing attempt watermark also protects
function-tool calls/results that arrive late. No new schema or retention work is
required. Cold archives and snapshots carry the existing storage identity as
metadata. Keep new readers for these records; older readers can misinterpret
scoped void targets. Old unambiguous raw-ID targets retain their meaning, but old
collisions that already lost target provenance cannot be reconstructed.

The event-level `denied` flag is independent of nested `tool_result.denied`,
`failed`, `successful` and error text. New readers accept booleans only. Old or
malformed `preliminary` defaults to false; absent/malformed event-level `denied`
falls back to a boolean nested denied value, otherwise false. That fallback is a
compatibility interpretation, not recovered original event provenance.

Full, Redact and Skip retain the established function-tool capture rules for
partial and final results. No new payload size budget or retention policy is
introduced. See [streaming](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#tool-calls-including-mcp-tools).
Older readers can drop the new flags and mistake partials for finals. After this
evidence is written, retain v0.27-capable readers and backups; a parseable older
reader is not an evidence-preserving rollback. Native approval continuation and
queued whole-workflow callbacks retain their existing unsupported boundaries.
Top-level parallel live streaming was still unsupported in v0.27; v0.28 adds the
separately gated process-backed path described above.

## v0.26.3 provider-tool event readers

No new migration or dependency change. Update stream consumers for
`swarm_provider_tool_event` and the durable control event
`swarm_provider_tool_attempt_invalidated`. Provider-native type/status are separate
from the Swarm discriminator and do not assert successful execution. Arbitrary
payloads follow output capture, with explicit availability and bounded data.

Older readers skipping these types is not evidence-preserving rollback. Upgrade
workers/readers together; pause and drain streaming work before worker rollback,
retain backups and v0.26.3 readers for audit, and do not run down migrations.
Existing cold archives that already lost attempt metadata cannot be repaired by
this upgrade. Internal database event/cold store constructors now take the composed
stream payload codec. Custom event-store integrations should preserve the new
fields and protected envelope; see [storage and compatibility details](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/provider-tool-events.md).


## v0.26.2 citation evidence

Run migrations before starting v0.26.2 workers, then drain and restart existing workers. Five existing tables gain nullable `citation_evidence` columns; no historical citations are fabricated. Built-in active stores fail before provider invocation if an existing required table lacks the column. Custom table configuration is respected by the migration.

Response constructors add an optional final `citationEvidence` argument. End-event payloads add `citation_status`, `citation_reasons`, and `citations` (absent under Skip). New `swarm_citation` events require consumers with exhaustive event switches to add a case. Older payloads read as unknown evidence. Completed live streams now retain their executed steps in the response.

Citations follow output capture and database encrypt-at-rest. They can contain sensitive URLs and titles. Byte/range provenance belongs to the original agent output, including when Swarm combines or truncates output. Custom stores can adopt the optional citation capabilities described in [citation evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/citations.md).

Code rollback is not evidence-loss-safe: older workers can discard fields and events. Keep the additive columns and retained replay data; do not drop the migration as a routine code rollback. Existing `swarm:prune` ownership and retention apply.


This guide is the action checklist for upgrading applications that use Laravel
Swarm. Read it when a release asks you to run commands, update published files,
or change application code.

[CHANGELOG.md](CHANGELOG.md) remains the full release history. This file only
records upgrade work an application operator or maintainer may need to perform.

Laravel Swarm follows [semantic versioning](https://semver.org/) for API and
behavior owned by this package. Swarm does not fully isolate your application
from **PHP**, **Laravel**, or **[Laravel AI](https://github.com/laravel/ai)**.
Treat Composer upgrades that touch those dependencies as integration-test events
for your app.

## Stability and the public API

Laravel Swarm distinguishes between a small public surface that is covered by
semver and a larger set of internals that may change at any time. The lists
below are the framing; specific class-level markers and the persisted schema
freeze are documented in the per-version blocks as they land.

### Public surfaces

The following are public and covered by semver:

- The `Swarm` and `SwarmHistory` Facades and their documented methods.
- The `Runnable` contract that user swarms implement.
- The keys published in `config/swarm.php`. Renaming or removing a key is a
  breaking change; adding a new key with a backward-compatible default is not.
- The documented event types dispatched by the runner, including
  `SwarmStarted`, `SwarmCompleted`, `SwarmFailed`, and the other events listed
  in the events documentation.
- The signatures of the `swarm:*` Artisan commands — command name, documented
  arguments, options, and exit codes.
- The audit evidence envelope, including its `schema_version` field. Envelopes
  are versioned and old `schema_version` values continue to be readable across
  minor releases.

Code that only uses these surfaces should upgrade with the steps listed in the
per-version blocks below and nothing more.

### Internal surfaces

Everything that is not in the list above is internal. That includes runners,
recorders, dispatchers, persistence stores, durable runtime components, queue
and stream adapters, and any contract that does not carry a `@stable` marker.
Internals may change in any minor release without notice. Applications that
extend, subclass, or directly instantiate internal classes are responsible for
re-validating those code paths on every upgrade.

### Semver pre-1.0

Laravel Swarm is pre-1.0 and follows the common pre-1.0 reading of semver:

- A minor bump (`0.x.0` → `0.(x+1).0`) may change or remove public surfaces.
  Each minor release ships a dedicated block in this file describing the
  required migration.
- A patch bump (`0.x.y` → `0.x.z`) is strictly additive on public surfaces.
  Patch releases may add new methods, new events, or new config keys with
  safe defaults, but will not remove or rename existing public surfaces.

The per-version blocks below are the authoritative change record for what
moved between releases.

### How stability is marked in code

Starting with v0.4, classes that are not part of the public surface listed
above are annotated with an `@internal` PHPDoc tag. Anything inside the
`BuiltByBerry\LaravelSwarm` namespace that is *not* marked `@internal` and is
reachable through the public surfaces above is treated as public.

Static analysis tools that respect `@internal` (PHPStan, Psalm) will flag
application code that reaches into marked classes. Treat those warnings as a
signal to switch to a public verb or open an issue describing the use case.

### Experimental surfaces

A surface documented as **experimental** is shipped for early use and feedback.
It is outside the deprecation policy below: it may change or be removed in any
later `0.x` release, minor or patch, and the change is recorded in the changelog.
Experimental features are default-off. In v0.28 the experimental surface is
terminal workflow callbacks: queued and durable `then()` / `catch()`, the
`swarm.callbacks.*` configuration, `swarm:relay --type=callback`, the
`CallbackDeliveryOutbox` and `ReadableCallbackDeliveryOutbox` contracts,
`CallbackDrainResult`, `SwarmTerminalContext`, the `swarm_callback_deliveries`
table, and the `callback.delivered` audit category.

### Deprecation policy

When a public surface needs to change, the existing API is first marked with
an `@deprecated` PHPDoc tag and a short note pointing at the replacement. The
deprecated surface continues to work through the next minor release, then is
removed in the minor release after that. Each removal gets its own block in
this file describing the migration.

The deprecation timeline applies only to public surfaces. Internals may be
removed in the same release that introduces a replacement.

## Upgrade Checklist

Use the normal Laravel package upgrade flow first:

```bash
composer update builtbyberry/laravel-swarm
php artisan config:clear
php artisan migrate
```

If your application caches configuration during deploys, rebuild the cache after
publishing or editing config:

```bash
php artisan config:cache
```

Then run the checks that match how your application uses swarms:

- run your application test suite
- run at least one synchronous `prompt()` path
- run a queued swarm if you call `queue()` or `broadcastOnQueue()`
- run a streamed swarm if you call `stream()`, `broadcast()`, or `broadcastNow()`
- run a durable swarm if you call `dispatchDurable()`
- verify `swarm:status`, `swarm:history`, `swarm:recover`, and `swarm:prune`
  in environments where operators use them

## Published Config And Migrations

Laravel Swarm loads its package migrations by default. If you have not published
or edited the migrations, running `php artisan migrate` is usually enough.

If you published package migrations, compare your copies with the new package
migrations before deploying. Keep table names, indexes, and foreign keys aligned
with your `swarm.tables.*` configuration.

If you published `config/swarm.php`, compare it with the current package config
after each upgrade:

```bash
php artisan vendor:publish --tag=swarm-config --force
```

Do not run that command directly against a production app unless you are ready to
merge your local changes back in. A common workflow is to publish into a clean
branch, review the diff, then copy the new keys or default changes into your
application config.

Pay particular attention to config that changes persistence, capture, queues,
stream replay, durable runtime tables, pruning, and encryption at rest.

## Persistence decrypt failures (minor)

When `swarm.persistence.encrypt_at_rest` is enabled with the database driver,
designated string columns are sealed with Laravel’s encrypter (`APP_KEY`). If the
application key no longer matches the key used when rows were written (for example
after rotation without re-encryption), decryption fails.

Configure **`swarm.persistence.decrypt_failure_policy`** (env
**`SWARM_PERSISTENCE_DECRYPT_FAILURE_POLICY`**):

- **`null_with_log`** (default) — affected sealed **string** fields are returned as
  **null**; a **warning** is logged without ciphertext in the log context.
- **`legacy`** — previous package behavior: return the stored value unchanged (opaque
  `sw0:` ciphertext for sealed payloads).
- **`throw`** — rethrow the decryption exception.

Non-empty values that are **not** one of the above (case-insensitive), including typos,
are treated as **`null_with_log`** for effective runtime behavior. When
**`swarm.persistence.warn_on_invalid_decrypt_failure_policy`** is **`true`** (default,
env **`SWARM_WARN_ON_INVALID_DECRYPT_FAILURE_POLICY`**), Swarm logs **once per worker**
when that misconfiguration is first resolved during a decrypt failure path. Set it to
**`false`** if you cannot emit extra log lines for unknown policy strings.

Encrypt-at-rest applies to **designated string columns** (for example context `input`,
history step I/O). **JSON columns** (`data`, `metadata`, `artifacts`, and similar)
remain structured JSON in the database; do not rely on Swarm to encrypt arbitrary
nested secrets inside JSON unless your application handles that separately.

## Composer minimum-stability

As of **v0.23.0** the package declares `"minimum-stability": "stable"` with
`"prefer-stable": true` in [`composer.json`](composer.json). `laravel/ai` ships
stable tags on the 0.9 line, so **applications need no special stability
settings** to install Swarm.

Before v0.23.0 this section instructed applications to propagate
`"minimum-stability": "dev"`. That is no longer necessary. If you added those
keys solely to install this package, you can remove them — they loosen the
resolution floor for your entire dependency tree, not just for Swarm.

Note that `minimum-stability` is read by Composer from the **root** package
only; a dependency's value is ignored during your application's resolve. So this
change is hygiene for Swarm's own resolution, and the setting that governs your
application is always your own.

## Durable Outbox: Queue Connection Rename Hazard

When a durable run is dispatched, the outbox row stores the `queue_connection`
name that was active at dispatch time. As of the fix for the silent-rerouting
bug, an outbox row whose `queue_connection` no longer matches any key in
`config/queue.connections` is treated as **permanently invalid**: the row is
deleted, the failure is reported to the error tracker, and `swarm:relay` exits
with status 1.

**Impact:** If you rename a queue connection in the same release that deploys
this fix, any outbox rows written under the old connection name will be
permanently deleted when workers running the new code drain them. Before this
fix, those rows were silently dispatched on the application default queue
instead; now they are removed.

**Action required when renaming a queue connection:**

1. Drain the outbox to empty **before** deploying:
   ```bash
   php artisan swarm:relay --drain-until-empty
   ```
2. Confirm the outbox is empty:
   ```bash
   php artisan swarm:health --durable
   ```
3. Deploy the connection rename.

Alternatively, keep the old connection key in `config/queue.connections`
alongside the new one for at least one deploy cycle so that any in-flight rows
can drain normally.

## Durable Outbox: swarm:relay Exit Codes

`swarm:relay` now exits with **status 1** in two cases:

- An unhandled exception escaped the drain loop (was already status 1 in earlier versions via Laravel's command exception handling, but is now emitted before the exception is re-thrown so the audit event is always written).
- One or more entries could not be dispatched due to a **transient error** (queue driver unavailable, network blip). The rows remain in the outbox and will be re-claimed after the reservation timeout; the exit code gives monitoring systems an actionable signal without losing the work.

Exit status 0 now means the outbox is genuinely clean — every claimed entry was
either dispatched or permanently removed. Update any monitoring rules that only
alert on non-zero exits to distinguish the two failure cases using the
`status` field in the `command.relay` audit event (`transient_failure` vs
`error`).

## Contract Changes

Most applications should interact with swarms through Laravel-style public
verbs: `prompt()`, `queue()`, `stream()`, `broadcast()`, `broadcastNow()`,
`broadcastOnQueue()`, and `dispatchDurable()`.

Upgrade notes matter most if your application extends package internals,
implements storage contracts, subclasses database stores, publishes migrations,
or manually resolves runner services. Those extension points can require code
changes even when the application-facing swarm API stays the same.

## Dependency Upgrades

This section preserves the dependency guidance for **Swarm v0.26.x**. For the
current AI 1.x requirement, see [Upgrading to v0.27.0](#upgrading-to-v0270).

`laravel/ai` is required in the **^0.11.2** range as of v0.26.0; support for
0.10 is dropped. Laravel AI remains **pre-1.0**. Public
contracts, streaming behavior, and provider integrations can change between
releases without the stability guarantees of a stable major line.

### Laravel AI compatibility policy

For **Swarm v0.26.x**, the compatibility policy supports one pre-1.0 Laravel AI
minor line at a time. Every Laravel AI patch or minor update is an integration-test
event: run the automated suite and the queued, streamed, and durable paths your
application uses before deploying the resolved version.

Integration testing is not a compatibility grant. A patch is supported only
when it remains inside the `laravel/ai` range declared by the installed Laravel
Swarm release. A new minor outside that range is unsupported until a later
Laravel Swarm release explicitly adopts that minor line after validation. Do
not widen the application constraint or infer official support only because a
local smoke test passes.

When upgrading PHP, Laravel, or Laravel AI alongside Swarm:

1. Note the currently resolved versions with `php -v` and `composer show laravel/framework laravel/ai builtbyberry/laravel-swarm`.
2. Update the dependency or constraint in your application.
3. Run `composer update`.
4. Run your automated suite and swarm-heavy smoke paths, especially queued,
   streamed, and durable execution.

You may pin `laravel/ai` to an exact or narrower range in your application’s
`composer.json` when you need reproducible builds or a slower upgrade cadence:

```bash
composer require laravel/ai:0.11.2
```

That pins your application’s dependency resolution. It does not change the semver
range Laravel Swarm declares for Packagist.

As of v0.23.0 this package’s `composer.json` uses `"minimum-stability": "stable"`
with `"prefer-stable": true`. Your application needs no special Composer
stability settings to install Swarm — see
[Composer minimum-stability](#composer-minimum-stability).

## Upgrading to v0.26.1

This additive support release introduces `swarm:upgrade` and the standalone
`swarm-upgrade` entry point. See the [upgrade assistant](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md)
for pre-upgrade archive usage, read-only inspection, selected safe manifest edits,
backups and guarded restore. No migration, capture default or orchestration
behavior changes. Runtime and application-specific verification remain manual.

## Upgrading to v0.26.0

### Adoption scope and application dependency example

For a release candidate, use the exact reviewed source/lock in an isolated
rehearsal. When installing the published v0.26.0 release, an
application pinned to the older lines can update both constraints together:

```bash
composer require 'builtbyberry/laravel-swarm:^0.26.0' 'laravel/ai:^0.11.2' -W
```

Keep Swarm's existing PHP/Illuminate floors and a stable application dependency
policy. Do not relax to a fork or development branch to resolve companion conflicts:
the release-level **C5-R1** gate requires fresh Packagist-only installation proof
against published core v0.26 and all four companions. Candidate aliases, path
repositories, synthetic metadata and installs against core v0.25 do not satisfy
that gate. Verify published companion compatibility before applying this example
to an app that installs them; the historical C5 contract harnesses are not that proof.

The [44-row release evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-0112-release-evidence.md) preserves public
verbs/aliases, response and operator types, attributes/config defaults, declared-class
background constraints and supported deprecated helpers. The only selected removal
is obsolete vendor fake coupling. Queued whole-workflow `then()` / `catch()` were
not implemented; use lifecycle listeners. Stream `each()` / `then()` remain.
Native ToolSearch/history are opt-in; Swarm capture and sealing do not govern
native conversation storage. Provider failover does not replace workflow retries.
These are contract clarifications, not new callback, history or recovery features.

### Upgrade execution and verification

1. Stop new swarm intake; drain in-flight provider calls and queued work, then
   stop workers. Inventory pending, waiting and running durable work before the
   switch, including application-owned swarm/agent classes and queue payloads.
2. Deploy the official dependency lock and Swarm code together. Refresh autoload
   and opcache, then restart workers. Never mix old/new code in long-lived workers.
3. Smoke-test the synchronous, queued, streamed and durable modes your application
   uses, plus its status/history, signal/recovery and replay operations. Resume
   intake only after these pass. Keep existing `swarm:prune` and `swarm:recover`
   schedules; this adoption adds no migration, backfill, config or retention owner.
4. Retain `APP_KEY` for existing sealed rows. Key rotation without a compatible
   re-encryption/key strategy is a separate operation and can make rows unreadable.

The [C5 upgrade evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-0112-upgrade-evidence.md) records executed
v0.25 job/row fixtures, candidate-to-old-reader checks, a custom native
`ConversationStore`, dependency lanes and bounded companion contract smoke.
These fixtures do not validate every application's serialized classes. Validate
those classes and custom stores in your own upgrade rehearsal.

Rollback uses the same stop/drain procedure and a tested dependency/code pair.
**After corrected denied/failed evidence exists, an unmodified v0.25 reader is
not an eligible rollback target**, even when rows parse. Retain a compatible
reader or return to reviewed design; do not erase evidence. The C2 approval
rejection and retry boundary must also remain intact.

Maintainers must separately run the exact compatible moving-dev nightly workflow
on `main` after its authorized merge, verifying its lock and required suites
before any later tag/release completion. C5's PR checks do not satisfy that gate.

### Streamed tool-result evidence and downgrades

Sequential and static-hierarchical streams now retain native tool-result `denied`
and `failed` flags under full, redacted and skipped capture and after replay. No
schema, serialized job, store signature or capture-default change is required.
Historical rows without the flags still read with false defaults. Native event
IDs, timestamps and available invocation IDs retain their existing provenance.

An unmodified pre-C3 reader can parse the additive flags but drops them when it
reconstructs the nested native tool result, potentially making its
`successful()` disagree with the preserved streamed status. The regression suite
runs the candidate JSON through the v0.25.0 reader to demonstrate this loss.
**Once corrected evidence is persisted, downgrading to that unmodified reader is
not supported.** Draining workers or pinning the dependency pair does not repair
this semantic loss. Retain a correction-preserving reader, or return to reviewed
design before any downgrade; do not delete or rewrite evidence to enable it.
Deploy the compatible reader and official dependency together, draining existing
workers before switching code. This restriction also applies to evidence moved
to cold storage. C2's approval rejection and nonretryability must remain intact.

See [streaming provenance and failure stages](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md).

### Native pending approval now fails explicitly

An agent returning pending native tool approvals now fails its affected Swarm
step/node/branch instead of allowing an empty or partial response to appear
successful. The internal `UnsupportedNativeApprovalException`, or the native
`ApprovalNotResumableException` when Laravel AI rejects the outcome first, is
nonretryable regardless of configured durable policies or queue tries. For
example, a queued two-agent workflow whose first agent asks for native tool
approval fails before invoking the second agent; raising queue tries to five
will not restart it. A durable parent configured for `partial_success` can still
complete using successful siblings while the approval-pending branch stays failed.

No supported Swarm approval continuation is removed: native approval integration
remains unavailable, and existing Swarm inter-step waits/signals remain supported.
Inspect effects before manually restarting: other native tools, conversation
storage and ordinary captured tool events may already exist. Do not treat the
failure as proof that nothing acted. See [native approval outcomes](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-outcome-boundary.md).

No new schema, config, serialized job format or maintenance command is introduced.
Deploy and roll back the official dependency/Swarm code pair together after worker
drain and applicable old-job/row fixture proof; reverting this boundary also removes
its explicit rejection and no-retry safeguards. Later adoption components have
separate preservation and rollback evidence requirements.

### Laravel AI dependency and fake compatibility

**Breaking:** require official `laravel/ai ^0.11.2`; 0.10 is no longer supported.
PHP and Illuminate requirements are unchanged. Keep stable dependency resolution;
no fork, patch, development branch, or upstream change is required.

Swarm now owns its internal fake pending dispatch. Queued and durable fake
responses keep their public `PendingDispatch` constructor contract and fluent
routing, but record intent only. They never wrap a real job or dispatch on
object destruction. Unsupported response methods, including queued `then()`
and `catch()`, still fail. See [testing limits](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/testing.md#fake-dispatch-limits).

Deploy the dependency and Swarm code as a pair: stop intake, drain in-flight
calls and queued work, stop workers, update Composer dependencies and application
code, refresh autoload/opcache, restart workers, smoke-test your supported modes
and durable operators, then resume intake. Never mix old and new code in
long-lived workers. No schema, serialized job format, config, or retention
change is introduced by this compatibility step.

Rollback requires the previous dependency **and** code pair after the same
drain/stop procedure, plus proof that the old readers accept the jobs and rows
your application retains. The compatibility step alone does not establish that
proof. See the bounded preservation and upgrade evidence linked above; application-specific rehearsal and release readiness remain separate gates.
Once corrected denied/failed tool-result evidence is written by the later stream
adoption, old readers must preserve those semantics: retain a compatible reader
or block the downgrade. Parseability alone is not sufficient. Existing prune and
recovery schedules and the `APP_KEY` rotation boundary still apply.

## Upgrading to v0.25.0

v0.25.0 has **no migrations**. Four changes may require attention: new
command-overlap lease configuration and scheduler guidance for operators, an
interface change for maintainers who implement `DurableRunStore` themselves, and
a console-prompt behaviour change for anyone piping answers into Artisan
commands, plus a security-driven Guzzle compatibility floor. One known
limitation is also worth reading if you use durable child swarms.

### Laravel AI compatibility in v0.25.0

v0.25.0 remains on `laravel/ai ^0.10.3`. Laravel AI 0.11 is outside this
release's declared support range and is being handled as a separate
architectural adoption. Do not broaden the dependency to `^0.10 || ^0.11` on
the assumption that application-level tests establish package compatibility;
wait for a Laravel Swarm release that explicitly adopts the 0.11 minor line.

### Security-driven Guzzle compatibility floor

v0.25.0 excludes Guzzle versions affected by CVE-2026-69246: versions below
7.15.2 and the 8.0.0 release. Applications pinned to an affected version must
allow Composer to resolve Guzzle 7.15.2 or later, or 8.0.1 or later.

```bash
composer update guzzlehttp/guzzle --with-all-dependencies
```

If resolution fails, inspect the root application's direct Guzzle constraint
and `composer why-not guzzlehttp/guzzle 7.15.2` (or `8.0.1`) before changing
Laravel Swarm's constraint. The exclusion is intentional and must not be
bypassed to preserve an older lock file.

### Relay and recovery now own finite overlap leases (#454)

`swarm:relay` and `swarm:recover` now acquire distinct command-owned atomic
leases before entering their sweeps. This protects manual, supervisor, and
job-driven invocations in addition to scheduler-launched copies. Contention
warns, emits `status: skipped_overlap`, exits `1`, and performs no work.

Two additive configuration keys are available:

- `swarm.commands.overlap.store` / `SWARM_COMMAND_OVERLAP_STORE` selects the
  atomic cache store; `null` inherits `cache.default`.
- `swarm.commands.overlap.lease_seconds` /
  `SWARM_COMMAND_OVERLAP_LEASE_SECONDS` defaults to `3600` and must exceed the
  worst-case relay or recovery duration.

Array, null, failover, and non-lock-capable stores now fail before a sweep. File
locks cover one host only. Multi-host deployments require a shared atomic store;
set `SWARM_COMMAND_OVERLAP_STORE` only when `cache.default` is unsuitable.

Existing applications must reconcile their scheduler entries. Rerunning
`swarm:install:durable` does not rewrite a previously managed schedule block.
Replace bare `withoutOverlapping()` calls (Laravel's 24-hour default) or fixed
expiries with the lease-derived whole-minute expiry:

```php
Schedule::command('swarm:relay')
    ->everyMinute()
    ->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));

Schedule::command('swarm:recover')
    ->everyFiveMinutes()
    ->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

The scheduler mutex uses Laravel's scheduler cache store; the command lease uses
the configured overlap store. `swarm:health --durable` now validates and reports
the command lease without acquiring it. See
[Command overlap leases](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#command-overlap-leases).

### `DurableRunStore` interface: child-dispatch claim signatures changed (#431)

The child-swarm dispatch marker became a **lease** rather than a one-way
marker, so three methods changed shape and one is new:

```php
public function markChildRunDispatched(
    string $childRunId,
    ?DateTimeInterface $dispatchedAt = null,
): bool;                                    // was: (string $childRunId): void

public function releaseChildRunDispatch(
    string $childRunId,
    DateTimeInterface $dispatchedAt,
): bool;                                    // new

public function updateChildRun(
    string $childRunId,
    string $status,
    ?string $output = null,
    ?array $failure = null,
    array $fromStatuses = [],
): bool;                                    // was: (...): void

public function undispatchedChildRuns(
    ?string $runId = null,
    ?string $swarmClass = null,
    int $limit = 50,
): array;                                   // unchanged signature, tighter contract
```

**Who is affected:** applications that implement `DurableRunStore` directly with
a custom store class, and anything extending `DatabaseDurableRunStore` and
overriding these four methods. PHP raises a fatal declaration-compatibility
error at class load, so this fails immediately and visibly rather than silently.

**Who is not affected:** applications that only *call* the store (via
`app(DurableRunStore::class)->...`), use the default database driver, or reach
the store through `DurableSwarmManager`. No application-level call site changes:
the added parameters are optional and the `void → bool` returns are additive for
callers that ignored them.

**Action required:** custom stores must adopt the three changed signatures
above. `undispatchedChildRuns()` keeps its signature but its contract tightens:
it must select only pending, unclaimed children. The
returns are load-bearing, so a stub that always reports success is wrong —
`markChildRunDispatched()` must return `true` only for the caller that actually
took the claim, or two workers will dispatch the same child. A minimal correct
implementation mirrors the shipped one:

```php
public function markChildRunDispatched(
    string $childRunId,
    ?DateTimeInterface $dispatchedAt = null,
): bool {
    $timestamp = $dispatchedAt !== null
        ? Carbon::instance($dispatchedAt)->utc()
        : Carbon::now('UTC');

    // One conditional UPDATE, so concurrent workers race a single row and
    // exactly one wins. Returning true unconditionally would let two workers
    // dispatch the same child.
    return $this->childRunTable()
        ->where('child_run_id', $childRunId)
        ->whereIn('status', ['pending', 'running'])
        ->whereNull('dispatched_at')
        ->update(['dispatched_at' => $timestamp, 'updated_at' => $timestamp]) === 1;
}

public function releaseChildRunDispatch(string $childRunId, DateTimeInterface $dispatchedAt): bool
{
    return $this->childRunTable()
        ->where('child_run_id', $childRunId)
        ->where('dispatched_at', Carbon::instance($dispatchedAt)->utc())
        ->update(['dispatched_at' => null, 'updated_at' => Carbon::now('UTC')]) === 1;
}
```

`updateChildRun()` must apply `whereIn('status', $fromStatuses)` when the array
is non-empty and return whether a row was written; `undispatchedChildRuns()`
must select only children that are pending or running **and** unclaimed. A claim
is never reclaimed on age — see the limitation below.

### Piped answers to console prompts are no longer read

Commands that prompt now detach stdin when this process has no terminal, so a
prompt cannot block forever on a stream that will never become readable (#449).

The side effect is that a piped answer is no longer consumed:

```bash
# Previously confirmed the action. Now declines and exits non-zero.
echo yes | php artisan swarm:audit:reconcile --dismiss=42 --reason="stale"
```

**Action:** pass the command's own non-interactive flag instead. For
`swarm:audit:reconcile` that is `--force`:

```bash
php artisan swarm:audit:reconcile --dismiss=42 --reason="stale" --force
```

**Why it cannot be avoided.** Nothing can distinguish a pipe that will deliver a
line from one that never will — the read blocks either way, and a command that
blocks forever is worse than one that declines. An operator at a real terminal
is unaffected; the detach only happens when stdin is not a TTY.

**Not affected:** interactive terminal use, `--no-interaction` (which
short-circuits before any stream is read), and anything already passing explicit
flags.

### Known limitation: a child stranded by an uncatchable worker death

*Fixed in v0.30.0 for the bundled database store: `swarm:recover` fails such a child and
continues its parent. The text below describes earlier versions.*

Dispatching a child stamps a claim on its intent row so exactly one worker
dispatches it. Every exit that does not leave a run dispatched hands that claim
back — but a `catch` block cannot cover an uncatchable death. A worker SIGKILLed
on deploy, reaped by `queue:work --timeout`, OOM-killed or evicted **between
claiming the child and committing its run** leaves a claim nobody hands back, and
that child is not re-dispatched: its parent waits on it indefinitely.

**How narrow this is:** the window spans container resolution, input validation
and input guardrails — ordinarily milliseconds — and closes as soon as the
child's run row is committed. It requires an uncatchable kill inside that window
specifically. A worker that throws, times out at the PHP level, or fails
validation releases its claim normally.

**Why it is not fixed here.** Re-dispatching a stranded child means a recovery
sweep must dispatch it, and the sweep can only build the child's input from the
stored `context_payload` — which is the capture/evidence view and is the literal
string `[redacted]` whenever `swarm.capture.inputs` is `false` (the default). A
sweep that re-dispatched today would run the child on that sentinel and return a
confidently wrong answer instead of failing. Fixing the strand therefore requires
separating a child's operational input from its evidence view, which is tracked
separately.

**What to do:** no proactive migration is required. If a parent run is waiting
on a child that never started, `php artisan swarm:inspect <run-id>` shows the
child intent as `pending` with a stamped dispatch claim and no corresponding
run; cancel the parent with `php artisan swarm:cancel <run-id>` and re-dispatch
it. Keeping `swarm.capture.inputs` enabled does not currently change this
behaviour.
## Upgrading to v0.24.0

**`laravel/ai` moves to `^0.10.3`.** laravel/ai 0.10 widens the `Agent` contract's
prompt-family methods so their first parameter accepts an approval continuation as
well as a prompt string: `prompt()`, `stream()`, `queue()`, `broadcast()`,
`broadcastNow()`, and `broadcastOnQueue()` now take
`Laravel\Ai\Approvals\Decisions|string` as their first argument (the
human-in-the-loop approval-resume path).

Swarm's `BuiltByBerry\LaravelSwarm\Contracts\Agent` extends the vendor contract, so
the change flows through. **If your application implements the `Agent` contract
directly, or overrides any of those six methods on a `ScriptedAgent` subclass,
widen the first parameter to `Decisions|string` to match.** A plain string prompt
behaves exactly as before; the `Decisions` case is only reached on the approval
continuation path, which Swarm does not itself model in this release. Agents that
subclass `ScriptedAgent` and override only `reply(string): string` need no change.

**Human-in-the-loop is not supported inside swarms yet.** Because Swarm does not
model laravel/ai's approval-resume path in this release, a swarm built from an
agent whose tools are *approval-gated* cannot complete: the agent pauses on a
`ToolApprovalRequest` that Swarm has no way to approve or resume. Until swarm-level
human-in-the-loop is adopted, keep approval-gated agents out of swarms (invoke them
directly through laravel/ai instead).

## Upgrading to v0.23.0

**Plain `laravel/ai` agents now work with Swarm unchanged.** Swarm type-hints
`Laravel\Ai\Contracts\Agent` at every public entry point and runner gate. This
reverses the v0.5.0 marker-contract migration: implementing
`BuiltByBerry\LaravelSwarm\Contracts\Agent` is no longer necessary.

```php
// Now accepted everywhere — no swarm-specific interface needed.
use Laravel\Ai\Contracts\Agent;

class CompetitorResearcher implements Agent
{
    use \Laravel\Ai\Promptable;

    public function instructions(): string
    {
        return 'Compare competitors.';
    }
}

Swarm::agent(new CompetitorResearcher)->prompt('...');
```

**No action required for existing agents.** `BuiltByBerry\LaravelSwarm\Contracts\Agent`
remains as a `@deprecated` alias and still extends the vendor contract, so
classes written against it since v0.5.0 keep working. It is slated for removal
in v1.0; prefer the vendor contract in new code.

### Breaking: custom `MemoryPropagationPolicy` implementations

If you implement `BuiltByBerry\LaravelSwarm\Contracts\MemoryPropagationPolicy`,
change the third parameter's type-hint:

```php
-use BuiltByBerry\LaravelSwarm\Contracts\Agent;
+use Laravel\Ai\Contracts\Agent;

 public function present(array $candidateEntries, RunContext $context, ?Agent $agent): array
```

This is required, not optional. PHP allows an implementation to *widen* a
parameter type but never to *narrow* it, so a policy still type-hinting the
swarm marker is now narrower than the interface and will raise a fatal error
when the class loads. The interface had to widen for vendor agents to reach a
policy at all — leaving it narrow would have thrown a `TypeError` at runtime
instead.

No other contract changed, and no application-facing behavior changed.

## Upgrading to v0.22.0

**No required action — additive, developer-experience release.** Every addition is new public surface you can adopt at your own pace. One behavior note before the list: `swarm:health` gains new checks that can exit non-zero (see below) — worth knowing if you gate CI on it.

- **Class-free entry points.** `Swarm::agent($agent)` runs a single agent through the full governed pipeline, and `Swarm::sequential()` / `Swarm::parallel()` / `Swarm::hierarchical($coordinator, [$workers])` run inline multi-agent swarms — all without authoring a `Swarm` class, all with the same audit, guardrails, capture, telemetry, and encrypt-at-rest as a class-based swarm. The class-free builders run **in-process** (`prompt`/`run`/`stream`/`broadcast`/`broadcastNow`); for **queued or durable** execution, author a one-agent `Swarm` class (`make:swarm:swarm YourSwarm`) *(corrected in v0.23.0 — this line originally named a one-agent flag on that command, which never existed)* — a background run is re-resolved from the container by class on the worker, which an ad-hoc swarm can't provide. See [Execution Modes](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/execution-modes.md#single-agent-swarmagent) and the [Cookbook](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/cookbook.md).
- **Testing.** `SwarmFake::interceptSwarmAuditSink()` returns a recording sink with `assertAuditChain()`, `assertEmittedAudit()`, `assertNotEmittedAudit()`, and `assertStepCount()`. See [Testing](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/testing.md#use-swarmfake-intercepts-for-the-audit-contracts-v07).
- **`swarm:health`** gained governed-by-default checks (guardrails resolvable, audit sink reachable, capture policy sane), included in `--json`. **Behavior note:** the guardrail and capture-policy checks report `failed` (command exits non-zero) when a configured `swarm.guardrails.*` ref or the bound `CapturePolicy` cannot be resolved from the container — a *new* failure condition on this command. If you gate CI on `swarm:health` and have a broken binding, it will now surface here (it would have thrown mid-run regardless). The default `NoOpSwarmAuditSink` is reported as a `note`, not a failure. See [Maintenance](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md).
- **`make:swarm`** is now an interactive front door (single-agent vs. multi-agent, topology prompts) with a `--single` scaffold; non-interactive/`--no-interaction` usage is unchanged. See [Generators](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/generators.md).
- **Laravel Boost.** The package ships Boost AI guidelines and a `swarm-development` skill; consuming apps pick them up via `php artisan boost:install`.

No migration, config, or schema change. `Swarm::run()`, `prompt()`, and class-based swarms are untouched. See the [CHANGELOG](CHANGELOG.md) for the full list.

## Upgrading to v0.20.0

**Required action only if your application pins `laravel/ai` below 0.9.** This release raises Swarm's `laravel/ai` requirement from `^0.8` to `^0.9` (v0.9.0); support for the 0.8 line is dropped. Swarm's own source is unchanged — the upgrade is verified against the full test suite and PHPStan level 7 — but Composer will now resolve `laravel/ai` to 0.9.x, so treat it as an integration-test event:

1. Run `composer update laravel/ai --with-all-dependencies`.
2. Run your automated suite plus swarm-heavy smoke paths (queued, streamed, and durable execution).
3. If you use structured-output agents, note that laravel/ai v0.9 uses native Anthropic structured outputs by default and strips markdown code fences before decoding; verify your structured-routing paths once against a live provider.

None of laravel/ai's own breaking changes affect Swarm's integration surface: the removed `TextGateway` contract is not referenced by Swarm, and the Anthropic default-model change (now Claude Sonnet 5) is not pinned or asserted anywhere in Swarm. See the [CHANGELOG](CHANGELOG.md#v0200---2026-07-13) for details.

## Upgrading to v0.19.0

**No required action — additive.** This release adds three public, read-only display seams for companion packages and external readers — `InspectsDurableRuns` (durable-run inspection), `ReadableRunHistoryStore` (run + step history), and `ReadableAuditOutbox` (audit-outbox health) — plus a `SwarmPersistenceCipher::openForDisplay()` helper. They are new interfaces, container-bound alongside the existing stores; no existing contract is widened, and there is no migration, config, or schema change. Every operational read (durable resume, guardrail, `RunHistoryStore::find()`, `AuditOutbox::drain()`) is untouched and still decrypts strictly / fails loud. If you are building an observability surface, bind these contracts instead of the `@internal` cipher or manager; otherwise nothing changes. See the [CHANGELOG](CHANGELOG.md#v0190---2026-07-08) and [Public Surface](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/public-surface.md#read-only-inspection-contracts-v0190) for details.

## Upgrading to v0.18.0

**No required action — additive.** This release adds the `make:swarm:blueprint` generator and four new curated blueprint trees (`triage`, `extraction`, `memory`, `streaming`) to the starter corpus. It is purely additive — a new Artisan command plus new stub files, with no migration, config, schema, or breaking API change. `swarm:install:examples`' behavior and file output are unchanged (it now also skips the package-side `blueprint.json` metadata alongside `README.md`). If you want the new scaffolder, run `php artisan make:swarm:blueprint <Name> --template=<slug>`; otherwise nothing changes. See the [CHANGELOG](CHANGELOG.md#v0180---2026-07-07) and [Generators](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/generators.md#makeswarmblueprint) for details.

## Upgrading to v0.17.4

**No required action — test-only.** This release adds behavior coverage for three public durable-routing capability seams — `ConfiguresDurableRetries`, `RoutesDurableWaits`, and `RoutesDurableBranches` — ahead of the 1.0 surface freeze. No code, config, or schema changes; the contracts themselves are unchanged. See the [CHANGELOG](CHANGELOG.md#v0174---2026-07-06) for details.

## Upgrading to v0.17.3

**No required action — documentation only.** This release restructures the README for scannability (adds a table of contents and groups the configuration-key reference by concern), documents the `swarm:install:memory` sub-installer and its `--with-memory` flag, fixes a non-compiling `#[DurableStreaming]` code example (`Runnable` is a trait, applied via `implements Swarm { use Runnable; }`), and de-stales `AGENTS.md`'s Pulse references after the v0.17.1 companion-package extraction. No code, config, or schema changes. See the [CHANGELOG](CHANGELOG.md#v0173---2026-07-06) for details.

## Upgrading to v0.17.2

**No required action — documentation only.** `v0.17.0` was tagged at the wrong commit and is identical to `v0.16.1`; it must not be used. The changes below shipped in `v0.17.1`, which remains a correct, valid release — this version only fixes docs that said "v0.17.0" for them and adds this note. See the [CHANGELOG](CHANGELOG.md#v0172---2026-07-06) for what happened.

## Upgrading to v0.17.1

**`CausalLogStore` and `ColdArchiveDriver` are now public contracts (#349) — no required action.** No behavior change, no config change, no migration. If you want to implement a custom persistence backend for the streaming substrate's hot/cold tiering, see the new [Streaming Substrate Driver Guide](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming-substrate-driver-guide.md) for what's actually pluggable (the read/query seam) and what isn't yet (compaction, `#[DurableStreaming]` per-node streaming both stay coupled to the concrete database implementations).

**BREAKING: Pulse integration extracted to a companion package (#351) — required action only if you use Pulse.** If you never installed `laravel/pulse` alongside Swarm, skip this. If you did:

1. Require the new package: `composer require builtbyberry/laravel-swarm-pulse`.
2. Update any imports from `BuiltByBerry\LaravelSwarm\Pulse\*` to `BuiltByBerry\LaravelSwarmPulse\*` — the classes are otherwise unchanged (same recorder logic, same card behavior, same `config/pulse.php` keys, same `swarm.pulse.memory.sample_rate` config knob still read from `config/swarm.php`).
3. If you dispatch `swarm:install` with `--with-pulse` or `--without-pulse` in scripts or CI, remove those flags — the base installer no longer knows about Pulse. Run `php artisan swarm:install:pulse` directly instead (still the same command, now shipped by the companion package).
4. Re-run `php artisan swarm:install:pulse` (or `--force` if the managed blocks are already present) to confirm the card/recorder registration still resolves correctly from the new package.

See [Pulse](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/pulse.md) for the full install flow.

**Shared `swarm:install*` test harness extracted to `builtbyberry/laravel-swarm-installer-testkit` (#355) — no required action.** Dev-only change to this repo's own test suite (`require-dev`), with no public API or runtime behavior change. Only relevant if you were extending or importing `BuiltByBerry\LaravelSwarm\Tests\Installer\InstallerTestCase` directly from outside this repo (not a supported pattern — `tests/` is `autoload-dev`, never part of the public surface); that base class now lives in the new package under `BuiltByBerry\LaravelSwarmInstallerTestkit\InstallerTestCase`.

## Upgrading to v0.16.1

**No required action.** v0.16.1 is a core hardening pass with no migration, no config change, and no breaking API — `swarm:compact` discovery is now a bounded SQL query instead of an unbounded in-memory pluck (#339), `DatabaseAuditOutbox::drain()` batches its retry/dead-letter writes with a per-row fallback (no observable change to `AuditDrainResult`'s shape or the audit trail), and two documentation lines (`AGENTS.md`'s `laravel/ai` version, `CONTRIBUTING.md`'s hook setup step) were corrected.

## Upgrading to v0.16.0

**No required action for most applications.** v0.16.0 is additive and backward-compatible — it promotes a public operator control contract and finalizes several audit and relay surfaces. Notes if any apply to you:

- **Prefer the new `SwarmOperator` contract for programmatic control.** To pause, resume, cancel, signal, or recover durable runs from application code, resolve `BuiltByBerry\LaravelSwarm\Contracts\SwarmOperator` (`app(SwarmOperator::class)`) instead of reaching into `DurableSwarmManager`, which stays `@internal`. The contract is control-only (reads stay on `SwarmHistory` / `RunHistoryStore`), authorization-agnostic (gate the call in your own app), and fails loud on an unknown run. See [docs/durable-execution.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md#operator-control-contract).
- **`DurableSwarmResponse::pause()`, `resume()`, and `cancel()` return result objects, not `bool`.** They previously returned `true`-or-throw. They now return `DurablePauseResult`, `DurableResumeResult`, and `DurableCancelResult`, which report the *effective* transition (`paused` vs `pause_scheduled`, `cancelled` vs `cancel_scheduled`, `resumed` vs `waiting`). If you assigned the return to a `bool`-typed variable or asserted `=== true`, update it — read `->status` / `->isImmediate()` instead. Most callers ignored the return and need no change; the verbs still throw on an invalid transition exactly as before.
- **`signature_key_id` on signed evidence + `IdentifiesSigningKey` (#49) — no required action; additive and opt-in.** Signed records now carry a `signature_key_id` naming the key that produced the signature, but only when your `SwarmAuditSigner` *also* implements the new opt-in `BuiltByBerry\LaravelSwarm\Contracts\IdentifiesSigningKey` interface (`keyId(): ?string`). Existing signers that implement only `sign()` are unaffected — no field is stamped. To adopt it, implement `IdentifiesSigningKey` and return a **non-secret** key identifier (HMAC key id, cert fingerprint, key-version label); sinks should treat the field as a routing *hint* and retain a try-all-keys fallback. See [docs/audit-evidence-contract.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md#exposing-the-key-id).
- **Tolerant `schema_version` verifier — `SinkEnvelopeValidator` (#50) — no required action; additive and opt-in.** A new sink-side helper (`BuiltByBerry\LaravelSwarm\Audit\SinkEnvelopeValidator`) manages the accepted-`schema_version` set for you across rolling deploys. The dispatcher does not consult it and strict-version sinks are unaffected; adopt it only if you want the package to own the supported-versions list. See [docs/audit-evidence-contract.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md#versioning).
- **The `@internal` promotion survey (#52) promoted nothing new — no action.** The pre-1.0 audit of `@internal` markers (`docs/internal-audit-1.0.md`) concluded the public extension surface is already correctly drawn. If you were depending on `RunAuditEmitter`, `DispatchValidator`, `LeaseManager`, `SwarmAuditDispatcher`, or a concrete `AuditOutbox` implementation directly (all still `@internal`): don't — customize audit and dispatch behavior by binding the already-public `SwarmAuditSink`, `SinkFailureHandler`, `AuditOutbox`, and `SwarmAuditSigner` contracts instead. The `AuditOutbox` contract and `AuditDrainResult` have been public since v0.5.0 and are unchanged.

### `OutboxDispatchType` is deprecated, split into `RelayLane` + `DurableDispatchType`

`BuiltByBerry\LaravelSwarm\Enums\OutboxDispatchType` was named for durable-job dispatching but also carried an `Audit` case for `swarm:relay --type=audit` — even though `Audit` never reaches the durable dispatcher (the audit lane drains a separate outbox). v0.16.0 splits the concept in two:

- **`Enums\RelayLane`** — names the lane a `swarm:relay` invocation drains: `Durable` and `Audit`.
- **`Enums\DurableDispatchType`** — the durable-run dispatch kinds persisted in the `swarm_durable_outbox` `dispatch_type` column: `Step`, `Branch`, `QueuedResume`.

**Nothing you run changes.** The `swarm:relay --type=step|branch|queued_resume|audit` CLI surface is preserved exactly — the flag strings, validation, and lane routing are unchanged. The persisted `dispatch_type` column values (`step`, `branch`, `queued_resume`) are identical, so no migration is required. `OutboxDispatchType` still exists with all four cases and its `isAudit()` method, so existing code keeps working.

**If you reference `OutboxDispatchType` directly** (uncommon — it is not part of the documented facade/command surface), migrate at your convenience:

- `OutboxDispatchType::Audit` / `->isAudit()` → `RelayLane::Audit`.
- `OutboxDispatchType::Step|Branch|QueuedResume` → `DurableDispatchType::Step|Branch|QueuedResume`. The `DurableOutbox::drain()` contract now type-hints `array<DurableDispatchType>`; pass `DurableDispatchType` cases to it.

The enum is scheduled for removal in a future major release.

## Upgrading to v0.15.1

**No required action.** v0.15.1 is three fixes to v0.15.0, with no migration, no config change, and no breaking API. A few notes if any apply to you:

- **`assertEventFired()` now works.** If you followed the testing docs and hit *"Swarm event recording is only available in tests where the recorder has been activated,"* add `use BuiltByBerry\LaravelSwarm\Testing\InteractsWithSwarmEvents;` to your test case — the trait the docs referenced now ships. See [docs/testing.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/testing.md#asserting-lifecycle-events).
- **Compaction is now scoped to durable streaming.** `swarm:compact` only ever graduated durable per-node streaming runs (`#[DurableStreaming]`); it now no longer generates phantom work for live, non-durable `stream()` runs. Those runs' hot `swarm_stream_events` rows are bounded by TTL via `swarm:prune` — schedule that command if you run high-volume live streaming and weren't already. (This was the effective behaviour before; v0.15.1 just stops the no-op churn and documents it.)
- **Streaming a structured-output agent now fails loud in-package.** A worker implementing `HasStructuredOutput` placed on a streaming path previously surfaced a bare `laravel/ai` `InvalidArgumentException`; it now throws a `StructuredOutputStreamingException` naming the node, the agent, and the remedy — and, for `#[DurableStreaming]` swarms, fails at dispatch rather than mid-run. The hierarchical coordinator (which legitimately uses structured output and runs via `prompt()`) is unaffected.

## Upgrading to v0.15.0

### New migration: `swarm_cold_archives`

v0.15.0 ships a new migration that creates the `swarm_cold_archives` table. Run `php artisan migrate` after updating the package. The table is inert until the background compactor (#287) is available — existing runs continue to read entirely from the hot store (`swarm_stream_events`). You can override the table name via `SWARM_COLD_ARCHIVES_TABLE` or `config('swarm.tables.cold_archives')`.

### `StreamEventStore` container binding change (internal)

Under the database persistence driver, resolving `StreamEventStore` from the container now returns a `TieredStreamEventStore` instead of a `DatabaseCausalLogStore`. Both classes are `@internal` — operators should not type-check the resolved instance. If your application does `instanceof DatabaseCausalLogStore` on the resolved store binding, update that check to use the `StreamEventStore` contract instead.

### Other migrations in this release

The same `php artisan migrate` run also adds five nullable columns to `swarm_stream_events` (`event_uuid`, `void_type`, `void_target_event_uuid`, `void_reason`, `sealed_at`) plus two run-scoped indexes (#282), the compaction lease/quarantine columns (`compaction_token`, `compaction_leased_until`, `compaction_quarantined_at`) on `swarm_durable_runs` (#287), the durable-streaming identity columns `node_id` + `attempt_epoch` (with a run-scoped index) on `swarm_stream_events` (#298), and the `durable_streaming` pin column on `swarm_durable_runs` (#310). All are additive and nullable (the pin defaults to `false`) — existing rows read back unchanged and no backfill is required.

### New (opt-in): schedule `swarm:compact` to bound the hot log

The background compactor is **not auto-scheduled** — if you stream long or high-volume runs on the database driver, schedule it or the hot `swarm_stream_events` table grows unbounded:

```php
// bootstrap/app.php (or routes/console.php)
$schedule->command('swarm:compact')->hourly();
```

`swarm:compact` discovers runs with a sealed window and dispatches a `CompactSwarmRun` queue job per run, so ensure a worker drains that queue. It is a no-op on the cache driver. Tune the lease with `SWARM_COMPACTION_LEASE_SECONDS` (default `300`). See the [Streaming Substrate Operator Runbook](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/operator-runbook-streaming-substrate.md) for the retention horizon and the quarantine recovery flow. Applications that do not stream, or that are content to let the hot log retain a run's full event history until `swarm:prune`, need take no action.

### New config block: `swarm.context_growth.*` (inert by default)

A new config block governs a streaming run's hot working set: `swarm.context_growth.{policy,budget_events,hard_cap_events,backpressure_delay_ms}` (env `SWARM_CONTEXT_GROWTH_*`). `budget_events` and `hard_cap_events` default to **null** (inert) — the package imposes no budget unless you set one. Setting `budget_events` activates the framework default `degrade_to_cold` behaviour unless a swarm declares a different rung via `#[ContextGrowthPolicy]`. No action is required to preserve v0.14 behaviour.

### Rolling deploy from v0.14.x (worker compatibility)

A v0.15.0 worker writes a `swarm_causal_seal_barrier` row immediately after the first `SwarmStreamEnd`. The forward-compatibility sentinel that skips unknown event types (`SwarmUnknownEvent`) was **not** backported to v0.14.x, so a **v0.14.x worker that resumes a run after a v0.15.0 worker has written a barrier will throw**. Two safe paths:

- **Coordinated full-fleet restart** — bring all workers to v0.15.0 before any long-running durable run completes. This is the guaranteed-safe path.
- **Standard rolling deploy** — safe in practice when the deploy finishes within one compaction window (default lease `300 s`), since the exposure window is short.

From v0.15.0 onward the sentinel protects you: a future package version's new event types will not crash a co-deployed v0.15.0 worker.

**Durable per-node streaming opt-in.** A swarm opts into durable per-node streaming with the `#[DurableStreaming]` attribute (off unless the attribute is present). It streams every durable topology — sequential, hierarchical, static_hierarchical, and parallel (including fan-out branches); the hierarchical coordinator emits structural events (token streaming is a follow-up). Declaring the attribute on a future, not-yet-wired topology fails loud at dispatch rather than silently no-op'ing. A streamed durable run writes `node_reexecuted` void-edges on top of the seal barriers above — both event shapes a lingering v0.14.x worker cannot read. The opt-in is resolved once and **pinned onto the durable run row at run-start**, so a run streams (or does not) for its whole life regardless of a later redeploy — a run started before you add the attribute will never stream, and one started after will, with no mid-flight flip. The only rolling-deploy concern is therefore the same v0.14.x-cannot-read-barriers window described above: don't add `#[DurableStreaming]` to a swarm with in-flight runs until the fleet is fully on v0.15.0. To pause durable streaming fleet-wide at runtime without a redeploy, set `SWARM_DURABLE_STREAMING_ENABLED=false` (env for `swarm.durable.streaming_enabled`, default `true`); it gates only emission, so opted-in runs fall back to `prompt()` while crashed attempts are still voided and committed nodes still sealed — flipping it mid-run is safe.

## Upgrading to v0.13.0

v0.13.0 raises the **minimum `laravel/ai` to `^0.8`** (dropping `^0.6 || ^0.7`). There are **no migrations** and no `config/swarm.php` changes. The durable persistence shapes (the `tool_calls` snapshot column and the audit envelope) are unchanged, so existing runs replay across the upgrade.

### Minimum `laravel/ai` is now 0.8

`laravel/ai` is not isolated from your application by Swarm. Update your own constraint to a version that resolves `laravel/ai ^0.8`, then re-run your integration tests. If your application is pinned to `laravel/ai` `0.6` or `0.7`, that pin must be raised before upgrading Swarm — Composer will refuse the resolution otherwise.

**Action:** `composer require builtbyberry/laravel-swarm:^0.13` (or `composer update`) and confirm `laravel/ai` resolves to `0.8.x`. Treat it as an integration-test event for your app, per the note at the top of this guide.

### `swarm_tool_call` stream events no longer carry `reasoning_encrypted_content`

laravel/ai 0.8 added a `reasoning_encrypted_content` field to its `ToolCall` DTO (the opaque OpenAI ZDR reasoning blob). Swarm's streamed/persisted `swarm_tool_call` event is deliberately pinned to the fields it owns — `id`, `name`, `arguments`, `result_id`, `reasoning_id`, `reasoning_summary` — and does **not** surface the encrypted blob. This is the same field set previous versions round-tripped, so consumers of the swarm event stream see no new keys.

**Action:** none for the documented event surface. Only code that reached *through* `swarm_tool_call` into a raw `laravel/ai` `ToolCall::toArray()` to read provider-internal reasoning fields (never a supported path) would notice; ZDR encrypted reasoning is the provider's contract and Swarm does not persist or echo it.

## Upgrading to v0.12.3

v0.12.3 is a review-follow-up release with **no migrations** and no config or API changes. One change affects `swarm:health` output.

### `swarm:health` now warns on aged unclaimed audit-outbox rows

The audit-outbox staleness check previously warned only on pending rows whose relay *reservation* had expired. Pending rows the relay had never claimed (e.g. the relay is unscheduled, misrouted, or starved before claim) were not aged, so a backlog could accumulate while the check reported `relay appears active`. The check now also warns when unclaimed pending rows age past `swarm.durable.relay.stale_warning_threshold_seconds` (default `2 × reservation_timeout_seconds`), reporting it as a distinct signal.

**Exit code and `--json` `ok` are unchanged:** a `warning` row is not a `failed` row, so the command still exits `0` and `ok` stays `true`. Monitoring that keys on the exit code or the `ok` field needs no change.

**Action:** only operators who parse the `swarm:health` *table text* (rather than the exit code / `ok` field) and treat the presence of a `warning` as actionable may see a new warning after upgrade — in which case the warning is a true positive: audit evidence is backing up and `swarm:relay` scheduling should be verified.

The same staleness thresholds (audit and durable) are now computed in UTC to match how the outbox stores its timestamps; on deployments with a non-UTC `app.timezone` this corrects a boundary skew that could previously hide or prematurely flag aged rows. No action required.

## Upgrading to v0.12.2

v0.12.2 is a hardening release with **no migrations**. Two changes may require operator attention: the audit signing guard (#223) described below, and the durable advance-job timeout correction (#243) described below that.

### `swarm:health --json` `ok` field now mirrors the exit-code contract (#247)

The `ok` key in `swarm:health --json` output previously returned `false` whenever any row had a status other than `ok` — including `note` (e.g. relay not scheduled) and `warning` (e.g. stale outbox rows). A healthy deployment that had a relay-scheduling note or a stale-outbox warning therefore emitted `{"ok": false}` while exiting 0, making the `ok` field useless for automated monitoring.

**New behavior:** `ok` is `true` if and only if no row has `status=failed`, which is the exact complement of the non-zero exit code. Note and warning rows no longer flip `ok`.

**Action:** scripts that keyed on `ok: false` to detect note or warning rows (e.g. to alert on a missing relay schedule) must now inspect the `checks` array for individual row statuses. Scripts that used `ok: false` only to detect failures continue to work correctly.

Also, audit-outbox checks (`runAuditOutboxChecks()`) are now skipped for failure policies that do not use the outbox (`swallow`, `log`, `halt`). Those configurations now return a single `note` row and exit 0 instead of potentially erroring if the audit-outbox migration has not been run. Scripts monitoring these configurations should expect a `note` row rather than the outbox table/staleness/dead-letter rows.

### `DurableRunStore` interface: `recoverableQueuedResumes()` added (#244)

`DurableRunStore` gained a new required method in v0.12.2:

```php
public function recoverableQueuedResumes(
    ?string $runId = null,
    ?string $swarmClass = null,
    int $limit = 50,
    int $graceSeconds = 300,
): array;
```

**Who is affected:** applications that implement `DurableRunStore` directly with a custom store class. The shipped `DatabaseDurableRunStore` already implements the method.

**Who is not affected:** applications that only *call* the store (via `app(DurableRunStore::class)->...`), use the default database driver, or interact with the store through the `DurableSwarmManager` facade methods.

**Action required:** custom store implementations must add this method. A minimal stub for stores that do not use `QueueHierarchicalParallel` coordination is sufficient:

```php
public function recoverableQueuedResumes(
    ?string $runId = null,
    ?string $swarmClass = null,
    int $limit = 50,
    int $graceSeconds = 300,
): array {
    return [];
}
```

### Durable advance jobs now pin their timeout to `step_timeout + margin` (#243)

Previously `AdvanceDurableSwarm` and `AdvanceDurableBranch` exposed a `timeout()` method, but Laravel's queue layer reads timeout from the job's `$timeout` **property** — the method was never called. Both jobs silently inherited the worker `--timeout` (default 60 s), which could prematurely kill long-running steps and churn leases.

As of v0.12.2 the jobs set `$this->timeout = step_timeout + timeout_margin_seconds` in their constructors, so the computed value is serialized directly into the queue payload and the worker honors it.

**Action required in most deployments:** confirm your queue worker `--timeout` is at least `SWARM_DURABLE_STEP_TIMEOUT + SWARM_DURABLE_JOB_TIMEOUT_MARGIN_SECONDS` (defaults: 300 + 60 = 360 s). Workers that were already running with a high `--timeout` continue to work; workers running at the default 60 s will now correctly time out jobs whose steps exceed the window rather than silently abandoning them.

**No application-code change is required.** `ConfiguresDurableAdvanceJob` is `@internal`; if you subclass it (unsupported), remove any `$timeout` property you declared and call `$this->applyDurableAdvanceJobTimeout()` in your constructor instead.

Note: the job timeout does not hard-cancel an in-flight provider call — it signals the worker to stop waiting for the job process. Raise `SWARM_DURABLE_STEP_TIMEOUT` if your steps routinely take longer than the default 300 s.

### Queued runs are attempted once by default

`InvokeSwarm` and `BroadcastSwarm` now attempt **once** regardless of the queue worker's `--tries` flag. A retry restarts the entire swarm run from step 0 — re-dispatching all tool calls and re-spending all LLM tokens — because these jobs hold no checkpoint. Previously they declared no `$tries` property and silently inherited the worker's global `--tries`, so a common `queue:work --tries=3` setup blind-retried expensive non-durable runs three times.

**Most operators need no action.** The new default (`SWARM_QUEUE_TRIES=1`) is the safe choice for all non-idempotent swarms.

**To opt back in:** if your swarms are idempotent and the token cost of a full restart is acceptable, restore the previous behavior by setting:

```env
SWARM_QUEUE_TRIES=3
```

or in `config/swarm.php`:

```php
'queue' => [
    'tries' => 3,
],
```

`SWARM_QUEUE_TIMEOUT` now also takes effect as expected. Previously the `timeout()` method was silently ignored by the queue worker (Laravel reads the `$timeout` property, not a `timeout()` method); `SWARM_QUEUE_TIMEOUT` is now wired through the property and reaches the serialized job payload. No action required unless you were relying on the setting having no effect.

### Audit signing now requires a `signature_algorithm` (#223)

The package signs audit evidence on emit but, by design, never verifies a signature on read — verification is the responsibility of the sink that persists the records. To keep stored signatures verifiable and rotatable, `SwarmAuditDispatcher` now enforces one rule: if your signer adds a non-empty `signature`, it **must** also add a non-empty `signature_algorithm`.

A signer that returns a `signature` without an algorithm name is treated as a signing failure and routed through your bound `SinkFailureHandler`, exactly like any other signing failure. Under `swarm.audit.failure_policy=halt` the run throws `AuditSinkHaltedException`; under `swallow` the record is dropped — either way it never reaches the sink. Under a `queue`/`dead-letter` policy the record follows the configured audit-outbox path and is delivered to the sink on the next drain (the outbox replays the stored payload directly and does not re-run the guard), so **a deployment that must never persist an unverifiable record should use `halt`**. **Action:** if your signer sets `signature`, confirm it also sets `signature_algorithm` (e.g. `'hmac-sha256'`). The per-category opt-out (returning the payload unchanged for categories you do not sign) is unaffected. See `docs/audit-evidence-contract.md` → "Audit Signing".

## Upgrading to v0.12.1

v0.12.1 is a patch release with **no migrations** and **no application-code changes**. It hardens how the durable runtime decrypts its operational resume state (#212).

### Durable resume reads now decrypt strictly and fail loud

On a wrong or rotated `APP_KEY`, the durable runtime previously read operational resume values (the run's top-level resume input, hierarchical node outputs, branch input/output, child-run context payloads) back through the display `swarm.persistence.decrypt_failure_policy` — so under `null_with_log`/`legacy` a durable run could resume with a `null`/ciphertext prompt instead of failing. As of v0.12.1 those operational reads decrypt strictly and throw a `BuiltByBerry\LaravelSwarm\Exceptions\SwarmException` instead. **No action is required**: the failure is the intended behavior — re-point `APP_KEY` to the key that encrypted the stored rows and re-dispatch the run. The display policy still governs the evidence reads (run history, audit, the durable run inspector).

The public `DurableRunStore` read API you may call from application code — `find()`, `runIdsForLabels()`, and the other documented operational reads — is unchanged. (The strict tightening applies to the durable runtime's own resume reads, not to `find()`.) A child swarm recovered on the crash-before-first-dispatch path under `swarm.capture.inputs=false` resumes with the redacted input — you cannot replay an input you chose not to capture; this is pre-existing behavior.

## Upgrading to v0.12.0

v0.12.0 ships breaking changes on the public surface. It includes **one new migration** that makes the run-history step columns nullable so a `CaptureDecision::Skip` can persist `NULL` (see below); run `php artisan migrate`.

### Breaking: `CaptureDecision::Skip` now omits fields instead of redacting them

A `CapturePolicy` returning `CaptureDecision::Skip` for a category used to behave exactly like `Redact` — the value was still persisted and emitted, just as the `[redacted]` string. As of v0.12.0, `Skip` means **true omission on the evidence surfaces** (run history, lifecycle/stream events, audit envelopes):

- **Persisted/emitted arrays** (run-history steps, history `context`, lifecycle and stream events) drop the key entirely instead of carrying `[redacted]`.
- **Nullable database columns** store `NULL`: `swarm_run_steps.input`/`output` and the already-nullable `swarm_run_histories.output`.
- **Failures** under `Skip` omit the `error.message` key while keeping `error.class`.

> **Scope: capture governs evidence, not operational state.** The active-context
> store (`swarm_contexts.input`) is the **only** persisted source of the top-level
> input that a durable run resumes its first step from, so it is operational
> runtime state — it always retains the (encrypted) input for the run's TTL and is
> **never** nulled by a `Skip`. `Skip` omits input from the evidence/history/event/
> audit surfaces above; it does not erase the operational input. (Durable runs
> additionally require a `Full` active-context decision at dispatch.)

A new migration (`*_make_swarm_capture_columns_nullable`) makes `swarm_run_steps.input`/`output` nullable. Run `php artisan migrate`. If you have **never** bound a custom `CapturePolicy` that returns `Skip`, no row shape changes — the migration only widens the columns.

**The boolean path is frozen.** The default `BooleanCapturePolicy` (driven by `swarm.capture.*`) only ever returns `Full` or `Redact`, never `Skip`. Every existing `swarm.capture.*=false` install continues to see `[redacted]` exactly as before — only an explicit `Skip` from a custom policy changes the shape.

If you read persisted history/events programmatically, treat the I/O keys as optional and the columns as nullable when a `Skip` policy is in effect:

```php
// A Skipped output omits the key; a Redacted output is the [redacted] string.
$output = $step['output'] ?? null;            // may be absent under Skip
$message = $history['error']['message'] ?? null; // omitted under Skip, class retained
```

Lifecycle and stream event I/O fields (`SwarmStarted::$input`, `SwarmCompleted::$output`, `SwarmStepStarted`/`SwarmStepCompleted` I/O, and the stream events' `input`/`output`/`delta`/`message`) are now `?string` and emit `null` under `Skip`. Artifacts `Redact`/`Skip` collapse is pre-existing and unchanged; `RedactingMemoryStore` Skip behavior is unchanged.

### Breaking: audit evidence schema version is now `"3"`

Because the `Skip` omission shape changes the audit payload contract, `EvidenceEnvelope::SCHEMA_VERSION` is bumped to `"3"`. Any consumer that pins or asserts the evidence schema version must accept `"3"`. Installs that never return `CaptureDecision::Skip` see no payload-shape change.

### Breaking: `Contracts\HasStructuredOutput` removed

`BuiltByBerry\LaravelSwarm\Contracts\HasStructuredOutput` has been removed. It was a zero-value wrapper — it added no methods beyond what `Laravel\Ai\Contracts\HasStructuredOutput` already declares. Switch any application code that references the Swarm-owned interface to the upstream contract directly:

```php
// v0.12 — use the upstream contract
use Laravel\Ai\Contracts\HasStructuredOutput;

class MyCoordinator implements HasStructuredOutput { /* unchanged */ }
```

> **Note:** This reverses the migration instruction from the
> [v0.5.0 upgrade guide](#upgrading-to-v050), which asked coordinator classes
> to adopt the Swarm marker. The upstream contract was always the runtime
> requirement; the Swarm marker was a redundant indirection.

Agent classes that implement only `HasStructuredOutput` (with no other Swarm contracts) are unaffected at runtime — method signatures are identical. Only the `use` statement and any `instanceof` checks against the Swarm namespace need updating.

### New: `dispatchDurable()` now supported for static-hierarchical swarms

Previously, calling `dispatchDurable()` on a `Topology::StaticHierarchical` swarm threw a `SwarmException`. As of v0.12.0, static-hierarchical swarms execute durably: the plan is built at dispatch time (fail-fast validation), and execution begins directly with the first worker — there is no LLM coordinator step.

If you had a `catch` block guarding against this exception, remove it.

`swarm_durable_*` rows are now written when `dispatchDurable()` is called on these swarms. The stored `route_cursor` metadata includes `coordinator_agent_class: ''` (empty string) for durable static-hierarchical runs. Guard against absent coordinator data with `!empty($metadata['coordinator_agent_class'])` rather than `isset`.

### Behavior change: streamed static-hierarchical runs now emit `swarm_memory_snapshots` rows

Previously, `SwarmRunner::stream()` on a `StaticHierarchical` swarm produced no `swarm_memory_snapshots` rows — a pre-existing gap tracked in [#159](https://github.com/builtbyberry/laravel-swarm/issues/159). As of v0.12.0, a snapshot is frozen before each worker invocation and tool-call pairs are appended, consistent with all other runners. Applications that explicitly assert a zero-row count in `swarm_memory_snapshots` for these runs — for example, in database-level integration tests — must update those assertions.

No migration is required; the `swarm_memory_snapshots` table already exists from v0.9.0.

### Behavior change: non-final streamed steps no longer re-execute on resume

Previously, re-running an abandoned streamed sequential run with the same run id replayed only the **terminal** step byte-identically (from its frozen `swarm_memory_snapshots` row); every **non-final** step re-executed against live memory — its provider was re-invoked and its tool side effects (memory writes, external calls) re-fired. As of v0.12.0 ([#202](https://github.com/builtbyberry/laravel-swarm/issues/202)), a completed non-final step is **skipped** on resume: its provider is not re-invoked and its side effects do not re-fire — its recorded output is rehydrated from the new `swarm_stream_step_checkpoints` table so the downstream prompt stays byte-identical. This is governed by the memory replay mode (`#[MemoryReplay]` / `swarm.memory.replay_mode`, default `frozen_view`; set `fresh_execution` to opt out) and requires the database persistence driver.

Applications that assert a non-final step runs **twice** across a crash + resume (for example, an invocation counter expecting `2`) must update those assertions to `1`. Behavior under the cache driver, in `fresh_execution` mode, and for fresh (non-resumed) runs is unchanged.

A new migration creates `swarm_stream_step_checkpoints`; run `php artisan migrate` (or `swarm:install:memory --migrate`). On the database driver without the migration, multi-step resume silently degrades to re-execution rather than failing.

## Upgrading to v0.11.0

**No required action.** v0.11.0 is purely additive — there are no breaking
changes for applications *or* for code that implements a Swarm contract or
extends a Swarm class. Everything new is opt-in:

- The `Recall` / `Remember` agent memory tools and the `HasSwarmMemoryTools`
  trait are **disabled by default**. They do nothing until you set
  `swarm.memory.tools.enabled` (`SWARM_MEMORY_TOOLS_ENABLED`) to `true` and
  attach the tools to an agent. Granting an LLM read/write access to shared run
  memory is an explicit decision — review your `MemoryPropagationPolicy` and
  `MemoryCapturePolicy` before enabling. See
  [docs/memory-recipes.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory-recipes.md) for the safe patterns.
- The `make:memory-tool` generator is a new command; it changes nothing about
  existing tools.
- The Octane worker-reset listener (#171) is wired only when `laravel/octane`
  is installed and is behaviourally invisible otherwise.

If you publish `config/swarm.php`, re-publish (or merge) it with
`php artisan vendor:publish --tag=swarm-config --force` to pick up the new
`memory.tools` block — optional, since the package falls back to the shipped
defaults for any key you don't override.

## Upgrading to v0.10.0

v0.10.0 is **non-breaking for applications** that only consume the documented
public surface, and the **default behavior is identical to v0.9** — see the
memory propagation policy note below for the one semantic change and why it does
not affect unmodified swarms. It is **breaking for code that implements the
`SnapshotsMemory` contract directly** — almost always a custom or companion
persistence driver (for example, the `laravel-swarm-memory-vector` package). If
you have never implemented `SnapshotsMemory` yourself, no action is required.

### Breaking for custom drivers: `SnapshotsMemory::allForRun()`

The `BuiltByBerry\LaravelSwarm\Contracts\SnapshotsMemory` contract gains one new
required method:

```php
/**
 * Return every persisted snapshot for $runId, ordered by step_index ascending.
 * Returns an empty array when no snapshots were recorded.
 *
 * @return array<int, \BuiltByBerry\LaravelSwarm\Memory\MemorySnapshot>
 */
public function allForRun(string $runId): array;
```

It backs the new `swarm:memory:inspect` operator command, which lists every step
recorded for a run without reaching past the contract into the underlying table.

The package's own drivers — `DatabaseMemorySnapshotRecorder` and
`NullSnapshotsMemory` — already implement it. **If you ship your own
`SnapshotsMemory` implementation, add the method or your container binding will
fatal with `Class … must implement method allForRun`.** A minimal database-style
implementation orders by `step_index` and hydrates each row the same way `find()`
does; a no-op store may simply `return [];`.

### New: `swarm:memory:inspect` command

No action required — additive. `php artisan swarm:memory:inspect <run-id>` renders
the frozen `MemorySnapshot` rows for a run (the database persistence driver only;
under the cache driver it surfaces a configuration hint). See
[docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md) for usage.

### New: memory propagation policy (semantic change, default preserves v0.9)

A new `BuiltByBerry\LaravelSwarm\Contracts\MemoryPropagationPolicy` now decides
which memory entries a worker agent sees at invocation. **The default
(`DefaultPropagationPolicy`) presents the Run-scoped view only — byte-identical
to what runners froze and agents saw before v0.10.** No package code writes to
the Conversation / Agent / Swarm scopes during a run, so unmodified swarms are
unaffected.

This is a **semantic** seam, not an API change: if you bind a custom policy
(globally via `swarm.memory.propagation_policy`, or per swarm with
`#[PropagationPolicy(MyPolicy::class)]`), downstream agents may see different
memory than they did before — by design. No action is required to keep the
v0.9 behavior; it is the default.

**Breaking for custom `SnapshotsMemory` drivers:** `snapshot()` gains a third
parameter:

```php
public function snapshot(string $runId, int $stepIndex, ?array $entries = null): MemorySnapshot;
```

This is a **required signature change for implementors**, in the same class as
the `allForRun()` addition above. A driver that keeps the two-argument
`snapshot(string $runId, int $stepIndex)` signature does **not** keep working —
PHP rejects it at class declaration with `Declaration of …::snapshot() must be
compatible with …`, so the container binding fatals on the first swarm run. You
must add the third parameter. *Callers* are unaffected: existing two-argument
calls to `snapshot()` still bind to the optional parameter and behave exactly as
before — only classes that **implement** the contract must update.

To honor propagation policy once you've updated the signature: when `$entries`
is non-null, freeze exactly those entries (the runner has already applied the
policy); when it is null, fall back to your existing Run-scope gather — that is
the back-compat path for any caller that hasn't adopted the parameter.

### New: memory capture policy (default preserves v0.9, no action required)

A new `BuiltByBerry\LaravelSwarm\Contracts\MemoryCapturePolicy` governs whether a
memory entry is written as-is, redacted, or dropped at the write boundary — the
write-side counterpart to the audit `CapturePolicy`. **The default
(`DefaultMemoryCapturePolicy`) writes every entry as-is, byte-identical to v0.9.**

This is a **sibling contract, not a change to `CapturePolicy`** — nothing is
added to the existing interface, so **no third-party `CapturePolicy`
implementation breaks** and there is no required signature change. Enforcement
lives in a new `RedactingMemoryStore` decorator applied with
`$this->app->extend(MemoryStore::class, …)`; if you resolve `MemoryStore` you now
receive the decorator (call `->inner()` for the wrapped driver). Because it is an
extender, it wraps **whatever** `MemoryStore` is bound — including a custom or
companion driver you register yourself — so redaction can't be bypassed by
rebinding the store. One caveat: bind a custom store with `bind()`/`singleton()`,
**not** `Container::instance()` — a pre-built instance registered via `instance()`
sidesteps container extenders and would not be wrapped.

To opt in to redaction, bind a policy:

```php
// config/swarm.php → 'memory' => ['capture_policy' => App\Memory\RedactSsnPolicy::class]
// or SWARM_MEMORY_CAPTURE_POLICY=App\Memory\RedactSsnPolicy

final class RedactSsnPolicy implements MemoryCapturePolicy
{
    public function memory(MemoryScope $scope, string $key, ?RunContext $context = null, ?Actor $actor = null): CaptureDecision
    {
        return $key === 'ssn' ? CaptureDecision::Redact : CaptureDecision::Full;
    }
}
```

`Redact` replaces scalar **values** with the `SwarmCapture::REDACTED` sentinel
(preserving array shape and keys, the same convention the audit path uses; entry
`metadata` and keys are not redacted — keep PII out of those); `Skip` drops the
entry entirely (no row, no `MemoryWritten` event) and leaves any pre-existing
entry at the address untouched. Because redaction happens at the store, the
propagation view and frozen `MemorySnapshot` honor it automatically. A `Redact`
dispatches a new `MemoryRedacted` event and a `Skip` a new `MemoryWriteSkipped`
event (address only, no value) for audit listeners; the default `Full` policy
fires neither. See [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#capture-policy-write-time-redaction).

### New: retention purge command and `(scope, created_at)` index migration

v0.10.0 adds the `swarm:memory:purge` retention command and a migration that
adds a `(scope, created_at)` index to `swarm_memories`. Two operational notes:

- **Large-table index build (action may be required).** The migration builds the
  index **inline**, which takes a write lock (MySQL/InnoDB) or an exclusive lock
  (Postgres) for the build duration. On a large `swarm_memories` table — exactly
  the population this index serves — running it during `php artisan migrate` can
  stall the deploy and block writes for minutes. If your table is large, build
  the index **out of band** before (or instead of) the inline migration —
  Postgres `CREATE INDEX CONCURRENTLY swarm_memories_scope_created_at_index ON
  swarm_memories (scope, created_at);`, MySQL online DDL or
  `pt-online-schema-change` — then mark the migration as run. On a small table
  the inline build is fine and needs no action.
- **Throttling the purge sweep.** `swarm:memory:purge` deletes in bounded
  batches. On large tables a flat-out scheduled sweep can pressure the database
  or a read replica; pass `--pause=<ms>` to sleep between batches (e.g.
  `--pause=100`) and schedule it off-peak. The default is no pause, preserving
  prior behavior. See [docs/compliance-audit.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/compliance-audit.md#memory-retention).

## Upgrading to v0.9.0

v0.9.0 is **non-breaking** on public-surface contracts but ships two new database
tables and one new env key. No public-method signatures changed; no existing
config keys were renamed or removed.

### Required: run migrations

Two new tables are added for the memory subsystem. If you use the
**database persistence driver**, run `php artisan migrate` before deploying:

```bash
php artisan migrate
```

This creates:

- `swarm_memories` — scoped key-value memory entries (`MemoryScope::Run /
  Conversation / Agent / Swarm`).
- `swarm_memory_snapshots` — frozen point-in-time snapshots of Run-scope memory,
  used by `MemoryReplayCoordinator` to serve a crash-retried agent the same view
  it saw at the original invocation.

If you use the **cache persistence driver**, neither table is needed and no
migration action is required. `CacheMemoryStore` is the automatic fallback on
non-database drivers and needs no configuration.

### Optional: seed `SWARM_MEMORY_REPLAY_MODE`

A new env key controls the default replay policy for the Run-scope memory
snapshot:

```
SWARM_MEMORY_REPLAY_MODE=frozen_view
```

- **`frozen_view`** (default) — a retried agent sees the frozen snapshot from the
  original invocation; mutations made between the crash and the retry are not
  visible. This is the safe choice for idempotent, deterministic reruns.
- **`fresh_execution`** — the retry agent reads live memory; useful when
  intermediate mutations are intentional (operator corrections, observability
  writes you want the retry to act on).

`swarm:install` seeds this key with `frozen_view` automatically if you run it
now. If you manage `.env` manually, append the line above. Omitting the key
defaults to `frozen_view` in the package config — existing deployments are
unaffected at runtime but may want the key explicitly for documentation and
operator clarity.

Override per-swarm with the `#[MemoryReplay]` attribute when the global default
does not fit a particular swarm's retry contract:

```php
use BuiltByBerry\LaravelSwarm\Attributes\MemoryReplay;
use BuiltByBerry\LaravelSwarm\Enums\ReplayMode;

#[MemoryReplay(mode: ReplayMode::FreshExecution)]
class MySpecialSwarm implements Swarm { ... }
```

### Optional: verify with `swarm:install:memory`

The new `swarm:install:memory` sub-installer verifies the two tables are present,
prints the effective memory driver, and confirms your `SWARM_MEMORY_REPLAY_MODE`:

```bash
php artisan swarm:install:memory
```

Use this for a quick sanity-check after deploying, or as part of a
post-deploy health script alongside `swarm:health`.

### What did not change

- No public `Swarm`, `SwarmHistory`, or `Runnable` method signatures changed.
- The audit pipeline contracts (`SwarmAuditSink`, `ReadableSwarmAuditSink`,
  `SwarmAuditSigner`, `ActorResolver`, `CapturePolicy`, `SinkFailureHandler`,
  `AuditOutbox`) are unchanged.
- The durable execution contract surface (`dispatchDurable()`, `swarm:relay`,
  `swarm:recover`, `swarm:prune`) is unchanged.
- `RunContext` is non-breaking: `mergeData()` and the existing fluent builder
  API continue to work unchanged. The new `ArrayAccess` implementation is
  additive; internal mutations already went through `mergeData()`, so the
  write-through to `SwarmMemory` is transparent to existing callers.
- Published `config/swarm.php`: new `memory` section with `driver` and
  `replay_mode` keys is appended with safe defaults; no existing key was renamed
  or removed. If you published and pinned the config, diff against the current
  package config to pick up the new keys.
- The Pulse recorder + dashboard card surface is unchanged.
- `swarm:health`, `swarm:trace`, `swarm:audit:status`, `swarm:audit:reconcile`
  command signatures and exit codes are unchanged.

## Upgrading to v0.8.0

v0.8.0 is purely additive on top of v0.7.0 — **no required action**. No
migrations, no env-var changes, no breaking surface, no public-method
signature changes. Existing v0.7 deployments can pull v0.8 in and ship
without code or config edits.

The new surfaces are all opt-in:

### Optional adoption

#### `php artisan swarm:install` (#85)

New orchestrator command — the recommended single entry point for any
fresh `composer require builtbyberry/laravel-swarm`. Walks the operator
through publishing `config/swarm.php`, seeding the canonical Swarm
`.env` keys with safe defaults, choosing the persistence path (runs
migrations on the database driver, or scaffolds
`LaravelSwarm::ignoreMigrations()` into `AppServiceProvider` for
cache-only), warns when `QUEUE_CONNECTION=sync`, and offers to dispatch
each sub-installer in turn. **Nothing to do at upgrade time** — the
manual install flow still works and is preserved in
`docs/advanced-setup.md`. Existing deployments that already have config
published, migrations run, and bindings wired by hand can ignore this
command entirely. New apps and new operators get a faster on-ramp; the
choice is the operator's. Flags for CI use: `--no-interaction`,
`--persistence=database|cache`, `--with-{durable,audit,pulse,examples}`
/ `--without-{...}`, `--force` (re-publish config), `--force-env`
(overwrite an existing `SWARM_PERSISTENCE_DRIVER` value on mismatch
with `--persistence`). See `docs/getting-started.md` for the
walkthrough.

#### Targeted sub-installers (#86, #87, #88, #90)

`swarm:install:durable`, `swarm:install:audit`, `swarm:install:pulse`,
and `swarm:install:examples` can each be invoked on their own at any
time — they are also dispatched from `swarm:install` when the operator
opts in. **Use these to retrofit one Swarm capability into an existing
install** without re-running the base installer. Each uses
sentinel-marker file mutation so re-runs are byte-level no-ops.
Sub-installer-specific flag documentation lives in each
command's Quick Setup section in the per-feature docs
(`docs/durable-execution.md`, `docs/audit-evidence-contract.md`,
`docs/pulse.md`, `docs/examples.md`).

#### `LogChannelSwarmAuditSink` (#102)

New concrete `SwarmAuditSink` implementation that writes every audit
record as a structured log entry (`swarm.audit.<category>`) to the
configured Laravel log channel (defaults to `audit`, falls back to the
default channel when `audit` is not configured). **The zero-config
dev/staging sink** the `swarm:install:audit --sink=readable` installer
binds. Implements only `SwarmAuditSink`, not `ReadableSwarmAuditSink`
(log channels are not queryable; `swarm:trace` degrades gracefully when
this sink is bound). Production deployments should still ship a bounded
backend (database, queue, SIEM export). **Nothing to do at upgrade
time** — existing custom audit sinks remain valid.

#### `BuiltByBerry\LaravelSwarm\Testing\ScriptedAgent` (#89)

New abstract base for runnable provider-free agents. Subclasses
implement `instructions(): string` and `reply(string $prompt): string`;
the shipped `prompt()` wraps the reply in a standard `AgentResponse`.
The starter examples extend it, and `make:swarm:agent` scaffolds it as
the default agent shape. `stream()`, `queue()`, and the broadcast
helpers throw with a clear "use a `Promptable` agent + `Agent::fake()`"
message — this base is for end-to-end shape demos and smoke tests, not
the test-double surface. **Nothing to do at upgrade time**; adopt as
needed for demos or starter scaffolds.

#### `make:swarm:swarm` and `make:swarm:agent` (#91)

The v0.7-era single `make:swarm` generator was split into two dedicated
commands so the generator surface matches the two kinds of class an app
actually writes. `make:swarm:swarm <Name>` scaffolds a swarm class
(with `--topology=sequential|parallel|hierarchical|static-hierarchical`);
`make:swarm:agent <Name>` scaffolds an agent class extending
`ScriptedAgent`. Both stubs are visually consistent with the starter
examples in `stubs/examples/`. **The legacy `make:swarm` keeps
working** — it is now a deprecated alias that delegates to
`make:swarm:swarm` and prints a deprecation notice to stderr. Existing
scripts, tutorials, and docs continue to function; migrate at your own
pace. The alias is slated for removal in a future major release.

#### Starter example pack (#89, #90)

Three curated runnable starter examples ship under `stubs/examples/` and
are copied into the host app via `swarm:install:examples`:
`sequential-blog-pipeline` (the "hello world"),
`parallel-research-fanout` (concurrent agents + result merge), and
`durable-approval-workflow` (durable mode + `RoutesDurableWaits`
checkpoint resumed by a `policy_decision` signal). Each runs end-to-end
with no API key — they use `ScriptedAgent` for the agent layer with
TODO markers showing where to plug in a real provider. **Nothing to do
at upgrade time**; opt in via `php artisan swarm:install:examples
--all` whenever it's useful for onboarding a new developer or
demonstrating the shape to a stakeholder.

### What did not change

- The persisted schema. No migrations land in this release.
- The `SwarmAuditSink`, `ReadableSwarmAuditSink`, `SwarmAuditSigner`,
  `ActorResolver`, `CapturePolicy`, `SinkFailureHandler`, or
  `AuditOutbox` contracts.
- The runner contract surface (`Swarm`, `Runnable`,
  `dispatchDurable()`, the broadcast helpers, the topology enum).
- The Pulse recorder + dashboard card surface (`SwarmRuns`,
  `SwarmStepDurations`, the three livewire cards).
- `swarm:health`, `swarm:trace`, `swarm:audit:status`,
  `swarm:audit:reconcile`, `swarm:relay`, `swarm:recover`, `swarm:prune`
  command signatures and exit codes.

## Upgrading to v0.7.0

v0.7.0 is purely additive on top of v0.6.0 — **no required action**. No
migrations, no env-var changes, no breaking surface, no public-method
signature changes. Existing v0.6 deployments can pull v0.7 in and ship
without code or config edits.

The new surfaces are all opt-in:

### Optional adoption

#### `swarm:trace <run_id>` (#44)

New read-only forensic CLI that reconstructs a single run's audit chain
across history, outbox, and the bound sink. **Nothing to do at upgrade
time** — the command works against any existing v0.6 deployment, with
graceful degradation when the bound sink doesn't expose a read API or
the outbox is unavailable (cache persistence). See
`docs/audit-evidence-contract.md` "Reading the Audit Chain" for the
operator walkthrough and the **Security and retention** subsection
covering how the command unseals encrypted-at-rest data on output.

#### `ReadableSwarmAuditSink` contract (#44)

Optional extension of `SwarmAuditSink` that adds `forRun(string $runId):
iterable<array>` so the sink can participate in `swarm:trace`. **You
only need to implement this if** you want your custom sink's records to
appear in trace timelines. The shipped `NoOpSwarmAuditSink` does not
implement it and existing custom sinks remain valid — `swarm:trace`
degrades to outbox + history only when the bound sink doesn't
implement the contract. See `src/Contracts/ReadableSwarmAuditSink.php`
for the documented return shape (`category`, `occurred_at`, optional
`run_id`, optional `payload`) and `docs/audit-evidence-contract.md`
"Reading the Audit Chain" for a worked database-sink example.

#### `RunContext::fake()` and `SwarmFake` audit intercepts (#42, #43)

New test-time additions to the testing surface. `RunContext::fake()` is
a named constructor that returns a context with sensible test defaults;
`SwarmFake::interceptCapturePolicy()` / `interceptSinkFailureHandler()`
/ `interceptSwarmAuditSigner()` install recording decorators around the
v0.4 audit-extension contracts so tests can assert against capture
decisions, failure routing, and signing without manually wiring the
dispatcher chain. **No action needed at upgrade time**; see
`docs/testing.md` for the new sections.

### What did not change

- The audit evidence envelope contract (`schema_version` stays at
  `"2"`; the new regression coverage in #76 locks the contract in
  place without modifying any production emit path).
- Every existing public-surface contract, method signature, attribute,
  config key, and Artisan command.
- Persistence migrations and durable-runtime wiring.

## Upgrading to v0.6.0

v0.6.0 is purely additive on top of v0.5.0 — no migrations, no env-var
changes, no breaking surface. Existing v0.5 deployments can adopt v0.6
surfaces incrementally.

### High Impact Changes

#### Custom `SwarmAuditSink` allowlists must add `command.audit_reconcile`

v0.6.0 introduces a new audit category, `command.audit_reconcile`,
emitted by the new `swarm:audit:reconcile` Artisan command on every
operator triage action against the audit outbox (requeue, dismiss, and
show). The category is enumerated in
`docs/audit-evidence-contract.md` and behaves like every other
`command.*` category — it carries `schema_version: "2"` and the
standard `metadata.actor` envelope slot.

**Required if you implement a custom `SwarmAuditSink` that allowlists
categories or schema-validates payloads:** add `command.audit_reconcile`
to your allowlist. Without this, operator triage actions are silently
dropped — exactly the records that exist to survive scrutiny. A sink
that rejects unknown categories will also reject these records, so
either accept the new category or extend the strict-validation switch
to cover it.

The frozen payload fields, in order:

- `action` (string, one of `requeue`, `dismiss`, `show`)
- `target_id` (int) — the `swarm_audit_outbox` row id
- `target_category` (string) — the category of the original failed emit
- `target_run_id` (string&#124;null) — the run id from the original payload, if present
- `prior_attempts` (int) — the outbox row's attempt count at the time of the action
- `reason` (string) — required on `dismiss`, optional on `requeue`, omitted on `show`
- `target_created_at` (ISO 8601 string) — when the outbox row was first written
- `target_age_seconds` (int) — age at the time of the action
- `target_payload_digest` (sha256 hex string) — **present on `dismiss` only**; a sha256 over the stored payload bytes so an auditor can verify the deletion against a forensic backup without unsealing

Sinks that ignore unknown categories (or fall through to a generic
`emit($category, $payload)` path) need no changes.

### Medium Impact Changes

#### Operator adoption — optional v0.6 surfaces

The new dashboard card and the two new Artisan commands are
opt-in operator surfaces. Adopt them where they fit; nothing about
v0.5 stops working if you defer.

- **Pulse card.** Register the new card by adding
  `\BuiltByBerry\LaravelSwarm\Pulse\Livewire\AuditOutbox::class` to
  your `pulse.cards` config, or place the `<livewire:swarm.audit-outbox />`
  Blade tag directly in a custom dashboard view. The card renders a
  neutral state with zero DB queries on cache persistence; no further
  configuration is required.
- **`swarm:audit:status`.** Read-only outbox summary; safe to run from
  the CLI or wire into a monitoring scraper via `--json`.
- **`swarm:audit:reconcile`.** Operator-on-demand forensic CLI. Treat
  it like `swarm:recover` — invoke from the CLI when triaging, do not
  schedule it. **Do not** add either of the new commands to the
  scheduler. `swarm:relay` (already scheduled in v0.5) continues to
  drain the audit lane on its existing cadence.

### Low Impact Changes

#### Compliance posture: dismissals are now digest-bound and reads are counted

v0.6 strengthens the chain of custody on operator dismissals via the
new `target_payload_digest` field — a sha256 over the stored payload
bytes that lets an auditor verify a `--dismiss` action against a
forensic backup of the outbox without unsealing. Payload **reads** are
also now counted: `swarm:audit:reconcile --show` emits a
`command.audit_reconcile` record with `action=show` (no payload
contents in the audit record), so operator inspection of a dead-letter
row is itself a tracked event.

Operators with shell access to `swarm:audit:reconcile --show` should
be treated the same as operators with direct database read access —
the audit emit accounts for individual reads but does not authorize
them. Gate shell access accordingly. The `docs/operator-runbook-audit-outbox.md`
"Audit trail of reads" subsection covers the operational expectations.

## Upgrading to v0.5.0

v0.5.0 settles the audit evidence envelope and lands the durability layer
underneath it. The shared `schema_version` bumps from `"1"` to `"2"`, the
legacy top-level `actor` field on `command.*` evidence moves into the
standard `metadata.actor` slot, sink failures are now **queued** by default
(via a new audit outbox) instead of silently swallowed, and `SwarmRunner`
splits into focused collaborators. The `Swarm\Contracts\Agent` and
`Swarm\Contracts\HasStructuredOutput` marker interfaces give swarm its own
stability story over laravel/ai.

### High Impact Changes

#### Audit sink failures are queued by default

`swarm.audit.failure_policy` defaults to `queue` in v0.5 (was `swallow` in
v0.4). When a bound `SwarmAuditSink` throws, the failed evidence record is
now persisted to the new `swarm_audit_outbox` table for retry via
`swarm:relay --type=audit`, rather than discarded. This is the
regulated-safe-by-default posture: a transient sink outage no longer drops
evidence on the floor.

**Required if you're on database persistence and want the new behavior:**

```bash
php artisan migrate
```

The new migration creates `swarm_audit_outbox`. Schedule the relay if you
have not already (the same relay drains both durable and audit lanes):

```php
Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

You can also drain audit only:

```bash
php artisan swarm:relay --type=audit
```

**Opting out:** set `SWARM_AUDIT_FAILURE_POLICY=swallow` (v0.4 behavior),
`=log` (write the failure to the application log, then swallow), or
`=halt` (rethrow as `AuditSinkHaltedException`, which fails the run). Use
`=dead_letter` to persist failures to the outbox without retry.

**On cache persistence:** the outbox is not available with the cache
driver. The dispatcher detects this and falls back to log-and-swallow
automatically, emitting a warning log. No code change is required.

**Encryption at rest:** when `swarm.persistence.encrypt_at_rest` is enabled
(the default for database persistence), the audit outbox seals the
`payload` and `last_error` columns using the same
`SwarmPersistenceCipher` flow as other persistence stores. No
configuration change is required.

**Dead-letter monitoring:** every time a record transitions to the
`dead_letter` status, the package emits `Log::error` with the category,
run_id, attempt count, and final error. For Part 11 / regulated workloads,
treat any dead-letter transition as a compliance signal — it means an
audit event was supposed to land in the sink but never will without
operator intervention. Wire your log aggregator to alert on this message.

**Signer rotation:** records that fail and land in the outbox carry the
signature produced by `SwarmAuditSigner` at the moment of the original
emit attempt. The outbox re-emits the **original signed payload** on
replay — it does not re-sign under a rotated key. Sinks that verify
signatures across a key-rotation window must accept old keys for at least
the duration of the longest expected outbox backlog. See
`docs/audit-evidence-contract.md` "Signer rotation" for details.

**Health visibility:** `swarm:health` (no flag) now runs two audit-outbox
checks by default — staleness (pending rows whose `reserved_at` aged past
2× the relay reservation timeout) and dead-letter count (any
`status='dead_letter'` row triggers a `warning`). For focused incident
investigation, `swarm:health --audit` runs only the audit checks and
skips persistence and durable. Both flags can be combined with `--json`
for machine-readable output to a monitoring stack.

**Dead-letter retention:** `swarm.audit.outbox.dead_letter_retention_days`
(env `SWARM_AUDIT_OUTBOX_DEAD_LETTER_RETENTION_DAYS`) governs how long
dead-lettered records persist. The default is `null` — preserve
indefinitely — because deleting unreconciled audit evidence before the
operator reviews it is destruction of compliance signal. Set to a
positive integer N to opt into automatic pruning via `swarm:prune` (deletes
dead-letter rows where `last_attempted_at < now - N days`). Pending and
reserved rows are never pruned by this policy; staleness and retry are the
relay's responsibility. `swarm.retention.prevent_prune=true` overrides as
with all other prune behavior.

#### `SinkFailureDecision` gains `Queue` and `DeadLetter` cases

Custom `SinkFailureHandler` implementations may now return:

- `SinkFailureDecision::Queue` — the dispatcher persists the failed record
  to the audit outbox for retry via `swarm:relay --type=audit`.
- `SinkFailureDecision::DeadLetter` — the dispatcher persists the record
  directly to the dead-letter status (no retry).

If your custom handler uses a `match` or `switch` over
`SinkFailureDecision`, add cases for these two new values. PHP throws a
`UnhandledMatchError` if your match expression is exhaustive and these
fall through.

#### Evidence `schema_version` bumps to `"2"`

Every payload emitted through `SwarmAuditDispatcher` and
`SwarmTelemetryDispatcher` carries `schema_version: "2"`. Sinks that branch on
`schema_version` (for example, to validate a payload against a known shape)
must be taught to recognize `"2"`. Sinks that ignore `schema_version` need no
changes.

The bump signals a **shape break on `command.*` evidence only.** Run-level
(`run.*`), step-level (`step.*`), and durable runtime (`durable.*`, `wait.*`,
`signal.*`) evidence shapes are unchanged from v0.4.

**Rolling deploy window.** During a rolling v0.4 → v0.5 deploy, workers
on the old version continue to emit `schema_version: "1"` while workers
on the new version emit `"2"`. Both will land in your sink simultaneously
until the rollout completes. Sinks that pin strictly to a single
`schema_version` value will reject one cohort or the other for the
duration of the window — particularly painful for callers running
`SWARM_AUDIT_FAILURE_POLICY=halt`, where rejections fail runs. Use
tolerant validation (accept both `"1"` and `"2"`) until every worker is
on v0.5, then optionally tighten back to `"2"` only. The
`command.*`-only shape break is the sole behavioral difference within
the envelope schema; every other category is unchanged.

#### `command.*` actor moves to `metadata.actor`

In v0.4, evidence emitted by `swarm:pause`, `swarm:resume`, `swarm:cancel`,
`swarm:recover`, and `swarm:relay` carried a literal top-level field
`'actor' => 'artisan'`. v0.5 removes that field. The actor identity is now
emitted on `metadata.actor` as an `Actor` value object array, consistent with
how every other evidence category exposes actor identity:

```php
// v0.4 command.pause payload (legacy)
[
    'schema_version' => '1',
    'category'       => 'command.pause',
    'run_id'         => '...',
    'actor'          => 'artisan',     // ← top-level literal
    'status'         => 'requested',
    ...
]

// v0.5 command.pause payload
[
    'schema_version' => '2',
    'category'       => 'command.pause',
    'run_id'         => '...',
    'status'         => 'requested',
    'metadata_keys'  => ['actor'],
    'metadata'       => [
        'actor' => [
            'id'       => 'artisan',
            'type'     => 'system',
            'name'     => null,
            'metadata' => [],
        ],
    ],
    ...
]
```

`swarm:prune` evidence, which previously carried no actor identity at all,
now also emits `metadata.actor`. Sinks that explicitly read
`$payload['actor']` on `command.*` evidence must switch to
`$payload['metadata']['actor']['id']` (or `['type']`, `['name']`) and
should treat the legacy top-level field as absent on v0.5.

There is no compatibility shim — the field is removed, not aliased — because
keeping it would mean carrying duplicate-emit code through a minor we already
need to delete before 0.6.

#### `Swarm\Contracts\Agent` and `Swarm\Contracts\HasStructuredOutput` marker contracts

v0.5.0 introduces swarm-owned marker interfaces that wrap the corresponding
contracts from `laravel/ai`:

- `BuiltByBerry\LaravelSwarm\Contracts\Agent` — extends
  `Laravel\Ai\Contracts\Agent`.
- `BuiltByBerry\LaravelSwarm\Contracts\HasStructuredOutput` — extends
  `Laravel\Ai\Contracts\HasStructuredOutput`.

The runtime contract is unchanged: every method already declared by the
vendor interfaces continues to exist. The markers exist so the Swarm public
surface (the `Swarm` contract, hierarchical/parallel runners, route planner,
`SwarmFake`, and the streaming event base class) can advertise types it
controls. This shields applications from churn in `laravel/ai`'s pre-1.0
contracts.

> **Reversed in v0.23.0 — this migration is no longer required.** Swarm now
> type-hints the vendor `Laravel\Ai\Contracts\Agent` at every public entry
> point and runner gate, so plain `laravel/ai` agents work unchanged and the
> swarm marker is a deprecated alias. The reasoning below (that the marker
> shields applications from `laravel/ai` churn) did not hold: the marker
> `extends` the vendor interface, so upstream signature changes propagate
> through it verbatim. If you migrated your agents in v0.5.0 you do not need to
> revert them — they keep working — but new agents should implement the vendor
> contract directly. See [Upgrading to v0.23.0](#upgrading-to-v0230).

**Migration required for custom agent classes** *(superseded — see the note
above)*. Application code that defines an agent and feeds it into Swarm must
implement the new marker interface:

```php
// v0.4 — vendor contract directly
use Laravel\Ai\Contracts\Agent;

class MyAgent implements Agent { /* ... */ }
```

```php
// v0.5 — swarm-owned marker
use BuiltByBerry\LaravelSwarm\Contracts\Agent;

class MyAgent implements Agent { /* ... */ }
```

Because the swarm marker extends the vendor interface, a class that
implements `BuiltByBerry\LaravelSwarm\Contracts\Agent` continues to satisfy
every place that accepts a `Laravel\Ai\Contracts\Agent` (the vendor APIs and
ecosystem code keep working). The reverse is not true, so agents that only
implement the vendor interface will no longer pass Swarm's hierarchical and
parallel runner type-checks.

Agents that produce structured output (hierarchical coordinators with
`schema()`) should also switch to the swarm-owned
`BuiltByBerry\LaravelSwarm\Contracts\HasStructuredOutput`:

```php
// v0.5
use BuiltByBerry\LaravelSwarm\Contracts\Agent;
use BuiltByBerry\LaravelSwarm\Contracts\HasStructuredOutput;

class MyCoordinator implements Agent, HasStructuredOutput { /* ... */ }
```

#### `Swarm\Streaming\StreamEvent` base class

Every `SwarmStream*` event now extends
`BuiltByBerry\LaravelSwarm\Streaming\StreamEvent` instead of
`Laravel\Ai\Streaming\Events\StreamEvent` directly. The swarm-owned base
class still extends the vendor `StreamEvent` so the invocation-id tracking,
`type()` method, and `toArray()` contract behave identically — only the
declared ancestor in the type tree changes. Consumers that type-hint against
`BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmStreamEvent` need no changes.

If you wrote custom listener code that type-hinted against the vendor
`Laravel\Ai\Streaming\Events\StreamEvent` to receive swarm events, that
hint still matches because `Swarm\Streaming\StreamEvent` is-a vendor
`StreamEvent`. New code should depend on the swarm-owned base instead.

#### Vendor data types intentionally remain passthrough

Some Laravel AI types still flow through Swarm unchanged because wrapping
them would advertise a portability story Swarm cannot deliver. These types
are documented as **passthrough** and may evolve with `laravel/ai`:

- `Laravel\Ai\Responses\Data\ToolCall` — embedded on
  `BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmToolCall::$toolCall` and
  handled by the internal `captureToolCall` paths in the sequential and
  static-hierarchical stream runners.
- `Laravel\Ai\Responses\Data\ToolResult` — embedded on
  `BuiltByBerry\LaravelSwarm\Streaming\Events\SwarmToolResult::$toolResult`
  and handled by the matching `captureToolResult` paths.
- `Laravel\Ai\Responses\AgentResponse` — read inside the
  `MergesAgentUsage` trait when extracting usage from the value returned
  by `Agent::prompt()`.
- `Laravel\Ai\Streaming\Events\TextDelta`, `TextEnd`, `ReasoningDelta`,
  `ReasoningEnd`, `ToolCall`, `ToolResult`, `StreamEnd`, and `Error` —
  yielded as-is from the provider stream into the runner's translation
  layer.
- `Laravel\Ai\FakePendingDispatch` — used historically by the Swarm fake.
  In v0.26.0 this coupling is removed; the Swarm-owned internal
  [FakePendingDispatch](src/Testing/FakePendingDispatch.php) supplies inert
  dispatch intent under `Swarm::fake()`, independently of `Bus::fake()`.

Treat these as read-only snapshots of the vendor data. Their shapes are not
covered by Swarm's semver guarantees; if `laravel/ai` changes them, Swarm
will surface those changes with the corresponding vendor upgrade.

### Medium Impact Changes

None.

### Low Impact Changes

None.

## Upgrading to v0.4.0

v0.4.0 ships four new contracts that extend the audit and identity surface:
`ActorResolver`, `CapturePolicy`, `SinkFailureHandler`, and `SwarmAuditSigner`.
Each one is bound in the service container with a conservative default that
preserves v0.3 behavior. Applications that do not bind custom implementations
do not need to change any code, but the new defaults and the deprecation of
the boolean capture keys are documented below.

### High Impact Changes

There are no breaking changes in v0.4.0. Every new contract is additive and
ships a default binding that matches v0.3 behavior.

### Medium Impact Changes

#### Actor binding for swarm runs

A new `BuiltByBerry\LaravelSwarm\Audit\Actor` value object and
`BuiltByBerry\LaravelSwarm\Contracts\ActorResolver` contract describe who
initiated a swarm run. The container binds `ActorResolver` to
`DefaultActorResolver` out of the box, which reads the actor from the active
context and falls back to the authenticated user when one is available.

Set the actor explicitly through `RunContext::withActor()`:

```php
use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

$context = RunContext::make()->withActor(
    new Actor(id: (string) $user->getKey(), type: 'user', label: $user->email),
);
```

You may also bind an actor onto the active context before dispatch:

```php
use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Facades\Context;

Context::add('swarm:actor', new Actor(
    id: (string) auth()->id(),
    type: 'user',
    label: auth()->user()?->email,
));
```

To enforce that every run carries an actor, set
`swarm.audit.actor.required` to `true` (env `SWARM_AUDIT_ACTOR_REQUIRED`,
default `false`). When the flag is on and resolution yields `null`, the
runner throws `BuiltByBerry\LaravelSwarm\Exceptions\MissingActorException`
at dispatch instead of starting a run without identity. The reserved
metadata key `actor` always flows through to sinks regardless of the
metadata allowlist.

Regulated callers (21 CFR Part 11, SOC 2, and similar audit regimes) should
set `SWARM_AUDIT_ACTOR_REQUIRED=true` and bind the actor explicitly through
`Context::add('swarm:actor', ...)` or `RunContext::withActor()` before each
dispatch. The default resolver is a convenience for application code, not
an attestation that an actor was present.

To bind a custom resolver, replace the default binding in a service
provider:

```php
use BuiltByBerry\LaravelSwarm\Contracts\ActorResolver;

public function register(): void
{
    $this->app->bind(ActorResolver::class, MyActorResolver::class);
}
```

#### Capture policy contract supersedes the boolean capture keys

The `BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy` contract replaces the
`swarm.capture.*` boolean keys with per-field decisions. The container binds
`CapturePolicy` to `BooleanCapturePolicy` by default, which reads the existing
boolean keys and returns `CaptureDecision::Full` or `CaptureDecision::Redact`
for each field. No action is required for applications that only use the
booleans.

The boolean capture keys are **deprecated** in v0.4 and are scheduled for
removal in v0.5. They continue to work through `BooleanCapturePolicy` for the
duration of the v0.4 line.

> **Historical note:** through the v0.4–v0.11 lines, `CaptureDecision::Skip`
> behaved identically to `Redact` at the field level (the value was persisted as
> `[redacted]`). As of **v0.12.0**, `Skip` is true omission on the evidence
> surfaces — the field is absent from persisted/emitted payloads and `NULL` on
> the nullable evidence columns. The operational active-context store
> (`swarm_contexts.input`) retains the input for durable resume. See
> [Upgrading to v0.12.0](#upgrading-to-v0120).

A minimal custom policy:

```php
use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy;
use BuiltByBerry\LaravelSwarm\Telemetry\EvidenceEnvelope;

class TenantCapturePolicy implements CapturePolicy
{
    public function inputs(EvidenceEnvelope $envelope): CaptureDecision
    {
        return $envelope->tenantId() === 'regulated'
            ? CaptureDecision::Redact
            : CaptureDecision::Full;
    }

    public function outputs(EvidenceEnvelope $envelope): CaptureDecision { /* ... */ }
    public function artifacts(EvidenceEnvelope $envelope): CaptureDecision { /* ... */ }
    public function activeContext(EvidenceEnvelope $envelope): CaptureDecision { /* ... */ }
}
```

Bind it in a service provider:

```php
$this->app->bind(CapturePolicy::class, TenantCapturePolicy::class);
```

#### Sink failure handler contract and `halt` failure policy

The `BuiltByBerry\LaravelSwarm\Contracts\SinkFailureHandler` contract makes
the audit dispatcher's reaction to sink failures pluggable. The container
binds it to `ConfiguredSinkFailureHandler` by default, which reads the
existing `swarm.audit.failure_policy` config value.

`failure_policy` accepts a new third value, `'halt'`, alongside the existing
`'swallow'` and `'log'`. When a sink throws under `halt`, the dispatcher
raises `BuiltByBerry\LaravelSwarm\Exceptions\AuditSinkHaltedException`, which
implements the `HaltsSwarmExecution` marker interface so callers can
distinguish it from generic sink errors.

The default value of `swarm.audit.failure_policy` remains `'swallow'` in
v0.4. The flip to a stronger default — currently planned as `'queue'` —
waits for the audit outbox work in v0.5. Regulated workloads that require
audit-or-abort behavior should set the value to `'halt'` today.

The dispatcher retry loop is capped at `MAX_HANDLER_ITERATIONS = 5` so a
handler that always returns `RetryInline` cannot loop indefinitely.

A minimal custom handler:

```php
use BuiltByBerry\LaravelSwarm\Audit\SinkFailureDecision;
use BuiltByBerry\LaravelSwarm\Contracts\SinkFailureHandler;
use BuiltByBerry\LaravelSwarm\Telemetry\EvidenceEnvelope;
use Throwable;

class TenantSinkFailureHandler implements SinkFailureHandler
{
    public function handle(EvidenceEnvelope $envelope, Throwable $error): SinkFailureDecision
    {
        return $envelope->tenantId() === 'regulated'
            ? SinkFailureDecision::Halt
            : SinkFailureDecision::Swallow;
    }
}
```

Bind it in a service provider:

```php
$this->app->bind(SinkFailureHandler::class, TenantSinkFailureHandler::class);
```

### Low Impact Changes

#### Audit signing slot

The `BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSigner` contract adds a
signing slot inside the audit dispatcher. There is no default binding, so
v0.3 behavior — unsigned envelopes — is preserved. When a signer is bound,
it is invoked after envelope enrichment and before sink emit.

Implementations must not mutate or remove existing envelope keys; they may
only add signature fields. Signing failures route through the same
`SinkFailureHandler` as sink failures, so strict regulated workloads should
combine a signer with `failure_policy=halt`.

A minimal custom signer:

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSigner;
use BuiltByBerry\LaravelSwarm\Telemetry\EvidenceEnvelope;

class HmacAuditSigner implements SwarmAuditSigner
{
    public function __construct(private readonly string $key) {}

    public function sign(EvidenceEnvelope $envelope): EvidenceEnvelope
    {
        $signature = hash_hmac('sha256', $envelope->canonicalPayload(), $this->key);

        return $envelope->withSignature(['alg' => 'HS256', 'value' => $signature]);
    }
}
```

Bind it in a service provider:

```php
$this->app->bind(SwarmAuditSigner::class, fn () => new HmacAuditSigner(config('app.audit_key')));
```

### Composer

Run the standard upgrade flow:

```bash
composer update builtbyberry/laravel-swarm
php artisan config:clear
php artisan migrate
```

If your application caches configuration during deploys, rebuild the cache
after publishing or editing config:

```bash
php artisan config:cache
```

## Upgrading to v0.3.5

No migrations. No breaking changes. Run the standard upgrade flow:

```bash
composer update builtbyberry/laravel-swarm
php artisan config:clear
```

### `swarm:health --durable` now fails on missing `SWARM_CAPTURE_ACTIVE_CONTEXT`

`swarm:health --durable` now reports a `failed` status (and exits `1`) when
`SWARM_CAPTURE_ACTIVE_CONTEXT` is not enabled. The runner has always thrown
`SwarmException` at dispatch when this env is missing for queued or durable
execution; the new check surfaces the misconfiguration at preflight rather
than at the first live run.

Operators whose deployments already rely on `SWARM_CAPTURE_ACTIVE_CONTEXT=true`
need take no action. CI/CD pipelines that previously passed `swarm:health
--durable` in an environment where the env was unset but durable execution was
never actually exercised may newly exit `1` on the same command. Set
`SWARM_CAPTURE_ACTIVE_CONTEXT=true` in any environment that runs queued or
durable swarms — the value was already required at runtime; the check has only
become more honest about it.

## Upgrading to v0.3.4

No migrations. No breaking changes. Run the standard upgrade flow:

```bash
composer update builtbyberry/laravel-swarm
php artisan config:clear
```

### `make:swarm` now prompts for topology on TTY

`make:swarm` now prompts interactively for topology when run from a TTY without
`--topology`. Existing scripts and CI invocations that piped a topology or
relied on the previous silent default of `sequential` are unaffected:
non-interactive callers (`Artisan::call()`, piped stdin) continue to default to
`sequential`. If you want to preserve the previous one-shot behavior in
interactive shells, pass `--topology=sequential` explicitly.

### Documentation site

The full documentation now lives at https://swarm.builtbyberry.com. The
in-repo `docs/` directory remains the offline mirror. No application action is
required — Composer metadata updates automatically when you upgrade.

## Upgrading to v0.3.3

No migrations. No breaking changes. Run the standard upgrade flow:

```bash
composer update builtbyberry/laravel-swarm
php artisan config:clear
```

### New config key: `static_hierarchical.stream_parallel_branches`

A new key controls how parallel groups behave when a `StaticHierarchical` swarm is
streamed. The package default is `concurrent`.

If you have **published `config/swarm.php`**, add the new block so the key is
configurable from your application config:

```php
'static_hierarchical' => [
    'stream_parallel_branches' => env('SWARM_STATIC_HIERARCHICAL_STREAM_PARALLEL_BRANCHES', 'concurrent'),
],
```

Applications that have not published the config are unaffected — the missing key falls
back to the package default automatically.

See [Static Hierarchical Topology — Streaming](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/static-hierarchical-topology.md#streaming)
for valid values (`concurrent`, `sequential`) and their behavior.

## Upgrading to v0.3.0

### Transactional outbox and `swarm:relay` scheduler entry

Run `php artisan migrate` after updating the package. Two migrations are added:

- `2026_05_11_000001_create_swarm_durable_outbox_table` — creates `swarm_durable_outbox`
- `2026_05_11_000002_optimize_swarm_durable_outbox_indexes` — replaces the initial composite
  index with two targeted drain indexes (plus a PostgreSQL partial index)

**Action required for all durable swarm users:** add `swarm:relay` to your scheduler. Without
it, durable swarms will stall after every step because the outbox is never drained.

```php
// app/Console/Kernel.php (or routes/console.php in Laravel 11+)
Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

If you also schedule `swarm:recover`, the relay should run at the same or higher frequency.
The relay is a fast, bounded operation (default limit 100 rows per run) and is safe to run
every minute on any database.

To verify the relay is working after deploying, run:

```bash
php artisan swarm:health --durable
```

The **Outbox relay** check warns when unclaimed rows are older than 2× the reservation timeout.
If you see that warning in a healthy environment, it means `swarm:relay` is not scheduled.

**`DurableOutbox::drain()` return type changed**

`DurableOutbox::drain()` now returns `DrainResult` (namespace
`BuiltByBerry\LaravelSwarm\Responses\DrainResult`) instead of `int`. The bundled
`DatabaseDurableOutbox` implementation is updated automatically.

If your application provides a **custom `DurableOutbox` implementation**, update its
`drain()` method signature and return a `new DrainResult(dispatched: $n, skipped: $m)`
instance. The `dispatched` count is entries successfully dispatched to a queue driver;
`skipped` is permanently invalid entries deleted without dispatch.

Applications that only *inject* `DurableOutbox` need no changes.

### `run_id` foreign-key constraints

Run `php artisan migrate` after updating the package. Migration
`2026_05_04_000001_add_run_id_foreign_keys_to_swarm_tables` adds
`ON DELETE CASCADE` foreign keys from every child table to its parent:

- `swarm_contexts`, `swarm_artifacts`, `swarm_run_steps`, `swarm_stream_events`
  → `swarm_run_histories`
- `swarm_durable_branches`, `swarm_durable_node_states`,
  `swarm_durable_run_state`, `swarm_durable_node_outputs`,
  `swarm_durable_signals`, `swarm_durable_waits`, `swarm_durable_labels`,
  `swarm_durable_details`, `swarm_durable_progress` → `swarm_durable_runs`
- `swarm_durable_child_runs.parent_run_id` → `swarm_durable_runs` (CASCADE)
- `swarm_durable_runs.parent_run_id` self-referential (SET NULL)
- `swarm_durable_waits.signal_id` → `swarm_durable_signals` (SET NULL)
- `swarm_durable_webhook_idempotency.run_id` → `swarm_durable_runs` (SET NULL)
- `swarm_durable_child_runs.child_run_id` — **no FK** (independent lifecycle)

Before applying this migration in an existing install, take a database backup
and check each child table for orphaned rows whose parent `run_id` no longer
exists. Foreign-key creation will fail on those rows. Export, delete, or
reconcile orphaned operational records before running `php artisan migrate`.

For general information about the FK contract and prune order, see
[docs/maintenance.md § Foreign-key constraints and prune order](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#foreign-key-constraints-and-prune-order).

**Custom table names:** If you have published the package migrations and renamed
any table, run the same orphan checks against your renamed tables and add the
equivalent FK constraints to your published copies. Without them, orphan rows
can accumulate once the parent table is pruned.

### Durable runtime schema split

Run `php artisan migrate` after updating the package. The migration creates
`swarm_durable_node_states` and `swarm_durable_run_state`, migrates existing
`route_plan`, `node_states`, `failure`, and `retry_policy` values from
`swarm_durable_runs`, then drops those columns. `DurableRunStore::find()` and
related inspection APIs keep the same PHP array shape; only the physical layout
changes.

If you override table names, publish `config/swarm.php` and set
`SWARM_DURABLE_NODE_STATES_TABLE` / `SWARM_DURABLE_RUN_STATE_TABLE` when you rename
the new tables.

### `DurableSwarmManager` surface trim

`DurableSwarmManager` no longer exposes `create()`, `dispatchStepJob()`, or
`dispatchBranchJob()`. Run row creation happens through `DurableRunStore` during
the normal start path, and durable step/branch jobs are built by
`BuiltByBerry\LaravelSwarm\Runners\Durable\DurableJobDispatcher`. Typical
application code should keep using `dispatchDurable()` and operator methods on
the manager; see
[docs/durable-runtime-architecture.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-runtime-architecture.md) for
the full map and testing notes.

## Audit exception messages redacted by default (minor)

As of v0.14.0, the free-text **message** of an exception thrown on an audit
sink-failure, signing, or outbox path is redacted to `[redacted]` in the audit
log context by default. The exception **class/type is always logged**, so failure
diagnosability by type is unchanged. Provider, driver, and tool exception messages
can carry prompt fragments or PII, so this routes them through the same capture
authority as the rest of the runtime.

Controlled by **`swarm.audit.redact_exception_messages`** (env
**`SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES`**), default **`true`**:

- **`true`** (default) — the message is logged as `[redacted]` unless capture already
  permits failure free-text (`swarm.capture.inputs` **and** `swarm.capture.outputs`
  both enabled).
- **`false`** — the raw message is always logged, regardless of capture posture (for
  trusted internal-only deployments that need full diagnostic detail in audit logs).

**Action:** none required. If your monitoring or incident tooling greps audit failure
logs for raw exception text, either enable capture for those runs or set
`SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES=false` to restore the prior verbatim behavior.
