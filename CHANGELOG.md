# Changelog

## swarm-does-what-you-set - unreleased

Places where Swarm ignored a setting, or lost something, without saying so.

### Changed

- **A sequential or parallel swarm with more agents than its step limit now fails instead of skipping the extra agents (#767).** It skipped every agent past `#[MaxAgentSteps]` (default 10) and still finished as successful, where the docs said it fails. It now throws a `SwarmException` before the first agent runs, naming the number of agents and the limit. This holds for `prompt()`, `queue()`, `stream()` and `dispatchDurable()`. A swarm at or under its limit, and hierarchical swarms, do not change. A durable run that started before the upgrade finishes on its stored step count. See [Upgrading](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-swarm-with-more-agents-than-its-step-limit-now-fails-767).
- **A swarm with a `guardrails()` method but no `DefinesGuardrails` interface is refused (#768).** Its guardrails never ran, and nothing said so. Running such a swarm with `prompt()`, `stream()`, `queue()` or `dispatchDurable()` (and `run()`, `broadcast()`, `broadcastOnQueue()`) now throws a `SwarmException` naming the swarm class and `DefinesGuardrails`, before any agent runs; `queue()` and `dispatchDurable()` throw at dispatch. **Breaking for affected swarms:** add `implements DefinesGuardrails`, or rename the method if it is not for guardrails. See [Upgrading to swarm-does-what-you-set](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-swarm-does-what-you-set).

### Fixed

- **The approval example respects a rejection (#765).** In the `durable-approval-workflow` starter example, signalling `policy_decision` with `approved` set to `false` still ended with "Status: approved and published." The finalize step now reads the signal and publishes only when `approved` is exactly `true`; `false`, a missing value, `"true"` or a timed-out wait completes the run as "rejected and not published". The example's `signal` command now requires `approve` or `reject` instead of defaulting to approve, its `status` command prints the output of a completed run, and `start` refuses to run unless `SWARM_CAPTURE_INPUTS` and `SWARM_CAPTURE_OUTPUTS` are both on, because otherwise the signal payload is stored as `[redacted]` and every run would read as rejected. With them on, prompts and outputs are persisted. Copies of the example already installed in an application are not changed: install it again or port the change.
- **An audit record that can't be decrypted is kept, not lost (#764).** When `swarm:relay --type=audit` could not decrypt a row in `swarm_audit_outbox`, for example after `APP_KEY` changed, it sent the sealed text to the sink as if it were the record and deleted the row (`null_with_log`, `legacy`), or one bad row stopped the rest of the batch (`throw`). The relay now moves such a row to `dead_letter` on the first failed decrypt, whatever `decrypt_failure_policy` says, with `last_error` `decrypt_failed` and the sealed payload unchanged. It doesn't send the row to the sink, and the other rows in the batch are still delivered. To recover one, put the old key in `APP_PREVIOUS_KEYS` and run `swarm:audit:reconcile --requeue=<id>`; see [APP_KEY Rotation](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/app-key-rotation.md). The `swarm:relay` warning for dead-lettered audit records no longer says they exceeded `max_attempts`. Rows that earlier versions already sent and deleted can't be recovered.

- **The audit relay no longer writes a sink's private error text to the dead-letter log or `report()` (#766).** `swarm.audit.redact_exception_messages` (on by default) hid the error message when a record was first sent, but when `swarm:relay --type=audit` later gave up on the record it logged the full message and passed the original exception to `report()`. Now, with the default settings, the dead-letter log entry's `last_error` is `[redacted]` and carries a new `class` key naming the exception, and `report()` receives a `SwarmException` that names the exception class and where it was thrown, without the message or the original exception. With `redact_exception_messages` set to `false`, or with `swarm.capture.inputs` and `swarm.capture.outputs` both on, both contain the message as before. The sealed `last_error` column keeps the full message, and `swarm:audit:reconcile --show=<id>` still prints it. **On upgrade:** by default your exception handler now receives a `SwarmException` for these failures, so `dontReport`, `reportable()` or tracker rules that match the sink's own exception class stop matching them unless the setting is `false`.

### Internal

- **Release branches can have a name instead of a version, and the review lenses live in the repository.** The branch check accepts `release/<name>` into `main` as well as `release/vX.Y.Z`. The lenses used to review changes are now files in `.conductyr/lenses/`, which aren't part of the installed package. Nothing changes for applications.

## v0.30.0 - 2026-12-25

Durable correctness: close the stuck-run, lost-checkpoint and lost-outcome gaps left after v0.29.0, and finish durable child-swarm recovery. The minimum `laravel/ai` is now 1.3.0 (#722).

### Fixed

- **A retry whose worker dies after taking its lease is recovered (#657).** `swarm:recover` now redispatches a durable step or branch stranded by a retry worker that crashed after acquiring its lease, before or after it started running, including rows already stranded before upgrading. Recovery follows the existing lease expiry, grace period and batch limit.

- **A child swarm is recovered with its real input, never with `[redacted]` (#455).** When a worker died after recording a child swarm and before starting it, `swarm:recover` started the child from the capture view, so with `swarm.capture.inputs` off (the default) it ran on the text `[redacted]`. The input the parent gave the child is now kept separately for recovery, in a new `recovery_input` column (additive migration), sealed under `swarm.persistence.encrypt_at_rest`, left out of every inspection view, and erased when the child finishes. A child whose input is not available is failed with `UnrecoverableChildIntentException` after `swarm.durable.recovery.grace_seconds` and its parent continues; one that cannot be decrypted is skipped until the key is corrected, and no longer stops the sweep under `decrypt_failure_policy=throw`.

- **Dispatching a child swarm again under the run ID of a completed child no longer leaves its parent waiting forever (#713).** The repeated dispatch reset the child to pending while keeping its claim, so nothing started it and nothing delivered its outcome. A completed child is now left as it is, and the next `swarm:recover` delivers its outcome. A child that another worker has claimed is also left as it is, instead of having its class and input replaced. An unclaimed child that has not completed is still replaced by the repeated dispatch. Custom `DurableRunStore` implementations should do the same in `createChildRun()`.

- **A parent no longer waits forever on a child whose worker was killed while starting it.** A worker killed uncatchably (SIGKILL, out of memory) after claiming a child swarm and before creating its run left the child claimed, and no sweep touched it. `swarm:recover` now fails such a child with `UnrecoverableChildIntentException` once the claim is older than `swarm.durable.recovery.grace_seconds`, and continues the parent. It does not start the child, which could run the work twice: dispatch it again under a new run ID if it is still needed. Children already stranded before upgrading are failed by the first sweep. Applies to the bundled database store and its subclasses.

- **A child swarm's outcome always reaches its parent (#717).** A parent waited forever when its child was cancelled before starting, while waiting or while paused, or when the child's worker died between ending the child's run and telling the parent. Cancelling an idle child now tells its parent at once, and `swarm:recover` delivers an outcome nobody delivered once `swarm.durable.recovery.grace_seconds` have passed since the child's run ended. One parent or child that errors no longer stops the sweep for the others. `swarm:prune` keeps the run of such a child until its parent is told; before, a completed child could be pruned and then reported as failed. Cancelling a parent no longer replaces the outcome of a child that had already ended, and no longer stops at a child that cannot be decrypted. **On upgrade, `swarm:recover` also continues parents already stuck this way.** Their deadline (`swarm.timeout`, 300 seconds by default, or `#[Timeout]`) has counted since they started: a parent still inside it runs its next agents, and one past it fails as timed out. Cancelling an idle child, or a parent with idle children, now also dispatches `SwarmChildFailed`; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). A child whose run was pruned before upgrading is still recorded as failed. Recovery, prune protection and the two parent-cancellation fixes apply to the bundled database store and its subclasses.

- **A durable run recovered after its deadline fails instead of staying `running` forever (#720).** When a worker was killed during a step and `swarm:recover` picked the run up after its deadline, the run could not be timed out: its failure was refused because the dead worker's lease on the run history had expired, and every later sweep was refused the same way. With the default settings recovery always comes after the deadline. The same could happen, with no worker killed, to a parallel run whose branches finished after its deadline, and when a branch failed under the `fail_run` policy more than `swarm.durable.step_timeout` after the fan-out. Such a run is now recorded as failed and dispatches `SwarmFailed`, and a parent waiting on it as a child swarm is told. **On upgrade, `swarm:recover` also ends runs already stuck this way**, once their last lease and `swarm.durable.recovery.grace_seconds` have passed, and continues their parents; a parent past its own deadline fails as timed out. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300).

- **A step checkpoint no longer moves a run past one of its open waits (#658).** When a step's checkpoint committed while a wait on the run was still open, the next step was queued anyway. A signal sent after that was recorded but not accepted, and closing the wait could queue the step a second time. The run now stays `waiting` at its next step, and the signal, timeout or child outcome that closes its last open wait dispatches that step once. A wait with no timeout that nothing closes now holds the run, where the run used to go on. A run that an earlier version already moved past an open wait is held at its next checkpoint; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). Applies to the bundled database store and its subclasses. No migration and no new setting. This closes the v0.29.0 known issue.

- **A step that opens a wait while it runs no longer loses its result (#638).** When `wait()` or `dispatchChildSwarm()` was called on a run while one of its steps was running, or such a wait closed before the step ended, that step's checkpoint was dropped. The step then ran again, with its provider cost, once its lease had expired, or the run failed as timed out if its deadline had passed by then, as it has with the default settings. The step's result is now saved, the run waits before its next step, and the step runs once. **If the last step opens an ordinary wait or child, the run now completes at once**, where it used to stay `waiting` and repeat the step. Time spent waiting counts against the run's deadline. Applies to the bundled database store and its subclasses. A queued hierarchical run behaves as before, apart from #740; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). No migration and no new setting.

- **A sequential durable step that runs again receives its original input, not its own earlier output (#726).** A step's output was saved as the next input just before the checkpoint that moves the run on. If that checkpoint did not commit, because the run was paused while the step ran, its worker died, or an error after the step was recorded led to a retry, the step ran again on its own output and the run completed with a wrong result and no error. The output is now saved with the checkpoint. The tokens of the discarded attempt still count in the run's total. **A synchronous `SwarmStepCompleted` listener that reads `ContextStore` now sees the context from before the step**, as hierarchical runs already did, **and a change it writes to `ContextStore` is overwritten when the step's checkpoint commits**; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). `completed_steps` in a sequential run's stored context and in the metadata of its next steps now counts the steps checkpointed so far, where it stayed 0. Hierarchical and parallel runs did not have the repeated-input bug. No migration and no new setting.

- **A write to a durable run's context nested inside another one in the same database transaction is no longer lost (#667, #733, #730).** Every writer of a run's context that another write of the run can run inside (a signal, a wait timeout, a child's outcome, a child's dispatch record, a step's usage, a sequential or hierarchical step checkpoint, a fan-out, the run's completion, its failure or cancellation) reads the context with a locking read, changes it and writes it back. A write of the same run made in between, in the same transaction (from a `DB::listen` callback, a `beforeExecuting` hook or a model hook), was written over with no error: a signal's payload, a wait outcome or a child's dispatch record was lost, and the run could move on without it. The outer write now lands only while the row is still as it read it; otherwise it reads the row again and writes only its own change over it, so both are kept. Each of these writers is tested on SQLite, MySQL and PostgreSQL. Signals, wait timeouts and child outcomes sent this way are accepted as any other, and a child's outcome delivered while its parent fails or is cancelled is kept. A wait closer, a child's dispatch record and a step's usage now write only the context's metadata. **If `swarm.capture.active_context` is turned off while a run is open, those writes no longer redact the input, data and artifacts stored before; the run's next step checkpoint or fan-out, its completion, or its failure or cancellation does, and a run that makes none of these writes keeps them until its context expires.** A subclass of `DatabaseContextStore` that overrides `put()` is no longer called by the durable writes to a row that exists (it overrides `contextRowValues()` instead); overrides of `findForUpdate()` and `findMetadataForUpdate()` still apply, to the run store's checkpoint and fan-out reads too. A store that replaces `waitForBranches()`, `checkpointHierarchicalStep()` or `checkpointHierarchicalStepWithNativeResult()` must keep a close nested inside the call. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). Applies to the bundled database stores and their subclasses. No migration and no new setting.

- **A signal whose name differs in case from its wait is read back under the wait's name (#665).** On MySQL, whose default collation ignores case, a signal named `gate` closes a wait opened as `Gate`, but its payload and outcome were published only under `gate`. `waitOutcome('Gate')` and `signalPayload('Gate')` returned `null`, and a declared `#[DurableWait('Gate')]` was opened a second time at the next step, so the run waited again for a signal it had already taken. The payload and outcome are now published under the wait's name and also under the signal's own spelling, so a read with either works. Which waits a signal closes is unchanged on every database; Postgres and SQLite compare names exactly, as before. A custom `DurableRunStore` gets the fix when its `waits()` returns each wait's `name` and the `signal_id` of the signal that closed it; otherwise the signal is published under its own name only, as before. No migration and no new setting.

- **A run that has completed, failed or been cancelled keeps its finished history (#744).** `wait()` on such a run set its database run history back to `waiting`, so status queries and `swarm:prune` treated a finished run as open, and a later child outcome or cancel did not set it back. A status write the history store makes without an execution token, which is how `wait()`, pause, resume and a run's other status changes publish, now writes nothing once the stored status is `completed`, `failed` or `cancelled`, decided in the same UPDATE, so a cancel nested inside that write is not overwritten either. The run keeps its ended status and finish time. A reused run ID still starts a new run, unless it belongs to a durable run (#748). A subclass of `DatabaseRunHistoryStore` that overrides `update()` or `syncDurableState()` must keep the check; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). Histories reopened before upgrading are not repaired. The cache history store is unchanged. No migration and no new setting.

- **A queued continuation's lease and a preflight failure no longer overwrite a run that was cancelled or failed during the write (#745).** Both read the run history under a lock and then wrote it by run ID alone, so a cancel made on the same database connection between the read and the write (from a query listener, a `beforeExecuting` hook or a model hook) was written over. The continuation of a queued hierarchical run could take its lease over the cancel: the fresh lease set the history back to `running`, and a crash-recovery reclaim gave the cancelled history a new lease, and either way the continuation ran. A preflight failure turned the cancel into a `failed` run and armed its `catch` callbacks. Each now decides in its own write: the fresh lease is taken only while the history is still `waiting`, a reclaim only while the row still has the status, execution token and lease it read, and a preflight failure is written only to an open history or as a new one. The write that loses changes nothing, the continuation does not run, and `catch` is not armed for the losing failure. A rejected preflight attempt can still dispatch `SwarmFailed`. A lease that expired less than a second ago is still reclaimed. A subclass of `DatabaseRunHistoryStore` that overrides `acquireQueuedRunContinuationLease()` or `recordPreflightFailure()` must keep the condition in its write; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). The cache history store is unchanged. No migration and no new setting.

- **A child's outcome delivered while its parent fails or is cancelled no longer leaves the parent's history unfinished (#737).** When a child swarm's outcome was delivered inside the transaction that fails or cancels its parent, on the same database connection (from a query listener, a `beforeExecuting` hook or a model hook), the parent's history was left `failed` or `cancelled` with no finish time. A failure also kept no error, and its `catch` callbacks were never armed, so they were never delivered. The child's outcome is now kept, the history records the failure or cancellation, the error and when the run ended, and `catch` is armed for a failure. A subclass of `DatabaseRunHistoryStore` that replaces `syncDurableState()` must do the same; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). Histories already left this way are not repaired. The cache history store is unchanged. No migration and no new setting.

- **A signal, wait timeout or child outcome delivered late in another write of the same run is kept in the run's history (#735).** The stored context already kept one that your code delivered inside another write of the run, in the same database transaction (from a `DB::listen` callback, a `beforeExecuting` hook or a model hook). When it came after that writer had saved the context, or inside its write of the history, the history was written without it, and could stay `waiting` or `running` for a run that the close had released. A child's outcome delivered while its parent completed, failed or was cancelled could be missing from the parent's history for good. The history now holds both changes and its status follows the run, including when the writer is opening a wait, a pause, a resume or a step's start. Each is tested on SQLite, MySQL and PostgreSQL. Two cases stay as before: a close delivered inside the write that holds a step's retry for an open wait can be missing from the history, and the history of a run waiting at its parallel branches says `running`. **The history of a paused run now says `paused` when a wait is opened or a child dispatched on it**, where it said `waiting`; resuming sets it to `waiting`. A close that lands after the writer's last query, or through a second database connection, is still missing from the history until the run's next durable write, and for good if the run has ended. Each durable write of the history is followed by a few extra row reads. A subclass of `DatabaseRunHistoryStore` that replaces `syncDurableState()` must call the new check; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). Finished histories are not repaired. The cache history store is unchanged. No migration and no new setting.

- **A run started under a durable run's ID no longer changes that durable run (#748).** `prompt()`, `run()`, `stream()`, `broadcast()` and `broadcastNow()` given a `RunContext` whose run ID belonged to a durable run ran the swarm and wrote over that run's history, stored context and callbacks. A live durable run was marked `completed` and its `then()` callbacks were armed. An ended one was rewritten as `completed`, undoing #744. An input guardrail block on any entry point, including `queue()`, `broadcastOnQueue()` and `dispatchDurable()`, marked a live durable run `failed` and armed its `catch()` callbacks. A queued `InvokeSwarm` or `BroadcastSwarm` job handled under such an ID did the same. These calls and jobs now throw the new `DurableRunIdInUseException` before any agent runs or anything is written, and the durable run is left as it was. The check comes before the call's own validation, so a colliding ID always gets this exception. A `dispatchDurable()` rejected by an input guardrail under a durable run's ID still throws `GuardrailViolation` and still dispatches `SwarmFailed` and the `run.failed` audit, but no longer writes that run's history. `dispatchDurable()` with valid input under an existing ID is still refused by the durable row, as before. A run ID used only by non-durable runs can still be reused, and a multi-worker queued hierarchical run's own durable record does not refuse its redelivered job. **A queued invoke job with valid input that collides now fails instead of doing nothing**; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-run-id-that-belongs-to-a-durable-run-is-refused-748). The check reads the bundled `DatabaseDurableRunStore`, with one indexed query per call given a `RunContext`. A process whose global, history and context drivers are all `cache` makes no query. No migration and no new setting.

- **A wait closed inside another close of the same run no longer leaves the run stuck waiting (#729).** A signal, wait timeout or child outcome closes its wait and then, in the store, describes the run from its open waits. If code in the same database transaction (a query listener or a database hook) closed the run's last other open wait right after that read, the run was left `waiting` with no open wait and an `open_wait_count` of 0 (or `NULL`), and no closer, queued step or `swarm:recover` sweep ever moved it again. That inner close now stands: the run moves on, both outcomes are kept, and the next step runs once. The step's job can be queued twice, once by each close; the second finds the step already taken and does nothing. With another wait still open the run keeps waiting on it, as before. Runs already stuck this way are not released by the upgrade; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). Applies to the bundled database store and its subclasses, except one that replaces `syncRunWaitSummary()`: its own last write of the run must check the run row as it is then, as the bundled store's now does. No migration and no new setting.

- **The relay runs a step on a `deferred` queue connection in its own cycle (#705).** A durable step, branch or queued hierarchical resume routed to a `deferred` connection (or an alias of that driver, or a failover chain that reaches one) is now run inside the relay's drain, apart from the application's other `defer()` callbacks, which stay pending, and its outbox row is deleted after the job has run. Previously the relay deleted the row after registering the callback. The job usually ran only at successful command completion: at daemon exit, never after a failing one-shot run, and not at all if the process was killed. If the installed `DeferredCallbackCollection` cannot be isolated safely, the relay stops the batch without running the job's deferred callback and throws the new public `DeferredIsolationUnsupportedException`, which identifies the accepting queue connection when the push exposes it; the run drains the audit and callback lanes before it fails, and the rows are reclaimed after the reservation timeout. The relay and `swarm:health` now read stored queue connection names as Laravel reads them (`''` and `'0'` store no name, `'null'` is the null driver, and an already-connected name is used after its configuration is removed), so such rows are delivered instead of deleted as unknown. On MySQL, MariaDB, PostgreSQL and SQLite, `swarm:health` groups stored connection names in the database. Other drivers retain the per-row scan. With `swarm.durable.eager_dispatch` on, steps and branches on `deferred` now wait for `swarm:relay` (see Changed). The `background` driver is unchanged in this release: a relay push still starts its process at command end and eager pushes stay eager (#738). A `dispatchEntry()` override or a `dispatch*` double that intercepted relay pushes must change (see Changed and [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#the-relay-runs-deferred-steps-in-its-own-cycle-705)). No migration and no new setting.

- **The signed webhook's timestamp window follows the framework clock (#484).** The signed driver compared `X-Swarm-Timestamp` with the system clock, which `Carbon::setTestNow()`, `freezeTime()` and `travel()` cannot move. A test that moved the clock and signed with `now()->timestamp`, as [Durable Webhooks](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-webhooks.md#testing) recommends, was refused with 401 once the test clock was more than `swarm.durable.webhooks.auth.tolerance_seconds` from the real one. The window is now measured from `now()`. Behavior is unchanged with the default application clock. A test that moves the clock more than `tolerance_seconds` from the real one but signs with PHP's `time()` is now refused instead, and should sign with `now()->timestamp`. The signing scheme, the 300-second default and the routes are unchanged. No migration and no new setting.

- **`recover()` inside your own transaction rethrows a wait-timeout close whose savepoint can no longer be rolled back, as after a MySQL deadlock, instead of carrying on (#670).** When `recover()` runs inside your application's database transaction and closing a timed-out wait fails and the close's own savepoint can no longer be rolled back (after a MySQL deadlock, because the database has already ended your transaction), recovery now stops and rethrows that failure. After a MySQL deadlock, MySQL has already rolled your whole transaction back. Before, recovery logged the failure and continued, so later waits could be written after MySQL had rolled back the application's writes. If the application then tried to commit, the commit failed because the transaction had already ended. Recovery now stops before the next wait and rethrows the exception it received. For an InnoDB deadlock during the nested close, Laravel raises `DeadlockException`. If the exception reaches the outermost `DB::transaction()` callback, Laravel retries that callback when it recognizes a concurrency error and attempts remain. This includes a recognized lock-wait timeout that ended the transaction. A nested `DB::transaction()` passes a concurrency error outward even if that nested call has attempts remaining. One warning is logged for the failed close: the "laravel-swarm: could not roll a failed durable wait timeout back to its savepoint" warning, naming the run and the wait, with new closing text and the close's own error as `cause_exception` and `cause_message`. The "skipping a timed-out durable wait" warning is no longer logged in this case. A failure after which the close's own savepoint still rolls back is logged and skipped, as before: a lock-wait timeout under MySQL's default `innodb_rollback_on_timeout=OFF`, and a deadlock on Postgres (where rolling back to the savepoint keeps your transaction usable). Outside a transaction, a close that still fails after its retries (#662) is logged and skipped, as before. On a retry, events already dispatched and jobs already pushed or run in the failed attempt can happen again. A duplicate step job normally returns when the step has advanced or another worker holds its lease. If a step ran inside the failed transaction, for example on the `sync` queue, rollback undoes its database checkpoint. The step can then run again and repeat external effects. A job deferred until commit does not run from the rolled-back attempt. Make a listener of your own on `SwarmWaitTimedOut` idempotent. The join steps earlier in the sweep are covered by #739, below. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). No migration and no new setting.

- **`recover()` inside your own transaction also stops when repairing, releasing or failing a waiting join loses that transaction (#739).** Before, recovery logged a MySQL deadlock in those steps and went on: your transaction and its writes were already gone, and each later join, dispatch and wait was committed on its own. Your `DB::transaction()` never saw the deadlock, so it did not retry. Recovery now logs one warning, starts nothing after that step and rethrows the failure it received; your retry does the work once. This is decided by whether the database has ended your transaction, not by the kind of error: a failure that leaves it open, such as a lock-wait timeout under MySQL's default setting, is logged and skipped as before, and outside a transaction nothing changes. A Postgres deadlock leaves it open too, but in a step without its own savepoint it leaves the transaction aborted, and recovery's next query then fails with SQLSTATE 25P02, as before. If a listener or logger on the same connection hid the failure, recovery stops after that step with a `SwarmException`, which Laravel does not retry automatically. A `SwarmFailed` event dispatched before the transaction was lost, and `SwarmChildFailed` when that run is a child swarm, are dispatched again by the retry, as the next sweep did before; make your listeners on them idempotent. Not checked on SQL Server. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). No migration and no new setting.

- **A stream whose replay write fails no longer crashes PHP when an internal function such as `iterator_to_array()` consumes it (#751).** With the `fail` policy, or with `continue` when the cleanup also fails, the response rethrew the error with the runner's generator still suspended, and PHP 8.5.14 on Linux could end the process with a segmentation fault instead of delivering the exception (php/php-src#25929). The response now releases that generator before the error leaves it. The error, the replay failure event and the order of your callbacks are unchanged.

- **The relay deletes an outbox row only when the row itself is invalid (#741).** An `UnexpectedValueException` thrown by anything else while `swarm:relay` delivered a valid row made the relay treat the row as corrupt and delete it, so the step was lost unless `swarm:recover` queued it again. The source could be a job run inline on a `sync` connection, a queue listener, a payload hook or the queue driver. The row is now kept and can be claimed again once its reservation is stale (`swarm.durable.relay.reservation_timeout_seconds`), as after any other exception. A row with an unknown `dispatch_type` or `queue_connection`, or a malformed or missing payload field, is still reported and deleted.

- **A queued hierarchical run whose first fan-out was not saved is recovered instead of failed (#756).** When the worker of a `multi_worker` queued hierarchical run died, or lost its lease, while the run's first parallel group was being saved, `swarm:recover` failed the run. It now replays the stored route plan up to that group: the coordinator is not called again, the workers before the group run again, and a fan-out that was saved is never replayed. Usage, the step count and one-shot messages end as they do on an uninterrupted run. An ordinary error that rolls the fan-out back still fails the run with that error. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-queued-hierarchical-run-is-recovered-when-its-first-fan-out-was-not-saved-756).

- **A wait, signal, timeout or child swarm that lands inside a queued hierarchical fan-out is saved with it (#740).** When your code opened a wait, closed one or dispatched a child on a `multi_worker` queued hierarchical run from inside the database transaction that saves its parallel group (a query listener, a database hook or a model hook), that write released the lease the fan-out still needed. The fan-out was rolled back, a signal already answered as accepted was lost with it, and nothing was logged. Both are now saved. **A wait or child swarm opened before such a run's first parallel group is saved is now refused with a `SwarmException`**, before anything is written; it used to leave the run stuck. **A worker of a queued run that loses the run's lease, and a fan-out that fails, now log a warning.** A wait opened and a signal accepted inside a fan-out are still lost if that fan-out then rolls back or its worker dies: the wait must be opened again before the signal is sent again. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300). Applies to the bundled database store and its subclasses. No migration and no new setting.

- **A signal, wait timeout or child outcome is retried when it deadlocks with a step entering a declared wait on MySQL (#662).** When a step saved its result and opened its `#[DurableWait]` wait while another wait of the same run was being closed, MySQL rolled the close back: `signal()` threw a deadlock error (SQLSTATE 40001), and a timeout or child outcome stayed undelivered until a later `swarm:recover` sweep. Two signals sent at once to different waits of one run could also deadlock on MySQL. The close is now tried up to three times, as `wait()` and step checkpoints already are, and a failed attempt's database writes are rolled back first. This applies to any concurrency error Laravel recognizes, lock-wait timeouts included. Inside your own database transaction the close still gets one attempt; what `recover()` does when it fails there is described under #670. A listener of yours that runs inside the close runs again on each attempt. See [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-signal-wait-timeout-or-child-outcome-is-retried-after-a-deadlock-662).

### Added

- **A parent can require a child swarm (#716).** Add `'required' => true` to an entry of `durableChildSwarms()`, or pass `required: true` to `DurableSwarmManager::dispatchChildSwarm()`. If that child fails or is cancelled, the parent fails with the new `RequiredChildSwarmFailedException`, which names the child, and runs no later step. It does not wait for anything else it was waiting on, and `swarm:recover` fails it if the job that should have was lost. A parent whose last step dispatches a required child saves that step and waits for the child, then completes with the result it already had, or fails if the child fails or is cancelled (#638). Off by default: without the mark a parent continues after a failed child, as before, and its next agent is not told. Needs the bundled database store; a queued hierarchical parent cannot require a child. A subclass of `DurableSwarmManager` that overrides `dispatchChildSwarm()` must add the new last parameter, `bool $required = false`. See [Requiring a child swarm](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-child-swarms.md#requiring-a-child-swarm).

- **`swarm.durable.child_swarms.retain_input` (`SWARM_DURABLE_RETAIN_CHILD_INPUT`, default `true`) (#455).** Controls whether a child swarm's input is kept for recovery, separately from `swarm.capture.inputs`. Turn it off to store no copy; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300).

### Changed

- **Deploy procedure: v0.30.0 has a migration (#455).** Stop the workers, the `swarm:recover` schedule and `swarm:relay`, run `php artisan migrate`, then start only the new version: durable runs refuse to start without the new column. Follow [Order of the upgrade](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#order-of-the-upgrade).

- **BREAKING: an open wait with no timeout now holds a durable run at its next checkpoint (#658).** The run used to go on past it. Close such a wait, or give it a timeout. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-run-waits-at-its-checkpoint-while-a-wait-is-open-658).

- **BREAKING: a run whose last step opens an ordinary wait or child completes at once (#638).** It used to stay `waiting` and repeat the step. It still waits for a required child (#716).

- **BREAKING: what a synchronous `SwarmStepCompleted` listener writes to `ContextStore` is overwritten when the step's checkpoint commits (#726).** It also reads the context from before the step. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-repeated-step-receives-its-original-input-726).

- **The first `swarm:recover` sweeps after upgrading can continue or fail old stuck runs (#717, #720).** Cancelling a parent now also dispatches `SwarmChildFailed` for its idle children. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-child-swarms-input-is-kept-for-recovery-455) for the query that lists stuck parents.

- **A paused durable run's history now says `paused` (#735).** See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-runs-history-keeps-a-nested-close-and-a-paused-runs-history-says-paused-735).

- **The supported databases are now stated: MySQL, MariaDB, PostgreSQL and SQLite.** Microsoft SQL Server is not supported. CI runs SQLite, MySQL 8 and PostgreSQL 16, not MariaDB.

- **BREAKING: the minimum `laravel/ai` is 1.3.0 (#722).** The requirement is now `^1.3.0`, up from `^1.0`. Two published advisories (`PKSA-vfs7-5xz6-7srf` and `PKSA-q4kk-fdbg-szk2`) cover releases through 1.2.3, and Composer's default advisory policy refuses to install them. If your lock is below 1.3.0, run `composer update laravel/ai builtbyberry/laravel-swarm`. Coming from before 1.3, provider default models are newer, and files attached by URL are refused on private addresses or above 100 MB when your application downloads them; see [`laravel/ai` 1.3.0 is now the minimum](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#laravelai-130-is-now-the-minimum).

- **BREAKING: a run started under a durable run's ID now throws `DurableRunIdInUseException` (#748).** `prompt()`, `run()`, `stream()`, `broadcast()`, `broadcastNow()`, `queue()` and `broadcastOnQueue()` throw it when given a `RunContext` whose run ID belongs to a durable run, live or ended, where most of these calls used to run and write over it. A queued job handled under such an ID fails. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-run-id-that-belongs-to-a-durable-run-is-refused-748).

- **BREAKING: opening a wait or dispatching a child too early on a `multi_worker` queued hierarchical run now throws a `SwarmException` (#740).** This applies before the run's first parallel group is saved. It used to leave the run stuck. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-wait-opened-too-early-on-a-queued-hierarchical-run-is-refused-740).

- **BREAKING: with `swarm.durable.eager_dispatch` on, steps and branches on a `deferred` connection now wait for `swarm:relay` (#705).** They are no longer pushed when their transaction commits, so the relay's cadence governs their delivery. There is no setting to restore the eager push. It registered a process-local callback whose execution depended on a later Laravel flush. If the process exited before an eligible flush, the callback was lost. For sub-minute delivery there, run `swarm:relay --daemon` or move durable steps to a worker-backed connection. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#the-relay-runs-deferred-steps-in-its-own-cycle-705).

- **BREAKING: a subclass of the internal `DatabaseDurableOutbox` that overrides `dispatchEntry()`, or a `DurableJobDispatcher` double that intercepts relay delivery through `dispatch*`, must change (#705).** The protected `dispatchEntry()` signature changed, so an override with the old one fails when the class loads, and the relay now calls `pushStep()`, `pushBranch()` and `pushQueuedResumeById()`, so a double that overrides only `dispatch*` no longer sees relay pushes. Other subclasses need no edit. See [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#the-relay-runs-deferred-steps-in-its-own-cycle-705).

- **BREAKING: an `UnexpectedValueException` thrown while the relay delivers a valid row is now a failed dispatch, not a skipped row (#741).** The row counts as `failed` instead of `skipped`, and a single-batch `swarm:relay` that meets it exits 1 and records `transient_failure`, where it exited 0. If a queue listener, a payload hook or the queue driver keeps throwing, the row is delivered again after each reservation timeout until that is fixed. A step whose agent throws is not redelivered this way: it fails, or follows its retry policy, as before. See [Timeouts And Database Requirements](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md#timeouts-and-database-requirements). An invalid row is now reported as the internal `InvalidOutboxEntryException`, a subclass of `UnexpectedValueException`, so an error filter or test that matches the exact class must be updated. A subclass of the internal `DatabaseDurableOutbox` that throws a plain `UnexpectedValueException` to discard a row must throw the new class; see [Upgrading to v0.30.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0300).

- **CI: the coverage gate's memory no longer grows with the number of tests.** `composer test:coverage:ci` sets `SWARM_COVERAGE_COMPACT=1`, so each parallel worker reports whether a line was covered, not which tests covered it. The merging process peaks at about 290 MB instead of more than 1 GB, with the same coverage for every file and the same 80% floor. Mutation testing and `composer test:coverage` keep the full data. Two architecture tests now check that runners do not use facades and that `src/Contracts` holds only interfaces. Test tooling only; no package behavior changes.

## v0.29.0 - 2026-12-11

Durable real-time dispatch and relay cost — with the opt-in `swarm.durable.eager_dispatch` on an asynchronous queue, a durable step reaches the queue the moment it commits instead of waiting for the next swarm:relay tick, with the relay as the fallback, and a relay drain can cost less. The minimum Laravel is now 13.46.0 (#703). Tool input and the `FinalAgent` native chat answer can stream live (both opt-in), durable per-node streaming can batch its writes, and on `laravel/ai` 1.4 a failing native tool of an agent Swarm invokes propagates again by default, as on earlier versions; the new `recover` policy opts out. On database persistence the upgrade needs a drained cutover; see [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#upgrading-to-v0290).

### Added

- **Explicit `0.28-to-0.29` upgrade-assistant recipe (#694).** It targets core
  0.29.0, keeps `laravel/ai ^1.0` with a 1.0.0 minimum, and targets Pulse 0.3.0,
  Filament 0.5.0, MCP 0.4.0 and memory-vector 0.4.0, the companion releases that
  add `^0.29` support and ship with this release. It blocks a lock below Laravel
  13.46.0 (or, with no `laravel/framework` locked, an `illuminate/concurrency`
  below it), which Composer would refuse, before any manifest edit. Stable 0.28.x is
  the supported source; 0.29.x gets verification advice only. Select it with
  `--recipe=0.28-to-0.29` on the standalone `bin/swarm-upgrade` from the v0.29.0
  source (an installed 0.28.x `swarm:upgrade` does not have it), or on
  `swarm:upgrade` once 0.29 is installed; the default recipe is unchanged. See the
  [upgrade-assistant guide](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md#swarm-v029-recipe).

- **Opt-in: tool input streams live as it is written (#651).** With `laravel/ai`
  v1.4.2 and later, a provider stream reports a tool call's input while the model
  writes it. New `swarm.streaming.tool_input.enabled` key
  (`SWARM_STREAMING_TOOL_INPUT`, default `false`): off, Swarm skips those events,
  so streams, replay, broadcasts and context-growth event counts are exactly as
  before. On, Swarm streams it as `swarm_tool_input_start`,
  `swarm_tool_input_delta` (one fragment of the arguments text) and
  `swarm_tool_input_error` (a call whose input never completed, such as one the
  token limit cut off; its tool is not executed), through every streaming path,
  persisted replay and broadcasting, which makes a cut-off tool call visible. Fragments and partial input follow output
  capture: kept under Full (including the partial arguments of a tool that never
  ran), `null` with `payload_status` `redacted` / `omitted` otherwise. The
  `FinalAgent` native chat projection sends them as standard frames (Vercel
  `tool-input-start` / `tool-input-delta` / `tool-input-error`; AG-UI
  `TOOL_CALL_START` / `TOOL_CALL_ARGS`, and `TOOL_CALL_END` with an error
  `TOOL_CALL_RESULT` for a cut-off call), or as custom frames when withheld or
  when the installed `laravel/ai` predates them; the `Workflow` projection
  carries them as `tool_input_*` workflow progress. With it on, each fragment is
  one more streamed event: it counts toward `swarm.context_growth` event budgets
  and is one more replay row and broadcast. Durable stream batching holds tool-input deltas
  like text deltas, and `#[WithoutBroadcasting(SwarmToolInputDelta::class)]`
  keeps them off a broadcast channel. Older `laravel/ai` versions emit none of
  these events and nothing changes there. See
  [Tool input as it is written](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#tool-input-as-it-is-written).

- **Opt-in live answers for the `FinalAgent` native chat projection (#651).**
  New `swarm.streaming.native_protocols.final_agent_live` key
  (`SWARM_NATIVE_CHAT_PROTOCOLS_FINAL_AGENT_LIVE`, default `false`, so nothing
  changes until you set it). With it on, a live sequential stream's final step
  (its text and tool calls, plus its tool input when
  `swarm.streaming.tool_input.enabled` is also on) reaches a Vercel or AG-UI client as the
  model produces them, in order, instead of all at once when the workflow
  succeeds. It applies only when no step or output guardrail can still reject
  that content: a configured step or output guardrail, a swarm implementing
  `DefinesGuardrails` or a child run that inherits its parent's guardrails keeps
  the answer buffered, as do persisted and in-memory replay. Frames already sent
  cannot be withdrawn, so a failure after them ends the stream with the protocol
  error terminal. `swarm_step_start` gains `live_final_step: true` on that step
  only, and a step that begins after it ends the projection with the new
  `swarm_final_step_not_final` reason. See
  [Vercel and AG-UI protocol projection](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-chat-protocols.md#choose-a-projection).

- **Eager durable dispatch on commit.** New `swarm.durable.eager_dispatch` key
  (`SWARM_DURABLE_EAGER_DISPATCH`, default `false`). With it on, the next durable
  step or branch job, and each `queue()` `multi_worker` hierarchical branch job,
  is pushed as soon as the swarm transaction that wrote its outbox row commits,
  instead of waiting for the next `swarm:relay` run. The job deletes its own
  outbox row once it holds its lease, so the relay never pushes it a second time;
  a lost push is recovered by the relay's existing stale-reclaim after
  `swarm.durable.relay.reservation_timeout_seconds`, and a duplicate push is a
  no-op. Keep `swarm:relay` scheduled `everyMinute()` as the recovery sweep
  rather than shortening its interval for latency. When a step enters a declared
  wait or dispatches a child swarm, the next step is not pushed until the wait or
  child releases it. The queued hierarchical resume job stays relay-driven, so
  `queue()` `multi_worker` runs still wait up to one relay interval at the join.
  Nothing is pushed eagerly on the `sync` queue driver. With the flag off,
  dispatch is exactly as before for the bundled outbox (a custom `DurableOutbox`
  must be updated either way; see Changed). Rolling back is safe: jobs queued by
  the new code that run under the old code simply never delete their row, and
  the relay reclaims it after the reservation timeout and dispatches a duplicate
  that does nothing. No data is lost and there is no schema change. See
  [Durable Eager Dispatch](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/configuration.md#durable-eager-dispatch).

- **Durable branch fan-out cap.** New `swarm.durable.parallel.max_concurrent_branches`
  key (`SWARM_DURABLE_PARALLEL_MAX_CONCURRENT_BRANCHES`, default `null` =
  unlimited, so nothing changes until you set it). With it set to `N`, a
  step-durable hierarchical parallel node dispatches its first `N` branches and
  holds the rest as outbox rows; each time a branch finishes, one held branch is
  released into its slot, so at most `N` branches of the fan-out are admitted and
  unfinished at once. The cap is per fan-out, not global: concurrent runs each get
  their own `N`, so a limit across all runs still comes from branch-queue workers or
  queue rate limiting. Every branch is still recorded at the fan-out and the join
  waits for all of them; failure policies are unchanged; held branches are never
  released by the clock, and no stray or duplicate job can run one. Works on the
  relay and eager-dispatch paths. `swarm:recover` also releases held branches a
  crashed worker left behind, and `swarm:health --durable` gains a **Held
  branches** line; held rows no longer count as relay backlog. Requires the
  bundled database run store and outbox on one connection, and rejects any other
  pairing — or a value that is not a positive integer — when a durable run
  starts. Set it only after every worker and `swarm:recover` run this version;
  before rolling back, set it to `null` and run `swarm:recover` until no branches
  are held. Top-level parallel, `queue()` `multi_worker` and the streaming branch
  cap are unaffected. No schema change. See
  [Capping branch fan-out](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md#capping-branch-fan-out).

- **`swarm:relay --daemon`: one long-lived relay process.** Instead of a
  framework boot per scheduled tick, the relay can run as one process under a
  supervisor, in the style of `queue:work`. Each cycle drains every selected
  lane once, each under its own lane lease taken for that lane's batch and
  released before any sleep; a lane another relay holds is skipped for that
  cycle only. Between cycles it sleeps `swarm.durable.relay.daemon.min_sleep_ms`
  (default 100) after moving durable or callback rows, and otherwise backs off by
  `backoff_multiplier` (2) up to `max_sleep_ms` (3000), all new config keys.
  `SIGTERM`/`SIGINT` let the current cycle finish and exit 0; `queue:restart`
  (read from the default cache store, as `queue:work` does) and the new
  `--max-time` and `--memory` options also stop it with exit 0, so the
  supervisor must restart it on any exit (`autorestart=true`). It exits non-zero
  only on genuine failure: invalid options or configuration, an exception from a
  drain (audited as `status: error`), or a failure reading the `queue:restart`
  key (not audited). Requires `pcntl`, and cannot be combined with
  `--drain-until-empty`. In daemon mode `command.relay` is emitted once per cycle
  that moved or failed durable or callback rows or found a lane held; idle and
  audit-only cycles emit nothing, so a failing audit sink cannot keep the daemon
  replaying its own evidence. Scheduled relays are unchanged. See
  [Daemon relay](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#daemon-relay).

- **Relay operability: maintenance mode, lifecycle evidence, lease release and
  lease warnings (#675).** `swarm:relay --daemon` now pauses while the
  application is in maintenance mode, as `queue:work` does: it drains nothing and
  takes no lane lease until the application is up, and still stops on a signal,
  `queue:restart`, `--max-time` and `--memory`; `--force` keeps it draining. The
  daemon records its own lifecycle as the new `command.relay_daemon` audit
  category (`started`, `paused`, `resumed`, `stopped` with its `reason`). New
  `swarm:relay --release-lease=<lane>` releases one lane's command overlap lease
  left behind by a relay killed mid-batch, instead of a tinker call; it asks
  first unless `--force`, drains nothing, and records the new
  `command.relay_lease_release` category. Every relay now warns when a lane's
  drain batch took more than half its lease, and when it outlived it. New opt-in
  `swarm.durable.relay.skip_idle_run_evidence`
  (`SWARM_DURABLE_RELAY_SKIP_IDLE_RUN_EVIDENCE`, default `false`) makes scheduled
  and one-shot runs follow the daemon's evidence rule, so a failing audit sink
  under `failure_policy=queue` stops collecting one `command.relay` row per run;
  off, every run still emits one event. Audit sinks that filter by category
  should expect the two new categories. See
  [Daemon relay](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#daemon-relay).

- **Batched causal-log writes for durable per-node streaming.** New
  `swarm.durable.stream_batching` keys: `enabled`
  (`SWARM_DURABLE_STREAM_BATCHING`, default `false`), `max_events` (50, capped at
  100), `max_bytes` (256 KiB) and `max_age_ms` (250). With it on, a
  `#[DurableStreaming]` node writes its text and reasoning deltas to
  `swarm_stream_events` as one multi-row `INSERT` per batch instead of one per
  event. This is a way to cut the write load other than turning
  `swarm.durable.streaming_enabled` off. A node's first event and every event
  that is not a delta are still written at once, carrying any deltas held before
  them. Everything a node emitted is written before its seal barrier. The age
  limit is checked as events arrive, not by a timer, so while a provider is
  silent mid-text, a reader can trail it by up to one held batch until its next
  event. A failing attempt drops the deltas it still holds, as a crashed worker
  would, and what it already wrote is retracted on resume as before. With the
  flag off, every event is its own `INSERT`, as before. No schema change; seal
  barriers, compaction and the cold archive are unchanged. See
  [Batched causal-log writes](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md#batched-causal-log-writes).

- **`Contracts\AcceptsDurableSignals`, an optional durable store capability
  (#611).** A store that implements it records a signal in the transaction that
  accepts it (`acceptSignal()`) and answers a repeated idempotency key without a
  lock (`signalForIdempotencyKey()`). `DatabaseDurableRunStore` implements it; a
  custom or decorating store that does not keeps the earlier behaviour. See the
  fix below and
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-wait-closing-while-its-run-fans-out).

- **`Contracts\ReleasesWaitingRunForFailure`, an optional durable store
  capability (#616).** Whether a `fail_run` branch failure fails its parent at
  once while the parent has an open wait now depends on this contract, not on
  the store being `DatabaseDurableRunStore`. A store that implements it moves
  the waiting parent to `pending` whatever waits are open
  (`releaseWaitingRunForFailure()`), so the failure is recorded at once.
  `DatabaseDurableRunStore` implements it, so nothing changes for the bundled
  store. A custom or decorating store without it keeps the fallback: the parent
  is not failed while a wait is open, and a later `swarm:recover` sweep fails
  it once its waits have closed. See
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-branch-join-waits-for-open-waits).

- **`swarm.native_tool_failure_policy` chooses what a failing native tool does to
  a swarm run (#634).** `propagate` (the default,
  `SWARM_NATIVE_TOOL_FAILURE_POLICY`) keeps Swarm's documented contract on every
  supported `laravel/ai` version: the tool handler's own exception surfaces at
  the agent-execution boundary and the run fails. `recover` defers to
  `laravel/ai`, which from v1.4.0 reports the failure and hands it to the model
  as a failed tool result so the agent can carry on; on `laravel/ai` 1.0–1.3
  there is no such recovery upstream, so `recover` behaves as `propagate` there.
  An unrecognised value falls back to `propagate`, and `swarm:health` reports
  the effective policy so the fallback is visible. The policy covers swarm runs
  only — agents your application prompts
  directly keep `laravel/ai`'s own behaviour. See
  [Error Handling](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/error-handling.md#native-tool-failures).

### Changed

- **`swarm:health --durable` reports eager dispatch, and the relay hints cover a daemon (#674).**
  A new `Eager dispatch` note row says whether `swarm.durable.eager_dispatch` is on, off,
  or inactive because the durable queue connection uses the `sync` driver. The
  `Relay scheduling` note now matches that mode: with eager dispatch off, durable execution
  advances only through the relay; with it on, the relay is still required to reclaim lost
  pushes and drive queued hierarchical resume jobs. In both cases it can run every minute
  on a schedule or as one long-lived `swarm:relay --daemon`. The warnings in `swarm:health`
  (outbox relay, audit outbox staleness, callback delivery) and `swarm:recover` that asked
  "is swarm:relay scheduled?" now ask "is swarm:relay running (on a schedule, or as
  swarm:relay --daemon)?". Update any alert that matches the old text. Row names, statuses
  and exit codes are unchanged.

- **BREAKING: the minimum Laravel is 13.46.0 (#640, #671, #686, #703).** `illuminate/concurrency`
  now requires `^13.46.0`, up from `^13.0` with an effective floor of 13.16.
  Laravel 13.40.0 fixed the process driver's handling of stray worker output
  (`PKSA-yxbx-3c9s-cjt9`). Laravel fixed the empty array key validation bypass
  in 13.43.0 and numeric validation resource exhaustion in 13.44.1. The IP
  spoofing and distinct validation advisories were fixed in 13.45.0. Six more
  framework advisories reported on 2026-12-09 cover query operators, proxy
  prefixes, validation messages, Vite asset tags, and redirects. All six affect
  Laravel 13 releases below 13.46.0. Composer's default advisory policy therefore
  selects 13.46.0 as the lowest installable version. Run
  `composer update laravel/framework` first if your lock is below 13.46.0. See
  [Laravel 13.46.0 is now the minimum](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#laravel-13460-is-now-the-minimum).

- **Anthropic web-search citations follow `laravel/ai` 1.4.1 (#641).** Swarm
  reports the citations `laravel/ai` reports, and its projection is unchanged.
  `laravel/ai` v1.4.1 changed what it reports for Anthropic web search: `prompt()`
  no longer reports a search result the answer does not cite (1.0.0 and 1.4.0
  reported one carried under a `search_results` key), and a streamed turn reports
  a URL the answer cites more than once a single time instead of once per mention.
  Swarm does not rebuild citations from the search payload `laravel/ai` still
  keeps. The citation test that asserted the old `search_results` behaviour now
  asserts what holds on 1.0.0, 1.4.0 and 1.4.1, and gates only the streamed
  duplicate count on the installed version. See
  [Anthropic web-search citations](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#anthropic-web-search-citations-on-laravelai-141).

- **BREAKING (deploy procedure): v0.29.0 needs a drained cutover, not a rolling
  deploy (#656).** On database persistence, stop every process that creates or
  closes durable waits (web, console, queue workers, `swarm:recover`, application
  processes) and let their transactions finish, run `php artisan migrate`, then
  start only the new version. Do not run old and new versions side by side: a wait
  an older process creates after the `open_wait_count` backfill is not counted, and
  a newer close can then release the run past it. Where another entry in this
  release says to migrate and then replace workers, or describes a rolling deploy,
  the drained cutover wins. See
  [Required for every upgrade to v0.29.0](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#required-for-every-upgrade-to-v0290).

- **BREAKING: `resume()`, `wait()` and `signal()` on a durable run throw
  `SwarmException` in new cases.** `resume()` throws once its retries are spent, or
  inside an application transaction when its scan finds no open wait but the run's
  wait generation has changed since it was observed (an open wait it does find
  returns the run to `waiting`); the run stays paused and the message asks you to retry (#621). `wait()` throws, and
  persists no wait, in the released `pending` window after the run's branch join was
  released and before the next step starts (#614). On MySQL, `signal()` inside an
  application transaction that has already read throws when it would close the
  run's last visible wait and the transaction cannot see every wait created on the
  run (#635). See
  [Concurrent wait creation and resume](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#concurrent-wait-creation-and-resume),
  [Wait creation at branch joins](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#wait-creation-at-branch-joins) and
  [A wait closed inside an older application transaction](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-wait-closed-inside-an-older-application-transaction).

- **BREAKING (`RoutesDurableWaits` and `DispatchesChildSwarms` implementations)
  (#614, #621):** `durableWaits()` and `durableChildSwarms()` now run inside the
  step checkpoint transaction, under the run lock, and may run again when that
  transaction retries. They must be fast, deterministic and side-effect free. See
  [Concurrent wait creation and resume](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#concurrent-wait-creation-and-resume).

- **BREAKING (a durable step can run again) (#621):** a failure persisting a
  step's declared wait or child intent rolls back that step's checkpoint, so retry
  or recovery can run the completed agent step again and spend its provider tokens
  again. Side effects in that step must tolerate the repetition. See
  [Concurrent wait creation and resume](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#concurrent-wait-creation-and-resume).

- **BREAKING for custom `DurableOutbox` implementations.**
  `enqueueStep()` and `enqueueBranch()` now take a trailing
  `bool $directDispatch = false` and return the id of the row they write, and
  the contract gains `settle(int $entryId, ?string $runId = null): void`. This applies on upgrade
  whether or not `swarm.durable.eager_dispatch` is on: PHP rejects the old
  signatures when the class loads. The bundled `DatabaseDurableOutbox` is
  updated; code that only injects the contract is unaffected. A subclass of the
  internal `DatabaseDurableOutbox` that overrides `dispatchEntry()` or `insert()`
  must match their new signatures. See [UPGRADING.md](UPGRADING.md#custom-durableoutbox-implementations).
- **BREAKING for custom `DurableRunStore` implementations, and classes extending
  `DatabaseDurableRunStore`.** They have new rules to follow, or they keep the
  behaviour #600 fixes: `releaseWaitingRunForJoin()` refuses while the run has an open
  wait, `recoverableWaitingJoins()` excludes runs with an open wait, and closing
  a run's last wait leaves it `waiting` when it is at a branch boundary. A
  `fail_run` failure fails such a parent at once, open wait or not, only when
  the store implements `Contracts\ReleasesWaitingRunForFailure` (#616). See
  [UPGRADING.md](UPGRADING.md#a-branch-join-waits-for-open-waits).
- `DrainResult::$reclaimed` (and the `command.relay` audit event's
  `reclaimed_count`) now also counts eager-dispatch rows whose pushed job did not
  settle them before the reservation went stale, not only rows a relay claimed
  and abandoned. Those are also reported on their own as the new
  `DrainResult::$reclaimedDirect` and `direct_reclaimed_count`, so
  `reclaimed_count` minus `direct_reclaimed_count` stays the relay-health signal.
- **`swarm:relay` takes one overlap lease per lane instead of one for the whole
  command.** The durable lane (step, branch, queued_resume), the audit lane and
  the callback lane each have their own lease, held only while that lane drains
  a batch. Relays selecting different lanes now run side by side, so
  `swarm:relay --type=step --type=branch --type=queued_resume` and
  `swarm:relay --type=audit --type=callback` can be scheduled on separate
  cadences, and a slow audit or callback drain never holds up another relay's
  step dispatch. Two relays selecting the same lane still exclude each other.
  When another invocation holds a selected lane, that lane's remaining batches
  are skipped for the run, the other lanes still drain, the command warns and
  exits non-zero, and the `command.relay` audit event lists the lane in its new,
  always-present `contended_lanes` field; `skipped_overlap` now means every
  selected lane was held. During a rolling deploy an old relay (single lease)
  and a new relay (lane leases) may drain the same lane at once; the bundled
  database outboxes claim with `FOR UPDATE SKIP LOCKED` on MySQL and PostgreSQL,
  so they take disjoint batches under the existing at-least-once contract. No
  flag, config key or migration. See
  [Command overlap leases](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#command-overlap-leases).
- **A relay drain reads each run's context once, not once per outbox entry.**
  To pick the job class for an entry, the drain reads the run's context and,
  for a run with native input, its native-input row. It now does that once per
  run in each drain and reuses the result for the run's other entries, so a
  batch of N entries from M runs costs M context reads instead of N. Nothing is
  kept between drains: the next drain reads every run fresh, and a read that
  fails is not reused. This covers the step, branch and queued-resume lanes.
  No flag, config key, contract change or migration. If your tests bind a
  `DurableJobDispatcher` double and drain the database outbox (`swarm:relay`),
  the drain now dispatches through the copy `forDrain()` returns, not through
  the bound instance. A double that records calls in its own properties (or a
  Mockery mock of the class) should override or stub `forDrain()` to return
  itself, so the calls are recorded on the instance your test reads.
- **BREAKING for custom `ClaimsQueuedRunExecution` history stores (#610).** They
  have a new rule to follow: `acquireQueuedRunContinuationLease()` takes the lease, fresh or as a
  crash reclaim, only while the run's durable coordination row is `pending`
  (released to its join), and otherwise returns a non-acquired outcome without
  touching the history row. The bundled `DatabaseRunHistoryStore` reads the
  durable row with a lock before the history row. A custom store that does not
  check keeps letting a stray resume job run the continuation early. The
  protected `DatabaseRunHistoryStore::isQueueHierarchicalParallelRun()` is removed.
  See [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-queued-hierarchical-resume-runs-only-once-its-join-is-released).

- **A failing native tool still fails a swarm run on `laravel/ai` 1.4 (#634).**
  `laravel/ai` v1.4.0 (laravel/ai#1191, "Let agents recover from tool failures")
  stopped a throwing tool from ending the run: the exception is wrapped
  internally, reported, and returned to the model as
  `The tool call failed: <message>`. Left alone, a swarm whose native tool failed
  would have completed successfully with output the model produced after being
  told the tool failed, and the four native-capability tests the moving-dev lanes
  were pinned away from in #603 stayed red. Swarm now rethrows the handler's own
  exception from inside `InvokesTools::executeTool()`'s catch, where `ToolFailed`
  is dispatched before the wrap — the same program point where 1.0–1.3 failed —
  so the contract is unchanged on upgrade, the exception a caller sees is the
  tool's own rather than `laravel/ai`'s internal wrapper, and a sibling tool call
  in the same step does not run its side effect first. Those four tests now pass
  on `laravel/ai` 1.4.0 and 1.4.1 under the default policy. The rethrow is scoped to swarm
  runs, and `ToolFailed` is still dispatched to application listeners registered
  by exact name. One consequence is upstream's, not this change's: up to v1.4.0,
  `AgentTool` caught the **own run failure** of a sub-agent held directly as a
  tool of the swarm-invoked agent and returned `Agent failed: <message>`, so it
  never reached this policy; **v1.4.1 removed that catch**, which makes the
  child's exception an ordinary tool failure of that agent's own call, so
  `propagate` now fails the swarm run. Only the first level is affected: one
  `AgentTool` deeper, the failure carries the intermediate agent, which Swarm is
  not invoking, so upstream recovers it there and the run still completes. Swarm follows `laravel/ai` rather than
  re-creating the old degradation. A tool throwing *inside* a sub-agent is a
  different case and is unchanged: that `ToolFailed` carries the child agent,
  which Swarm is not invoking, so `laravel/ai` recovers it inside the child.
  For the preconditions under which propagation holds, and what
  `recover` changes for exception-message handling, audit evidence and durable
  retry, see
  [Error Handling](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/error-handling.md#native-tool-failures)
  and
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#native-tool-failures-on-laravelai-14).

### Fixed

- **The upgrade assistant and live parallel streaming follow the Laravel
  13.46.0 minimum (#679).** The upgrade assistant's Laravel framework check is
  now part of each recipe instead of fixed at 13.16. The three shipped recipes,
  for Swarm 0.26 to 0.28, still block a lock below 13.16, with the same message,
  so their reports and preview digests are unchanged. A future recipe must state
  its own minimum. Live parallel streaming no longer keeps the plain-JSON result
  path for Laravel releases that did not sign concurrency results: every
  supported release signs them, so a branch result is read only from a frame
  verified with that branch's key, and a branch without a key fails.

- **A durable streaming run's final node is sealed when the run completes
  (#678).** The last step completes the run instead of checkpointing it, and
  only checkpoints wrote a seal barrier, so the final node's streamed events, and
  every branch of a hierarchical fan-out whose join completes the run, stayed
  above every barrier: compaction never moved them to the cold archive and they
  sat in `swarm_stream_events` until the run's data TTL. Completion now writes the
  barrier in the same transaction that marks the durable run completed, under
  the same lease, so a worker that lost that lease writes none. This covers the
  queued `multi_worker` hierarchical profile too, whose join completed the run
  without a barrier; there the barrier is written with the durable coordination
  row's completion, which precedes the run history's own completion. Stream
  replay already leaves seal barriers out, so clients see no new event. A
  top-level `Topology::Parallel` run is unchanged: its branch events
  are still left unsealed, as documented. The durable execution guide now also
  documents two database limits of durable streaming: PostgreSQL's stream-event
  id sequence must keep `CACHE 1`, and a node attempt does not freeze its
  connection's session state, such as a tenant `search_path`. **`swarm_cold_archives`
  now grows with completed runs:** wherever `swarm:compact` is scheduled, those
  final-node and join-completing branch events reach `swarm_cold_archives` when the
  window that holds them graduates (a scheduled run picks a bounded number of runs
  and skips quarantined ones). Before, they stayed in `swarm_stream_events`, where
  `swarm:prune` could remove them after the run's data TTL. Cold rows have no `expires_at` and no history foreign key, and
  `swarm:prune` does not remove them, so they stay until your application deletes
  them. Give the cold archive an explicit retention policy; see
  [the retention horizon](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/operator-runbook-streaming-substrate.md#4-the-retention-horizon).

- **An eagerly pushed zero-delay retry runs once it is due on a worker whose
  clock is behind (#677).** With `swarm.durable.eager_dispatch` on, a step or
  branch retry with no backoff is pushed the moment it is scheduled, and its
  `next_retry_at` is the failing worker's clock. A worker running even a second
  behind refused the lease and the retry waited for the relay to reclaim its
  outbox row, a full `relay.reservation_timeout_seconds`. That job is now pushed
  again, delayed until the retry is due by the receiving worker's clock (one
  second when the lease attempt straddled the due second), so a retry never runs
  early. A retry due further off than the reservation timeout, a job already
  pushed again three times, and a lost push are still left to the relay.
  Nothing changes with the flag off, on the `sync` queue driver, or for
  relay-pushed jobs.

- **Concurrent outbox drains (#676).** After another relay reclaims a row,
  a late durable or audit drain preserves the newer reservation. A failed
  audit emit still counts toward the surviving row's attempt cap and the
  relay's failure total when it loses its claim. A failure to write one audit
  outcome is reported and the drain continues with the remaining rows.
  An earlier failed callback push also preserves the replacement job's claim. A durable job settling an entry with a run ID can delete only that
  run's entry. Delivery remains at least once when a reservation expires. The
  internal `DatabaseAuditOutbox` no longer has the protected `writeFailedGroup()`,
  `writeDeadLetterGroup()`, `logDeadLetter()` and `upsertBatch()` methods; a
  subclass that overrode them must move that logic, see
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#v0290-outbox-changes-676).

- **Closing several open waits of one name continues the run (#664).** A run can
  have more than one open wait with the same name. A signal recorded before it is
  accepted, a wait timeout, or a child outcome closes all of them at once (a timeout
  closes only those whose deadline has passed). Before, such a close returned
  `false`, so the closed waits were committed without the outcome being written to
  the run's context or history. The run was also not moved on, and when those were
  its last open waits it stayed `waiting` with nothing left to wait for.
  `releaseWaitWithSignal()`, `releaseTimedOutWait()` and `releaseWaitWithOutcome()`
  now return `true` for such a close and decide the run exactly as a single close
  does. Their callers write the outcome, and continue the run only when that close
  lets it go on: they queue the next step once when no open wait is left (a run that
  still holds a retry deadline ahead of it, #653, is queued by recovery once the
  deadline is due), or release a branch join once it is ready. A run with another wait still open keeps waiting,
  and a paused run stays paused until it is resumed. Signal
  acceptance through `acceptSignal()` still refuses a name with more than one open
  wait. See
  [Closing several waits of one name](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#closing-several-waits-of-one-name-664).

- **A child wait opened again after its child's outcome was delivered continues
  the parent when it closes (#664).** The child-outcome event is still announced
  only on the child's first committed delivery. As before, a delivery made by
  `recover()` inside your application's transaction announces the event before that
  transaction commits. If your application then rolls the transaction back, a later
  recovery delivers and announces it again. Before, the second delivery closed the wait and wrote the
  outcome, but queued no step and released no branch join, so the parent could be
  left waiting.

- **A wait timeout or child outcome delivered inside your application's own
  transaction takes its own savepoint, as a signal's acceptance does (#666).**
  When `recover()` runs inside a database transaction your application opened, or a
  child run finishes inside one (for example on the sync queue), and closing a
  timed-out wait or delivering the child's outcome fails part-way (for example a
  lock-wait timeout on the run's context), the closed wait, the run's move and the
  history are now undone together, so committing your transaction commits none of
  it. The wait stays open and a later recovery delivers it exactly once. A failed
  wait timeout is logged and skipped by `recover()`, which returns normally; a
  failed child outcome is thrown to the caller, as before. This is a safety net:
  Laravel 13.40 and later, which this package requires, already roll the inner
  transaction back in that case. The closers no longer rely on that, and the older
  handling, which rethrew without the rollback, is covered by an emulated test. If
  the savepoint itself cannot be rolled back (after a real deadlock the database has
  already ended the whole transaction), a warning names the run and the wait: do not
  commit that transaction.
- **A durable step's checkpoint takes the run row first, so it no longer deadlocks
  with a signal, wait timeout or child outcome closing a wait on the same run
  (#655).** The sequential checkpoint wrote the run's history row before its run row,
  and the hierarchical checkpoint (generated and static) wrote the history and context
  rows before it. A wait closer takes the run row, then the context and history rows
  it publishes to. With a wait open while the step still held its history lease, the
  two could each hold one row and wait for the other. MySQL rolled back the
  checkpoint (SQLSTATE 40001) and its automatic retry rolled back too, so the step
  job ended without its checkpoint. Postgres rolled back the closer (SQLSTATE
  40P01): `signal()` threw `deadlock detected`, and a wait timeout closed by
  `swarm:recover` was logged as `Deadlock detected` and left open. Both checkpoints now write the run row
  first, under the step's lease, then the context and history rows, so a closer
  arriving mid-checkpoint waits for the checkpoint to commit and publishes after it.
  One extra update of the run row per step checkpoint. No migration and no
  configuration. The fix holds once every step worker runs this version. A
  checkpoint that enters a declared `#[DurableWait]` boundary can still deadlock
  with a closer of another wait on MySQL; that is tracked separately (#662). See
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-wait-closing-while-its-run-fans-out).

- **A durable step that opens a wait and then fails is retried once, after the
  wait closes (#653).** A step that called `wait()` or dispatched a child swarm and
  then threw a retryable exception lost its retry: the retry rolled back because
  the wait had already taken history ownership from the step, and the dead step's
  lease stayed on the run. Closing the wait made the run `pending`, but no retry
  could start until that lease expired, and the attempt was never counted. When the
  retry ran in the gap before the wait published its history, it was scheduled
  `pending` over the open wait. A retry is now held while the run has an open wait.
  The bundled store's guarded retry write keeps the run `waiting` with the attempt
  and `next_retry_at` recorded and the step's lease released, decided under the run
  row lock from `open_wait_count` and confirmed against the run's open wait rows. History moves to `waiting` with the retry
  annotations; the context and artifacts the wait's opener or closers published are
  left as they are. Closing the last wait makes the run `pending` at the same step,
  and the retry is dispatched once. If its deadline has passed when the close is
  decided, the close clears `next_retry_at` and the closer queues it, so recovery's
  due-retry sweep does not queue it again. A deadline still ahead is left to that sweep, and the closer queues
  nothing. This covers sequential, hierarchical and static-hierarchical runs. A
  retry with no open wait is scheduled exactly as before. A held retry logs
  `Durable swarm step retry held until the run's open wait closes.` A custom
  `DurableRunStore` whose `scheduleRetry()` sets `pending` keeps today's behaviour; a
  store that holds must clear a passed `next_retry_at` when the last wait closes, see
  UPGRADING.md. No migration.

- **A durable step no longer erases a signal, wait timeout or child outcome that
  closed a wait after the step loaded its context (#652).** A durable step loads
  the run context before it runs and keeps that copy. When a wait closed in between
  — a signal accepted, a wait timed out, or a child finished — the step wrote its
  older copy back and erased the closer's entry from `durable_signals`,
  `durable_wait_outcomes` or `durable_child_runs`. The next step then read `null`
  from `signalPayload()` and `waitOutcome()`, and a declared `#[DurableWait]` whose
  outcome had already arrived was opened a second time. This happened when the
  close committed while the step's job was starting, or between the step saving its
  history and its context. It also happened at a fan-out, and when the step failed or
  was cancelled. A step now merges those three keys from a locking read of the
  context row's metadata before each of those writes, once it holds the run row
  (run, then context, the order the closers take). When the step starts, fails or
  is cancelled, it has already written the run row under its lease. A fan-out
  takes the run row with a locking read first, as before (on SQLite, which has
  no row locks, a writer that commits between the fan-out's read and its write
  makes one of them fail with a busy error rather than lose the outcome). The step's own context
  write now runs in a short transaction that first writes the run row under the
  lease, so a step that lost its lease there stops with `LostDurableLeaseException`,
  as its ownership check before it already did. The row's entry wins for the same wait or
  child, and nothing else in the step's context is taken from the row. The history
  the step publishes when it starts running, fans out or is cancelled carries the
  merged keys. Overrides of `DatabaseDurableRunStore::waitForBranches()` must keep
  the merge; see UPGRADING.md. No migration. Context already erased by an earlier
  version is not restored.

- **Closing a run's last open wait always continues the run, even from an older
  MySQL snapshot (#656).** With two open waits, a signal, wait timeout or child
  outcome closing the second one inside an application transaction that had
  already read still saw the first one open in its older `REPEATABLE READ`
  snapshot, after another process had closed it. The run was left `waiting` with
  no open wait and its next step was never queued. Each durable run now keeps
  `open_wait_count` on its row, changed only under the run lock: creating a wait
  adds one and each close removes what it closed. When the count reaches zero the
  run is released and the closer queues its next step once, whatever its snapshot
  shows, unless a held retry's deadline is still ahead, when recovery queues it once
  due (a step checkpoint can also have queued it; see Known issues). A paused run stays paused and a run at a branch boundary stays waiting
  for its join, as before. A wait created during the close still keeps the run
  waiting, and #635's refusal of a close that cannot see every created wait is
  unchanged. The bug only appeared on MySQL, but the new migration and its drained cutover are
  required on every database; see UPGRADING.md. The counter also lets a closer
  inside an older MySQL snapshot see a run that a step checkpoint moved to
  `pending` past an open wait, and queue that step a second time. The extra job
  does nothing while the first job holds the step's lease, or once the run has
  moved past that step; when it can run the step again is under Known issues
  below.

- **Dispatching a durable child no longer erases parent context committed
  just before it (#650).** Recording a child's dispatch intent merges the child
  into the parent run's context and writes the row back. It read that context
  before it locked the parent run, so a signal, wait timeout or child outcome on
  another of the parent's waits, or a fan-out's data, metadata and artifacts,
  committed in between was erased from the parent's context and history. This
  happened on MySQL and Postgres. On MySQL, a child dispatched inside an
  application transaction that had already read also erased anything committed
  after that first read. Child intent now reads the parent context with a
  locking read once it holds the parent run, the order wait closers and fan-out
  already use. No migration, configuration or public contract change. Context
  already lost before the upgrade is not restored.

- **A wait closed inside an older application transaction no longer erases the
  context a fan-out saved (#636, MySQL).** A signal, wait timeout or child
  outcome writes its outcome into the run's context. On MySQL, a closer running
  inside an application transaction that had already read loaded that context
  from the transaction's older snapshot and wrote the whole row back. That
  replaced the data, metadata and artifacts a fan-out committed in between,
  for example earlier step outputs, in the run context and in its history. The
  same read could drop the entry of another signal accepted in between. Closers
  now read the context with a locking read (`SELECT ... FOR UPDATE`), taken
  after the run row, which is the order a fan-out already uses. Postgres and
  SQLite were not affected. No migration, configuration or public contract
  change; a `DatabaseContextStore` subclass that changed how `find()` decodes a
  row must move that into the new `hydrateContextRow()`. Context already lost
  before the upgrade is not restored. See
  [upgrade guidance](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#wait-closers-read-the-context-with-a-locking-read).

- **Cancelling or pausing a durable run inside an older application transaction
  no longer erases or misreports the context a fan-out saved (#649, MySQL).** An
  immediate cancel writes the run's context back and publishes terminal history
  from it; an immediate pause publishes paused history from it. On MySQL, inside
  an application transaction that had already read, both loaded that context
  from the transaction's older snapshot. A cancel then replaced the data,
  metadata and artifacts a fan-out committed in between, in the run context and
  in its history; a pause published history without them. The `SwarmCancelled`
  and `SwarmPaused` event metadata came from the same context. Cancel and pause
  now read the context with a locking read (`SELECT ... FOR UPDATE`) after the run row is
  written, the order a fan-out already uses. What the context and history keep
  still follows the capture settings. Postgres and SQLite were not affected. No
  migration, configuration or public contract change; an override of `find()` in
  a `DatabaseContextStore` subclass no longer applies to these reads. Context
  already lost before the upgrade is not restored. See
  [upgrade guidance](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#wait-closers-read-the-context-with-a-locking-read).

- **Streamed steps no longer log a false "durable record incomplete" warning
  (#651).** `StreamStart`, `TextStart` and `ReasoningStart`, which Swarm
  deliberately does not map, were counted as unrecognized stream events, so
  every real streamed step logged that the durable record was incomplete. They
  are now skipped quietly; a genuinely unrecognized event still logs the
  warning. With `laravel/ai` v1.4.2 the new tool-input events had also failed
  the package's event-inventory test on every latest-dependency lane.

- **A paused run cannot resume past a concurrently created wait (#621).** Ordinary
  declared waits and child intents now commit with the step checkpoint. Resume
  can fail loudly inside an application transaction, leaving the run paused and
  asking the caller to retry outside it. A boundary persistence failure rolls
  back the checkpoint, so retry/recovery re-runs the step and spends its provider
  tokens again; notifications and child dispatch remain after commit. Rollout
  requires all wait creators, resumers (web, console and application processes)
  and checkpoint executors to run this version. No new migration or configuration.
  See [upgrade guidance](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#concurrent-wait-creation-and-resume).

- **`swarm:recover` repairs queued-hierarchical runs stranded by a pre-upgrade
  wait closer (#615).** Before the open-wait join rule (#600), a signal, wait
  timeout or child outcome that closed the last wait of a `queue()`
  `multi_worker` hierarchical run still at its parallel boundary moved it to
  durable and history `pending` and pushed an ordinary advance job. That job ran
  the run on the step-durable path, re-queuing itself until the branches
  finished; once it was lost (dropped, failed past its tries, flushed in a
  deploy) nothing selected the run again and it never finished. `swarm:recover`
  now puts such a run back at its boundary (durable and history `waiting`, with
  the continuation flag the history needs) once it has been quiet past
  `swarm.durable.recovery.grace_seconds`, then releases its join through its own
  queued-hierarchical continuation, fails it for a `fail_run` branch failure, or
  leaves it for its last branch. A run with a live lease, an open wait, or
  recent activity is not touched, nor is any other profile. An ordinary advance
  job delivered for a queued-hierarchical run is now ignored before it takes the
  lease (it settles its own outbox entry and logs a warning): such a run is only
  ever continued by its resume job, so a delayed stray job can no longer run it
  beside its continuation. The terminal-children sweep also no longer selects a
  parent whose child outcome was already delivered, so a parent still waiting on
  its branches cannot take the place, under `--limit`, of a parent that needs its
  outcome; a custom `DurableRunStore` keeps the old selection until its
  `parentsWaitingOnTerminalChildren()` applies the same open-wait filter before
  its limit. No migration or configuration. Replace every worker before the new
  `swarm:recover` runs; see
  [upgrade guidance](UPGRADING.md#rolling-out-the-open-wait-join-rule).

- **Wait creation cannot slip past a branch join release (#614).** Creators and
  join releases serialize on the run row. An internal `wait_generation` epoch
  detects creation across the wait scan without taking another wait-row lock
  after locking the run. Creation that loses to an already released join
  throws `SwarmException` without persisting a new wait. Accepting it was rejected
  because an open obligation could coexist with a queued continuation. Framework
  declared waits and child intents at durable hierarchical fan-out now commit
  with the checkpoint and branch outbox records; notifications and child dispatch
  remain after commit, including recovery after a notification failure. Whole
  package-owned transactions retry database concurrency errors up to three
  attempts; application-owned outer transactions must retry as a whole. The
  additive run-row counter defaults to zero without a logical backfill and is
  pruned with the run. Migrate before replacing workers; no new configuration.
  Deterministic SQLite and real-process
  PostgreSQL/MySQL regressions cover both race orders and declared boundaries.
  See [durable waits](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#creating-a-wait-from-application-code)
  and [upgrade guidance](UPGRADING.md#wait-creation-at-branch-joins).

- **A wait closed inside an older MySQL application transaction no longer moves
  a run that just fanned out to `pending` (#617).** When a run's last wait
  closes, the run stays `waiting` if it is at a branch boundary and goes
  `pending` otherwise. That was decided by reading the run's branch rows. Inside
  an application transaction that had already read on MySQL (`REPEATABLE READ`),
  that read used the transaction's older snapshot and missed a fan-out that
  committed after it, so the run went `pending` and a step was queued while its
  branches were still running. The closer now also decides from the run row it
  has just locked, which is current on every engine: a row a fan-out wrote, with
  no step run since, keeps the run `waiting`, and the join is released once the
  branches finish, as before. A top-level parallel `fail_run` parent that was
  leased to be failed is not taken for a fan-out and still goes `pending`; a
  hierarchical one stays `waiting` at its boundary, as it did before. Postgres
  was not affected. No lock is added, and there is no migration, configuration
  or public API change. The decision is made by whichever process closes the
  wait — your web requests, commands and jobs as well as the queue workers — so
  a process still on the old code keeps the old decision until it is replaced.
  A custom `DurableRunStore`, or a subclass overriding `syncRunWaitSummary()`,
  keeps the old decision until it applies the same rule; see
  [upgrade guidance](UPGRADING.md#a-branch-join-waits-for-open-waits).
  Deterministic SQLite regressions cover each fan-out path, and a real-process
  MySQL/PostgreSQL regression covers the stale snapshot itself and the join's
  release once the branches finish.

- **A wait closed inside an older MySQL application transaction no longer
  releases a run past a wait that is still open (#635).** When a run's last wait
  closed, the store scanned for other open waits with an ordinary read. Inside an
  application transaction that had already read on MySQL (`REPEATABLE READ`), the
  scan used the older snapshot and missed a wait created since, so the run went
  `pending` and a step ran with that wait still open. Each wait now records the
  run's `wait_generation` it was created at (new nullable
  `swarm_durable_waits.creation_generation` column, new migration), and a closer
  that cannot see every wait created on the run refuses, writing nothing:
  `signal()` throws `SwarmException` asking you to send it again after your
  transaction ends (with the same idempotency key; with a new one for a custom
  store without `Contracts\AcceptsDurableSignals`), and a refused timed-out wait
  or child outcome is retried by the next `swarm:recover` sweep. Postgres and SQLite are not affected; signals sent outside a
  transaction are never refused. Rollout requires every process that creates or
  closes waits to run this version. Real-process MySQL/Postgres and SQLite
  regressions cover the refusal, a transaction that already wrote the run row, a
  second close in one transaction, and the run released once when its last wait
  closes. See [durable waits](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#signals-inside-an-older-database-transaction)
  and [upgrade guidance](UPGRADING.md#a-wait-closed-inside-an-older-application-transaction).

- **Atomic concurrency-test markers (#628).** The shared lock-barrier fixture now
  publishes complete marker values through a same-directory atomic rename, so a
  reader cannot observe a newly created PID file before its contents are written.
  Deterministic publication and cleanup tests plus a real two-process exchange
  cover the helper. Existing database contention assertions remain unchanged.
  This affects the test harness only; package runtime behavior is unchanged.

- **Parallel stream process results on newer Laravel releases (#625).** Live
  parallel streams and `swarm:health --parallel-streaming` now support Laravel's
  signed concurrency result envelopes. Each child receives a separate signing
  key, and framed results require a valid HMAC before the class-free terminal
  marker is read. Signed mode never downgrades to unsigned output, and since
  #679 there is no unsigned path at all. Malformed results and child-reported
  exceptions fail with redacted diagnostics. This preserves the upstream
  authentication fix rather than pinning Laravel back or trusting unsigned
  stdout. No migration or configuration change. Re-run the health probe after
  updating Laravel.

- **A queued-hierarchical join now applies the durable parallel failure policy
  (#612).** When a `queue()` `multi_worker` hierarchical run reached its join, it
  carried on with whichever branches completed and ignored the ones that failed,
  so it completed where a `dispatchDurable()` hierarchical run with the same
  branch outcomes fails. Under `collect_failures` (the default) a run with any
  failed branch, and under `partial_success` a run whose every branch failed,
  now fails once all its branches have finished, as
  [Hierarchical Routing](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/hierarchical-routing.md)
  already documented. The failure is the same as the step-durable one: the run's
  history and durable row are `failed` with "Durable parallel branches failed:"
  and the failed branch ids, the context carries `durable_parallel_branches`,
  the `durable.failed` audit event is emitted, and `SwarmFailed` is dispatched
  once with execution mode `queue`. The resume job returns normally rather than
  throwing, so the failure is not retried. `fail_run` is unchanged: the failing
  branch's worker still fails the run at once. `partial_success` with at least
  one completed branch still continues with the completed branches' outputs.
  The rule also applies to runs already waiting at a join when you deploy: such
  a run with a failed branch fails when its resume arrives. If you relied on
  these runs completing, handle `SwarmFailed`, or use `partial_success` to keep
  going whenever at least one branch completed. No migration or config change.
- **A stray or duplicate queued-hierarchical resume job no longer runs the
  continuation early (#610).** A `ResumeQueuedHierarchicalSwarm` job that
  arrived while its run was not released to its join, such as a late duplicate
  from an earlier pass of a parallel node, could take the continuation lease
  anyway. With an open wait the run completed past the wait; with branches still
  running, the run failed with "invoked before parallel branches are terminal".
  The job now runs the continuation only while the run's durable row is
  `pending`, and is otherwise acknowledged as a no-op: it is not failed, not
  retried and not logged. A resume that arrives while its own join release is
  still committing waits for it and then runs. The same rule applies to the
  crash reclaim of a continuation whose worker died. A resume job now reads the
  run's durable row and context after it takes the lease, so a delivery that
  started before a signal or a later join release continues from the current
  boundary and context instead of an older one. If one of those reads fails, the
  job throws and may show in `failed_jobs`, but the run is not failed: its retries
  find the lease held and do nothing, and once the lease and the recovery grace
  period have passed a scheduled `swarm:recover` reclaims the continuation.
  `swarm:recover` now also redispatches a crashed continuation only while its run
  is still released, instead of a resume that would be refused on every sweep.
  No migration or config change. See
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-queued-hierarchical-resume-runs-only-once-its-join-is-released).
- **A signal delivered while a durable run is paused is accepted (#601).** With
  the bundled database store, a signal sent to a paused run that has an open
  wait of that name now closes that wait, records its payload and outcome, and
  returns `accepted: true` (HTTP 202 from the signal webhook). The run stays
  paused; when it is resumed it has nothing left to wait on and its next step is
  queued. Before, the signal was recorded and never applied, and had to be sent
  again after resume with a new idempotency key. The acceptance is the same
  single transaction a waiting run's signal already uses, so the signal is
  matched to the wait that was open when it arrived, never by timestamp, and a
  signal sent before the wait opened still does not satisfy it. A timeout that
  passed during the pause no longer wins over a signal accepted during it. Sending
  the same delivery again after resume with a new key, the earlier workaround, is
  recorded and not applied a second time. A paused run's signal is still recorded
  without being accepted when it is sent inside a database transaction (this
  includes transaction middleware and Laravel's `RefreshDatabase` /
  `DatabaseTransactions` test traits), and with a custom store that does not
  implement `AcceptsDurableSignals`. `swarm:signal` now says what happened: accepted
  while paused, still waiting, a duplicate, or recorded but not accepted and why.
  When a paused run's last wait closes, its wait summary (`wait_reason`,
  `waiting_since`, `wait_timeout_at`) is now cleared, including when a child
  finishes during the pause. See
  [Signals While Paused](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#signals-while-paused)
  and [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#resuming-a-run-that-was-paused-while-waiting).
- **`swarm:recover` releases a waiting join through the outbox (#613).** When
  recovery released a run waiting at a branch join, it committed the release and
  then pushed the continuation job itself. A worker crash or a failed queue push
  between the two left a queued-hierarchical run with durable `pending` and
  history `waiting`, which no recovery sweep selects, so it never finished. The
  release and the continuation's outbox row now commit in one transaction, as
  every other join release already does. If the outbox write fails, that run's
  release rolls back and the sweep moves on to the next run instead of stopping.
  The continuation is now pushed by the next `swarm:relay` run, not by
  `swarm:recover`: a recovered join needs `swarm:relay` scheduled to finish, and
  can wait up to one relay interval longer.
  A step-durable join is pushed right after commit when
  `swarm.durable.eager_dispatch` is on (not on the `sync` driver). Recovery of a
  queued-hierarchical resume whose history lease expired still pushes directly.
  Runs already stranded this way are not repaired by this change. No schema or
  configuration change. See
  [Maintenance](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#rolling-deploys).

- **Structured-output agents keep their text when nothing decodes (#589).**
  With `laravel/ai` 1.3, an agent that declares a schema always returns a
  structured response, with an empty payload when its output was not valid
  JSON, and that response reads as `"[]"`. Swarm recorded `"[]"` as the step's
  output, so the model's text was lost from the step, the next agent's input and
  history, and a hierarchical coordinator failed with "must define a non-empty
  [start_at] node id" instead of "Hierarchical coordinator output must be valid
  JSON". Swarm now records the text whenever the structured payload is empty
  and the text is not, and output guardrails see that same text, so a guardrail
  that accepted `"[]"` now checks what the model actually said. This also applies on `laravel/ai` 1.0, where a provider
  whose structured output failed to decode already produced the empty payload,
  so that output changes from `"[]"` to the model's text there too. A populated
  payload is recorded exactly as before. The `laravel/ai` constraint stays
  `^1.0`.
- The generator tests that publish a custom stub no longer share it with other
  test processes (#642). Five tests in four files wrote a custom stub into the
  shared testbench skeleton used by those generator tests. With a custom
  `stubs/swarm.stub` held there by one process, a `make:swarm` test in a second
  process rendered the custom stub and failed, reproduced on demand. The tests
  that publish the single-agent, agent and memory-tool stubs wrote to the same
  skeleton in the same way; no collision was run for those three. Each of the
  five now publishes its stub under a unique temporary base path. The tests
  stay in the parallel pass and the `ci-serial` group is unchanged. Test code
  only.
- CI no longer ignores any security advisory (#640). The Laravel 13.16
  compatibility lane, which ignored three advisories and needed a fourth to keep
  installing the release it proved, is removed along with its ignores. The lowest-dependency
  jobs are the floor proof instead, and their dependency verification fails
  unless they ran exactly Laravel 13.46.0, so the floor can no longer drift
  upward unnoticed when an advisory excludes it.
- CI's moving-development lanes (the PR/nightly lane and the moving-dev rows of
  the real-database jobs) now run Laravel `13.x-dev` with the latest stable
  `laravel/ai` 1.x release, instead of `laravel/ai`'s unreleased `1.x` branch.
  That branch's head (laravel/ai#1191, which returns tool failures to the model
  instead of rethrowing them) failed four native-capability tests on every pull
  request. The package's requirements are unchanged (#603).
- Static analysis passes again on Laravel 13.39.0 and later. That release
  widened `PendingProcess::start()` to return `InvokedProcess|FakeInvokedProcess`,
  and the parallel stream session's internal process list was typed as real
  processes only, so `composer analyse` failed on the stable-latest and 13.x-dev
  lanes. The type now names both. Older 13.x releases' `FakeInvokedProcess` has
  no `stop()`, so cancelling a session now skips stopping a faked process that
  lacks it, where it used to fail with an undefined-method error. Real processes
  are stopped exactly as before.
- **Resuming a paused durable run no longer advances past an open signal or
  child-swarm wait (#592).** `resume()` put a run paused in a signal or child
  wait back to `pending` and queued its next step, which then ran without the
  signal or the child's outcome. Resume now returns such a run to `waiting`
  (`DurableResumeResult::isWaiting()` is `true`), and it continues when the
  signal arrives, the child finishes, or `swarm:recover` releases a timed-out
  wait, as if it had never been paused. A child that finished while the parent
  was paused is still honoured on resume. The decision reads the run's open
  waits with a shared lock, so a wait released at the same moment, such as a
  child finishing, cannot leave the run waiting on nothing. A signal delivered
  while the run is paused is accepted at delivery (#601, above). See
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#resuming-a-run-that-was-paused-while-waiting).
- **A branch join no longer runs past an open signal or child-swarm wait
  (#600).** A durable parent waiting at a parallel join that also had an open
  wait (an application `wait()`, or a child swarm's wait) was released to its
  join as soon as its branches finished, or by `resume()` or `swarm:recover`, and
  the join ran without the signal or the child's outcome. The join now waits
  until every wait is closed and every branch is done; then it is released
  through the profile's own continuation (the queued-hierarchical `multi_worker`
  resume included), or by a later `swarm:recover` sweep if that hand-off cannot
  run. A wait that is never signalled and has no timeout now keeps such a run
  `waiting`: give it a timeout, or close it. `swarm:recover` no longer selects a
  run with an open wait, so it neither releases nor re-sweeps it every pass.
  Under `fail_run`, a branch that fails still fails the parent at once, open
  wait or not, as `Bus::batch()` fails on its first failure; a join is never
  released past that failure, and if the failing worker dies before failing the
  parent, `swarm:recover` fails it instead of joining it. After a signal is
  accepted, a child swarm finishes, or a wait times out while another wait is
  still open or the run is still at its branch boundary, the run's history now
  stays `waiting` instead of `pending`. No configuration or schema change. See
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-branch-join-waits-for-open-waits).
- A paused durable run is no longer put back to `waiting` when one of several
  open waits is released while it is paused, for example by a child finishing
  (#592). It stays paused, with its wait summary updated, until it is resumed.
- **A wait closing while its run fans out no longer deadlocks (#611).** A
  durable step that had called `wait()` could still fan out to parallel branches,
  and a signal, a wait timeout or a child's outcome closing that wait at the same
  moment locked the run and context rows in the opposite order to the fan-out
  (and, for top-level parallel and step-durable hierarchical fan-outs, the history
  row too). MySQL or Postgres then aborted one side with a deadlock. The fan-out
  now locks the run row before anything else, so the closer waits for it. A custom
  `DurableRunStore`, or code that calls `waitForBranches()` inside its own
  transaction, must follow the same order: see
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-wait-closing-while-its-run-fans-out).
- **A signal whose acceptance fails can be sent again (#611).** The signal row
  was recorded before the transaction that accepts it, so when that transaction
  failed (a deadlock, a lock timeout, a crash) the signal stayed recorded and
  sending it again with the same idempotency key came back as a duplicate: the
  signal was lost. The database store now records it inside the acceptance
  transaction, after the wait and run rows are locked, so a failed acceptance
  leaves nothing and the same key is accepted once. Inside an application
  transaction that catches the failure and commits, the acceptance is rolled back
  to its own savepoint too, independently of the nested-transaction rollback
  Laravel attempts on a lock-wait timeout since 13.40. Every outcome that does not fail returns what it returned
  before, `$result->signal` included. Atomic acceptance is the new optional store
  capability `Contracts\AcceptsDurableSignals`; a custom store without it keeps
  the earlier behaviour. See
  [UPGRADING](https://github.com/builtbyberry/laravel-swarm/blob/main/UPGRADING.md#a-wait-closing-while-its-run-fans-out).
- **On MySQL, a write that changes nothing is no longer read as a lost lease
  (#609).** MySQL counts the rows an `UPDATE` changes, not the rows it matches,
  and Laravel does not ask it for matched rows. So a lease-guarded write whose
  values were all already stored came back as 0 and was treated as a lost lease.
  Two such writes failed in practice. A `queue()` `multi_worker` hierarchical run
  could not finish its continuation or, under `fail_run`, fail its parent: the
  lease's node-state write left the current node as it was, and
  `LostDurableLeaseException` was thrown. A queued or durable step that finished
  within the same second it started also had its history lease renewal rejected,
  so the run was left `running` with no worker driving it. Both stores now
  re-read the lease guard, under a row lock, when a guarded write changes no row.
  A lease that is still held counts as written; a lease another worker took or
  that expired is refused as before. Postgres and SQLite already reported matched
  rows and are unaffected. No schema change. Runs this left stranded before you
  upgrade are not all recovered on their own. A `multi_worker` continuation left
  `running` is dispatched again by `swarm:recover` once its lease and grace period
  expire, and now finishes. A `fail_run` parent left `pending` while its history
  shows `waiting`, and a queued run without a durable row left `running`, are not
  picked up by `swarm:recover`: cancel the durable parent with `swarm:cancel` and
  dispatch those runs again.

- **Eager dispatch no longer pushes onto a failover connection that can fall back
  to the sync driver (#700).** With `swarm.durable.eager_dispatch` on, only a
  connection whose own driver is `sync` was left to the relay. A `failover`
  connection whose push can fall through to a `sync` connection (followed in
  order through nested failovers, each connection once) now gets plain relay
  rows too, instead of a push that could run the whole run inline, one step
  inside the next. A chain stops at a member whose push does not throw
  (`deferred`, `background`, the null driver), so a `sync` member after one of
  those stays eager. Connection names are read as Laravel reads them: an enum by
  its value, a falsy name as the default connection, any other name by its
  string form, and the reserved name `null` always as the null driver. Two
  configurations change: a connection named `null` configured with the `sync`
  driver is now pushed eagerly (Laravel resolves it to the null driver), and so
  is a connection name the relay would not accept (such as `''` unless a
  literal `''` key is configured), or `'1'` for a
  `queue.connections` key `1` with the `sync` driver, which was left to a relay
  that discarded its row. A default set through `Queue::setDefaultDriver()`
  with an int-backed enum naming a `sync` connection is now read as Laravel
  reads it and left to the relay. The `deferred` and `background` drivers are still
  pushed eagerly. The check reads `queue.connections` only: a driver registered
  with `Queue::extend()`, and a `Queue::route()` or `Queue::forward()` that sends
  a job elsewhere, are not recognised. `swarm:health --durable` reports these
  failover connections as inactive, and classifies the durable connection name
  exactly as a run stores it. The flag-off path is unchanged.

### Known issues

- **A step checkpoint can move a run past one of its open waits (#658, issue open).**
  An ordinary continuation checkpoint taken while one of the step's waits is still
  open moves the run to `pending` and queues the next step (a fan-out or a newly
  entered declared boundary does not). A signal for that wait that reads the run after the checkpoint is
  recorded but not accepted, and the wait stays open. When the wait closes instead,
  a second job for the same step can be queued. With `open_wait_count`
  (#656), a closer inside an older MySQL application snapshot can do the same. The
  second job does nothing while the first job holds the step's lease, or once the
  run has moved past that step. If the first worker stalls past its lease, the
  second job can run the step again, much as `swarm:recover` re-runs a step whose
  lease expired, which the second job can reach before
  recovery's grace period ends. See
  [durable waits](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md#creating-a-wait-from-application-code).

## v0.28.1 - 2026-10-10

Post-ship fixes for v0.28.0 found against a live model: make the
`RoutePlanSchema` helpers emit route plans the hierarchical planner accepts, and
stop the stock memory tools reporting success for a write that stored
nothing.

### Added

- **`HasSwarmMemoryTools` can reach the `agent` scope without subclassing
  (#569).** `Recall` and `Remember` gain `forAgent()`, and the trait can bind
  them to the using agent. This is off by default and needs two things: the new
  `swarm.memory.tools.agent_scope` key (`SWARM_MEMORY_TOOLS_AGENT_SCOPE`,
  default `false`), without which no `forAgent()` binding takes effect, and
  `swarmMemoryTools(agentScope: true)` in the agent (or your own `forAgent()`
  call on a custom tool). With either left off, the tools behave as in v0.28.0,
  apart from the decline now reading as failed. A subclass that overrides
  `agent()` is not governed by the key, and an `agent()` override wins over a
  `forAgent()` binding. Agent memory is keyed by agent class, so it is shared
  across runs and tenants of that class. Writing and reading are separate: a
  bound `Remember` stores the entry under any propagation policy, and a bound
  `Recall` returns it only under a policy that includes the `agent` scope.

### Changed

- **Behavior change: a `frozen_view` retry's memory writes are now saved
  (#575).** Under the default replay mode, a Run-scope `SwarmMemory` put or
  forget made through the replay view, including a `Remember` write, was held
  in memory and discarded, yet read as stored. Those mutations are now saved
  once the retried step's invocation, guardrails, and step recording succeed,
  before the durable checkpoint, and later steps can read them. A retry that
  fails before that point saves nothing. This changes documented default
  behaviour and has no switch: the save is not atomic, a successful retry now
  emits the ordinary memory events, and a write the capture policy skips at
  save time fails the step. See
  [UPGRADING.md](UPGRADING.md#upgrading-to-v0281) before upgrading.
- **Regression coverage for the `frozen_view` retry save (#585).** New
  runner-level tests drive the recovery described in UPGRADING.md: after a
  durable checkpoint failure that follows the save, and after a save-time
  capture-policy `Skip` on the durable sequential and branch paths, the next
  retry saves its complete mutation sequence again and the downstream step
  reads the value. A structural test pins, per runner, how many replay
  boundaries are opened and how many are saved, so a runner path that opens
  one without saving fails the suite, and a second pins the streamed
  tool-result handlers to marking declined calls first. Test-only change — no
  `src/` behavior change.

### Fixed

- **Declined `Remember` writes now read as failed (#569).** A write that stored
  nothing (empty key, reserved `swarm:` prefix, unknown scope, or a scope the
  run cannot address) is reported as failed in `nativeResult->tools` and as an
  unsuccessful `SwarmToolResult` event, with the decline message as `error`.
  These existing calls previously read as succeeded; their reported outcome
  changes to failed. The run continues and the model can retry.
- **A `Remember` write the capture policy skips now reads as failed (#574).**
  When a `MemoryCapturePolicy` returns `Skip`, the tool tells the model `The
  entry [key] was not stored. Do not retry this write.` and the call is
  reported as failed in `nativeResult->tools` and as an unsuccessful
  `SwarmToolResult` event. It previously answered `Stored [key] ...` and read
  as succeeded while storing nothing; the reported outcome of that existing
  call changes to failed. The policy's reason is not shown to the model. An
  application whose policy skips writes will see those tool calls move from
  succeeded to failed in its tool results, events, and any metrics built on
  them; nothing more or less is stored than before. A direct
  `SwarmMemory::put()` or `MemoryStore::put()` returns a prospective entry that
  was not persisted. Its outcome metadata is internal and applications must not
  rely on it; `MemoryWriteSkipped` is the supported application signal.
- **`make:memory-tool --scope=agent` no longer generates an unaddressable tool
  (#569).** The command now warns that the generated tool needs a `forAgent()`
  binding and the `agent_scope` key, and new stubs no longer generate an
  `agent()` override. Existing generated classes that override `agent()` keep
  working; remove the `null`-returning placeholder from a previously generated
  tool before binding it with `forAgent()`.
- **Route plans following `RoutePlanSchema::rollup()` / `node()` now validate
  (#568).** The planner accepts `with_outputs` as a list of node ids (alias =
  node id) alongside the existing alias map, and `RoutePlanSchema::worker()`
  now declares `with_outputs` as required (it may be empty). A provider
  following a `worker()` / `node()` schema therefore emits `with_outputs` on
  worker nodes (`[]` when none), and the worker schema's `required` set gains
  that field. The planner still accepts a worker node that omits it, so
  scripted coordinators and PHP-authored plans need no change; alias maps
  validate as before, and static plans may also use the list form.
- **Helper-typed parallel fan-outs and terminal workers now validate (#572).**
  `RoutePlanSchema::worker()` declares `next` as required but nullable, and the
  planner treats a plain worker branch's `next` as redundant when it names the
  join of every parallel group that owns it. The worker schema's `next` type
  changes from string to string-or-null for callers snapshot-testing it.
  Existing valid PHP-authored plans keep validating unchanged; a static plan
  whose plain branch names its group's join now validates instead of throwing,
  and a model constrained by `worker()` may now return `next: null`.

## v0.28.0 - 2026-10-06

Native feature access through Laravel Swarm workflows.

### Added

- Explicit `0.27-to-0.28` upgrade-assistant recipe for core 0.28.0 and its
  coordinated companion targets, with verification-only handling for 0.28.x,
  guarded preview/apply/restore, and the v0.28 breaking-change checklist.
- Native media and retrieval capabilities proven inside workflows: classification,
  image generation, audio text-to-speech, transcription, provider files and vector
  stores, embeddings, and reranking, each exercised from an application-owned native
  agent or tool participating in a Swarm run (via `prompt()` and the queued path;
  other execution modes inherit the same in-tool-loop path). Ships a runnable
  `native-media-retrieval` starter example (`swarm:example:media-retrieval`, offline
  via `ScriptedAgent`) and a [native capabilities guide](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-capabilities.md)
  with a feature/mode/provider support matrix and the unsupported combinations
  (verified against `laravel/ai` v1.0.1 source, with image-on-Anthropic proven to
  fail loud in-workflow). Generated artifacts (images, speech, provider files,
  vector-store documents) thread stable references, keeping large binaries off the
  workflow payload; a nested capability's typed result and usage are consumed at the
  tool layer, never folded into the outer agent's step or text-token total. Proof
  only — tests, docs, and stubs; no runtime change.
- **Experimental:** default-off terminal workflow callbacks, which may change or be
  removed in a later `0.x` release without a deprecation cycle
  ([UPGRADING](UPGRADING.md#experimental-surfaces)): `then()` / `catch()` on queued
  ([QueuedSwarmResponse](src/Responses/QueuedSwarmResponse.php)) and durable
  ([DurableSwarmResponse](src/Responses/DurableSwarmResponse.php)) responses, and `catch()` on the
  streaming response ([StreamableSwarmResponse](src/Responses/StreamableSwarmResponse.php)). `then`
  is armed once only when the whole workflow settles as completed and `catch` is armed once only
  when it settles as a failure — including the permanent unsupported-native-approval boundary —
  never on an intermediate agent success, recoverable error, or cancellation. Queue and durable
  callbacks are HMAC-signed, cipher-sealed serializable closures in a new
  `swarm_callback_deliveries` table and delivered **at-least-once (never exactly-once)** by
  `swarm:relay --type=callback`; make them idempotent. Delivery is lease-based and fenced by an
  opaque claim token. Reclaiming an expired pending reservation retains its token so an earlier
  queue-delayed job can still acquire it, while reclaiming stale `delivering` work rotates the token
  and fences the earlier lease. An attempt is counted only when a delivery job acquires the current
  token, not when the relay reserves it; failures become eligible after
  `swarm.callbacks.retry_backoff_seconds`, and jobs can use
  `swarm.callbacks.queue.connection` / `.name`. The default-off
  `swarm.callbacks.enabled` kill switch requires database persistence, stops registration and new
  deliveries, and leaves earlier rows to settle with their run and resume when re-enabled. With it
  off, queued/durable `then()` / `catch()` throw as before; stream `catch()` remains in-process.
  Successful delivery removes the row before emitting `callback.delivered`. Settlement starts the
  eligible-work age clock. `swarm:health` warns on aged or stale callback work and dead letters,
  validates a configured callback queue connection, and reminds operators that the relay and a
  worker for that queue must both run. `swarm:prune` removes eligible callback rows before their run
  history and never a row being delivered; a positive dead-letter retention setting may prune
  sooner, while null still permits removal after terminal run-history expiry. A callback failure
  never replays model/tool effects
  or changes the settled result. Delivery restores only a signed closure, rejecting foreign objects
  and unsigned bodies without invoking them; every registering or delivering process needs
  `APP_KEY`, and registration without it throws.
- Default-off native Laravel AI `UserMessage` and message-bearing `AgentInput` workflow input, with decisions-first approval rejection, explicit topology-stable attachment recipients, original-versus-predecessor text selection, and optional per-recipient provider/model/timeout overrides.
- Versioned, cipher-sealed native-input operational envelopes for queue, concurrency and durable recovery. Queue payloads carry opaque references; staged envelopes record planned paths before private local/base64 attachments are promoted to an application-selected disk, recoverable headers/provider options are preserved as plain resolved values, content identity and authorization are rechecked, and `swarm:prune` owns only Swarm-created temporary files.
- Default-off native per-run agent settings through `RunContext::withAgentConfiguration()`. Topology-stable recipients preserve Laravel AI `withTools()`, one-shot `withMessages()`, conversations, provider, model and timeout across sequential, real process-parallel, queued, durable, routed-worker, retry and recovered execution. Explicit empty tools/messages remain meaningful overrides; input routing and settings compose in either order. Tools use reconstructible class references or registered factories; recoverable conversations require an existing native conversation and a saved Eloquent participant.
- Atomic one-shot history consumption and v2 capability-marker jobs. Database-backed terminal history and consumption commit together, so a failed attempt or rolled-back checkpoint receives the history again while a committed step does not; tools remain available at every invocation. `swarm:health` reports active and retained v2 envelopes for rollout and reader removal. Sealed operational settings remain separate from capture evidence, whose audit shape exposes counts and presence only, and existing v2 work drains while new v2 admission is disabled.
- Deterministic direct-native versus through-Swarm wire parity coverage using Laravel AI's real mocked HTTP request construction, plus legacy payload, capture-independent reconstruction, mixed-version, expiry/revocation/mutation and confidentiality guards.
- Executable proof of Laravel AI's public native approval pause, inspection,
  ownership, decision, and continuation contracts, including exact controlled
  provider wire, approve/reject/edit behavior, repeated pauses, and fresh-process
  `SIGKILL` crash and recovery classification at every named boundary. Unsafe
  effect windows remain explicitly non-automatable. The proof documents that a saved
  result cannot presently resume the same native turn through a supported public
  operation, defines the minimal upstream requirement and safe operator
  alternative, and keeps the production bridge default-off and blocked.
- Bounded, versioned native Laravel AI result access on every completed
  `SwarmStep`, preserving structured values, reasoning, provider/model, native
  invocation and conversation/message identities, generation evidence, and
  normalized tool status across sync, process, queue, durable, and supported
  streaming paths. Full and Redact remain distinct; the shipped false capture
  flag maps to Redact, while custom Skip policies write only an omitted status.
  Database envelopes are sealed and bounded. History, durable, checkpoint, and
  hot replay envelopes prune with their owners; cold archives remain application-owned.
- Default-off, process-backed top-level parallel live streaming and broadcast
  multiplexing. Native Laravel AI branch streams now deliver concurrently with
  bounded authenticated frames, per-event acknowledgements/backpressure, an
  absolute deadline, sibling cancellation, and deterministic process cleanup.
  Branch events add stable `branch_id`, request-local `attempt_id`, and
  per-attempt `branch_sequence` without rewriting reusable native IDs or
  inventing a global cross-branch order. The parent remains the sole owner of
  guardrails, history, replay, capture/redaction, citation/native-result evidence,
  and once-only usage accounting. Unsupported concurrency drivers fail before
  provider invocation; `prompt()` remains the explicit buffered alternative.
  `swarm:health --parallel-streaming` exercises the real provider-free child and
  authenticated loopback handshake before enablement. SSE responses send
  advisory no-transform/no-buffering headers, while operators remain responsible
  for verifying end-to-end proxy/CDN flushing and application-wide process
  capacity (`concurrent live streams × max_branches`, with several descriptors
  per branch). Branch process result envelopes are deserialized with object
  construction disabled.
- Native Laravel AI agent onboarding through the upstream `make:agent` command,
  including structured-output generation and an executable provider-free test
  that drives a native tool call and Swarm stream with `Agent::fake()`.
- Default-off Vercel AI SDK and AG-UI projection through Laravel AI's native
  protocol encoders. Complete workflow projection uses capture-safe custom
  progress with run/node/branch/attempt/sequence identity across every live
  topology, including process-parallel multiplexing without invented global
  order. A sequential-only final-agent projection buffers until workflow
  success, preserves real content-block and optional native conversation-row
  identities, and emits standard text/tool/citation frames only when their
  payloads are actually available. Raw text and function-tool events carry
  capture availability; legacy rows without that field remain `unknown` and are
  never promoted to standard protocol content. Unsupported approvals, unmatched
  final steps, incomplete replay, invalid aggregate usage, and stream failures
  terminate with protocol errors and no success/finish frame. Adapter-created
  failures dispatch an inspection-safe `NativeProtocolProjectionFailed` event
  for application monitoring without claiming client delivery. Those lazy
  failure callbacks retain only Laravel's event dispatcher, not the owning
  stream runner and its orchestration graph, so replay-failure teardown does
  not inherit the runner lifetime. Older published config, including empty
  associative sections, receives missing nested defaults through recursive
  merging while published list values remain atomic instead of receiving
  appended package defaults.
  The adapter adds no migration or persistent data; rollback is revert-safe
  after projected streams drain, cached config is rebuilt, and long-lived
  application workers are recycled.
- Native ownership and limits contract ([docs/native-ownership-and-limits.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-ownership-and-limits.md))
  recording what belongs to native Laravel AI versus what Swarm retains, the limits
  kept on purpose — the structured-output streaming rejection (early swarm-domain
  failure via `StructuredOutputStreamingException` plus the synchronous coordinator,
  verified against `laravel/ai` v1.0.1) each with its exact evidence, affected modes
  and reevaluation trigger — native conversation storage as separately configured
  from Swarm capture and sealing, and the legacy-retirement schedule, including the
  `Contracts\Agent` (deprecated since v0.23.0) removal follow-up tracked for v1.0
  (#547). Documentation only; no runtime change.
- Combined native-feature ecosystem proof ([docs/native-feature-ecosystem-proof.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-feature-ecosystem-proof.md)): the v0.28.0 native features verified together with the four companions in a fresh application. The reproducible ecosystem harness is now release-agnostic (package and native pins come from `sources.json`), so one harness serves the ai-1 and v0.28 candidate sets. Records the frozen candidate set, the combined fresh-install proof with discriminating fault probes, per-companion core-0.28 CI evidence, the F1–F9 / R1–R9 assessment reconciliation, and the limits carried forward (the upstream Laravel 13.16 compatibility-lane advisory, the companion `^0.28` publication gate, and the permanent native-approval rejection boundary). Four sanctioned companion siblings (Pulse, Filament, MCP, memory-vector) add `^0.28` core compatibility in their own projects. Proof and docs only; no runtime change, and publication remains a later shipping gate.

### Changed

- Terminal callback workers now cache only positive schema readiness, clear a warm settlement cache
  after a callback-table query fails, and re-probe missing or transiently unreadable schema without
  restart. `swarm.callbacks.retry_backoff_seconds` is clamped to at least one second.
  `recordPreflightFailure()` always uses one database transaction so its terminal write-once check is
  atomic even with callbacks disabled. Unreadable callback dead-letter logs carry the fixed specific
  package reason category without exception messages.
- Text and function-tool stream events now carry the additive optional `payload_status` wire key by
  default, without a feature flag; text events also carry `message_id` when the native event has one.
  Existing replay rows may omit these keys.

- **BREAKING (authored parallel/hierarchical swarms):** v0.27 already required
  every parallel agent class to be container-resolvable; an agent with an
  unbound runtime constructor argument already failed before dispatch. v0.28
  additionally requires the authored swarm class itself to be container-resolvable
  and each selected slot to reconstruct from that fresh swarm's `agents()` result,
  even when every v0.28 feature flag is off. Swarm classes with runtime constructor
  state, or `agents()` results derived from mutable instance state, must move per-run
  values into `RunContext` and keep the reconstructed definition stable. Authored
  hierarchical parallel workers follow the same rule. Ad-hoc concurrent
  builders require explicit configuration for every reconstructed slot/node
  when native per-run settings admission is enabled, and fail before dispatch
  instead of silently discarding live instance state.
- **BREAKING (queued swarms require APP_KEY):** Queued and broadcast swarm jobs
  (`queue()`, `broadcastOnQueue()`, and their native-input and native-settings
  variants) now implement Laravel's `ShouldBeEncrypted`, so the run payload they
  carry inline — the prompt, structured data, metadata, and artifacts — is stored
  in the queue backend and in `failed_jobs` encrypted with `APP_KEY` instead of as
  plaintext. Queuing a swarm now requires an application key and fails early with
  `NonQueueableSwarmException` when the key is missing or invalid. Jobs already
  queued before the upgrade still run. Undecryptable package jobs log a warning
  and emit a degraded `job.failed`. See
  [UPGRADING](UPGRADING.md#encrypted-queued-swarm-payloads).
- **BREAKING (database persistence: migrate before serving):** Native step
  results add schema through migration `2026_09_25_000001`. With database
  persistence, every execution mode — including inline `prompt()`, `run()`, and
  `stream()` calls in web processes — fails closed with `SwarmException` until
  that migration has run. Cache-driver applications are unaffected. Native
  results keep final usage and citations on their existing Swarm surfaces,
  preserve unknown/mixed historical usage semantics, never serialize raw native
  responses or unrestricted provider payloads, and do not fabricate absent
  native identifiers. Code rollback is unsafe after writes while affected
  identities can resume or retry: stop intake, drain work, deploy and restart all
  old workers before resuming, then handle schema removal only after evidence
  retention is satisfied.
- **BREAKING (database run history is write-once):** On database persistence, a
  terminal write without an execution token can no longer change a run that is
  already `completed`, `failed`, or `cancelled`. `failWithMetadata()` and
  `recordPreflightFailure()` leave a finished run untouched, including its
  metadata; the cache history store is unchanged. A failure event may still
  follow a completed run after a post-completion exception, as in v0.27; that
  event/history distinction is tracked for a later release. Applications that
  have not enabled callbacks pay one indexed callback-existence check per
  finished database run. Callback-free writes add no transaction except
  `recordPreflightFailure()`, whose write-once guard now always runs transactionally.
- Hosted Pest 5 runs the configured Unit, Feature, and Installer suites across
  four fresh-per-file ParaTest workers with Xdebug in the four coverage matrix
  jobs. `ProviderToolPreservationTest` runs separately in the `ci-serial` group
  with a 512 MB limit; both processes must pass, and the parallel coverage pass
  retains the complete source filter and 80% floor. The moving-development
  nightly remains coverage-free, the informational mutation job has a four-hour
  timeout, and local `composer test` remains sequential. This isolates the
  repeatable long-lived-worker exit-139 failure without weakening the hosted
  behavior or coverage gates; generator tests also remove only their own files.
- Execution-verb and assertion task parameter unions on `Runnable` and
  `SwarmFake`, plus inline pending-run execution verbs and
  `RunContext::from()` / `RunContext::fromTask()`, now accept native
  `AgentInput|UserMessage`.
  `SwarmRelayCommand::handle()` also gains a `CallbackDeliveryOutbox` parameter.
  Only subclasses that override these methods need matching signature changes;
  see [UPGRADING](UPGRADING.md#widened-method-signatures).
- Installation, generator, starter, example, testing, README, and upgrade
  guidance now present native Laravel AI agents as the normal model-agent path.
  `make:swarm:agent` and deprecated `make:swarm --single` remain deterministic
  offline compatibility scaffolds with their existing arguments, namespaces,
  class shapes, and application-published stub precedence. Existing classes and
  published `swarm.agent.stub` / `swarm.single-agent.stub` files are not rewritten.

- Native input preserves the v0.27.0 background envelope for inline swarms and
  does not itself add an execution mode. Top-level parallel streaming separately adds default-off,
  process-backed top-level parallel live multiplexing. Approval `Decisions`
  remain outside fresh-run input and fail with continuation guidance.
- Native settings admission now validates known agent compatibility before queue or concurrency dispatch, applies attachment authorization and byte limits to request-local and recovered one-shot messages, bounds the complete recoverable envelope before persistence, resolves conversation policies per invocation, and rejects recoverable message attachment profiles that Laravel AI cannot reconstruct faithfully.
- `SWARM_CALLBACKS_ENABLED` is parsed as a boolean, so `off` and `no` now
  disable terminal callbacks.
- The Laravel 13.16 compatibility lane ignores advisory `PKSA-d5tc-s1qs-h781`
  (CVE-2026-102279, fixed upstream only in Laravel 13.30.0) in its temporary lane
  manifest, so it can keep installing the exact 13.16.0 release that proves the
  declared floor. The package's requirements and advisory policy are unchanged, and
  any other advisory against 13.16.0 still fails the lane. Composer's process
  timeout is raised to 900 seconds so the sequential local `composer test` gate is
  no longer killed at the 300-second default.
- Laravel AI's provider-tool filtering is adopted as-is. Laravel AI v1.1.0 and
  later skip a provider tool the selected provider does not support and send the
  request without it, so provider failover keeps working. Laravel AI v1.0.1 and
  earlier throw before any request. Detect the installed behavior with
  `method_exists(\Laravel\Ai\Gateway\TextGenerationLoop::class, 'toolsSupportedBy')`.
  Swarm adds no
  compatibility check of its own and emits nothing for a skipped tool. See
  [UPGRADING](UPGRADING.md#laravel-ai-provider-tool-filtering).
- Seeded `withMessages()` history is bounded per recipient on request-local and
  recoverable admission: 100 messages and 1 MiB encoded by default
  (`swarm.native_agent_settings.max_messages` / `max_message_bytes`), with hard
  ceilings of 1,000 messages and 16 MiB. Recovered worker admission no longer
  rebuilds every configured tool or re-authorizes every conversation in bulk;
  the tool and conversation an invocation uses are still resolved and authorized
  at that invocation.
- `swarm:prune` counts expired native-input envelopes it could not clean up
  (undecryptable payload, unavailable disk, or a failed file delete): the count is
  printed, recorded as `counts.native_inputs_retained` in the `command.prune`
  audit event, and logged with the envelope and run identifiers only.
  `swarm:health` warns while expired envelopes remain unpruned.

### Fixed

- `swarm:health` no longer aborts when its native-input check cannot reach the
  database. The check now returns a failed row instead of throwing, and skips
  database probes under cache persistence when the native-input writers are off.
- The `job.failed` fallback telemetry now covers the native-input and
  native-settings job variants. When one of these jobs failed before its handler
  ran (for example after exceeding its attempts), no `job.failed` was emitted,
  because the queue failure listener only recognised the five base job classes.
- Long-lived queue workers no longer accumulate memory for every package job
  attempt that fails and is retried. The in-process guard that stops a failed
  job's `job.failed` telemetry from being emitted twice kept one entry per failed
  attempt and released it only on the job's final failure, so retried attempts
  (and jobs that later succeeded) left entries behind for the life of the worker.
  The entry is now dropped when the attempt ends, and the guard holds at most 256
  entries regardless. Emitted telemetry is unchanged. (#476)

## v0.27.0 - 2026-09-24

Adopt official Laravel AI 1.0 while preserving Laravel Swarm workflow capabilities.

### Added

- Consolidated [adoption evidence and release-wrap handoff](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-release-evidence.md), linking reviewed core/companion sources, the final installed candidate proof, preservation gates and application-owned migration/rollback boundaries. Publication remains a separate phase.

- Reproducible fresh-application proof for the exact core and four companion candidates, with lock/installed source validation, discovered providers, migrations, workflow/history/replay, Pulse/Filament usage, authenticated MCP resources and vector memory. A separate default-Packagist mode supports later published verification; candidate runs do not establish publication.

- Reviewed compatibility candidates for Pulse 0.1.8, Filament 0.3.0, MCP 0.2.0 and memory-vector 0.2.0, with frozen source/manifests, real reader/provider/protocol checks and independent evidence in [the companion map](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-companion-evidence.md). The [ecosystem proof procedure](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-ecosystem-evidence.md) combines those sources in a fresh application.

- Frozen v0.26.3 producer fixtures and candidate-reader guards for retained workflow state, plus a 54-row preservation ledger. Usage guards distinguish empty reports from no contributors; native hosted-code wire fixtures preserve provider identity and output capture.
- Explicit `0.26-to-0.27` upgrade-assistant recipe preserves the old recipe/default, binds preview and backups to the selected recipe, and provides native/core migration advice. Reviewed optional companion targets preserve constraint style and section, refuse unsupported sources and never add absent packages.
- Application-owned native conversation migration and authorization examples, with semantic fresh/backfill/custom-store/backup rehearsals routed through SQLite and the existing MySQL/PostgreSQL service jobs. Preflight refuses unresolved approvals before DDL; native tables remain outside Swarm capture/sealing/pruning.
- Native conversion preserves row-local repeated tool IDs and edited executed arguments/results. Executed arguments occupy the new single native slot; the original proposal remains in the coordinated backup. This avoids preserving proposal arguments at the cost of misdescribing execution. Tests and the upgrade guide document upstream replay/unanswered-call losses and the non-atomic MySQL DDL boundary.

- Native preliminary function-tool results retain independent event-level denied flags, identity and capture semantics across supported streams. Final-only snapshot pairing keeps cumulative progress out of completed tool history.
- Durable function-tool storage identities isolate repeated native IDs across nodes and retries without changing public IDs. Existing attempt watermarks exclude stale late results; hot/cold replay and snapshots retain the stored target identity.

### Changed

- **Breaking:** require official `laravel/ai ^1.0`. Native implementations accept the released richer input signatures and use `TextUsage`; `ScriptedAgent` keeps its string-only reply contract and deprecated Swarm marker.
- Usage aggregation preserves unknown categories, raw historical report keys and completed workflow work. Mixed legacy/native accounting is unavailable rather than relabeled or partially summed; empty structural groups remain neutral. Native invocation subtotals are retained without claiming completeness across their internal model generations.
- The native ToolCall field guard now explicitly recognizes `thoughtSignature`. Swarm keeps its pinned serialized fields instead of exporting the entire native DTO: opaque provider continuation state remains owned by Laravel AI. Direct and both-mapper tests guard that boundary.
- Native middleware fixtures prove per-generation `PendingStep` transformations while retaining original prompt events, workflow guardrails, side-effect and recovery assertions. Exact Laravel 13.16 and moving official development dependency lanes retain the existing coverage, concurrency, analysis and advisory policies.

### Fixed

- Bound the application-owned conversation conversion example to 10,000 messages per conversation and use linear unmatched-tool ownership lookup, failing before DDL when an application needs a separately rehearsed large-conversation strategy.
- Bound every external command in the published-ecosystem proof and preserve partial timeout output, so a stalled Composer or application process fails with an actionable log instead of hanging indefinitely.
- Distinguish corrupt upgrade backups from a valid backup created for another recipe/target, without exposing manifest contents.

Upgrade workers and readers together. Older readers may discard preliminary and
event-level denied evidence; preserve compatible readers and backups before any
rollback. See [v0.27.0 upgrade guidance](UPGRADING.md#upgrading-to-v0270).

## v0.26.3 - 2026-09-23

Preserve native provider-tool activity across streaming, replay, and broadcast,
with workflow attribution, bounded capture, and durable attempt history.

### Added

- **Provider-tool activity** preserves native event and item identifiers, type/status, provider, timestamps, invocation, and workflow attribution through supported streams, completed event collections, replay, and all broadcast helpers. These are observations of provider activity, not fabricated function-tool results or approval continuation.
- **Bounded, private payloads** apply output capture rules to structured data, distinguish empty, withheld, limited, and unavailable payloads, and seal database envelopes without a schema change. Event, step, and nesting limits bound arbitrary data before serialization.
- **Durable attempt evidence** keeps repeated native IDs and interleaved activity distinct across nodes and attempts. Invalidation markers exclude superseded activity from effective evidence, including late events, while retaining audit history through hot and cold replay.

### Changed

- **Replay compatibility** retains durable attempt metadata for cold invalidation anchors without changing existing event wire shapes. Older readers can skip the new event types; that does not preserve their evidence during rollback. Existing archives that already lost attempt metadata cannot be repaired by this upgrade.
- **Provider payload redaction** withholds arbitrary keys as well as values, since keys can contain sensitive content. Payloads that exceed limits are withheld whole instead of presenting incomplete JSON as complete evidence; identity and availability remain visible.
- **Operational guidance** documents capture, payload limits, supported execution modes, broadcast, mixed readers, and the new provider envelopes in the APP_KEY rotation inventory. Agent guidance now distinguishes provider payload withholding from function-tool/reasoning redaction. Existing cold archives remain exempt from ordinary TTL pruning; explicit tiered replay deletion removes both hot and cold activity.

No new migration or dependency change is required. Upgrade workers and event readers
together, and retain readers and backups that can interpret the new evidence before
rolling back. See [provider-tool events](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/provider-tool-events.md) and the
[upgrade instructions](UPGRADING.md#v0263-provider-tool-event-readers).

## v0.26.2 - 2026-09-22

Preserve native citation evidence throughout a swarm run, and keep the full
coverage suite within its existing memory limit with Pest 5.

### Added

- **Final and per-step citations** preserve native URL/title evidence through ordinary responses, completed streams, queued history, durable recovery, replay, and broadcast. Immutable evidence distinguishes available, partial, withheld, unavailable, and legacy unknown data.
- **Source attribution** retains native event identity and original agent-output ranges. Final sources follow actual output contributors; earlier-step sources stay separate. Ranges are not shifted onto combined, rewritten, or truncated output, avoiding attribution the provider did not supply.
- **Capture and persistence** reuse output capture rules and designated database encryption for citation evidence. Five existing tables gain nullable columns without inventing historical sources; optional store capabilities preserve existing custom-store contracts.
- **Bounded evidence** uses per-invocation count and byte limits, reporting partial availability when a limit is reached.

### Changed

- **Storage health checks** verify active citation columns, including optional stream checkpoint storage, before provider invocation and through `swarm:health`. Portable `longText` columns accommodate accepted evidence plus encryption overhead on MySQL.
- **Completed stream responses** retain their executed steps. Step and stream end events carry citation evidence; older rows and payloads read as unknown.
- **Pest 5 development tooling** keeps the full coverage suite at a 1 GiB limit and 80% floor. Separate PHP 8.4/8.5 jobs verify the full suite, process concurrency, and static analysis on exact Laravel 13.16.0 with a temporary Pest 4 toolchain. Runtime requirements are unchanged.

### Fixed

- **CI token permissions** explicitly restrict the test and Laravel 13.16 compatibility jobs to repository content reads.
- **Operational evidence guidance** now inventories nested citation ciphertext for APP_KEY rotation and requires decoded-evidence verification before retiring the old key. Cold archive retention guidance explicitly distinguishes application-owned deletion from hot-row TTL pruning.

Run the additive migration before starting upgraded workers, then drain and restart
existing workers. Older code can discard citation evidence: retain the new columns
and replay data during rollback. See [citation evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/citations.md) and the
[upgrade instructions](UPGRADING.md#v0262-citation-evidence) for capture, retention,
rollout, and rollback limits.

## v0.26.1 - 2026-09-21

Preview and safely apply application upgrade guidance.

### Added

- **Upgrade assistant:** `swarm:upgrade` and the standalone `swarm-upgrade` CLI
  inspect application manifests, locks and installed metadata for the v0.25-to-v0.26
  recipe. Human and JSON reports show exact dependency edits and the remaining
  application, Laravel AI and operational verification steps. The standalone
  entry point runs from the release archive without booting the target application.
- **Guarded dependency fixes:** explicitly selected edits require the reviewed
  preview digest and approval. Malformed or conflicting metadata blocks mutation;
  writes preserve unrelated bytes, ownership and permissions, retain private
  backups, and support a restore that refuses to overwrite later edits. Temporary
  replacement files stay beside the manifest to preserve atomic replacement.

See the [upgrade assistant](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md) for usage, exit codes and
backup retention. Chosen: mechanical dependency edits with manual runtime
verification; rejected: automatic application rewrites or treating a manifest
restore as package/data rollback. This release changes no orchestration behavior,
schema or configuration default and introduces no breaking changes.

## v0.26.0 - 2026-09-21

Selective adoption of official Laravel AI ^0.11.2 while preserving supported
Swarm capabilities, with native boundary compatibility and upgrade evidence.

### Added

- **Upgrade and dependency evidence:** fixtures execute v0.25 serialized jobs and sealed active rows against
  the adoption candidate, and candidate-written rows through historical readers.
  A custom native conversation store preserves text/tool history while Swarm
  capture remains disabled; actual database history redaction is asserted
  (review C5-F1). Minimum/current and official moving-dev CI lanes
  verify lock and installed-source provenance before running hard gates, including
  MySQL/Postgres concurrency checks. See the [upgrade evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-0112-upgrade-evidence.md)
  for exact bounds, companion manifest limitations and the separate post-main gate.
  Chosen: refuse semantic downgrade after corrected evidence; rejected: treating
  parseable rows as rollback safety or deleting evidence to permit rollback.

- **Retained workflow coverage:** preservation evidence for all 30 retained Swarm responsibilities and eight
  selected native integrations under official Laravel AI 0.11.2. Native HTTP
  tests cover middleware/options, deferred tool discovery, structured routing,
  conversation memory and repeatable effects on workflow retry. Baseline tests
  characterize signal capture/crash windows, stranded child claims and concrete
  durable-store requirements; they do not expand those guarantees. See the
  [row-to-evidence report](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-0112-preservation-evidence.md).

### Changed

- **Development version:** update the `dev-main` branch alias from `0.25.x-dev`
  to `0.26.x-dev` so development installs identify the current release line.

- **Documented adoption contracts:** reconcile streaming topology, default versus coordinated queue execution,
  unavailable queued whole-workflow callbacks, and the resume job's durable retry
  profile with their owning sources. Bound queue restarts to the actual duplicate/coordination path (review C6-F1), and stream resume to readable checkpoints and selected frozen memory, without byte-identical output or effect-deduplication promises (review C6-F2). Supported stream callbacks and lifecycle
  completion examples remain. Publish the [complete 44-row disposition and deletion
  evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-0112-release-evidence.md), native tool/history/privacy boundaries,
  and upgrade limits. Chosen: source-backed bounded adoption; rejected: broad runtime
  deletion or treating green PR tests as release readiness. C6 is docs-only; existing
  reference tests plus independent semantic review verify the change. Companion
  publication is verified separately under C5-R1 with fresh Packagist-only
  installation against published core v0.26 and all four companions. A separate
  post-main moving-dev nightly must pass before core tagging; component and PR
  checks do not replace either release gate.

- **BREAKING:** require official `laravel/ai ^0.11.2` and drop the 0.10 line.
  PHP and Illuminate constraints are unchanged; deploy or roll back the
  dependency and Swarm code together after draining workers (see UPGRADING.md).
- **Intent-only fakes:** replace the removed vendor fake pending dispatch with a small internal Swarm
  fake, preserving response types, fluent routing, intent assertions, and inert
  destruction. Real job execution is tested separately with native agent fakes;
  wrapping native jobs or adding queued completion callbacks was rejected
  because Swarm fakes must remain intent-only.

- **Native approval boundary:** reject unsupported native tool-approval outcomes before
  the affected Swarm step/node/branch is recorded as successful. Native
  `ApprovalNotResumableException` also bypasses retries. Durable run/branch
  policies and all affected queue jobs cannot automatically retry these outcomes,
  even with tries > 1; permitted partial parents still use successful siblings.
  Detection can follow tool effects and ordinary captured tool events. Chosen:
  explicit failure with operator-controlled restart; rejected: silent success,
  automatic effect replay or a synthetic continuation API. Native HTTP, process,
  real-job and negative-control proof covers the boundary. See
  [native approval outcomes](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-outcome-boundary.md) and UPGRADING.md.

### Fixed

- Preserve native approval rejections when job failure telemetry also throws
  (readiness READY-R3). The original rejection reaches the permanent-failure
  guard instead of an ordinary telemetry error allowing a worker retry. Chosen:
  retain the original native failure even if telemetry is incomplete; rejected:
  repeating possible tool effects to recover telemetry. Actual database-worker
  tests with five allowed tries cover both native exception types, all five
  package jobs, failed telemetry lookups and failed telemetry-state writes;
  ordinary failure retry behavior remains unchanged.

- Remove remaining source-comment promises of crash-safe tool-call capture and
  byte-identical resumed output; link replay handling to its owning sources.
  Remove the stale configuration-doc statement that C6-R1 is still open
  (readiness READY-R1, READY-R2). These corrections leave executable PHP unchanged.

- Correct queue-setting ownership and conditional retry/replay source comments
  (review C6-R1, C6-R2). Link execution and memory-selection behavior to their owning
  sources; remove byte-identical output and crash-safe flush promises. This changes
  comments only, with no executable code or configuration-value changes.

- Make the unknown-stream test fixture implement the native `StreamEvent`
  contract while retaining its unknown type and secret privacy sentinel. This
  corrects moving-dev test input without changing production event handling.

- **Stream outcome evidence:** preserve native streamed tool-result `denied` and `failed` flags through full,
  redacted and skipped capture and historical/hot/cold replay, for sequential
  and static-hierarchical streams. Existing native event identities, outcome
  vocabulary, usage accounting and callback stages remain unchanged. Chosen:
  retain native evidence with additive reader fields; rejected: dropping flags,
  inferring failure from text, or introducing a second telemetry collector.
  Controlled native HTTP, interleaved generator/Fiber, teardown, storage and
  old-reader tests cover the boundary. Old readers parse new rows but lose the
  correction: after corrected evidence is persisted, retain a compatible reader
  or return to reviewed design before downgrade. Worker drain alone is
  insufficient. Error text still follows capture policy (review C3-F1). New
  parity tests attribute coverage to their mapping/reader targets without changing
  test execution or the coverage threshold (review C3-F2). See UPGRADING.md.
- Preserve rejected native approval outcomes across fallible failure listeners,
  snapshot cleanup and parent joins (review C2-F1); classify approval events as
  rejected in the upstream event inventory (review C2-F2).
- Inspect all built-in process/fork batch outcomes before choosing a failure so
  an earlier ordinary error cannot hide a sibling approval rejection (review
  C2-F3). Sync short-circuit and custom-driver behavior stay unchanged. Keeping
  only the first concurrent error was rejected because it can permit retries
  after tool effects; real-process and actual queue-worker tests cover the choice.

## v0.25.0 - 2026-09-03

Durable-execution correctness and documentation integrity, carrying the work
deferred from v0.23.0: the child-swarm dispatch race, overlap protection for the
two commands the package tells you to schedule, an explicit `laravel/ai`
pre-1.0 compatibility policy, PR-time validation of the package's own
documentation references, a companion vector-memory compatibility release, and
PHP 8.4 support across core and the first-party companion ecosystem.
The child operational-input question and dispatch strand moved to v0.26.0 on
2026-07-29; CI quality gates moved to v0.26.0 on 2026-09-02.

### Added

- **The package's documentation references are now validated on every pull
  request.** Nothing checked them before: `src/` carries ~600 `{@see}`
  references plus file paths, Artisan command names and stated requirements
  quoted in prose, and PHPStan has no phpdoc reference rules. v0.23.0 showed the
  cost — `AGENTS.md` pointed every agent at a review skill that is not
  installed, listed 8 of the package's 29 Artisan commands, and carried stale
  dependency pins. All mechanically checkable; none checked.

  `tests/Unit/DocumentationReferenceTest.php` asserts four things: every
  `{@see}` in `src/` resolves to a real type, member, constant or function;
  every repository path named in a source comment or a relative markdown link
  exists; every documented `php artisan` command in this package's own
  namespaces is registered by it; and the README's stated requirements agree
  with `composer.json`. Failures name each offender with its file and line — a
  corpus-total assertion is insufficient, as a `>= 11` floor in this repo once
  demonstrated by passing while every generator stub beneath it was broken.

  **Scope is referential only, by design.** These checks answer "does the thing
  this sentence points at exist" and nothing more. They cannot catch a semantic
  claim that was false when written, which was the other half of the v0.23.0
  defects. A green run means the references resolve, not that the documentation
  is true — the test says so in its own docblock, so the next reader does not
  assume broader coverage.

  Each check is narrow on purpose, because an over-eager reference check
  produces false positives, gets suppressed, and then reports green while
  testing nothing. Facade members, global functions, unimported package types
  and uninstalled optional dependencies all resolve rather than failing;
  `config/*.php` paths are excluded because every one named in prose except
  `config/swarm.php` belongs to the consuming application; and the requirements
  check reads only the README's `## Requirements` block, so prose that
  legitimately cites an older version — "the MCP tools added in `laravel/ai`
  0.8" — is not mistaken for a stale pin. Each check was verified to fail
  against a deliberately broken reference of its own kind.

### Changed

- **PHP 8.4 is now supported across Laravel Swarm and its first-party
  companions (#493).** Core lowers its runtime requirement from `^8.5` to
  `^8.4`, removes the inaccurate claim that it depends on PHP 8.5 language
  features, and tests PHP 8.4 and 8.5 against latest and lowest supported
  dependency sets. The minimum-runtime database and process-concurrency lanes
  run on PHP 8.4. Compatibility patch releases for the installer testkit, MCP,
  Filament, Pulse, and vector-memory companions carry the same runtime matrix.
  PHP 8.3 is not part of the supported range.

- **Composer's `dev-main` branch alias now identifies the v0.25 development
  line.** It previously remained on `0.23.x-dev`, so consumers testing the main
  branch through a `^0.25@dev` constraint could not resolve it as v0.25.

- **The Guzzle conflict floor now excludes every release affected by
  CVE-2026-69246.** Composer can no longer select versions below 7.15.2 or the
  vulnerable 8.0.0 release through Laravel's transitive HTTP dependency.

- **The pull-request checklist now matches the release workflow.** Every PR is
  directed to the active version's `- unreleased` section; the stale docs/chore
  exemption and nonexistent generic `## Unreleased` target are gone.

- **Laravel AI compatibility is now an explicit, single-minor-line policy
  (#435).** Because `laravel/ai` is pre-1.0, every patch and minor dependency
  update is an integration-test event, but testing does not expand the declared
  Composer range. Laravel Swarm supports one validated Laravel AI minor line at
  a time; a new breaking minor becomes supported only when a later Swarm release
  explicitly adopts it after validation. v0.25.0 remains on
  `laravel/ai ^0.10.3`; Laravel AI 0.11 is a separate architectural adoption,
  not a dual-version compatibility promise.

- **Cross-component docblock claims are now an explicit review blocker (#452).**
  `AGENTS.md` asks reviewers whether a docblock asserts something about a file
  it is not in, permits comments that explain their own code, and directs
  duplicated claims about another component's API, behavior, or infrastructure
  back to the owning source. The Docs engineer review lens now applies the same
  check. This is deliberately a manual reminder: the documentation-reference
  test added in #450 proves that references resolve, not that semantic claims
  are true.

- **Five dead `{@see}` references in `src/` corrected**, all found by the new
  check on its first run. `DatabaseDurableRunStore` pointed at
  `openForDisplay()` twice as though it owned the method (it is on
  `SwarmPersistenceCipher`) and at `openChildContextForDisplay()`, which exists
  nowhere — the real helper is `openContextTopLevelInputForDisplay()`.
  `StreamStepAccumulator` pointed at `SequentialRunner::mapStreamEvent()`, a
  method that no longer exists; the mapping lives in `StreamEventMapper::map()`.
  `PhpStanTypeAliases` used `{@see}` for `@phpstan-import-type`, which is an
  annotation rather than a symbol. No behaviour changes.

- **Vector-backed memory remains installable with the current core release.**
  Companion package `builtbyberry/laravel-swarm-memory-vector` v0.1.2 widens its
  core constraint through `^0.25` while retaining Laravel AI support through
  `^0.10.3`; v0.1.3 adds PHP 8.4 support while preserving that compatibility.
  The published v0.1.3 suite passes against the supported range endpoints,
  core v0.20.0 and v0.24.1, and its PHP 8.4 candidate proof passed against
  immutable core commit `97bf2267ca347ce3886c81c9d72d3e6ac05ddb89`
  before release handoff. A final Packagist-only proof follows the core v0.25.0
  tag, as tracked by #493.

### Fixed

- **BREAKING (relay/recovery operations): `swarm:recover` and `swarm:relay` now own finite overlap protection (#454).**
  Scheduler scaffolding already used `withoutOverlapping()`, but that mutex was
  editable application code, applied only to scheduler-launched copies, used the
  scheduler's cache store, and previously inherited Laravel's 24-hour crash
  expiry. Manual, supervisor, and job-driven invocations had no command-owned
  protection at all.

  Both commands now acquire distinct finite atomic cache leases before entering
  their sweep. Contention emits `status: skipped_overlap`, warns, exits non-zero,
  and never calls the recovery manager or either outbox. Array, null, failover,
  and non-lock-capable stores fail before work rather than simulating safety.
  `SWARM_COMMAND_OVERLAP_STORE` selects the store; file locks cover one host,
  while multi-host deployments require a shared atomic store. The one-hour
  `SWARM_COMMAND_OVERLAP_LEASE_SECONDS` default must exceed the application's
  worst-case invocation: hard crashes unblock at expiry, and an invocation that
  outlives its lease is no longer protected.

  The installer and every shipped scheduling example now use relay every minute,
  recovery every five minutes, and derive `withoutOverlapping()` minutes from the
  configured command lease as defense in depth. This finite scheduler expiry stays
  aligned when the lease changes instead of inheriting Laravel's 24-hour default.
  Deterministic process-concurrency coverage proves
  a second OS process cannot enter during the lease and that a hard-crashed holder
  stops blocking after expiry; command integration tests pin both keys, evidence,
  exit codes, unsafe-store failure, and owner-safe exception release.

- **BREAKING (non-interactive CLI): console commands no longer hang forever on a stdin that cannot answer.** A
  command that prompts with no terminal behind it did not fail — it blocked
  indefinitely, which in CI or a test lane reads as a stuck runner rather than a
  failure. Diagnosed by sampling a hung process: 2266 of 2313 samples sat inside
  `stream_select()`, in Symfony's `TerminalInputHelper::waitForInput()`.

  What blocks is narrower than "stdin is not a terminal". The busy-wait is keyed
  on the *identity of the stream*: `QuestionHelper` reads
  `$input->getStream() ?? \STDIN`, and `TerminalInputHelper` only spins when
  that stream's uri is `php://stdin`. So every prompting command now detaches an
  unanswerable stdin in `initialize()` — if the input has no stream of its own
  and this process has no terminal, it is given an empty in-memory stream. The
  busy-wait becomes unreachable, the question reads EOF, and the prompt returns
  its own declared default, or aborts loudly where an argument is required.

  This changes only what a prompt READS FROM, never whether it is asked, so
  behaviour on a non-terminal run is unchanged: `laravel/prompts` already
  returned its declared default there, and every command still reaches the same
  branch it reached before. An operator at a real terminal is unaffected —
  the hook does not fire when stdin is a TTY.

  Covers all four generators (`make:swarm`, `make:swarm:swarm`,
  `make:swarm:agent`, `make:memory-tool`) including the framework's inherited
  prompt for a missing argument, which fires before `handle()` runs, plus
  `make:swarm:blueprint`, `swarm:audit:reconcile` and the five
  `swarm:install:*` sub-installers.

  Note the condition arming the blocking fallback is
  `windows_os() || $app->runningUnitTests()`, and `runningUnitTests()` is
  `$app['env'] === 'testing'` — a shipped configuration value, not "PHPUnit is
  running". An application deployed with `APP_ENV=testing` arms it in
  production, so this was never a test-only concern.

  **One behaviour change, and it is a regression:** a piped answer is no longer
  read. `echo yes | php artisan swarm:audit:reconcile --dismiss=42` previously
  confirmed and now declines. Nothing can distinguish a pipe that will deliver a
  line from one that never will — the read blocks either way — so the choice is
  between losing piped answers and hanging indefinitely. See `UPGRADING.md`;
  `--force` is the replacement.

- **BREAKING (custom `DurableRunStore` implementations): race-safe child-swarm dispatch makes the dispatch marker an ownership claim,
  and the claim — not the error classifier — decides who dispatches.** A durable
  child could be dispatched twice, and the loser would bury the winner. More than
  one worker can reach a child's dispatch: `swarm:recover` sweeps children the
  parent may be inline-dispatching at that instant, and the scheduler-level
  `withoutOverlapping()` the installer scaffolds serialises neither a sweep against
  an inline dispatch nor two hosts unless its cache store is shared. Both saw `find() === null`,
  both called `dispatchDurable()`, and the loser caught the unique-key
  `QueryException` and wrote `failed` over the **winner's live child**, releasing
  the parent's wait with `child_failed` while that child executed normally — so
  under a fail-run policy the parent failed while its child was running. No
  infrastructure fault was required. `SwarmChildStarted` also fired
  unconditionally, so a re-dispatched intent emitted it twice.

  `markChildRunDispatched()` now returns whether the caller won the conditional
  claim (which is also guarded on status, so a child that already reached a
  terminal state cannot be claimed and dispatched), and only that winner dispatches or emits `SwarmChildStarted` — a
  duplicate `start()` is unreachable rather than something to recognise from a
  driver-specific SQLSTATE after the fact. Every exit that does not leave a run
  dispatched hands the claim back through the new
  `DurableRunStore::releaseChildRunDispatch()`.

  A throwing application listener for `SwarmChildStarted` is logged and isolated
  after the child run has been dispatched, so it cannot fail or replay the
  parent. The failure also emits `child.started_delivery_failed` audit evidence
  with capture-gated diagnostics; a failure of that evidence sink is logged but
  cannot invalidate the authoritative child dispatch. Start notification is
  deliberately at-most-once; observers that need an exhaustive view must
  reconcile child run state or consume terminal events.

  The claim does **not** expire, and one narrow strand is knowingly left open: a
  worker killed uncatchably between claiming a child and committing its run —
  SIGKILL on deploy, `queue:work --timeout`, OOM, eviction — leaves a claim
  nobody hands back, and that child is not re-dispatched. Re-dispatching it would
  mean a recovery sweep building the child's input from the stored
  `context_payload`, which is the capture/evidence view and is `[redacted]`
  whenever `swarm.capture.inputs` is `false` (the default) — so the sweep would
  run the child on the literal sentinel and return a confident wrong answer
  instead of failing. Closing the strand therefore waits on separating a child's
  operational input from its evidence view; `UPGRADING.md` documents the window,
  how narrow it is, and how to recover a parent stuck behind it.

  `updateChildRun()` now returns whether it wrote and accepts an optional
  expected-status set; the failure path uses it so a child that finished under
  another worker is not overwritten with `failed`, and the parent is reconciled
  only when this worker actually owns the terminal write. A dispatch that fails
  *after* `start()` committed the child's run — reachable because the queue write
  happens at `PendingDispatch` destruct — no longer marks that child failed
  either; it is left to `recoverable()`, which is the same reasoning the run-row
  gate applies. Both of those, and a claim that cannot be handed back, are now
  logged rather than silently swallowed.

  Covered by regression tests that fail without the fix, plus a
  `tests/ProcessConcurrency` lane racing four real OS processes for one child's
  claim.

  Dispatch failures otherwise stay **terminal** for now: the retry path is gated
  on separating a child's operational input from the capture/evidence view,
  because a swept retry re-reads a `[redacted]` input under
  `swarm.capture.inputs=false` and would run the child on the literal sentinel.

  Custom `DurableRunStore` implementations must update four signatures — see
  `UPGRADING.md`.

## v0.24.1 - 2026-08-24

Documentation-only correction. No code, configuration, or dependency changes —
v0.24.1 is byte-identical to v0.24.0 outside `README.md`.

### Fixed

- **README stated the wrong `laravel/ai` floor.** v0.24.0 raised the requirement
  to `^0.10.3` but the `## Requirements` block still read `^0.9`, so the page
  rendered on GitHub and Packagist understated a hard constraint and pointed
  readers at the v0.20.0 changelog entry for adoption notes that now live under
  v0.24.0. The surrounding prose about which `laravel/ai` lines are supported,
  and about stability configuration, is corrected to the 0.10 line alongside it.

  The check that catches this class of drift — `DocumentationReferenceTest`,
  added for the next release — is not on `main` yet, which is why v0.24.0 could
  ship with the mismatch in the first place.

## v0.24.0 - 2026-08-14

Compatibility-only upgrade of `laravel/ai` from `^0.9` to `^0.10.3`. The bump
widens the `Contracts\Agent` prompt-family signatures to laravel/ai's new
`Approvals\Decisions|string` first parameter (the human-in-the-loop resume path)
and triages the new `ToolApprovalRequest` streaming event; adopting 0.10's
additive features and its human-in-the-loop approval flow is deliberately out of
scope.

### Changed

- **BREAKING: Requires `laravel/ai` `^0.10.3`** (previously `^0.9`). laravel/ai 0.10 widens the
  `Agent` contract's prompt-family methods — `prompt()`, `stream()`, `queue()`,
  `broadcast()`, `broadcastNow()`, `broadcastOnQueue()` — so their first parameter is
  now `Laravel\Ai\Approvals\Decisions|string` (the human-in-the-loop approval-resume
  path). Because `BuiltByBerry\LaravelSwarm\Contracts\Agent` extends the vendor
  contract, any agent implementing it directly — or overriding those methods on a
  `ScriptedAgent` subclass — must widen its own first parameter to match. Agents that
  subclass `ScriptedAgent` and override only `reply(string)` are unaffected. See
  `UPGRADING.md` for details.

### Fixed

- **Triaged laravel/ai 0.10's new `ToolApprovalRequest` streaming event.** The upstream
  event set that the streaming runners' triage is pinned against grew, so the
  `LaravelAiStreamEventSetTest` guard failed until the new class was classified. It is
  triaged as *ignored*: Swarm does not adopt human-in-the-loop in this release, so the
  event flows through the runners' existing log-once breadcrumb (class name only, no
  payload) and needs no runner change.

## v0.23.0 - 2026-07-20

Compatibility and correctness: `laravel/ai` agents drop in unchanged, plus
documentation, dependency and CI fixes that close gaps between what this
repository says and what it does.

### Added

_Nothing._ This release adds no public API, configuration key, or command. Its
one new test (the documented-Artisan-invocation guard) ships with the fix it
protects, under **Fixed** below.

### Changed

- **Tightened `minimum-stability` from `dev` to `stable` in `composer.json`, and
  stopped telling applications to loosen their own.** The `dev` floor was inert —
  `prefer-stable: true` already resolved every dependency to a stable tag, and no
  package in the tree requires a dev version. Composer reads `minimum-stability`
  from the **root** package only, so this is hygiene for Swarm's own resolution
  and has no direct effect on a consuming application. The consumer-facing half
  is documentation: `README.md`, `UPGRADING.md`, `docs/getting-started.md` and
  `docs/advanced-setup.md` instructed applications to set
  `"minimum-stability": "dev"` in their own `composer.json` on the premise that
  `laravel/ai` ships dev-tagged releases. It ships stable tags on the 0.9 line —
  a strictly-stable root resolves `laravel/ai ^0.9` to `v0.9.1` with no stability
  flags — so that instruction was needlessly loosening the resolution floor of
  every consumer's entire dependency tree. All four sites now say no special
  stability configuration is required. Verified against both the default and
  `--prefer-lowest` resolutions, and against an explicit dev-branch requirement
  (Composer adds its own stability flags for those, so dev-branch CI lanes are
  unaffected). No dependency versions changed.
- Bumped `extra.branch-alias.dev-main` from `0.22.x-dev` to `0.23.x-dev`, so an
  application tracking `dev-main` resolves under a `^0.23` constraint.
- **`AGENTS.md` corrected against the codebase.** The contributor/agent guidance
  had drifted: it pointed at a code-review skill that is not installed, and left
  the topic-branch convention ambiguous about the `v` prefix (topic branches drop
  it, the release branch keeps it). Both are now stated correctly. Five sections
  that duplicated the codebase — pinned dependency versions, an Artisan command
  list covering 8 of 24 commands, a `src/` directory tree, the checkout path, and
  a capability summary — were replaced with pointers to the source of truth, so
  they cannot silently go stale again. No runtime or public-API change.

### Fixed

- **The documented `--single` flag for `make:swarm:swarm` never existed.** Eight
  sites — the `PendingRun` docblock, the execution-modes and cookbook docs, the
  Laravel Boost guidelines and skill, and `UPGRADING.md` — told you to author a
  one-agent swarm by passing `--single` to that command. It has no such option
  and errors out. The flag exists only on the deprecated `make:swarm`
  alias, where it scaffolds an *agent* rather than the swarm class every one of
  those sites was pointing at. All eight now say what actually works:
  `php artisan make:swarm:swarm YourSwarm`, returning a single agent from
  `agents()` — the default sequential scaffold is already the one-agent shape,
  and no dedicated flag is needed.

  The v0.22.0 CHANGELOG entry below still carries the original wording; released
  entries are historical record and are not rewritten.

  A new test asserts that every package Artisan command and option this repo
  documents actually exists, so a documented-but-nonexistent invocation now
  fails on the pull request that introduces it.

- **Plain `laravel/ai` agents work with Swarm again.** Every public entry point
  and runner gate type-hinted the swarm-owned `Contracts\Agent` marker. Because
  interface inheritance runs one way, a class implementing only
  `Laravel\Ai\Contracts\Agent` was not an instance of that marker, so Swarm
  rejected it — at `Swarm::agent()`, in the parallel and hierarchical runner
  gates, in the hierarchical route planner, and inside the memory view. This
  contradicted the documented "drop in unchanged" behaviour. Swarm now
  type-hints the vendor contract throughout, so existing Laravel AI agents run
  through a swarm without modification.

  `BuiltByBerry\LaravelSwarm\Contracts\Agent` remains as a `@deprecated` alias
  and still extends the vendor contract, so agents written against it since
  v0.5.0 keep working unchanged; it is slated for removal in v1.0. The v0.5.0
  upgrade note that required migrating to the marker is reversed. **One
  breaking change**: custom `MemoryPropagationPolicy` implementations must
  re-type their `present()` agent parameter to the vendor contract — see
  [UPGRADING.md](UPGRADING.md#upgrading-to-v0230).

- **Nightly Laravel-dev CI lane now actually runs.** The `nightly` workflow
  required `laravel/framework:dev-main` plus twelve `illuminate/*:dev-main`
  aliases, but no such branch is published — every run failed to resolve
  dependencies, and a job-level `continue-on-error` reported those runs as
  successful, so the lane installed nothing and executed no tests from the day it
  was added. It now requires `laravel/framework:13.x-dev` (the framework
  `replace`s the `illuminate/*` splits, so the individual requires were
  unnecessary), no longer swallows failures, and fails loudly if the resolved
  framework is not a dev build. This lane is CI-only and does not affect the
  published package.

## v0.22.0 - 2026-07-18

Developer-experience release: smooth the paved road so the governed path is the
easiest path. A single agent — or an inline, class-free swarm — can now run
through the full audited Swarm pipeline (audit, guardrails, capture, telemetry,
encrypt-at-rest) without authoring a `Swarm` class, with matching improvements to
the generators, testing helpers, IDE/static-analysis support, docs, and
first-class Laravel Boost AI guidelines and skills. Purely additive — no
migration, config, or dependency changes.

### Added

- **Class-free entry points.** `Swarm::agent($agent)` runs a single agent through
  the full governed pipeline without a `Swarm` class, and
  `Swarm::sequential([...])` / `Swarm::parallel([...])` /
  `Swarm::hierarchical($coordinator, [$workers])` do the same for inline
  multi-agent swarms. Governed identically to a class-based swarm; per-call
  `->guardrails([...])` is additive to the globally configured guardrails. The
  class-free builders expose the **in-process** modes — `prompt()`/`run()`,
  `stream()`, `broadcast()`/`broadcastNow()`. For queued or durable execution,
  author a one-agent Swarm class (`make:swarm:swarm --single`); background
  execution needs a container-bound class to survive job re-resolution. See
  [Execution Modes](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/execution-modes.md#single-agent-swarmagent) and the
  [Cookbook](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/cookbook.md).
- **Testing.** `SwarmFake::interceptSwarmAuditSink()` returns a recording
  `RecordingSwarmAuditSink` with `assertAuditChain()`, `assertEmittedAudit()`,
  `assertNotEmittedAudit()`, and `assertStepCount()` to assert the governed audit
  trail a run emitted. See [Testing](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/testing.md).
- **`swarm:health`** gained governed-by-default checks (guardrails resolvable,
  audit sink reachable, capture policy sane), included in `--json`. See
  [Maintenance](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md).
- **Interactive `make:swarm`** guides single-agent vs. multi-agent and prompts
  for topology, with a `--single` scaffold; non-interactive / `--no-interaction`
  usage is unchanged. See [Generators](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/generators.md).
- **Laravel Boost.** Ships AI guidelines (`resources/boost/guidelines/core.blade.php`)
  and a `swarm-development` agent skill, auto-loaded by a consuming app's
  `php artisan boost:install`.
- IDE-autocomplete `@method` annotations for the fluent builders on the `Swarm`
  facade; a repo-wide docs cohesiveness pass and a new DX cookbook.

### Changed

- Bumped `extra.branch-alias.dev-main` to `0.22.x-dev`.

## v0.21.0 - 2026-07-16

Adopts four capabilities from the `laravel/ai` ^0.9 line that the v0.20.0 upgrade
made available but left unexploited: broadcast suppression via the
`#[WithoutBroadcasting]` attribute, filesystem agent tools alongside
Recall/Remember, richer hierarchical-coordinator schemas via native `anyOf`, and
tightened static analysis across the `laravel/ai` collection boundary.

### Added

- **Broadcast suppression via `#[WithoutBroadcasting]`.** A swarm can now declare
  `laravel/ai`'s `#[WithoutBroadcasting(SwarmTextDelta::class, ...)]` attribute to
  keep high-frequency stream-event types out of the broadcast. All three broadcast
  helpers (`broadcast()`, `broadcastNow()`, `broadcastOnQueue()`) honor it.
  Suppression affects broadcast delivery only — the events still flow through the
  returned stream and crash-replay persistence, and suppressed events emit no
  `broadcast.event` telemetry. See [docs/streaming.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#suppressing-event-types-from-broadcast).
- **Filesystem agent tools.** A `HasSwarmFilesystemTools` concern exposes Laravel
  AI's filesystem tools (`ReadFile`, `WriteFile`, `ListFiles`, `DeleteFile`,
  `CopyFile`, `FileExists`, `GetFileMetadata`, `GetFileUrl`) to agents, every
  operation scoped to a single configured Filesystem disk. Governed by the new
  `swarm.filesystem.tools` config: disabled by default and inert until you name a
  `disk` (no default), with a per-tool toggle each. Model-supplied paths are
  disk-relative and cannot traverse outside the disk root, and Swarm logs a
  warning if the configured disk is a broad default (`local`/`public`). See
  [docs/filesystem-tools.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/filesystem-tools.md).
- **`RoutePlanSchema` for richer hierarchical coordinator schemas.** A reusable
  helper (`BuiltByBerry\LaravelSwarm\Routing\RoutePlanSchema`) that types each
  route-plan node variant (worker, rollup, parallel, finish) and combines them
  with `laravel/ai` ^0.9's native `anyOf`, so a coordinator with a known node
  skeleton can constrain the model to a valid node shape up front instead of
  relying solely on post-hoc validation. The hierarchical-support-triage example
  now uses it. `HierarchicalRoutePlanner` remains the authoritative validator.
  See [docs/hierarchical-routing.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/hierarchical-routing.md#constraining-node-shape-with-anyof).

### Changed

- Dropped now-redundant local `@var` overrides in `SnapshotToolCallNormalizer`:
  `laravel/ai` ^0.9 types `TextResponse::$toolCalls` / `$toolResults` as
  `Collection<int, ToolCall>` / `Collection<int, ToolResult>`, so the element
  types now flow across the boundary without hand-maintained casts. Internal
  only — no behavior change; PHPStan level 7 stays clean.

## v0.20.0 - 2026-07-13

Upgrades the `laravel/ai` dependency to the v0.9 line. This is the first Swarm
release to require `laravel/ai ^0.9` (v0.9.0); support for the 0.8 line is
dropped. No Swarm source changes were required — the bump is verified against
the full test suite (1919 passing) and PHPStan level 7 — but because Swarm does
not isolate your application from Laravel AI, treat it as an integration-test
event. See [UPGRADING.md](UPGRADING.md#upgrading-to-v0200) for the checklist.

### Changed

- **Requires `laravel/ai ^0.9`** (was `^0.8`). laravel/ai v0.9.0 consolidates
  provider tool-calling onto a shared `TextGenerationLoop` / `StepTextGateway`,
  switches Anthropic to native structured outputs by default (default text model
  now Claude Sonnet 5), adds collection generics across response and streaming
  events, and introduces new capabilities — filesystem tools for agents, a
  `WithoutBroadcasting` stream-event attribute, native `anyOf` structured-output
  schemas, and a configurable OpenAI-compatible provider. None of laravel/ai's
  breaking changes (the removed `TextGateway` contract; the Anthropic
  default-model change) affect Swarm's integration surface — the removed contract
  is not referenced by Swarm, and no default model is pinned or asserted.

## v0.19.1 - 2026-07-11

Documentation cohesiveness pass. Surfaces the shipped companion ecosystem — the
Filament observability panel and the MCP observability server, alongside Pulse
and the vector-memory companion — from the core docs, and reconciles the
mirrored `docs/` index and read-seam contract docs that had drifted behind the
now-shipped companions. No code changes; no API impact.

### Changed

- **README + docs index: new `Companion Packages` section.** Consolidates and
  links the shipped companions — [`laravel-swarm-filament`](https://github.com/builtbyberry/laravel-swarm-filament),
  [`laravel-swarm-mcp`](https://github.com/builtbyberry/laravel-swarm-mcp),
  [`laravel-swarm-pulse`](https://github.com/builtbyberry/laravel-swarm-pulse),
  and [`laravel-swarm-memory-vector`](https://github.com/builtbyberry/laravel-swarm-memory-vector) —
  in both `README.md` and the offline `docs/README.md` index (with a ToC entry),
  so the two are in lockstep.
- **Read-seam contract docs now link their shipped consumers.** `docs/public-surface.md`
  and `docs/durable-execution.md` described the read-only inspection seams'
  consumers as hypothetical ("a Filament panel, an MCP server"); they now link
  `laravel-swarm-filament` and `laravel-swarm-mcp` as the reference read-only
  consumers of those seams.
- **Observability index** points to `laravel-swarm-mcp` as an AI-client
  observation surface.
- Standardized `.env` code-fence language tags to ` ```env ` across the docs.
- README polish: consistent heading casing, and a trimmed `Documentation`
  section that points to the comprehensive docs index rather than maintaining a
  third partial link list (anchors unchanged).

## v0.19.0 - 2026-07-08

Public display-read seams for ecosystem companions. Adds separate, additive, read-only contracts so a companion (starting with `laravel-swarm-filament`) can DISPLAY durable-run branch/child/hierarchical-node data and audit-outbox health through supported public seams that honor `swarm.persistence.decrypt_failure_policy` — without binding to the `@internal` cipher or the strict-operational resume reads. Operational strict/consuming methods are untouched; the display and operational paths stay separate by construction.

### Added

- **`InspectsDurableRuns` — public read-only durable inspection contract.** The supported, container-bound seam for companion packages and external readers to DISPLAY a durable run's assembled state (`find()`, `inspect()`, `inspectByLabels()`), returning a display-decrypted `DurableRunDetail`. It is the read-only counterpart to `SwarmOperator` (control): resolve it with `app(InspectsDurableRuns::class)` instead of binding the `@internal` `DurableSwarmManager`/`DurableRunInspector` or the `@internal` `SwarmPersistenceCipher`. Every sealed field is opened through the evidence path that honors `swarm.persistence.decrypt_failure_policy` and **degrades per row** — an undecryptable value becomes `null` with an explicit `*_available: false` flag rather than throwing or leaking `sw0:` ciphertext, so one poison row never aborts the batch or 500s a display surface. The operational resume reads on `DurableRunStore` are untouched and still decrypt strictly (fail loud on a rotated `APP_KEY`).
- **`ReadableRunHistoryStore` — public read-only run-history display contract.** The display twin of `RunHistoryStore::find()`, which is a SHARED read that also feeds operational consumers (guardrail parent lookups, hierarchical execution, durable recording) and must fail loud under the `throw` policy. `findForDisplay()` returns the same record shape but degrades the run context input, run output, and every step's input/output per field (`*_available` flags) so a run + step detail surface never throws and never renders `sw0:` ciphertext; `query()` is the decryption-free run-list projection. The shared `find()` / `SwarmHistory` / `swarm:history` paths are unchanged. Bound to the same instance as `RunHistoryStore`.
- **`ReadableAuditOutbox` — public read-only audit-outbox health contract.** The non-mutating counterpart to `AuditOutbox::drain()` (which reserves and consumes rows): `pending()`, `deadLettered()`, `record()`, `healthSummary()`, and `isAvailable()` for outbox-health surfaces. Every read is a pure SELECT that never writes `reserved_at` and never deletes, so it coexists with a concurrent `swarm:relay --type=audit` drainer instead of stealing its rows. Sealed `payload`/`last_error` are display-decrypted with the same per-row degrade. To minimize decrypted-evidence exposure, the list reads (`pending()`/`deadLettered()`) return metadata + `last_error` only; the full evidence payload is fetched on demand per row via `record()` (mirroring how `swarm:trace` gates payloads behind `--include-payloads`). Bound to the database outbox when the persistence driver supports it and a no-op (reporting an empty, unavailable outbox) otherwise.
- **`DurableRunDetail::hierarchicalNodeOutputs`.** The assembled durable read model now includes hierarchical node outputs (display-decrypted, per-row `output_available` flag), completing cross-topology parity with parallel branches and child runs on the inspection surface.

### Changed

- **`DurableRunInspector` now implements the public `InspectsDurableRuns` contract** (the class stays `@internal`; consumers bind the contract). Its branch, child-run, and hierarchical-node-output display reads now degrade per row via a new `SwarmPersistenceCipher::openForDisplay()` helper rather than surfacing raw ciphertext under the `legacy` policy or throwing under the `throw` policy.

## v0.18.0 - 2026-07-07

Ecosystem epic #254 Phase 1 — blueprint templates. Adds a name-parameterized `make:swarm:blueprint` generator over a unified, tokenized blueprint catalog, so a developer can scaffold a complete, runnable, use-case-shaped swarm (swarm + agents + console command + README) as their own — renamed and namespaced — rather than only reading the fixed-name reference copies that `swarm:install:examples` lands. One tokenized corpus now serves both: `install:examples` lands it verbatim, `make:swarm:blueprint` lands it renamed.

### Added

- **`make:swarm:blueprint` — scaffold a complete, runnable swarm from a curated blueprint (#378).** Where `make:swarm:swarm` scaffolds an empty swarm shell for a topology, `make:swarm:blueprint <Name> --template=<slug>` scaffolds a whole working use-case — the swarm class, its agents, and a runnable console command — renamed and namespaced as your own. It draws from the same curated corpus under `stubs/examples/` that `swarm:install:examples` lands, but where the installer copies a tree **verbatim** (fixed-name reference to read), this copies it **renamed** (a starting point to edit). Omit `--template` in an interactive terminal to pick from a list; the swarm name can be prompted too. Ships three blueprints to start — `pipeline` (sequential), `research` (parallel fan-out), and `approval` (durable, human-in-the-loop) — with more to follow. The generator fails loud rather than overwrite existing app files (pass `--force` to overwrite) or generate uncompilable code (reserved names are rejected). Each blueprint declares its canonical class/command names in a per-tree `blueprint.json` manifest; agent class names are preserved on rename by design.
- **`triage` blueprint — hierarchical routing (#379).** Adds a fourth blueprint, `hierarchical-support-triage`, exercising the hierarchical topology: a `RequestClassifier` coordinator reads the incoming request, classifies it, and returns a structured route plan (`start_at` + `nodes`) that dispatches to exactly one of three worker handlers (`BillingResponder`, `TechnicalResponder`, `GeneralResponder`). It is the first shipped example of a coordinator-owned route plan — no `route()` callback — and, like the other blueprints, runs end-to-end with no live model by shipping the coordinator as a `ScriptedAgent` that also implements `HasStructuredOutput`. Scaffold it with `make:swarm:blueprint <Name> --template=triage`.
- **`extraction` blueprint — structured output, not free text (#380).** A new sequential blueprint (`--template=extraction`) that pulls a typed, schema-validated record out of unstructured input: `FieldExtractor` extracts the raw fields as JSON, then `RecordNormalizer` validates and canonicalises them into a trusted contact record. Both agents implement Laravel AI's `HasStructuredOutput` and declare a `schema(JsonSchema $schema): array`, so the example demonstrates producing a validated STRUCTURED result rather than prose — the headline structured-output pattern. Runs end-to-end via `prompt()` with the shipped `ScriptedAgent`s (no provider, no API key), which keeps the structured-output agents off the streaming path where the #321 guard applies.
- **`streaming` blueprint — durable per-node streaming, end to end (#382).** A new sequential blueprint (`--template=streaming`) that runs in durable mode with `#[DurableStreaming]`: two worker nodes each token-stream a section of a digest, every delta is persisted to the causal log under its node id, and the run is replayable per node afterwards via `CausalLogView::forRun($store, $runId)->fold()` + `SwarmTextDelta::combine()`. It ships a small provider-free streaming agent — `ScriptedStreamingEditor`, whose `stream()` hand-yields `TextDelta` → `TextEnd` → `StreamEnd` offline — because the corpus's usual `ScriptedAgent` cannot stream. And it stays honest about durability: the runner command dispatches via `dispatchDurable()` (never `->run()`/`->stream()`, which would carry the attribute but persist zero rows), and the smoke test asserts the run is *actually* durable — `durable_streaming` pinned true on the run row **and** per-node `swarm_text_delta` rows in `swarm_stream_events`. Requires the database persistence driver + migrations; the in-process advance drain in the runner is a demo-only shortcut for a queue worker, and the streamed tokens are scripted, not model-generated.
- **`memory` blueprint — share a fact across steps through Swarm memory (#381).** A new sequential blueprint (`--template=memory`, tree `sequential-conversation-memory`) that demonstrates the `remember` / `recall` memory-as-tool surface: `RequestListener` extracts the subject from a customer message and writes it to **Run-scoped** memory with the real `Remember` tool, then `ReplyWriter` reads it back with the real `Recall` tool and composes a reply that names it. Step one's acknowledgement deliberately omits the subject, so the only channel that can carry it to step two is memory — proving a value written in an earlier step shapes a later one, not the prompt chain. Run-scoped writes reach later agents via the default propagation policy (no custom policy needed), and Recall reads *through* that policy. Runs end-to-end via `prompt()` with the shipped `ScriptedAgent`s (no provider, no API key), which call the same production tools a live model would. Scaffold it with `make:swarm:blueprint <Name> --template=memory`.

### Changed

- **Shared blueprint-corpus machinery extracted from `swarm:install:examples` (#378).** The tree-walking, namespace-placeholder rewriting, and host-root-namespace resolution that `swarm:install:examples` used are now shared with `make:swarm:blueprint` via the `InteractsWithBlueprintCorpus` and `ResolvesHostRootNamespace` concerns, so the two commands stay in lockstep. `swarm:install:examples`' file output is unchanged — it continues to land example trees verbatim and skips the package-side `README.md` and (new) `blueprint.json` metadata. Its interactive picker now prefers the tree's `blueprint.json` summary as the single source of truth for the one-line description (falling back to the README's first line for any tree without a manifest).

### Documentation

- **Blueprint generator + catalog documented (#383).** Added a `make:swarm:blueprint` section to [docs/generators.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/generators.md) — the whole-use-case-vs-empty-shell distinction, the install-verbatim-vs-scaffold-renamed relationship with `swarm:install:examples`, the seven-blueprint catalog table (what each teaches / when to reach for it), the interactive and `--template` flows, options, and the fail-loud behavior. Surfaced the command in the README quick-start and added it to `docs/public-surface.md`.

## v0.17.4 - 2026-07-06

Durable contract-seam hardening. Closes test-coverage gaps on three public durable-routing capability seams — `ConfiguresDurableRetries`, `RoutesDurableWaits`, and `RoutesDurableBranches` — before the 1.0 surface freeze. Each is the programmatic (contract) alternative to a PHP attribute, and the interface branch (checked first) was previously the untested path. No behavior, config, schema, or public-surface changes.

### Tests

- **Durable-routing contract-seam coverage (#371, #372, #373).** Added opt-in behavior tests for the three durable-routing capability seams. `ConfiguresDurableRetries` — locks the full `DurableRetryHandler::resolveRetryPolicy` precedence chain (interface-agent > agent-attribute > interface-swarm > swarm-attribute), including the null-return fall-through. `RoutesDurableWaits` — interface-declared waits win over the `#[DurableWait]` attribute and receive the `RunContext`, so declared waits vary per run. `RoutesDurableBranches` — `durableBranchQueue()` routing is stamped onto the branch payload the dispatch reads, with an empty-array return falling back to the run's routing.

## v0.17.3 - 2026-07-06

Documentation-only patch. Corrects cross-repo cohesion gaps found in a full documentation review: an editorial refresh plus fact-fixes to the README, and de-staling of `AGENTS.md`'s Pulse references after the v0.17.1 extraction. No code changes. The companion packages `laravel-swarm-pulse` and `laravel-swarm-installer-testkit` received their own doc patches in parallel.

### Documentation

- **README: table of contents + accuracy pass (#364).** Added a grouped table of contents for the ~35KB README, and grouped the Configuration key reference by concern. Folded in fact-fixes: corrected a non-compiling `#[DurableStreaming]` example (`Runnable` is a trait, applied via `implements Swarm { use Runnable; }`, not `implements Runnable`); documented the `swarm:install:memory` sub-installer and its `--with-memory` flag in the Installation section; and expanded the Configuration reference to cover the previously-undocumented `memory`, `context`, `context_growth`, `compaction`, `guardrails`, `retention`, `history`, and topology-plan config sections.
- **AGENTS.md: de-stale Pulse references after the v0.17.1 extraction (#365).** Removed the `src/Pulse` entry from the package-shape map (that directory moved to the companion package in v0.17.1), rewrote the `## Pulse` section to point at [`builtbyberry/laravel-swarm-pulse`](https://github.com/builtbyberry/laravel-swarm-pulse) (namespace `BuiltByBerry\LaravelSwarmPulse\*`) and note the shared `swarm.pulse.memory.sample_rate` config seam core retains, and corrected the Tech Stack, Current State, and test-coverage descriptions that still framed Pulse as living in core.

## v0.17.2 - 2026-07-06

Documentation-only release. `v0.17.0` was tagged at the wrong commit — a stale local branch reference caused it to be tagged against the v0.16.1 tree (no Phase-0 changes at all) — and it was published to Packagist before the mistake was caught. Packagist's version-immutability guard correctly refused to let the tag's contents change after publication, so `v0.17.0` has been left as-is: it is identical to `v0.16.1` and **must not be used**. The actual Phase-0 work described below shipped in `v0.17.1`, which remains a valid, correct release — this release only corrects documentation that said "v0.17.0" for changes that actually first shipped in `v0.17.1`, and adds this explanation. No code changes.

## v0.17.1 - 2026-07-06

Phase-0 surface-settle: extract Pulse (and the shared test harness it needed) into companion packages, and promote the streaming substrate's driver contracts to public — settling the core public surface before the adoption packages (Filament/MCP/driver-family) bind it. An audit of the Contracts namespace for pruning candidates (#350) found the work already done in v0.12.0 and was closed without further changes.

### Removed

- **BREAKING: Pulse integration extracted to a companion package (#351).** `src/Pulse/*` (the `SwarmRuns` / `SwarmStepDurations` / `SwarmMemoryMetrics` recorders and the `swarm.runs` / `swarm.steps` / `swarm.audit-outbox` / `swarm.memory` Livewire cards), the `swarm:install:pulse` Artisan command, and the `laravel/pulse` dev-dependency are removed from core and now ship as [`builtbyberry/laravel-swarm-pulse`](https://github.com/builtbyberry/laravel-swarm-pulse), with a new namespace (`BuiltByBerry\LaravelSwarmPulse\*`). `swarm:install`'s `--with-pulse`/`--without-pulse` flags are also removed — the base installer no longer knows about Pulse. Anyone referencing `BuiltByBerry\LaravelSwarm\Pulse\*` classes or `laravel/pulse` as a dependency of core must install the new package; see [UPGRADING.md](UPGRADING.md) for the migration steps. Establishes the companion-package pattern ahead of the Filament plugin and MCP server.

### Added

- **`CausalLogStore` and `ColdArchiveDriver` are now public contracts (#349).** Both have been stable for two minors since their v0.15.0 introduction. They are **read/query-seam extension points only** — a custom implementation is consumed by durable per-node streaming's void-on-resume path, hierarchical stream causal-log resolution, and `TieredStreamEventStore`'s hot/cold read seam. A pre-implementation design gate confirmed, and this release explicitly discloses, two scope limits that a driver author must know before implementing: compaction (graduation to cold, hot reclaim) stays coupled to the concrete `DatabaseCausalLogStore`/`DatabaseColdArchiveDriver` classes, so a custom driver's runs are never compacted; and `#[DurableStreaming]` per-node streaming requires the concrete database implementation and fails loud at dispatch otherwise. `ColdArchiveDriver::readSnapshot()` is contract-ready for a forthcoming snapshot-based resume feature but has no production caller yet. See the new [Streaming Substrate Driver Guide](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming-substrate-driver-guide.md) for the full driver-author story. Also fixes a stale `docs/public-surface.md` description that incorrectly listed `graduate()`/`reclaim()` as part of the `ColdArchiveDriver` contract — those methods are internal to the compactor and were never part of this interface.

### Changed

- **Shared `swarm:install*` test harness extracted to `builtbyberry/laravel-swarm-installer-testkit` (#355).** `InstallerTestCase`, `InstallerRunResult`, and `DoubleRunResult` moved out of this repo's `tests/Installer/` into a new standalone package (v0.1.0) so companion packages — starting with `laravel-swarm-pulse`, which had duplicated roughly 250 lines of the harness — can share it instead of each carrying their own copy. This repo's own installer tests now extend a thin `SwarmInstallerTestCase` that supplies the swarm-specific service-provider list on top of the shared base class. Dev-only: added to `require-dev`, no public API or runtime behavior change.

## v0.16.1 - 2026-07-03

Core hardening pass: tighten the operator-contract surface shipped in v0.16.0 before v0.17.0 Phase-0 (Pulse extract + contract prune + driver-surface promotions) and the adoption packages. Scoped via an `/improve-laravel` audit rather than pre-filed issues.

### Fixed

- **`swarm:compact` discovery no longer plucks the full quarantined-run-id set into memory (#339).** `SwarmCompactCommand::discoverEligibleRuns()` loaded every quarantined `run_id` from `swarm_durable_runs` into a PHP array, then built an unbounded `whereNotIn()` from it, before applying the discovery `--limit`. Replaced with a `whereNotExists` correlated subquery against `swarm_durable_runs`, so the exclusion runs entirely in SQL and scales with the quarantine table size instead of the process's memory. Scoped strictly to the discovery query — no change to leasing, sealing, or graduation. No public API change.
- **`DatabaseAuditOutbox::drain()` batches retry/dead-letter writes instead of issuing one `UPDATE` per row (#345 improve-laravel finding, hardened via a pre-implementation design gate).** A drain batch with many failed or dead-lettered entries (e.g. during a sustained sink outage) previously issued one individual `UPDATE ... WHERE id = ?` per entry. Writes are now batched via two `upsert()` calls (failed vs. dead-lettered — different column sets), each falling back to the original independent per-row `UPDATE` loop if the atomic batch statement throws. The fallback exists because a single-statement `upsert()` is all-or-nothing: one malformed row would otherwise fail the whole batch's writes, silently losing already-computed state for every sibling in the group — a regression the design gate caught before any code was written. The per-row `Log::error` dead-letter alert still fires once per row, only after that row's write has actually succeeded, matching the original ordering. No public API change; `AuditDrainResult`'s shape is unchanged.

### Tested

- **`swarm:relay --type=audit` lane isolation now has direct coverage (#338).** `--type=audit` alone was untested — only `--type=step`, `--type=bogus`, and the no-flag (both-lanes) case were covered. A new test asserts an audit-only relay drains the audit lane while leaving a pending durable-lane entry untouched, mirroring the existing `--type=step` asymmetric-drain test.
- **A batch spanning both the failed and dead-lettered outcome in one `drain()` call is now covered (change-review F1).** The two regression tests added for the batching fix above each exercised only one outcome group; a new test seeds one entry that stays failed and another that reaches `dead_letter` within a single `drain()` call, confirming the two independent `upsert()` calls don't interfere with each other.

### Documentation

- **`AGENTS.md`'s Tech Stack section corrected to `laravel/ai` `^0.8`.** It still read `^0.6`, one range behind the floor `composer.json` has required since v0.13.0.
- **`CONTRIBUTING.md` documents the `composer hooks:install` setup step.** The local commit-msg Conventional Commits hook (`tools/git-hooks/commit-msg`) existed but was never mentioned in the contributor setup docs — a new paragraph in "Local Setup" covers it.

## v0.16.0 - 2026-07-02

Public surface & operator contract: promote a stable public operator control contract out of `@internal DurableSwarmManager` (the epic #254 keystone), complete the `@internal` promotion survey, and finalize the audit contract/envelope shapes (`RelayLane` split, tolerant `schema_version` verifier, `signature_key_id`). Additive and backward-compatible.

### Added

- **Public operator control contract — `SwarmOperator` (#329, epic #254 keystone).** Durable-run control is now a stable, container-bound public contract instead of reaching into the `@internal DurableSwarmManager`. Resolve `BuiltByBerry\LaravelSwarm\Contracts\SwarmOperator` (`app(SwarmOperator::class)`) to `pause()`, `resume()`, `cancel()`, `signal()`, and `recover()` durable runs from an operator console, HTTP controller, approval workflow, or scheduled maintenance. The contract is **control-only**: operational reads (status, current step, queue routing, labels) stay on the existing public `SwarmHistory` / `RunHistoryStore` path — the public read row already carries what an operator console needs, so no read verbs or inspector methods were promoted (`DurableRunInspector` and its `updateLabels`/`updateDetails`/`updateQueueRouting`/`recordProgress` mutations stay `@internal`, as do the engine internals `start`/`wait`/`advance`/`dispatchChildSwarm`). It is implemented by a thin, stateless adapter (`DurableSwarmOperator`) bound as a shared singleton and delegating to the already-decomposed durable collaborators; the `@internal DurableSwarmManager` deliberately does **not** implement the contract, preserving the `@internal` boundary. The contract is **authorization-agnostic** — verbs take a bare `runId` and perform no permission checks (authorizing a caller is the consuming app's responsibility, documented as such) — and every verb **fails loud** (`SwarmException`) on an unknown or foreign run, never a silent no-op.
- **Rich lifecycle result objects — `DurablePauseResult`, `DurableResumeResult`, `DurableCancelResult`, backed by the `DurableLifecycleStatus` enum (#329).** The control verbs return value objects that report the **effective** transition instead of a bare `bool` that hid it. The effective status is a typed `BuiltByBerry\LaravelSwarm\Enums\DurableLifecycleStatus` enum (`Paused`/`PauseScheduled`/`Cancelled`/`CancelScheduled`/`Resumed`/`Waiting`), not a raw string — a producer typo is a type error, not a silent breaking change. `pause`/`cancel` are step-boundary controls: a run idle at a checkpoint transitions immediately, a mid-step run is marked to transition at its next boundary — the result distinguishes `Paused` vs `PauseScheduled` and `Cancelled` vs `CancelScheduled` (with `isImmediate()`); `resume` distinguishes `Resumed` vs `Waiting` (with `isWaiting()`) and reports `waitingBoundaryDispatched`. Each carries the run id, swarm class, topology, and a `toArray()`. `signal()` continues to return the existing `DurableSignalResult` (accepted/duplicate/status), and `recover()` continues to return the redispatched run ids (`array<string>`), both with their existing idempotency guarantees.
- **`signature_key_id` on signed evidence + the `IdentifiesSigningKey` opt-in interface (#49).** A signed audit record can now name *which* key produced its signature, so a sink verifying a tamper-evident chain across key rotation resolves the key deterministically instead of trying each candidate. A signer opts in by implementing the new `BuiltByBerry\LaravelSwarm\Contracts\IdentifiesSigningKey` companion interface (`keyId(): ?string`); `SwarmAuditDispatcher` stamps its return onto the envelope as the package-standardized `signature_key_id` field — **exactly once at sign time**, dispatcher-owned (any signer-supplied value is cleared first), and **omitted** when the key id is null/absent so unsigned and legacy records never carry it. The field survives the outbox enqueue→drain→replay path **verbatim under the original key** (no re-sign on replay), and a throwing `keyId()` degrades to an absent field rather than failing an already-verifiable record. It is a **non-authoritative routing hint** — a sink still verifies the signature and should retain a try-all fallback — so a wrong or absent key id can never turn a valid record invalid. Additive: no `schema_version` bump; signers that implement only `sign()` are unaffected.
- **Tolerant `schema_version` verifier for sinks — `SinkEnvelopeValidator` (#50).** A sink that validates the evidence envelope's `schema_version` no longer hard-codes the accepted values or hand-rolls rolling-deploy tolerance. `BuiltByBerry\LaravelSwarm\Audit\SinkEnvelopeValidator::acceptsSchemaVersion()` returns true for the in-band set (the current value plus the immediately previous value during its two-minor window); `supportedVersions()` / `SUPPORTED_VERSIONS` expose that set. It is **computed** from a new `EvidenceEnvelope` version history (`SCHEMA_VERSION_HISTORY` + `CURRENT_MINOR`), so a future `schema_version` bump automatically widens the accept-list to include the previous value for two minors and then drops it — no hand-edited accept-list, and no silent loss of tolerance on the next bump. Sink-side convenience only and fully opt-in: the dispatcher is unchanged and strict-version sinks remain valid.

### Changed

- **`DurableSwarmResponse::pause()`, `resume()`, and `cancel()` now return rich lifecycle result objects instead of `bool` (#329).** They previously always returned `true`-or-throw, which hid whether the run actually transitioned or only scheduled a transition at its next boundary. They now return `DurablePauseResult` / `DurableResumeResult` / `DurableCancelResult` respectively. This is a source-level signature change for callers that typed the return as `bool`; see `UPGRADING.md`. Throwing behavior on an invalid transition is unchanged.
- **`OutboxDispatchType` split into `RelayLane` + `DurableDispatchType`, deprecated (#51).** The overloaded `OutboxDispatchType` enum — which mixed durable-job dispatch kinds (`Step`/`Branch`/`QueuedResume`) with an `Audit` relay lane that never reaches the durable dispatcher — is split into two cohesive enums: `Enums\RelayLane` (`Durable`, `Audit`) names the lane a `swarm:relay` invocation drains, and `Enums\DurableDispatchType` (`Step`, `Branch`, `QueuedResume`) is the durable dispatch kind persisted in `swarm_durable_outbox.dispatch_type`. `OutboxDispatchType` is `@deprecated` but retained with all four cases and `isAudit()`, so existing code keeps working; the `swarm:relay --type=step|branch|queued_resume|audit` CLI surface and the persisted `dispatch_type` string values are byte-identical, so no migration is required. Scheduled for removal in a future major release. See `UPGRADING.md`.

### Notes

- **`@internal` promotion survey complete — net promotions: 0 (#52).** A deliberate pre-1.0 audit of every `@internal` marker in `src/` (`docs/internal-audit-1.0.md`) confirms the public extension surface is already correctly drawn: the two classes the issue named as most-likely promotions — the `AuditOutbox` contract and its `AuditDrainResult` — were **already public** (documented in `docs/public-surface.md` since v0.5.0; the issue's `@internal` premise was stale). Every other candidate is an engine mechanic, a persistence-driver implementation, a decomposition helper, or a provisional schema-coupled surface that has not been stable for two minors — all kept `@internal`. The runner collaborators `RunAuditEmitter`, `DispatchValidator`, and `LeaseManager` stay `@internal` (a user customizes audit and dispatch behavior by binding the already-public `SwarmAuditSink` / `SinkFailureHandler` / `AuditOutbox` / `SwarmAuditSigner` contracts, never by replacing these). The two `@internal` contracts `CausalLogStore` and `ColdArchiveDriver` are recorded as deferred — needs design review (provisional and schema-coupled; the natural next promotion once stable for two minors, not before). No source change; this survey is intentionally a documentation-and-decision pass.

## v0.15.1 - 2026-07-01

Three follow-up fixes to v0.15.0: compaction is scoped to durable streaming (a live `stream()` run no longer generates compaction work it cannot perform, and `swarm:prune` is the documented hot-log bound for live streaming); streaming a structured-output agent now fails loud in-package instead of leaking an internal `laravel/ai` error; and the documented `Testing\InteractsWithSwarmEvents` trait ships, so `assertEventFired()` is finally usable.

### Fixed

- **Compaction no longer generates phantom work for non-durable `stream()` runs.** The hot/cold compaction substrate (#287/#288) leases against the `swarm_durable_runs` row, so only a durable run can be compacted. But the live `stream()` runners emitted a `SwarmCausalSealBarrier` on completion, and the `degrade_to_cold` context-growth rung dispatched `CompactSwarmRun`, for non-durable runs that have **no** durable row — so `swarm:compact` discovered them and queued compaction jobs that could never acquire a lease and silently no-op'd forever, while the operator runbook presented compaction as a general streamed-run control. v0.15.1 scopes compaction to durable streaming: **(1)** the live `SequentialStreamRunner` and `StaticHierarchicalStreamRunner` no longer emit a seal barrier — durable per-node streaming still emits its own (`DurableNodeStreamRecorder`) where a lease anchor exists; **(2)** `swarm:compact` discovery now joins to `swarm_durable_runs`, so a barrier with no durable anchor — e.g. a pre-upgrade live-stream row still within its TTL — is never dispatched; **(3)** the `ContextGrowthGovernor` `degrade_to_cold` rung, which only ever runs in the live (non-durable) stream runners, now warns **once** that cold graduation is unavailable for a live stream instead of dispatching a no-op job (it deliberately does not gate on the `#[DurableStreaming]` attribute, which a live run can carry without being durable-anchored). A live `stream()` run's hot `swarm_stream_events` rows are bounded by TTL via `swarm:prune` — the documented hot-log control for live streaming — and the operator runbook now scopes compaction to durable streaming accordingly. No migration; no public API change; durable per-node streaming compaction is unchanged.
- **Structured-output agents fail loud (not a leaked `laravel/ai` error) when streaming is requested (#321).** `laravel/ai` cannot stream an agent implementing `HasStructuredOutput` — a structured-output agent produces a single parsed object, not an incremental token stream — so `$agent->stream()` throws a bare upstream `InvalidArgumentException` with no swarm context. A new `StructuredOutputStreamingException` now guards this: a single `StructuredOutputStreamingException::guard()` (one detection + message, no per-site drift) is called before every worker `$agent->stream()` site — the live sequential and static/dynamic-hierarchical stream paths, and the durable sequential, hierarchical, and parallel-branch paths — and throws a clear message naming the node, the agent class, and the remedy (remove `HasStructuredOutput`, or run the node without streaming). For durable runs the same check also runs at **dispatch** (`DispatchValidator`), so a `#[DurableStreaming]` swarm with a structured-output worker fails loud before any job runs rather than mid-execution on every attempt. The hierarchical **coordinator** legitimately implements `HasStructuredOutput` and runs via `prompt()` (never streamed), so it is explicitly excluded. No public API change.
- **Ship the documented `Testing\InteractsWithSwarmEvents` trait so `assertEventFired()` is usable (#324).** `Runnable::assertEventFired()` is a public test helper, but the only thing that activates the `SwarmEventRecorder` it checks lived in the package's own private `tests/TestCase.php` — there was no public API to turn it on, and the docs referenced a `BuiltByBerry\LaravelSwarm\Testing\InteractsWithSwarmEvents` trait that was never shipped, so a consumer following the docs always hit *"Swarm event recording is only available in tests where the recorder has been activated."* The trait now exists: `use` it on a Laravel/Testbench `TestCase` (the `RefreshDatabase`/`WithFaker` idiom — its `setUp`/`tearDown` hooks are auto-invoked, no manual calls) to activate recording and reset it between tests. The captured lifecycle events have a single source of truth, `SwarmEventRecorder::recordableEvents()`, and the package's own `TestCase` now dogfoods the trait rather than duplicating the wiring. No production code path changes.

## v0.15.0 - 2026-06-30

Legible self-structuring streaming: an append-only causal-log substrate that makes dynamic swarms streamable, with background-compacted hot/cold durability and author-owned context bounding.

### Added

- **Append-only causal event log + typed void-edges (#282).** `swarm_stream_events` is promoted into the substrate's single source of truth: every event is appended in DB-sequenced causal order and never mutated or deleted in place. Course-corrections are recorded as **typed void-edges** — a `SwarmCausalVoidEdge` event that points at the `event_uuid` of the event it `supersedes`, `replaces`, or `abandons`, with a reason — so the voided event stays in the log and every later shaping is a read-time fold (the fold layer arrives in #283). A new **database-only** `CausalLogStore` contract (extending `StreamEventStore`) exposes `appendVoidEdge()` and `isSealed()`; `DatabaseCausalLogStore` implements it. The append is guarded so it **fails loud rather than corrupting history**: voiding a sealed target throws `SealedCausalWindowException`, voiding an unknown target throws `UnknownCausalTargetException`, and the check + insert run under a row lock (`lockForUpdate()`) so a concurrent seal can never slip past the guard (the seal itself arrives with the #287 compactor; the guard ships first). The migration adds five nullable columns to `swarm_stream_events` (`event_uuid`, `void_type`, `void_target_event_uuid`, `void_reason`, `sealed_at`) plus two run-scoped indexes; existing rows and all non-void events read back unchanged. Void-edge rows inherit the table's existing `expires_at` TTL and `swarm:prune` retention — no new prune hook. There is no behavior change for existing `stream()` replay: the database `StreamEventStore` binding now resolves the `DatabaseCausalLogStore` subclass, which inherits the prior `record()`/`events()` contract.
- **Read-policy fold layer over the causal log (#283).** A read-time view, `CausalLogView`, lets a consumer request different shapes of the same log without changing it — the log stays truth; every shaping is a **pure fold** (deterministic, idempotent, never writes to the store). The view folds along two independent axes: an **order** axis (`ViewOrder::Causal` keeps events in stored append order; `ViewOrder::Presentation` reorders sibling node open/close into the order a parent declared via `child_node_ids`, a stable sort that leaves undeclared nodes in causal order) and a **supersession** axis (`ViewSupersession::Clean` honors void-edges — suppressing a `supersedes`/`replaces` target, and an `abandons` target *and its node subtree*; `ViewSupersession::Everything` exposes voided events as `VoidedEvent` wrappers carrying their void type and reason — including every member of an abandoned subtree, each wrapped under the abandoning edge's reason, so an audit view never shows a retracted event without its mark). Construct it from a run (`CausalLogView::forRun($store, $runId)`) or any `iterable<SwarmStreamEvent>`, then call `fold($order, $supersession)`. The fold reads structure from each event's `toArray()` payload by string key (`node_id`, `parent_node_id`, `child_node_ids`), so it is decoupled from the node-event classes that carry that structure; where a payload has no `node_id` — every #282-era event — it degrades gracefully (presentation order collapses to causal order, and `abandons` suppresses only its single target). Dangling void-edges (target absent from the window) are a no-op in the clean view and still shown in everything; multiple edges on one target apply in causal order. Tiered paging from cold storage is out of scope (arrives with #286).

- **Structural stream-event grammar — structure as payload (#284).** A run's structure becomes first-class on the causal log: three new `SwarmStreamEvent` subclasses — `SwarmNodeOpened`, `SwarmNodeChildrenDecided`, and `SwarmNodeClosed` (event types `swarm_node_opened` / `swarm_node_children_decided` / `swarm_node_closed`) — bracket each run-structure node and declare its children, so a reader can reconstruct the run's shape from the log alone (the read-policy fold that consumes them arrives in #283). Every substantive event now also carries a **nullable `node_id`** tagging the node it belongs to: a `node_id` property + `withNodeId()` are added to the swarm `StreamEvent` base beside the vendor's `invocationId`, every concrete event's `toArray()` emits the key, and `SwarmStreamEvent::fromArray()` restores it centrally. The carry is **additive and non-breaking** — an absent or null `node_id` is a top-level event with no enclosing node, and a pre-grammar persisted log (which lacks the key) rehydrates to null. `node_opened` is **self-identifying** (`node_id == id`) and records its `parent_node_id` (null at the root), `node_children_decided` lists `child_node_ids` **in chosen order** (the list order is the declared sibling/presentation order), and `node_closed` carries the node's `result`. The streamed **decider path** is wired in `StaticHierarchicalStreamRunner`: a sequential worker node opens **before** any event tagged with its id (causal completeness), streams its deliberation (text/reasoning/tool deltas, each tagged with the node id), terminates that deliberation in a `node_children_decided` declaring the child it routes forward to, and closes — with a looping node opening once and closing once at its iteration bound. The concurrent/parallel fan-out branches are intentionally left un-bracketed for now; the executor that *walks* the structure is deferred to #285.
- **Streaming `Topology::Hierarchical` swarms (#285).** `SwarmRunner::stream()` now routes `Hierarchical` topology through a new `HierarchicalStreamRunner` (extends `StaticHierarchicalStreamRunner`). Because `laravel/ai` does not support streaming `HasStructuredOutput` agents, the coordinator step runs **synchronously via `prompt()`** — wrapped in `ActiveRunContext::enter/exit` so memory and guardrails work identically to the sync path — and only structural causal-log events are emitted for it: `SwarmNodeOpened` (role `coordinator`, id `__coordinator__`), `SwarmStepStart` / `SwarmStepEnd` (index 0), `SwarmNodeChildrenDecided` (the plan's `startAt` as the sole child), and `SwarmNodeClosed`. Worker nodes then stream as normal via the inherited plan-walk generator, starting at step index 1 with `__coordinator__` as the initial parent node. Budget accounting counts the coordinator as step 0, so a swarm with `#[MaxAgentSteps(N)]` may have at most `N - 1` worker executions. The planner now rejects node ids that start with `__` (reserved prefix, validated in `HierarchicalRoutePlanner::normalizeAndValidateWithCoordinatorClass()`). A new `swarm.hierarchical.stream_parallel_branches` config key (honoured alongside `#[StreamParallelBranches]`) controls concurrent vs. sequential parallel-branch streaming for this topology independently of `swarm.static_hierarchical.stream_parallel_branches`. `DispatchValidator::ensureStreamableTopology()` now accepts `Hierarchical` alongside `Sequential` and `StaticHierarchical`. The plan-walk loop is extracted from `StaticHierarchicalStreamRunner::executeStaticPlan()` into a new protected `drivePlanNodes()` generator — enabling reuse without duplicating 500 lines — which both runners call with topology-specific starting arguments (`nextIndex: 0 / initialParentNodeId: null` for static, `nextIndex: 1 / initialParentNodeId: '__coordinator__'` for dynamic).
- Hot/cold tiering: `ColdArchiveDriver` contract with atomic base-pointer swap, addressable-by-coordinate cold storage, and separate snapshot (resume) + raw-event (audit) retention paths (#286).
- `TieredStreamEventStore`: transparent decorator that yields cold events below the base pointer then hot events at/above it, with a half-open seam guarantee (no gap, no duplicate) (#286).
- `DatabaseColdArchiveDriver`: default database-backed cold archive driver with `swarm_cold_archives` table (#286).
- Resume reads on cold snapshots use `openStrict` (decrypt-or-throw), consistent with the established #212 convention — `APP_KEY` rotation after graduation triggers a re-dispatchable `SwarmException` (#286).
- **Background compactor — seal-barriers, graduate-to-cold, base-pointer CAS (#287).** The hot event log is now bounded without losing audit history. Streaming runners emit a `SwarmCausalSealBarrier` immediately after `SwarmStreamEnd` — a lightweight internal marker (type `swarm_causal_seal_barrier`) whose DB auto-increment `id` IS the graduation boundary; it is filtered from `events()` replay output and never visible to stream consumers. `DatabaseColdArchiveDriver` gains `graduate()` (cold write → `sealed_at` UPDATE → CAS base-pointer advance, all in one transaction) and `reclaim()` (DELETE from hot WHERE id < barrier, called only after a successful CAS). `CausalLogView::snapshot()` serialises the fold's accumulated state for cold storage. `SwarmCompactor` drives the per-run compaction cycle: acquire a compaction lease (CAS on new `compaction_token` / `compaction_leased_until` columns in `swarm_durable_runs`), locate the latest barrier, read events from the current base pointer to the barrier, fold them, graduate, and reclaim; a run whose graduation throws is quarantined (`compaction_quarantined_at`) and logged, never crash-looped; fail-safe: hot is never reclaimed on doubt. `CompactSwarmRun` queues the cycle per run. `swarm:compact` discovers eligible runs (have a barrier, not quarantined) and dispatches the queue job per run. Ordering spine invariants: cold-durable → base-pointer advance → reclaim, never inverted; CAS prevents concurrent advance; base pointer is monotonically non-decreasing. `TieredStreamEventStore::events()` correctly stitches cold + hot after reclaim so a consumer sees the complete history with no gap. **Operator note:** `swarm:compact` must be explicitly scheduled by the consumer application — the package does not auto-schedule it. The recommended schedule is `$schedule->command('swarm:compact')->hourly()` in `bootstrap/app.php`. The command discovers eligible runs and dispatches a `CompactSwarmRun` queue job for each; compaction work happens asynchronously on the queue. Configure the lease duration with `SWARM_COMPACTION_LEASE_SECONDS` (default `300`). If a run's graduation repeatedly throws, the run is quarantined (`compaction_quarantined_at` is set in `swarm_durable_runs`) and excluded from future sweeps to prevent crash-looping. To recover: inspect the `warning` log entry for `run_id` and `exception_class`, resolve the underlying issue, clear the flag (`DB::table('swarm_durable_runs')->where('run_id', $runId)->update(['compaction_quarantined_at' => null])`), then re-trigger with `swarm:compact --run-id={run_id}`.

- **Forward-compatibility sentinel for unknown persisted event types (#287).** `SwarmStreamEvent::fromArray()` previously threw `SwarmException` on any `type` string not in its dispatch registry. This became load-bearing when the compactor (also in #287) introduced `swarm_causal_seal_barrier` rows written by new workers: a v0.14.x worker resuming a run after a barrier was written would call the old (unfiltered) `events()`, hit `fromArray()` with `type='swarm_causal_seal_barrier'`, and throw — crashing the durable job. A new `@internal SwarmUnknownEvent` sentinel replaces the throw: `fromArray()`'s `default` arm now returns `new SwarmUnknownEvent($payload)`, and all three storage-layer iterators — `DatabaseStreamEventStore::events()`, `DatabaseStreamEventStore::eventsFrom()`, and `DatabaseColdArchiveDriver::readEvents()` — filter it out before yielding to consumers. Unknown future event types are silently skipped rather than surfaced or thrown. This gives v0.15.x (and later) workers forward-compatibility against infrastructure types introduced by a future package version — a v0.16.0 worker writing a new event type will not crash a co-deployed v0.15.0 worker. **Rolling-deploy note (v0.14.x → v0.15.0):** this sentinel was not backported to v0.14.x. During a rolling deploy from v0.14.x to v0.15.0, new workers begin writing `swarm_causal_seal_barrier` rows immediately after the first `SwarmStreamEnd`; a v0.14.x worker that later resumes that run will throw. A coordinated full-fleet restart (all workers updated to v0.15.0 before any long-running durable run completes) is the safe upgrade path. For most deployments a standard rolling deploy that finishes in under one compaction window (default lease: 300 s) is safe in practice, since the window is short.

- **Rollup nodes — author context-bounding idiom (#289).** A workflow author can now place a `'type' => 'rollup'` node in a hierarchical plan that digests a generation and bounds what flows downstream. A rollup runs a digester agent exactly like a worker; its `with_outputs` does double duty — it is the digester's prompt context **and** names the generation being digested. After the digest output is recorded, the walk runs three rollup-only effects: (1) **operational bounding** — the digested nodes are pruned from the in-process node-output map (and thus from the persisted hierarchical boundary that survives resume), so a downstream node can only read the digest, never the raw generation; (2) **display fold** — a new `CausalVoidEdgeType::RolledUp` void-edge is appended against each digested node's current step-end, so `CausalLogView` suppresses **exactly those nodes' events by node_id** (a new membership pass, distinct from `abandons` subtree suppression — because the sequential walk records each node as the parent of its `next`, a subtree fold would erase the entire forward chain including the rollup itself), surfacing the digested events in the `Everything` view as `VoidedEvent`s carrying a `digestNodeId` pointer to the summary; (3) **sealability** — a mid-run `SwarmCausalSealBarrier` so the #287 compactor can graduate the digested window to cold mid-run rather than only at completion. Context-unreferenceability is **enforced, not assumed**: plan materialization (both `fromStaticPlan` and the coordinator-driven `fromCoordinatorOutput`, so static and dynamic swarms alike) rejects any node ordered after a rollup that references a digested node via `with_outputs` or a finish node's `output_from` — it fails loud before the walk runs, naming the rollup to reference instead, never a silent empty read on resume. The edges + barrier are written in **one transaction** (`CausalLogStore::sealRollup()`) so a crash can never leave a partial rollup the compactor would graduate, and the seal is **idempotent** (a target already carrying a `rolled_up` edge is skipped) so a re-dispatched/re-executed pass never double-voids or throws. The edges + barrier are **best-effort and require the database causal log** (matching the existing run-end seal barrier); off the database driver only the operational prune applies and the display fold degrades to showing the raw nodes. A rollup composes with **bounded loops** — placed in a loop body it digests each iteration's fresh outputs by targeting the live, unsealed step-end (never the once-only node-open event, which a prior iteration's barrier may have sealed). **Scope:** hierarchical topology only (the `drivePlanNodes` walk — static-plan and coordinator-driven); the pure `Sequential` runner has no plan nodes and is unaffected. **Operator note:** a rollup bounds the **agent prompt context** (downstream reads one digest, not the raw generation) and the **hot causal log** (the digested window becomes sealable → reclaimable to cold), and it makes the #288 `degrade_to_cold` nudge *functional* by creating a sealable barrier mid-run; it does **not** lower the context-growth budget metric, which counts cumulative emitted stream events per segment and is monotonic by design — so an operator watching that number will not see it drop after a rollup. In **synchronous `run()` and durable `queue()` execution** (the non-streaming paths), a rollup node runs as an ordinary digester worker: it bounds the operational node-output map but emits **no** seal barrier or void-edges — those are streaming causal-log constructs, so there is no mid-run seal or display fold off the stream path. See the author guide and operator runbook (#291).
- **Context-growth policy ladder + operator hard-cap (#288).** A streaming run's hot working set is now governed by declared intent rather than surprise. A workflow author declares a `#[ContextGrowthPolicy(GrowthPolicy::…)]` on the swarm; the operator supplies the budget number and an optional hard-cap veto via config. The ladder is a set of **cumulative severity bands** — a declared rung includes the behaviour of every lower one: `ignore` (take no action; the hard-cap still applies) → `warn` (emit telemetry + a throttled warning) → `degrade_to_cold` (warn, and nudge background compaction to reclaim what it can — **the framework default**, loud and least-destructive) → `backpressure` (warn, degrade, and insert a bounded delay) → `refuse` (warn, then abort the run loud with a re-dispatchable `ContextBudgetExceededException`). The policy is evaluated at each **step boundary** by the streaming runners (`SequentialStreamRunner` and the shared `drivePlanNodes()` plan-walk), measuring the run's hot working set as its in-process stream-event count — the same rows compaction reclaims. The operator **hard cap clamps author intent**: a breach refuses regardless of the declared policy (even `ignore`), mirroring the `swarm.limits.*` precedent. The governor (`ContextGrowthGovernor`) is **stateless / Octane-safe** — per-run throttle memory is threaded through the runner's generator scope, never an instance field, so two runs in one worker never share warn/nudge bookkeeping — and **fail-safe**: the whole evaluation is wrapped so a throwing, slow, or mis-measuring policy degrades to the least-destructive action and the run proceeds; the *only* intentional throw is the `refuse`/hard-cap `ContextBudgetExceededException`, which is re-raised, never swallowed. Every over-budget evaluation emits a `context_growth.action` telemetry event attributing the action to the declared policy. New config block `swarm.context_growth.{policy,budget_events,hard_cap_events,backpressure_delay_ms}` (env `SWARM_CONTEXT_GROWTH_*`); the budget and hard-cap default to **null** (inert — the package ships the machinery and the author's intent, never an imposed number). **Supplying a budget activates the framework default `degrade_to_cold`** (a `CompactSwarmRun` nudge per over-budget run) unless an author declares a different rung — setting a number is the operator's opt-in to the default behaviour, not just to measurement. The working set is measured **per stream segment** (the in-process event count, which resets to zero when a run resumes in a fresh process), so the budget and hard-cap are enforced per segment rather than across a run's full history — a deliberate trade (no persisted counter, idempotent on resume) consistent with the hard-cap being best-effort. **Scope:** the streaming substrate only — non-streaming `prompt()` runs do not accumulate a hot causal log and are out of scope. Within a single non-rollup run there may be no sealed prefix for `degrade_to_cold` to reclaim until completion (the nudge materialises when a seal barrier exists — run end, or once rollup nodes #289 land); the timely live-growth responses are `backpressure` and `refuse`. The hard cap is best-effort governance, not a correctness invariant — consistent with "delegate preference, never correctness." See the author guide and operator runbook (#291).

- **Per-node streaming from durable execution (#298).** A durable run can now stream each node's events into the causal log instead of producing one blocking `prompt()` response per node, so operators get a live, replay-safe signal from a durable run — gated behind a per-swarm `#[DurableStreaming]` opt-in (#310), **off by default**. Without the attribute the blocking `prompt()` path is byte-for-byte unchanged; with it, `DurableSequentialStepAdvancer` calls the agent's `stream()` and appends each mapped `SwarmStreamEvent` to the `CausalLogStore` under the run id. Every streamed event is stamped with its **node id** and a **durable attempt epoch** — two new queryable, indexed columns on `swarm_stream_events` (`node_id`, `attempt_epoch`; nullable and additive, so existing rows and all non-durable-streamed events read back unchanged) — promoted out of the JSON payload so the resume-time rollback is a **metadata-only** lookup that never decrypts. **Crash-resume is retractable, not corrupting:** the attempt epoch is the run's `recovery_count`, bumped before any recovery/retry re-dispatch, so a node that re-executes after a crash always streams under a strictly higher epoch than its crashed attempt (the nullable vendor `invocation_id` cannot key attempt-distinction). On resume the advancer retracts the crashed attempt with a single idempotent `CausalVoidEdgeType::NodeReexecuted` void-edge — located by `latestAttemptEpochBelow()` and applied via `voidNodeAttempt()` — **before** the fresh attempt emits anything; `CausalLogView` then suppresses the retracted attempt by `(node_id, epoch)` membership while the resumed attempt (same node id, higher epoch) survives in the clean fold and the crashed one surfaces in the `Everything` view as a `VoidedEvent`. **Seal-follows-commit** is the load-bearing invariant: the per-node seal barrier is emitted in the **same lease/execution-token-fenced step-commit transaction** that advances the durable cursor (`DurableRunRecorder::checkpointSequential`), so an uncommitted (crashed) node's events are always **above the last committed barrier** — unsealed, hence retractable — and background compaction (#287/#288/#289) only graduates **below** a barrier, so it can never seal an in-flight node out from under the resume void (which would otherwise leave the crashed attempt frozen beside the fresh one). The seal is deliberately not best-effort: a barrier-write failure rolls the checkpoint back so the step re-executes safely on recovery, rather than advancing the cursor without its barrier. **Octane-safe by construction (#298 F4):** nothing per-attempt is held on the advancer — the per-event sink is a fresh closure per `advance()` call, capturing the node id and epoch in its own scope, so two concurrent durable runs in one worker never share a step's buffer. As part of this the live `SequentialRunner::stream()` loop and the new durable `streamSingleStep()` now fold provider events through **one shared `StreamEventMapper`** (#310), so the two paths cannot drift. **Dispatch gate (F7):** with the opt-in on, dispatch fails loud unless the database causal log is available and migrated for streaming, rather than silently dropping events or falling back to `prompt()`. **Scope:** `Sequential` durable runs (the issue's acceptance scope); the `CausalLogStore` contract is `@internal`. The contract gains `voidNodeAttempt()` and `latestAttemptEpochBelow()`; a new migration adds the `node_id` + `attempt_epoch` columns and a run-scoped `(run_id, node_id, attempt_epoch)` index.
- **Per-swarm `#[DurableStreaming]` opt-in + shared `StreamEventMapper` (#310).** Durable per-node streaming (#298) is now opted in per swarm class with the `#[DurableStreaming]` attribute instead of a global flag, and the decision is **pinned onto the durable run row at run-start** (`durable_streaming` column, additive migration, default `false`) — so every resume reads the value the run started with, never live config, and a swarm streams (or does not) for its entire life regardless of a mid-run redeploy. `SwarmAttributeResolver::resolveDurableStreaming()` reads the attribute (no config fallback; absent ⇒ off); the dispatch gate and the runtime void/seal/sink sites all read the one pinned value, so they can never disagree (no dispatch-on/runtime-off dropped events or runtime-on/dispatch-off ungated writes). The vendor→swarm event fold is extracted from `SequentialRunner::mapStreamEvent()` into a standalone, injectable, identity-agnostic `StreamEventMapper` (it never stamps node id / attempt epoch — that stays in the per-attempt sink), so the durable hierarchical and parallel-branch paths (#311/#312) reuse one fold rather than forking it; a golden-sequence test locks the live and durable paths to an identical event sequence. A new operator kill-switch `swarm.durable.streaming_enabled` (env `SWARM_DURABLE_STREAMING_ENABLED`, default `true`) lets an operator pause durable streaming fleet-wide at runtime without a redeploy; it gates **only emission** — when off, opted-in runs fall back to `prompt()` but every crashed attempt is still voided and every committed node still sealed, so the causal-log fold stays consistent and flipping it mid-run is safe. **Scope:** `Sequential` durable runs (hierarchical and parallel-branch streaming arrive in #311/#312). Because `#[DurableStreaming]` is a topology-agnostic surface, the dispatch gate carries an explicit streaming-supported-topology allow-list: opting in on a not-yet-wired topology **fails loud at dispatch** rather than silently pinning the opt-in and never streaming — the allow-list grows as #311/#312 land. The global `swarm.durable.stream_to_causal_log` flag from #298 — never in a tagged release — is removed.
- **Per-node streaming for hierarchical & static-hierarchical durable runs (#311).** `#[DurableStreaming]` now streams hierarchical and static-hierarchical durable runs, not just sequential ones — both topologies are added to the dispatch allow-list, so opting in on either streams instead of failing loud. Each durable worker node calls the agent's `stream()` and folds every event through the shared `StreamEventMapper` (#310) into the causal log via a per-attempt sink that stamps it with the **plan node id** and the run's **`recovery_count`** epoch, bracketed by `SwarmNodeOpened`/`SwarmNodeClosed` structure events (#284) — exactly the sequential resume contract (#298), lifted to the per-node hierarchical walk. The same crash-resume guarantee holds per node: on re-execution the prior attempt is retracted with one `NodeReexecuted` void-edge **before** the fresh attempt emits, so the clean fold shows exactly one attempt per node and the `Everything` view surfaces the voided one. The per-node seal barrier is emitted inside `DurableRunRecorder::checkpointHierarchical`'s lease-fenced transaction (the hierarchical twin of `checkpointSequential`), preserving seal-follows-commit. The coordinator step (index 0) ships **structural-only**: it runs via the blocking `prompt()` path and writes its node-structure events (`open → children-decided → close`) under the reserved `__coordinator__` node id, sealed under `recovery_count`; coordinator **token**-streaming is a decoupled `#314` fast-follow. Per-attempt sink closures hold no shared state, so concurrent runs in one Octane worker never cross streams. **Scope:** `Hierarchical` + `StaticHierarchical` durable runs; the blocking (non-opt-in) path is byte-for-byte unchanged. `Parallel` remains gated until #312.
- **Per-node streaming for durable parallel branches, with seal-on-join (#312).** Durable parallel branches now stream too — both top-level `Topology::Parallel` branches and hierarchical fan-out branches, which run as independent durable jobs through `DurableBranchAdvancer` and write concurrently into one run-scoped causal log. `Parallel` is added to the dispatch gate's streaming-supported-topology allow-list, so a `#[DurableStreaming]` parallel swarm streams instead of failing loud; queue-hierarchical-parallel inherits this automatically (its branches run through the same advancer), and child swarms self-gate through the allow-list on their **own** topology + attribute (the pin is read from the child's class, never inherited). The branch's per-event sink reuses the shared `StreamEventMapper` and `DurableNodeStreamRecorder::sinkFor()` — no forked fold. Three invariants make concurrent branches safe: **(1) Branch epoch = the branch's `attempts` counter**, not the run's `recovery_count` (unmoved by a branch crash) and not `retry_attempt` (misses hard crashes) — `acquireBranchLease()` bumps `attempts` on every successful acquire, so any re-execution streams under a strictly higher epoch than its crashed attempt; the advancer re-reads the branch after the lease to read the post-bump value. **(2) Seal-on-join, never seal-on-branch-commit** — the branch advancer never seals; the branch generation is sealed by the parent's next post-join `checkpointHierarchical` (the run-scoped barrier graduates everything below it). This is safe because the join gate (`DurableHierarchicalCoordinator::dispatchWaitingBoundary`) only releases the parent once every branch is terminal, so a retrying branch blocks the join and nothing is in-flight at seal time — a per-branch seal would instead prematurely seal a concurrent sibling's in-flight window and throw `SealedCausalWindowException` on its crash. **(3) Branch node id = `node_id ?? branch_id`** — top-level parallel branches persist `node_id = null`, which would collapse every branch into one void/fold bucket, so the void lookup and membership fold fall back to the stable, unique, resume-stable `branch_id` (e.g. `parallel:2`); hierarchical fan-out branches carry a real `node_id` and use it. **Crash-resume is per-branch:** on resume a branch retracts only its own crashed attempt — keyed on `(branch node id, branch epoch)` — so a sibling that committed while it was mid-retry is never voided and never sealed against. Per-branch sinks are call-scoped closures (Octane-safe): two branch sinks in one worker carry distinct `(node_id, epoch)` stamps. Blocking (non-opt-in) parallel and branch durable runs are byte-for-byte unchanged. **Operator-visible asymmetry — top-level parallel events are never sealed:** seal-on-join applies to a **hierarchical** fan-out (the parent's post-join `checkpointHierarchical` seals the branch generation, so it graduates and compacts to cold), but a **top-level `Topology::Parallel`** run converges by completing the run with no post-join checkpoint — so its streamed branch events are retained-but-uncompacted in `swarm_stream_events` and expire only at the run's data TTL (`swarm.context.ttl`), never graduating to cold storage. This is deliberate (a top-level parallel run has no subsequent node to fence), but size `swarm_stream_events` retention accordingly for high-fan-out top-level parallel streaming. **Scope:** completes the durable per-node streaming matrix for parallel and fan-out branches; hierarchical main-walk node streaming lands in #311.

### Tested

- **Substrate correctness suite (#290).** A correctness suite encoding the design-gate invariant for the streaming substrate (#282–#289): a run's durable state reconstructs to **exactly one** consistent value, every read folds the true state or fails loud, and no graduated history is lost. It covers the seams the gate attacked so the later change review confirms rather than discovers — (1) **folds-equal**: a compacted log folds identically to its uncompacted twin (resume is unaffected by compaction), and the sealed cold snapshot reconstructs to the same value as folding the raw window (snapshot ≡ replay); (2) **compaction concurrent with live resume**: a crash *after* `graduate()` succeeds but *before* `reclaim()` leaves the run readable with no gap or duplicate (the half-open seam excludes the un-reclaimed hot rows), the reclaim/lease-expiry race (#287 OG3) cannot wipe cold then find an empty hot log, and a full restart re-folds to the same value; (3) **Octane**: the compactor, cold-archive driver, and `ContextGrowthGovernor` carry no mutable per-run instance state (asserted via reflection), two runs compacted by one singleton in one worker do not leak, the compaction lease is released in `finally` even when graduation throws, and the governor's per-run throttle memory (threaded via the caller's `&$state`) keeps two runs' warn/nudge bookkeeping independent; (4) **rotated key**: a cold-snapshot resume read under a rotated `APP_KEY` fails loud via `openStrict()` with a re-dispatchable `SwarmException`, never folding `null` or ciphertext, while the correct key still decrypts; (5) **supersede/causal-order**: a void-edge against a sealed target throws `SealedCausalWindowException` (sealed history is not retractable) while an unsealed target is still retractable, and concurrent-branch causal order follows the monotonic DB sequence assigned at append time, not arrival or wall-clock order — surviving a graduation unchanged. No production defect was found; the suite confirms the shipped behavior.

### Changed

- **`stream()` now accepts `Topology::Hierarchical` (#285).** `DispatchValidator::ensureStreamableTopology()` previously rejected dynamic hierarchical swarms; it now streams them alongside `Sequential` and `StaticHierarchical`. Existing streamed topologies are unaffected — this widens what `stream()` accepts, it does not change how a sequential or static-hierarchical run streams.
- **The database `StreamEventStore` binding now resolves a tiered store (#282, #286).** Under the database persistence driver, resolving `StreamEventStore` from the container returns a `TieredStreamEventStore` (cold-below-base + hot-at/above, stitched at a half-open seam) wrapping the `DatabaseCausalLogStore`, instead of the bare `DatabaseStreamEventStore`. The `record()` / `events()` contract is preserved, so a consumer reading a run's history sees the same complete timeline; only `instanceof` checks against the concrete store class are affected (both classes are `@internal`).
- **`SwarmStreamEvent::fromArray()` no longer throws on an unrecognized `type` (#287).** It now returns an `@internal SwarmUnknownEvent` sentinel, which every storage-layer iterator filters out before yielding. This makes a v0.15.0 worker forward-compatible against infrastructure event types introduced by a future package version, rather than crashing the durable job. (See the rolling-deploy note below for the v0.14.x → v0.15.0 transition, where the older worker lacks this sentinel.)

### Fixed

- **swarm:compact no-ops on a non-database persistence driver (#290 review).** The command now returns early with an informational message instead of throwing a QueryException when swarm.persistence.driver is not database — matching the documented operator-runbook behavior.

### Documentation

- **Streaming substrate guide — operator runbook + author guide, and per-release surface updates (#291).** Two new docs document the v0.15.0 substrate against verified class/command/event names. `docs/operator-runbook-streaming-substrate.md` is the operator side: the hot/cold tiering model (`swarm_stream_events` hot, `swarm_cold_archives` cold, the base pointer, `TieredStreamEventStore`), scheduling the `swarm:compact` discover-and-dispatch command (`--run-id`, `--limit`), how a single `SwarmCompactor` cycle works (lease → seal barrier → fold → graduate → reclaim, ordering-spine invariant), the retention horizon (graduate on the compaction clock, expire on the `swarm:prune` clock), the context-growth budget knobs, the recovery/quarantine decision tree (`compaction_quarantined_at`), and the v0.14.x→v0.15.0 rolling-deploy note. `docs/streaming-substrate-author-guide.md` is the author side: streaming `Topology::Hierarchical` swarms (synchronous coordinator + streamed workers), "structure as payload" and folding the log with `CausalLogView` (`ViewOrder`, `ViewSupersession`, `VoidedEvent`), declaring `'type' => 'rollup'` plan nodes for context bounding, and the `#[ContextGrowthPolicy(GrowthPolicy::…)]` ladder. Per-release surface discipline: `docs/public-surface.md` gains the `swarm:compact` command, the `#[ContextGrowthPolicy]` attribute, the `CausalLogStore` / `ColdArchiveDriver` / `TieredStreamEventStore` / `GrowthPolicy` / `ContextBudgetExceededException` surfaces, the `'type' => 'rollup'` plan node, the new `swarm.compaction.*` / `swarm.context_growth.*` / `swarm.hierarchical.stream_parallel_branches` config keys, and a `digestNodeId` correction on `VoidedEvent`; `docs/events.md` gains a Structural Stream Events section (the `swarm_node_*` grammar, `swarm_causal_void_edge` + `CausalVoidEdgeType`, and the `swarm_causal_seal_barrier` / `SwarmUnknownEvent` infrastructure markers). Docs only — no production code change.

## v0.14.0 - 2026-06-23

Durable runtime hardening & idiom polish — batches the durable recovery sweeps off per-row hydration, investigates and guards the durable run-state write path, finishes the `readonly class` / Collection idiom adoption, and redacts exception messages on the audit event/log paths.

### Added

- **Redact exception messages on the audit sink-failure / signing log paths through the capture authority (#275).** Audit failure and signing paths previously embedded the raw `$exception->getMessage()` directly into audit log context (`ConfiguredSinkFailureHandler`'s five policy branches, and `SwarmAuditDispatcher::routeToOutbox`'s outbox-unavailable warning and outbox-enqueue-failure error). Provider, driver, and tool exception messages can carry prompt fragments or PII, so these embeds bypassed the runtime's capture/redaction authority. A new `SwarmCapture::auditExceptionMessage(\Throwable $e): string` helper now routes every such embed through the single capture chokepoint: the raw message passes through only when capture already permits failure free-text (`capturesFailures()` — i.e. both `swarm.capture.inputs` and `swarm.capture.outputs` are on) or the operator has explicitly opted out via the new config key (below); otherwise it collapses to `SwarmCapture::REDACTED` (`[redacted]`). The exception **class/type is always preserved** for diagnosability and is never gated — the `logUnknownPolicyAndSwallow` path, which previously logged only the message with no `class` sibling, now also records `class`. `SwarmCapture` is injected into both audit classes via the established container DI (autowired for `ConfiguredSinkFailureHandler`; passed explicitly in the `SwarmAuditDispatcher` singleton binding).

- **New `swarm.audit.redact_exception_messages` config key (`SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES`), default `true` (#275).** Governs the redaction above. The safe-production default redacts audit-path exception messages unless capture already permits failure free-text. Set to `false` to always emit the raw message regardless of capture posture (e.g. trusted internal-only deployments that need full diagnostic detail in audit logs).

### Changed

- **Finish the `final readonly class` / Collection idiom adoption on the response DTOs (#274).** Pure internal polish, no behavior change. The three response DTOs that are already `final` — `DrainResult`, `SwarmStep`, and `AuditDrainResult` — are promoted to `final readonly class` (the per-property `readonly` keyword is dropped in favour of the class-level modifier). The non-final / extensible response DTOs (`SwarmResponse`, `StreamedSwarmResponse`, `DurableRunDetail`, `DurableChildRun`, `DurableRetryPolicy`, `DurableSignalResult`, `DurableWaitOutcome`, `SwarmArtifact`, `HierarchicalRoutePlan`, and the `HierarchicalRouteNode` hierarchy) are **intentionally left** as per-property `readonly`, because `readonly class` is breaking for an external non-readonly subclass — completing the convention there is a separate public-surface decision. Alongside it, a handful of `array_values(array_filter(...))` / `array_map(...->toArray())` round-trips across the response, tool, memory, and persistence paths are rewritten as `collect(...)->filter()/->map()/->unique()->values()->all()` chains; every site still returns an identical array (each chain ends in `->all()`), so no public output type changes.
- **Audit sink-failure / signing log paths now redact exception messages by default — operator-visible behavior change (#275).** Before this release, the free-text message of a sink, signing, or outbox exception was always written verbatim into the audit failure log context, regardless of `swarm.capture.*`. As of v0.14.0 those messages are redacted to `[redacted]` unless capture permits failure free-text or `swarm.audit.redact_exception_messages` is `false`. The exception **class** is still always logged, so failure diagnosability by exception type is unchanged. **Operator note:** if your monitoring or incident tooling greps audit failure logs for raw exception text, either enable capture for those runs or set `SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES=false` to restore the prior verbatim behavior.
- The `@internal` audit classes `ConfiguredSinkFailureHandler` and `SwarmAuditDispatcher` gained a required `SwarmCapture` constructor dependency (driving the redaction above); both are container-resolved, so consumers using the service container need take no action.
- **Confirm — and document with a concurrency test — that the durable `run_state` read-modify-write cannot lose an update (#273).** `DatabaseDurableRunStore::upsertRunState()` reads the `swarm_durable_run_state` row with `first()`, merges the patch in PHP, and writes it back with `updateOrInsert()` — no `lockForUpdate()` and no surrounding transaction at that method. An audit flagged this as a possible lost-update window: if two writers ever read-merge-write one run's `run_state` row concurrently (e.g. one patching `route_plan`, another patching `failure`), the later write could clobber the earlier. Per the "durable fixes, not patches" rule this was treated as **investigate-then-guard**, not a blind lock. The investigation (a new `tests/ProcessConcurrency/DurableRunStateConcurrencyTest.php`, in the real-DB `skip-locked-real-db` lane) drives the only genuinely-unguarded interleavings — `cancel()` (the sole `upsertRunState` caller not gated by the execution-token lease) racing a lease-holding `markFailed()`, plus a lease-expiry overlap where a stale-token advancer races a worker that re-acquires the expired lease — at 24 concurrent runs per scenario through the Laravel process driver. Across **MySQL 8 ×10 and PostgreSQL 17 ×5 (360 cancel-vs-advance + 360 lease-expiry races) it observed zero torn `run_state` rows.** The window is never *opened*: every caller is serialized on the **main** `swarm_durable_runs` row before it reaches `upsertRunState()` — advance callers hold the atomically-acquired execution lease (`guardedUpdate()` in the same transaction; only one token is ever valid per run), and `cancel()` nulls that lease under the main-row write lock so a racing advancer's `guardedUpdate()` matches 0 rows and rolls back (its `run_state` write with it), while an advancer that already reached a terminal status makes `cancel()`'s status guard a no-op. **Outcome: no code-path change** — the serializing invariant is now documented in a code comment at `upsertRunState()`, with an explicit note that any *future* caller writing `run_state` without first taking the main-row lease/status guard must wrap the read-merge-write in `transaction()` + `lockForUpdate()`. No behavior or API change for consumers.

### Fixed

- **Batch-hydrate the durable recovery sweeps to kill a per-row `find()` N+1 (#272).** `DatabaseDurableRunStore::recoverableWaitTimeouts()` and `parentsWaitingOnTerminalChildren()` previously hydrated each candidate row with a per-row `find()` — and `find()` itself issues three queries (main row + `run_state` + `node_states`) — so a bounded sweep of N candidates fanned out to `1 + 3N` queries. Both now route their candidate collection through the existing batched `hydrateSweepRecords()` helper (the same single-source-of-truth assembler `find()` and the `recoverable()` / `dueRetries()` / `recoverableWaitingJoins()` sweeps already use), which loads `run_state` and `node_states` for all candidates in one `whereIn` pass each: a sweep is now a constant **three** queries (candidate select + two side-table loads), and an empty candidate set short-circuits to the single candidate-select query with zero side-table round-trips. The hydrated output shape is byte-for-byte identical to the old `find()`-per-row path (asserted by new equality tests). Two intentional, acceptable behavior deltas come with the shared path: (1) a candidate run concurrently deleted between the candidate-select and hydration is no longer silently dropped (the old `.filter()` removed runs that vanished mid-sweep) — this now matches the rest of the sweep family, which never re-fetches; and (2) `parentsWaitingOnTerminalChildren()` JOINs children→parents with `select('parents.*')`, so a parent with N terminal children still yields N identical rows (no dedup was added — preserving the prior behavior). Internal performance fix; no public-surface or contract change.

## v0.13.0 - 2026-06-23

Adopt laravel/ai 0.8 (floor raise from `^0.6 || ^0.7`) + dependency hygiene — surfaces MCP client/server tool support and OpenAI ZDR encrypted reasoning, hardens the streaming-event mapping against silent drops, and refreshes dev-tooling floors and the supported matrix.

### Added

- **Surface `laravel/ai` 0.8 MCP tool support through Swarm's passthrough, with a degrade-safe tool-result boundary (#256).** laravel/ai 0.8 adds MCP client/server tool support. Swarm's tool model is pure passthrough — a `ToolCall`/`ToolResult` is carried as an opaque object through tool-call capture, the `SnapshotToolCallNormalizer`, the step memory snapshot, and the streamed `SwarmToolCall`/`SwarmToolResult` events — so MCP-backed tools flow through with **no MCP-specific code**, including a **structured** (non-scalar) MCP result, which is preserved intact end to end (verified by a new `tests/Feature/Tools/McpToolPassthroughTest.php` that round-trips a structured MCP result through capture, the snapshot's `encodeJson`→`decodeJson`, and persisted stream replay). A tool result is typed `mixed`, so at the edges it can be a value JSON cannot represent (a binary-ish MCP result with invalid UTF-8, recursion, a resource-like value); previously that would throw a `JsonException` up through the strict shared JSON encoder and **crash a live run**. A new `BuiltByBerry\LaravelSwarm\Support\ToolResultEncoding` helper now degrades **at the tool I/O boundaries only** — the snapshot recorder's `tool_calls` column (`DatabaseMemorySnapshotRecorder`) and the streamed `swarm_tool_call` / `swarm_tool_result` events (`SwarmToolCall::toArray()` / `SwarmToolResult::toArray()`, whose payload the strict `DatabaseStreamEventStore` then encodes unchanged): an unencodable result is replaced by a **fixed, pure-scalar** typed placeholder (`{"__swarm_unencodable_tool_result__": true, "tool": "<name>"}`) that never echoes the original payload, and an unencodable set of call **arguments** (the same `mixed` shape, sharing the identical strict-encode crash path) degrades the same way to `{"__swarm_unencodable_tool_arguments__": true, "tool": "<name>"}`, each with a **class-only** breadcrumb (the tool name + exception class, never the payload bytes — mirroring the #257 and v0.12.3 `SafeReporting` discipline, routed through never-throw `safeLog()`/`error_log`). The shared strict `InteractsWithJsonColumns::encodeJson` (`JSON_THROW_ON_ERROR`) the nine audit/durable/resume/evidence stores depend on is **left strict and untouched** — the degrade is site-scoped to tool I/O, where the placeholder is valid `mixed` and resume is unaffected (the replay coordinator does not read tool-call results). The strict `decodeJson` read path also stays strict: a decode throw still means genuine corruption/tamper. The snapshot `payload` column and every non-tool stream event keep failing loud. **Operator note:** an `…a tool result could not be JSON-encoded for persistence; substituting a typed placeholder…` breadcrumb means a single tool's output was not JSON-representable and was recorded as the placeholder; the run itself completed normally.

- **Adopt `laravel/ai` `^0.8` with regression guards against the upgrade's silent-drift surfaces (#255).** Three guards land alongside the floor raise, each targeting a 0.8 contract change a green suite on the old floor would otherwise miss: an **event-set lock-step** test (`tests/Unit/Streaming/LaravelAiStreamEventSetTest.php`) enumerates the installed `Laravel\Ai\Streaming\Events\*` classes and fails if the set drifts from the runners' triaged handled/ignored split — so a future bump that adds a content-bearing event can no longer slip silently into the log-once breadcrumb (the `else` added in #257) and vanish from the durable snapshot; a **snapshot backward-compatibility** fixture (`tests/Fixtures/Persistence/pre_0_8_tool_calls.json` + `tests/Unit/Memory/SnapshotToolCallBackwardCompatTest.php`) — a *literal* pre-upgrade `tool_calls` blob, not one regenerated by the current normalizer — asserts it rehydrates byte-identically under 0.8 and that `SnapshotToolCallNormalizer` stays pinned to its five keys (`id`, `name`, `arguments`, `result`, `result_id`) regardless of the reasoning fields 0.8 added to `Data\ToolCall`; and a **ZDR end-to-end** stream test (`tests/Feature/ZdrReasoningStreamTest.php`) drives a reasoning stream with null summaries and an opaque `reasoningEncryptedContent` tool call through both runner capture paths, proving the run completes without crashing and the encrypted blob never reaches swarm's event contract.

### Changed

- **Raise the minimum `laravel/ai` to `^0.8` (drop `^0.6 || ^0.7`) (#255).** laravel/ai shipped v0.8.1 outside the prior constraint; it is Swarm's core runtime spine, and the 0.8 dependency adds MCP tool support (surfacing it through Swarm is tracked separately in #256) and OpenAI ZDR (zero-data-retention) encrypted reasoning. From an operator's view nothing changes; from a consumer's view the minimum supported `laravel/ai` rises to 0.8. The one consumer-visible shape change is defensive: `SwarmToolCall::toArray()` previously delegated to `Laravel\Ai\Responses\Data\ToolCall::toArray()`, which in 0.8 began emitting a `reasoning_encrypted_content` key (the opaque ZDR reasoning blob). The streamed/persisted `swarm_tool_call` event is now pinned to the exact field set it already round-trips through `fromArray()` — `id`, `name`, `arguments`, `result_id`, `reasoning_id`, `reasoning_summary` — so the swarm event contract stays swarm-owned and insulated from upstream DTO drift, and the encrypted reasoning blob (which Swarm never echoes back to the provider) is deliberately excluded from the broadcast/persistence stream. The durable snapshot's `tool_calls` shape is unchanged, so pre-upgrade snapshots replay byte-identically. **Breaking:** consumers pinned to `laravel/ai` below 0.8 must upgrade.

- **Refuse known-vulnerable `guzzlehttp/guzzle` (`< 7.12.1`) via a `conflict` constraint.** The `composer audit` CI job (added in v0.12.2, non-blocking) flagged two medium advisories — CVE-2026-55767 (dot-only cookie domains match all hosts) and CVE-2026-55568 (silent HTTPS proxy downgrade to cleartext) — both fixed in guzzle `7.12.1`. Guzzle is a purely transitive dependency here (pulled by `laravel/framework` and `aws/aws-sdk-php`), and only the `--prefer-lowest` resolution picked the vulnerable range; `--prefer-stable` already resolved a patched version. A root `conflict` on `guzzlehttp/guzzle: <7.12.1` floors the transitive resolution above the advisory without taking a direct runtime dependency on a package Swarm does not use, so the lowest-resolution audit is advisory-clean. No `require` constraint changed; the full suite passes under `--prefer-lowest` with guzzle `7.12.1`.

- **Refresh dev-tooling dependency floors so the `--prefer-lowest` CI lane tests a current minimum (#258).** The `require-dev` floors for `orchestra/testbench` (`^11.0` → `^11.1`), `pestphp/pest` (`^4.4` → `^4.7`), `larastan/larastan` (`^3.0` → `^3.10`), and `laravel/pint` (`^1.0` → `^1.29`) are raised so the lowest in-range resolution pulls in upstream fixes instead of long-stale tooling. Dev-only — no `require` (runtime) constraint changed, so this is invisible to consumers. The full suite (`composer test`, `composer analyse`, `vendor/bin/pint --test`) passes under `--prefer-lowest --prefer-stable` on the raised floors (resolved: testbench `v11.1.0`, pest `v4.7.0`, larastan `v3.10.0`, pint `v1.29.0`).

### Documentation

- **Refresh the supported matrix for the `laravel/ai` 0.8 floor raise (#259).** The README and Getting Started requirements/prerequisites now state the matrix to match the package's actual constraints — PHP **^8.5** (a deliberate floor built on 8.5 language features), Laravel **13** (`illuminate/*` **^13.0**), and `laravel/ai` **^0.8** — replacing the stale `laravel/ai` **^0.6** line. Both pages note, where consumers look, that **0.6 / 0.7** support was dropped in v0.13.0 and that applications pinned below `laravel/ai` 0.8 must upgrade. Docs only — no code or constraint change (the floor raise itself is #255, above).

### Fixed

- **Unrecognized AI stream events now leave a fail-visible breadcrumb instead of vanishing from the durable snapshot (#257).** Both streaming runners map the provider event stream with an `instanceof` if/elseif chain (`SequentialRunner::stream()` and `StaticHierarchicalStreamRunner::streamAgentEvents()`). Neither chain had a final `else`, so an event type that matched no branch — most plausibly a *new* event surfaced by an upstream `laravel/ai` bump — was dropped silently: it never mapped to a `SwarmStreamEvent` and never reached the frozen snapshot, leaving the durable replay source quietly incomplete with no signal. Both chains now end in a degrade-safe `else` that records the unrecognized event **class** (never its payload) into a per-step set and emits **one** `warning` per step from the existing `finally` — mirroring the per-run aggregation of the checkpoint-failure warning, so a high-frequency new event type logs once rather than flooding. The breadcrumb **logs, never throws**: a harmless new provider event cannot abort an otherwise-successful run. Only the class name is logged — an unrecognized event may carry un-redacted user/agent content and the breadcrumb is emitted outside the `SwarmCapture` redaction pipeline, so it holds the same class-only discipline as `SafeReporting` — and the emit is routed through `SafeReporting`'s never-throw `safeLog()`, so a hostile or misconfigured logger cannot turn the breadcrumb into a second failure surface that masks an in-flight stream exception (the recorded context is `run_id`, `step_index`, and the list of dropped event types). **Operator note:** this makes the drop *visible*, not *recovered* — a `laravel-swarm: <n> unrecognized stream event type(s) were dropped from the snapshot …` warning means content for that step is **missing from the durable record**, and (because replay reads the frozen snapshot, not the live provider) the warning fires only on the original live run, not on replay; the log line is the sole evidence. Whether a newly surfaced event type should be *mapped* into the snapshot is a separate decision handled as part of the `laravel/ai` 0.8 adoption. To carry the breadcrumb, `SequentialStreamRunner` (the static runner's parent) now receives a `Psr\Log\LoggerInterface` via constructor injection — autowired, no binding or configuration change. Covered by a new behavioral chain-parity suite: every handled event type breadcrumbs in neither runner, an unrecognized event breadcrumbs in both, the run still completes, and the logged record is asserted to contain the event class but not its payload.

## v0.12.4 - 2026-06-23

Hotfix: the persistence cipher no longer requires an `APP_KEY` at boot, so a fresh `composer install` (and Laravel Cloud builds) succeed before a key is generated. Also floors the transitive `guzzlehttp/guzzle` above two medium advisories.

### Changed

- **Refuse known-vulnerable `guzzlehttp/guzzle` (`< 7.12.1`) via a `conflict` constraint.** The `composer audit` CI job flagged two medium advisories — CVE-2026-55767 (dot-only cookie domains match all hosts) and CVE-2026-55568 (silent HTTPS proxy downgrade to cleartext) — both fixed in guzzle `7.12.1`. Guzzle is a purely transitive dependency here (pulled by `laravel/framework` and `aws/aws-sdk-php`), and only the `--prefer-lowest` resolution picked the vulnerable range; `--prefer-stable` already resolved a patched version. A root `conflict` on `guzzlehttp/guzzle: <7.12.1` floors the transitive resolution above the advisory without taking a direct runtime dependency on a package Swarm does not use, so the lowest-resolution audit is advisory-clean. No `require` constraint changed. (Mirrors the same floor on the v0.13.0 line, #262.)

### Fixed

- **`SwarmServiceProvider` no longer forces an `APP_KEY` at boot / `package:discover` time (#122).** `SwarmPersistenceCipher` autowired Laravel's `Encrypter` into its constructor, so merely *resolving* the cipher resolved the encrypter — which throws `Illuminate\Encryption\MissingAppKeyException` when no `APP_KEY` is set. Because `composer install` runs `package:discover` (which boots every service provider) on a fresh checkout *before* the consumer has generated a key, every fresh install and the Laravel Cloud build threw (the build previously needed a throwaway build-time `APP_KEY` workaround). The provider now binds the cipher with a lazy `Closure(): Encrypter` resolver instead of autowiring the encrypter, and the cipher resolves it only when a `seal()`/`open()` actually needs it. Encryption is opt-in (`encrypt_at_rest`) and the (de)cipher methods early-return before touching the encrypter when there is nothing to process, so booting without a key is safe — while a genuinely missing key still **fails loud at use time** (a real `seal()` with encryption enabled throws `MissingAppKeyException`), never silently. No public API or configuration change; the cipher is `@internal`. Covered by a regression test that resolves the cipher through the container with no `APP_KEY` and asserts no exception, plus fail-loud-at-use and key-present round-trip cases.

## v0.12.3 - 2026-06-21

CTO review follow-ups on the v0.12.2 tree — truthful audit-backlog health signal and degrade-safe failure-path hardening.

### Fixed

- **`swarm:health` now ages *unclaimed* audit-outbox rows, closing a false "relay appears active" signal (review F1).** `runAuditOutboxStalenessCheck()` only warned on pending rows whose reservation had expired (`reserved_at` set and stale). Rows the relay had *never* claimed (`reserved_at IS NULL`) were never aged, so a relay that is unscheduled, misrouted, or starved **before claim** let audit evidence back up while the check still reported `"<n> pending row(s), relay appears active"` — a false clean signal in a regulated deployment where audit-backlog observability is a compliance concern, not an ops nicety. The check now also counts unclaimed pending rows older than the warning threshold (by `created_at`) and reports the two backlog modes **separately** in the warning detail (`<n> pending row(s) with stale reservations` vs `<n> unclaimed pending row(s) aging past <T>s`). The threshold reuses the existing `swarm.durable.relay.stale_warning_threshold_seconds` key (the audit outbox already shares the durable relay timeout), so no new configuration surface is introduced; the config and `docs/configuration.md` entries for that key now document that it governs both the durable (`swarm:health --durable`) and audit (bare `swarm:health`) staleness checks. Recent unclaimed rows still read `ok` (normal between relay runs). Mirrors the existing, proven `runOutboxStalenessCheck()` durable-outbox pattern. The health check's staleness/warning thresholds are now computed in UTC (`now('UTC')`) to match how the outbox stores `created_at`/`reserved_at` (`Carbon::now('UTC')`) — a bare `now()` compared app-timezone wall-clock against the UTC columns and skewed the boundary by the UTC offset on any non-UTC `app.timezone`, hiding (or prematurely flagging) genuinely-aged rows; this corrects the audit *and* durable staleness checks. Covered by a non-UTC-timezone regression test.

- **The audit/durable "degrade safely" paths can no longer become a second failure surface if the logging or error-reporting stack itself throws (review F2).** The fallback `report()` and `logger->{level}()` calls on the failure-handling paths assumed the logging/reporting stack was safe; a hostile or misconfigured logger could turn a *contained* failure into an uncaught one. A new internal `BuiltByBerry\LaravelSwarm\Support\SafeReporting` trait centralizes containment behind never-throw `safeReport()` / `safeLog()` helpers (with an `error_log()` last resort that is itself guarded), and is now used by `ConfiguredSinkFailureHandler` (all five policy log calls), `DatabaseAuditOutbox` (the three `report()` calls plus the dead-letter transition log), and `DatabaseDurableOutbox` (both drain-loop `report()` calls). The `failure_policy=halt` decision still returns `Halt` (and the dispatcher still throws) when the logger throws — only the log/report call is contained, never the halt itself. `safeLog()` invokes the level-specific logger method, so logging behavior is byte-identical to before; only the throw is contained. The `error_log()` last resort emits only the exception **class** (never `getMessage()`), so the rare double-failure breadcrumb cannot leak a caller-supplied audit payload into PHP's ungoverned system error log — the full detail is still persisted sealed in the outbox row's `last_error`. Covered by a new hostile-logger/hostile-reporter test suite exercising the trait in isolation, the `error_log` leak boundary (asserting the class is present and a sensitive sentinel is absent), the failure handler (including halt-survives-hostile-logger), and the real `DatabaseAuditOutbox::drain()` dead-letter path with both the sink *and* the logger throwing.

  Operator-facing notes for the `swarm:health` output change and the timezone correction are in `UPGRADING.md` (exit code and `--json` `ok` are unchanged).

## v0.12.2 - 2026-06-18

Hardening & hygiene — close the vetted improve-laravel audit findings (against 66b8f42).

### Added

- **Isolated serialization round-trip coverage for every `Streaming/Events/*` event (#221).** The 12 streaming event classes' `toArray()`/`fromArray()` were only exercised end-to-end via the crash-replay feature tests, where a silently dropped field (e.g. an error event losing `recoverable` or its `exception_class`) would surface only on a real replay. A new `tests/Unit/Streaming/EventSerializationRoundTripTest.php` asserts, per class over representative null/empty/full payloads, that `toArray()` → `SwarmStreamEvent::fromArray()` → `toArray()` round-trips identically and that every field — including the base-class `invocation_id` — survives. A directory-enumeration guard fails the suite if a new `src/Streaming/Events/*` class is added without a round-trip payload case. Coverage only — no event serialization shape changed.

### Changed

- **Queued swarm runs are now attempted once by default, regardless of the worker's `--tries` flag (#237). Behavior change.** `InvokeSwarm` and `BroadcastSwarm` previously declared no `$tries` property, silently inheriting the worker's global `--tries`. A common pattern of `queue:work --tries=3` (needed for durable advance jobs) therefore blind-retried non-durable queued runs three times — each retry restarts the entire swarm from step 0, re-dispatching tools and re-spending LLM tokens, because these jobs hold no checkpoint. Swarm now asserts the safe default: both jobs expose a `tries()` method returning `swarm.queue.tries` (default `1`), so worker-wide retry settings no longer silently apply. Opt back in by setting `SWARM_QUEUE_TRIES=3` (or `swarm.queue.tries` in config) if your swarms are idempotent and the token cost of a full restart is acceptable. `swarm.queue.timeout` / `SWARM_QUEUE_TIMEOUT` now takes effect: the value is wired through the `$timeout` property (which is what Laravel's queue payload builder reads — it never calls a `timeout()` method), so an explicit ceiling can be set without affecting legitimately long LLM runs. Previously the configuration key was silently inert. `ResumeQueuedHierarchicalSwarm` is reclassified from `ConfiguresQueuedSwarmJob` to `ConfiguresDurableAdvanceJob`: it is lease-guarded durable coordination (DurableRunStore + continuation lease, re-dispatched by the durable recovery sweep), not a fire-and-forget queued run — the tries=1 "blind retry re-spends tokens" rationale does not apply. Contrast: durable advance jobs (`AdvanceDurableSwarm`/`AdvanceDurableBranch`) safely retry from the last persisted checkpoint and continue to derive their tries/timeout/backoff from the separate `swarm.durable.job.*` keys.

- **`swarm:history` and multi-run `swarm:status` no longer over-hydrate steps to render the Steps column (#236).** The list query path (`DatabaseRunHistoryStore::query()`, which backs `SwarmHistory::latest()` and the `forSwarm()`/`withStatus()` filters) fully reconstructed every listed run's steps — per-run normalized-step loads plus per-step cipher decryption — only to call `count()` on the result. The list path now projects each row through a new lean `mapRecordLean()` that skips step/context/output decryption entirely and computes the step count directly: the size of the union of the legacy-JSON step indices and the normalized `swarm_run_steps` indices, reproducing exactly what full hydration would have counted (legacy-only runs, normalized-only runs, and overlapping/disjoint indices all match). The normalized indices for every listed run are batch-loaded in a single `(run_id, step_index)` query, so the list path is now a fixed two queries regardless of run count instead of scaling per run. Operators see identical output — the Steps column is unchanged. `find()` and stream-replay (`findMatching()` over a decrypted-context cursor) keep full step hydration and decryption, so single-run inspection and replay are unaffected. **Fail-safe side effect:** because list views no longer decrypt step IO, a run with a poison/undecryptable step row now lists successfully (the count needs no plaintext) instead of tripping `decrypt_failure_policy` on an interactive list command; `find()`/replay still decrypt fully and surface such failures.
- **Added a `composer audit` CI job that surfaces dependency advisories on every push and PR (#219).** The new `.github/workflows/audit.yml` resolves a fresh `--prefer-stable` tree (this package commits no `composer.lock`, so CI always tests against a freshly resolved tree) and runs `composer audit`. It starts non-blocking (`continue-on-error: true`) so a transient upstream advisory landing mid-review never gates a merge; the documented path to gating is to drop `continue-on-error` once the tree has held advisory-clean for a release cycle. The advisory-affected transitive deps flagged at the time (`guzzlehttp/psr7`, `symfony/http-foundation`, `symfony/routing`, `symfony/polyfill-intl-idn`) resolve advisory-clean under the current constraints, so no top-level constraints in `composer.json` changed. The job audits both resolutions CI tests against — `--prefer-stable` and (added in #230) `--prefer-lowest` — via a build matrix, so an advisory present only in the lowest in-range tree is caught too; the matrix job name shows which resolution flagged it.
- Test-determinism: time-boundary durable lease-expiry and stale-run recovery assertions now run inside a frozen clock window (`$this->freezeTime()`), so the past `leased_until`/`updated_at` markers and the runtime's live `now()` resolve to the same instant. Removes the tight sub-second real-clock margin that left the durable/lease/recovery lane vulnerable to execution jitter under load. (Cross-process `tests/ProcessConcurrency` subprocesses keep their generous margins — a frozen clock can't be shared across processes.)
- Test-determinism follow-up (#231): the frozen-clock durable lease markers now build their timestamps with plain `now()` instead of `now('UTC')`, matching the clock the runtime reads, so the assertions no longer depend on the test environment's timezone being UTC.
- **Idiom/immutability nits (#222).** `StreamedSwarmResponse::$events` is now declared `readonly`, closing a value-object immutability hole — its parent `SwarmResponse` already marks every prop `readonly`, and `$events` is never reassigned after construction. The Pulse `SwarmRuns` card's topology/count assembly (`src/Pulse/Livewire/SwarmRuns.php`) is now expressed as Collection chains (`->filter()->sortByDesc()->values()`) instead of procedural `array_filter` + `usort` wrapped in `collect()`, matching the package's Laravel-native idiom. Zero behavior change: same filtering, same sort order, same Pulse card output.
- **Collection fluency in propagation policies (#238).** The `array_values(array_filter(...))` + `usort` chains inside `ConversationPropagationPolicy` and `DefaultPropagationPolicy` are now expressed as fluent Laravel Collection chains (`->filter()->partition()`/`->sortBy()->values()->all()`), matching the Laravel-native idiom established in #222. No behavior or return-type change; both methods still return `array<int, MemoryEntry>`.
- **Audit signing now enforces a `signature_algorithm` whenever a signature is present (#223).** Resolves the #223 spike: the package signs evidence on emit but, by design, never verifies a signature on read — verification is the sink's responsibility. To keep stored signatures verifiable and rotatable, `SwarmAuditDispatcher` now treats a signer that adds a non-empty `signature` without a non-empty `signature_algorithm` as a signing failure, routing it through the bound `SinkFailureHandler` like any other signing failure. Under `failure_policy=halt` (throws) or `swallow` (drops) the unverifiable record never reaches the sink; under a `queue`/`dead-letter` policy it follows the configured outbox path and is delivered on the next drain. The documented per-category opt-out (returning the payload unchanged) is unaffected. `docs/audit-evidence-contract.md` now states the verification responsibility split and the canonicalization footgun explicitly. **Behavior change** — see `UPGRADING.md`.

- **Behavior change: durable advance jobs now enforce `step_timeout + margin` as the queue-worker timeout (#243).** `ConfiguresDurableAdvanceJob` previously exposed a `timeout()` method, but Laravel's queue layer reads timeout from the job's `$timeout` property via `Queue::getAttributeValue()` — a `timeout()` method is never called (unlike `tries()`/`backoff()`, which have explicit `method_exists` guards in `getJobTries`/`getJobBackoff`). As a result `AdvanceDurableSwarm` and `AdvanceDurableBranch` silently inherited the worker `--timeout` (default 60 s), which prematurely killed long-running steps and churned leases. The `timeout()` method is replaced by a `public int $timeout` property assigned in the constructor via `applyDurableAdvanceJobTimeout()`, so `step_timeout + timeout_margin_seconds` reaches the serialized queue payload exactly as documented. No behavior change for operators who raised `SWARM_DURABLE_STEP_TIMEOUT` above 60 s and observed correct behavior — those deployments happened to have a worker `--timeout` ≥ the step window; this fix makes the job's own timeout authoritative. **Corrective:** raise `SWARM_DURABLE_STEP_TIMEOUT` if your steps need longer than the current value; the worker `--timeout` must remain ≥ the job timeout. Does not hard-cancel an in-flight provider call.

### Fixed

- **`swarm:health --json` `ok` field now mirrors the exit-code contract; audit outbox checks are scoped to the configured failure policy; `swarm.audit.failure_policy` docs corrected (#247).** Three related operator-surface gaps: (1) `ok` in `--json` output was `true` only when every row had `status=ok`, so a healthy deployment with a `note` (relay scheduling) or `warning` (stale outbox) row emitted `{"ok": false}` while exiting 0 — `ok` is now the exact complement of the failure exit: `true` iff no row has `status=failed`. (2) `runAuditOutboxChecks()` ran table/staleness/dead-letter checks for all database-backed installs regardless of `swarm.audit.failure_policy`; only `queue` and `dead_letter` write to the audit outbox, so `swallow`/`log`/`halt` installations would fail with a misleading "table does not exist" if they had not run the outbox migration — those policies now return a single `note` row and exit 0. (3) `docs/configuration.md` listed `failure_policy`'s default as `swallow` (the real default is `queue` since v0.5) and omitted `queue`, `dead_letter`, and `halt` from the description; corrected with accurate policy documentation.

- **Queued-hierarchical-parallel resumes stranded in `running` after a worker crash are now reclaimed and recovered (#244).** When a multi-worker queued hierarchical run's post-join continuation worker died *after* acquiring the continuation lease, the run was left with its history row in `running` and an expiring lease that no path re-drove: `recoverable()` excludes the `QueueHierarchicalParallel` coordination profile and `recoverableWaitingJoins()` only matches `waiting`, so neither a queue retry nor `swarm:recover` re-dispatched it. `DatabaseRunHistoryStore::acquireQueuedRunContinuationLease()` now reclaims such a run once its lease expires — rotating to a fresh execution token while keeping the status `running` and returning the previously-unused `QueuedRunAcquisition::reclaimed()` outcome — scoped narrowly to the `QueueHierarchicalParallel` profile (confirmed via the durable runs table) so no other profile, all of which resume through the durable lease path, is ever touched. A new `DurableRunStore::recoverableQueuedResumes()` query (batched, single join, no N+1) surfaces these stranded resumes to `DurableRecoveryCoordinator::recover()`, which re-dispatches each via `dispatchQueuedHierarchicalResume()`. Mutual exclusion rides the existing execution-token guard: a reclaim rotates the token, so a merely-slow (not-dead) prior worker's first lease-checked write fails with `LostSwarmLeaseException` and aborts before any side effect, and the parallel-boundary fan-out (enqueued inside the continuation's token-guarded, outbox-transactional write) rolls back rather than double-dispatching. (#244)

- **Durable recovery sweeps batch-load run hydration instead of an N+1 per candidate (#235).** `recoverable()`, `dueRetries()`, and `recoverableWaitingJoins()` on `DatabaseDurableRunStore` fetched a bounded candidate list and then called `find()` once per row, and each `find()` re-queried the main row plus the `swarm_durable_run_state` and `swarm_durable_node_states` side tables (~3 queries × N, and `recoverableWaitingJoins()` an extra branch lookup per surviving run) — the N+1 fired hardest during incident-driven recovery, exactly when the database is already under load. The side-table state is now batch-loaded for all candidate `run_id`s in one pass each, so `recoverable()`/`dueRetries()` issue a constant 3 queries and `recoverableWaitingJoins()` a constant 4, regardless of candidate count, and zero side-table queries when there are no candidates. The 45-field run shape is now assembled by a single shared `hydrateRunRecord()` that both `find()` and the sweeps call, so the batch path can never drift from the per-record output — the returned arrays (including the `node_states` map contents and ordering, and the waiting-join terminal-branch filtering) are byte-for-byte identical to before. This path reads only JSON columns; no decryption is introduced. **No migrations; no application change.**

- Standardized scheduler-location docs on `routes/console.php` (the only valid location for this Laravel-13-only package). Removed stale `bootstrap/app.php` and `app/Console/Kernel.php` references from `docs/durable-execution.md`, `docs/configuration.md`, and `docs/execution-modes.md` so copying the relay/recover/prune schedule into the wrong file can no longer leave the scheduler silently non-running. (#218)

## v0.12.1 - 2026-06-14

Operational resume reads decrypt strictly via `openStrict()`, independent of the display `decrypt_failure_policy`.

### Fixed

- **Durable resume reads decrypt strictly and fail loud on a wrong/rotated `APP_KEY` (#212, the durable twin of #202).** The durable runtime read its operational resume state — the run's top-level resume input (`swarm_contexts.input`), hierarchical node outputs (`hierarchicalNodeOutputsFor`), branch input/output (`findBranch`/`branchesFor`), and child-run context payloads (`childRunForChild`/`childRuns`) — back through the display-policy-aware `SwarmPersistenceCipher::open()`. That policy (`null_with_log` / `legacy` / `throw`) is the correct gate for evidence/display reads (audit, history, inspector) but the wrong gate for operational resume state: on a rotated or wrong `APP_KEY` it silently fed `null` or still-sealed ciphertext into a durable resume, so a durable run could continue with a wrong/empty prompt instead of failing visibly and being re-dispatched. These operational reads now decrypt via `openStrict()` / the new `openContextTopLevelInputStrict()` and, on failure, throw a clear `SwarmException` ("Cannot decrypt durable … for run [X] …; verify APP_KEY …") so the durable job fails visibly and is re-dispatchable by the operator. Unlike the streaming twin (#202), which degrades safely by **re-executing** the cheap step, the durable runtime cannot cheaply re-run a completed node mid-resume, so the durable path **fails loud by design**. The `swarm.persistence.decrypt_failure_policy` now governs only the evidence/display reads — the durable run inspector reads through new policy-aware methods so audit/history surfaces still honor it.

  Decrypt-or-throw is applied at the point a value is actually **consumed for resume** (the single-run reads: context input, node outputs, `findBranch`, `childRunForChild`), so a single undecryptable row fails exactly the run it belongs to. The **cross-run recovery sweeps** (`recoverableBranches` / `dueRetryBranches` / `undispatchedChildRuns`, which batch up to 50 unrelated runs and read only status/queue fields) decrypt non-strictly so one run's key mismatch cannot starve recovery of every healthy run in the batch — the strict read still fires per-row when each swept item is actually resumed. The strict-vs-display choice is a method-stack parameter (no instance/static state — Octane-safe), and `openStrict()` passes plaintext / `null` / empty values through unchanged, so `encrypt_at_rest=false` deployments and legitimately-plaintext rows never throw. The durable run inspector reads evidence through internal, policy-aware helpers on the concrete store (`DatabaseDurableRunStore`); the public `DurableRunStore` read API (`find()`, `runIdsForLabels()`, …) is unchanged, so applications reading durable rows for dashboards are unaffected. **No migrations; no application change.** See [Compliance & audit](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/compliance-audit.md).

## v0.12.0 - 2026-06-12

Close every open-ended / half-built feature surfaced by the v0.11.0 audit: memory completeness, audit fidelity, durable/streaming execution, and contract surface.

> **Breaking for coordinator agents.** `BuiltByBerry\LaravelSwarm\Contracts\HasStructuredOutput` is removed — switch the `use` statement to `Laravel\Ai\Contracts\HasStructuredOutput`. Method signatures and `instanceof` checks are identical; only the import namespace changes. See [UPGRADING.md](UPGRADING.md#upgrading-to-v0120).

### Added

- **Bounded loops in hierarchical route plans (#190).** Hierarchical and static-hierarchical plans were acyclic-only — `HierarchicalRoutePlanner` and `HierarchicalRoutePlan` both rejected any cycle ("Loops are not supported in this release" / "…in durable recovery"). A worker node may now declare a bounded `loop` back-edge — `{"loop": {"to": "<ancestor worker node>", "max_iterations": <positive int>}}` — to revisit an earlier node under an explicit iteration guard. After the worker runs, control routes back to `loop.to` while its iteration count is below `max_iterations`, then falls through to the worker's `next` (a looping worker must define `next` as the exit). The bound is the termination condition: `loop.to` must be a worker node that is a genuine ancestor on the looping node's own path, `max_iterations` must be a positive integer, and a missing/non-positive bound is rejected as unbounded — cycles formed by plain `next`/`branch` edges are still rejected as before. `#[MaxAgentSteps]` is checked against the worst case (first pass plus every bounded replay of the loop body), so a loop that could exceed the limit fails before any worker runs. `dispatchDurable()` resumes a looped plan correctly: the persisted route cursor rewinds to the loop target while the durable step index advances monotonically, so a resumed loop never re-dispatches infinitely and each iteration is counted exactly once (idempotent across crash-replay). Each iteration is its own persisted step carrying a `loop_iteration` value in step metadata. Loops are hierarchical-only — non-hierarchical topologies are unaffected. **Loops compose:** a loop body may contain another bounded loop (each outer back-edge resets every inner loop's counter, so an outer bound `Mo` over an inner bound `Mi` runs the innermost worker up to `Mo * Mi` times), and a parallel group may sit inside a loop (the fan-out and join re-run every iteration, with each branch step carrying the enclosing loop's `loop_iteration` — across sync, queued, and durable). `#[MaxAgentSteps]` is therefore budgeted as the **product of the enclosing bounds**, not their sum (`reachableWorkerCount()` folds each loop body in as `max_iterations * bodyCost`), so an over-budget nested plan is rejected before any worker runs. Nested loops must be **fully contained** — an inner back-edge that escapes its enclosing loop's body is rejected at plan time. Lowering `max_iterations` in a redeploy that lands mid-run is safe: when the freshly-read bound is already at or below the persisted iteration count, the loop **clamps and falls through** to its `next` exit (no rewind, no crash, no extra pass beyond the one in flight). The build (`HierarchicalRoutePlanner`) and durable-rehydrate (`HierarchicalRoutePlan`) paths now share a single internal `LoopRuleValidator`, so both surfaces enforce identical loop/acyclicity/containment invariants with identical diagnostics. See [Bounded Loops](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/hierarchical-routing.md#bounded-loops).

- **`dispatchDurable()` now supported for static-hierarchical swarms (#191).** Previously threw `SwarmException`. Static-hierarchical swarms now execute durably: the plan is built and validated at dispatch time (fail-fast — no LLM coordinator step), and execution starts directly with the first worker node. The plan-build step is step-0 (no agent call); subsequent steps advance the declared DAG exactly as in the sync/queued runners, including parallel-branch fan-out and join. `coordinator_agent_class` in the stored `route_cursor` is `''` (empty string) for these runs. If you had a `catch` block guarding against the old exception, remove it. See [UPGRADING.md](UPGRADING.md#upgrading-to-v0120).

- **Crash-replay durability for non-durable streamed runs (#192).** A streamed sequential run that is abandoned mid-stream — a worker crash, a dropped connection, an early `break` before `swarm_stream_end` — can now resume and replay byte-identically from its frozen memory snapshot. Two changes close the gap. **Crash-safe tool-call capture:** the streamed final agent's pending tool calls are now flushed into the snapshot in a `finally`, so a `swarm_tool_call` still in flight when the generator is torn down is persisted with a `null` result instead of being lost (previously the flush only ran on the happy path after `StreamEnd`, so an abandoned stream dropped the in-flight pair). **Snapshot-backed resume:** the final streamed step now opens a `MemoryReplayCoordinator` boundary — the same primitive `DurableBranchAdvancer` uses — so re-running the swarm with the **same run id** detects the prior frozen snapshot, serves the agent the frozen memory view (drift in live memory after the crash cannot leak in), and rebuilds the tool-call record from scratch. `SequentialRunner` now receives `MemoryReplayCoordinator` via constructor injection. The happy-path stream event sequence and final snapshot byte-content are unchanged — the replay boundary is a no-op on first execution. Resume is governed by the memory replay mode (`#[MemoryReplay]` / `swarm.memory.replay_mode`, default `frozen_view`; `fresh_execution` opts out) and requires the database persistence driver. **Scope — terminal step only:** only the **final, streamed** step replays byte-identically from its frozen snapshot. Non-final steps in a multi-step swarm **re-execute against live memory** on resume — their providers are re-invoked and any tool side effects re-fire (the primer step that seeds memory runs again). This is safe when earlier steps are idempotent; applications that need idempotent multi-step resume should use `dispatchDurable()`, which checkpoints every step across processes. Closing this gap for `stream()` (per-step replay of non-terminal steps) is tracked as #202. This is **not** full durable-mode streaming — use `dispatchDurable()` for checkpointed cross-process execution; #192 makes the non-durable `stream()` path's terminal step recoverable rather than silently lost. The frozen view is scoped per-invocation on the run's `ActiveRunContext` frame (not rebound on the container), so concurrent in-process streams under Octane each replay against their own snapshot with no cross-run bleed. See [Streaming — Crash-Replay Durability](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#crash-replay-durability).

- **Streamed static-hierarchical runs honor bounded loops (#203).** Bounded loops (#190) reached `prompt()`, `queue()`, and `dispatchDurable()`, but `StaticHierarchicalStreamRunner` walked the plan with its own advance that set the next node to `next` unconditionally — it never consulted `hasLoop()`/`loopTo`/`loopMaxIterations` and kept no iteration counter, so a streamed looped plan ran the loop body **once** and exited instead of iterating. `stream()` (and `broadcast()`/`broadcastNow()`, which wrap it) now re-streams the loop body up to `max_iterations` before falling through to `next`, emitting a fresh `swarm_step_start` … `swarm_step_end` group per pass with a monotonically increasing `stepIndex`, and records each looped step with its `loop_iteration` in run history — parity with the other execution modes. A parallel group inside a loop body re-runs on every pass, and each branch step carries the enclosing loop's `loop_iteration`. Unbounded loops are still rejected at plan build, before any worker streams. To remove the drift that caused this gap, the loop-continuation decision now lives on the route node itself — `HierarchicalWorkerNode::successor($iteration)` (and its `loopsBackAt($iteration)` predicate) is the single authority that the sync, queued, durable, and streamed runners all consult, replacing the per-runner copies of the back-edge rule. No new loop semantics and no persisted-format change; this is a streamed-path parity fix for an already-supported plan shape. The non-durable `stream()` path keeps no route cursor, so loop state is purely in-flight and replay (#192) re-emits the recorded per-iteration events without re-running the loop. See [Bounded loops](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/static-hierarchical-topology.md#bounded-loops) and [Streaming](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md).

- **Idempotent multi-step resume for non-durable streamed runs (#202).** #192 made the **terminal** streamed step replay byte-identically on resume, but **non-final** steps re-executed against live memory — their providers were re-invoked and tool side effects (memory writes, external calls) re-fired. A streamed sequential run abandoned after step _N_ and re-run with the **same run id** now **skips** every completed non-final step instead: its provider is not re-invoked and its tool side effects do not re-fire, and its output + usage are rehydrated so the downstream prompt — and therefore the terminal streamed step's events — is byte-identical to the original run. The terminal step still replays from its frozen snapshot (the #192 guarantee, unchanged). The blocker that made this its own component: a `MemorySnapshot` freezes the agent-visible memory **view** + tool calls, not the agent's **output** string, so the value fed into the next step's prompt was not recoverable. A new `StreamStepCheckpointStore` contract (with `DatabaseStreamStepCheckpointStore` / `NullStreamStepCheckpointStore` implementations, a `StreamStepCheckpoint` value object, and a `swarm_stream_step_checkpoints` table keyed by `(run_id, step_index)`, overridable via `swarm.tables.stream_step_checkpoints` / `SWARM_STREAM_STEP_CHECKPOINTS_TABLE`) records each completed non-final step's raw output + usage — the non-durable analogue of the durable runtime's `swarm_durable_node_outputs`. The checkpoint is written only **after** the step completes and its guardrails pass, so "checkpoint present ⟹ step fully completed"; a step that crashed before completion leaves no checkpoint and re-executes. On the skip path the recorded guardrails still run against the rehydrated output (parity with a fresh run). The checkpoint store is bound in lockstep with `SnapshotsMemory`: resume is governed by the memory replay mode (`#[MemoryReplay]` / `swarm.memory.replay_mode`, default `frozen_view`; `fresh_execution` writes and reads nothing) and requires the database persistence driver — under the cache driver both resolve to their no-op implementations and every step re-executes on resume as before. It is Octane-safe (a stateless `(run_id, step_index)` store, no process-global rebind) and is **operational resume state** (parallel to `swarm_contexts.input`), not an evidence surface: the raw output is **encrypted at rest** through `SwarmPersistenceCipher` (like `swarm_contexts.input` / `swarm_run_steps.output`, on by default under the database driver) so the resumed prompt stays byte-identical, it is not `swarm.capture.*`-gated or audited, and it is pruned with the run — early-pruned alongside snapshots by `swarm:memory:purge` (retained together with `--keep-snapshots`) and cascade-deleted via the `swarm_run_histories` foreign key as the backstop. The checkpoint write is best-effort: a store failure — or a missing table in a deploy-before-migrate window — logs a warning and the step still completes (resume just re-executes that step). `swarm:install:memory` verifies the table alongside the snapshot table. Exactly-once execution of arbitrary external side effects **across process boundaries** remains `dispatchDurable()`'s job — #202 closes the same-process `stream()` gap. **Behavior change:** a 2-step crashed-then-resumed `stream()` run now runs its non-final primer **once**, not twice; applications that assert a non-final step re-executes on resume must be updated. `SequentialRunner` now receives `StreamStepCheckpointStore` via constructor injection. See [Streaming — Crash-Replay Durability](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#crash-replay-durability).

- **Conversation-scoped memory surfaces to agents via a run conversation handle (#186).** `MemoryScope::Conversation` was always storable and queryable (`SwarmMemory::all(Conversation, $id)`) but never reached an agent at runtime: `AgentVisibleMemoryView` and `MemoryToolScopeResolver` both resolved the Conversation scope id to `null` because the runtime exposed no conversation handle, and `Recall`/`Remember` declined it as "not addressable in this run". `RunContext::withConversationId()` now binds an opaque conversation id to a run (with a `conversationId()` accessor), stored in the run metadata so it threads through every execution path — sync, queued, durable, and the parallel/hierarchical branches — without a new column, mirroring how `withActor()` is carried. With a conversation id bound, `AgentVisibleMemoryView` gathers `Conversation`-scoped entries under that id (so a `MemoryPropagationPolicy` declaring the scope surfaces them, isolated per conversation), and the `Recall`/`Remember` tools read and write `conversation` scope; with none bound the scope stays unaddressable and those call sites skip or decline it gracefully, exactly as before. `ConversationRunResolver` is promoted out of `@experimental` (its `string -> list<string>` signature is now stable); `NullConversationRunResolver` remains the default no-op binding, since Swarm still records no queryable conversation→run link in its own tables for `swarm:memory:dump` expansion. Deriving the conversation id from request/session state is application wiring and is left to the operator. `conversation_id` is added to `EvidenceEnvelope::RESERVED_METADATA_KEYS`, so its value is always emitted on audit and telemetry payloads as run provenance regardless of the metadata allowlist (no `schema_version` bump — the addition is shape-preserving); keep conversation ids opaque (non-PII), since reserved values bypass the allowlist. See [Conversation-scoped memory](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#conversation-scoped-memory) and the [audit evidence contract](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md).

### Changed

- **BREAKING (evidence-surface shape):** `CaptureDecision::Skip` now omits fields entirely instead of collapsing to `[redacted]` (#187). This pairs with the `EvidenceEnvelope::SCHEMA_VERSION` bump below — together they change the audit payload contract for installs returning `Skip`. Previously a `CapturePolicy` returning `CaptureDecision::Skip` for a category behaved identically to `Redact` — the value was persisted and emitted as the `[redacted]` string. `Skip` now means true omission **on the evidence surfaces** (run history, lifecycle/stream events, audit envelopes): the field is **absent** from persisted/emitted arrays (run history steps, history context, lifecycle and stream events) and **`NULL`** on the nullable evidence columns. A migration makes `swarm_run_steps.input`/`output` nullable; `swarm_run_histories.output` was already nullable. The operational active-context store (`swarm_contexts.input`) is runtime state required for durable resume and always retains the encrypted input — `Skip` never nulls it; durable runs additionally require a `Full` active-context decision at dispatch. Failures under `Skip` omit the `error.message` key while keeping `class`. New Skip-aware `SwarmCapture` helpers (`applyInput()`/`applyOutput()`/`applyFailureMessage()` returning `?string`, plus `stepToPersistedArray()`, `omitSkippedHistoryContextKeys()`, and `failureArray()`) implement the omission shape; lifecycle and stream event I/O fields are now nullable (`?string`). A `StreamedSwarmResponse` rebuilt from Skipped stream events coerces the omitted output to `''` and sets `metadata['output_skipped'] = true` (on the response and each affected step) so consumers can distinguish a deliberate omission from a genuinely empty output. **The boolean path is frozen:** the default `BooleanCapturePolicy` only ever returns `Full` or `Redact`, so every existing `swarm.capture.*=false` install still sees `[redacted]` — only an explicit `Skip` from a custom policy changes the shape. Artifacts `Redact`/`Skip` collapse is pre-existing and unchanged (out of scope). `RedactingMemoryStore` Skip behavior is unchanged. See [UPGRADING.md](UPGRADING.md#upgrading-to-v0120) and the [audit evidence contract](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md).

- **BREAKING (audit evidence schema):** `EvidenceEnvelope::SCHEMA_VERSION` is bumped to `"3"` (#187). The `Skip` omission shape (absent keys, `NULL` columns, omitted `error.message`) changes the audit payload contract, so consumers pinning the schema version must accept `"3"`. No payload-shape change occurs for installs that never return `CaptureDecision::Skip`. See [UPGRADING.md](UPGRADING.md#upgrading-to-v0120).

- **BREAKING (contract surface):** `BuiltByBerry\LaravelSwarm\Contracts\HasStructuredOutput` is removed (#189). The interface was a zero-value marker — it extended `Laravel\Ai\Contracts\HasStructuredOutput` verbatim and added no methods or behavior. Switch any `use BuiltByBerry\LaravelSwarm\Contracts\HasStructuredOutput` import to `use Laravel\Ai\Contracts\HasStructuredOutput`; the `instanceof` check and all method signatures are identical. This reverses the v0.5.0 upgrade guide instruction, which asked coordinators to adopt the Swarm marker — the upstream contract was always the runtime requirement. See [UPGRADING.md](UPGRADING.md#upgrading-to-v0120).

### Documentation

- **Four durable-runtime extension points added to the public surface contract (#189).** `ConfiguresDurableRetries`, `RoutesDurableBranches`, `RoutesDurableWaits`, and `DispatchesChildSwarms` are now listed in [docs/public-surface.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/public-surface.md). These contracts have been available since v0.10.0/v0.11.0; this corrects an omission in the surface documentation. No behavior change; no migration required.

### Fixed

- **`MemoryScope::Agent` entries were silently omitted from memory snapshots on hierarchical-parallel branches (#198).** `HierarchicalRunner::executePlan()` discarded the return value of `resolveParallelWorker()` and passed `null` to `AgentVisibleMemoryView::present()`, causing the Agent scope to be skipped at snapshot time for concurrent branch workers. Agents could still read Agent-scoped entries live (e.g. via the `Recall` tool), but the frozen snapshot — the audit and replay record — omitted them, creating a gap between what `swarm:memory:inspect` showed and what the agent actually saw. The return value is now captured and forwarded; snapshots for hierarchical-parallel branches are now byte-identical to the agent's live view for any propagation policy that declares `MemoryScope::Agent`. **Behavior change**: if your swarm uses a `MemoryPropagationPolicy` that declares `Agent` scope and runs the hierarchical topology with parallel branches, those branch snapshots now include Agent-scoped entries where they previously did not — update any assertions that expect a zero Agent-scope count in hierarchical-parallel snapshots.

- **`StaticHierarchicalStreamRunner` now freezes a `MemorySnapshot` before every worker invocation (#159).** Streamed static-hierarchical runs previously produced no `swarm_memory_snapshots` rows — a gap that left `swarm:memory:inspect` empty for those runs and gave the streaming-crash-replay path (#192) no snapshot anchor. A snapshot is now frozen immediately before each worker node executes, capturing the propagation-policy-filtered entry view the agent will see, and tool-call pairs are appended live as they stream in — matching the behavior of `SequentialStreamRunner` and all other runners. All three execution sub-paths are covered: sequential worker nodes, sequential parallel branches, and concurrent parallel branches (which pre-freeze their snapshots before `ConcurrencyManager` dispatches the work, then append tool-call pairs from the serialisable response payload after the concurrent run completes). `StaticHierarchicalStreamRunner` now receives `SnapshotsMemory` and `AgentVisibleMemoryView` via constructor injection, mirroring the pattern used on `SequentialRunner`. **Behavior change**: streamed static-hierarchical runs now emit `swarm_memory_snapshots` rows where they previously emitted none; applications that assert a zero-row count for these runs must be updated — see [UPGRADING.md](UPGRADING.md#upgrading-to-v0120).

## v0.11.0 - 2026-06-05

Memory-as-tool DX. First-class Recall/Remember tools agents can use mid-prompt, streaming-compatible. make:memory-tool generator and recipe book for common patterns. Purely additive — no breaking changes; existing apps upgrade with no required action.

### Added

- **`Recall` and `Remember` agent memory tools (#128).** New `BuiltByBerry\LaravelSwarm\Tools\Recall` and `Tools\Remember` implement `Laravel\Ai\Contracts\Tool`, so an agent can read and write Swarm memory mid-prompt with no Swarm-specific code — drop them into any `laravel/ai` agent's `tools()` array. `Recall` reads by `key`, `prefix`, or whole `scope`; `Remember` writes a `key`/`value`. Both take a `scope` name (default `run`, with `swarm` for shared state) but resolve the scope **id** from the active run, never from the model, so an agent cannot address another run's or swarm's memory. `Recall` reads through the active swarm's `MemoryPropagationPolicy` (it can only surface what the policy permits — no leaking from withheld scopes); `Remember` writes through `SwarmMemory::put()` so the `MemoryCapturePolicy` redacts or drops at the write boundary, and reserved `swarm:` keys are rejected. Tool-driven writes are tagged with an `origin` of `tool:remember` (plus the agent class when the tool is agent-bound) in the entry metadata, so `MemoryWritten` audit listeners can tell a model-initiated write apart from a framework write. Both work across all four topologies and nested runs, and degrade to a graceful "memory is not available" message outside a swarm run. The new `Concerns\HasSwarmMemoryTools` trait plus `swarm.memory.tools.{enabled,recall,remember}` config provide optional, default-off, container-resolvable registration (bind a subclass to customise a tool or bind it to a specific agent for `agent`-scope addressing). See [Swarm Memory](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#recall-and-remember-tools).
- **`Recall` and `Remember` work inside streamed agent responses (#129).** The memory tools now have end-to-end coverage inside `$agent->stream(...)`. Because both implement `Laravel\Ai\Contracts\Tool`, `laravel/ai` already drives their invocation during a streamed turn, so the tool call and result surface in the `StreamableSwarmResponse` as ordinary `swarm_tool_call` / `swarm_tool_result` events — no streaming-specific tool code. The sequential stream runner publishes the active run before invoking the final agent's `stream()`, so a streamed `Recall` resolves its scope id from the ambient run (and sees what earlier steps wrote) and a streamed `Remember` write lands in memory before its result event is yielded and is visible to later steps. The [snapshot mechanism](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#snapshot-mechanism) captures the call's input **and** output: the runner holds each `ToolCall` until its matching `ToolResult` arrives, then appends a single paired entry to the step snapshot (a call left unmatched at stream end is recorded with a null result so replay can detect a partial run). Combined with persisted stream replay, a streamed run that used the memory tools replays byte-identically via `SwarmHistory::replay($runId)`. This release adds the integration and capture tests proving the path; no new runtime logic was required. See [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#memory-tools-with-streaming).
- **`make:memory-tool` generator (#130).** New `php artisan make:memory-tool {name}` Artisan command scaffolds a custom Swarm memory tool under `app/Ai/Tools/`, following the v0.8 `make:swarm:*` generator pattern (#101 / #91) and the `app/Ai/` starter-example conventions (#89). The generated class extends one of the shipped `Recall` / `Remember` tools (#128), so a custom tool inherits the same shape and safety guarantees — scope ids resolve from the active run (never from the model), reads honour the propagation policy, and writes flow through the capture policy. `--scope=run|conversation|agent|swarm` seeds the tool's default `MemoryScope`; `--base=recall|remember` chooses the read- or write-tool shape (default `recall`); `--vector` scaffolds a semantic, vector-aware variant but only when the `builtbyberry/laravel-swarm-memory-vector` companion is installed (detected via Composer's `InstalledVersions`), erroring with an install hint otherwise; `--force` overwrites an existing file. Unknown `--scope` / `--base` values exit 1 with the valid options. Stubs are publishable via `vendor:publish --tag=swarm-stubs` (`swarm.memory-tool.stub`, `swarm.memory-tool.vector.stub`). See [Generators](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/generators.md#makememory-tool).
- **Octane worker-reset flush for `ActiveRunContext` (#171).** When `laravel/octane` is installed, `SwarmServiceProvider` now wires a listener on Octane's `OperationTerminated` contract that calls `ActiveRunContext::flush()` on every worker reset (request, task, and tick), so a stale run frame left by an abnormally-terminated run — a hard timeout or fatal that bypasses the `enter()`/`exit()` finally — is cleared eagerly instead of relying on the next run to shadow it. Opt-in by presence: the listener is registered only when Octane's contract is loadable, so non-Octane apps see zero behaviour change and the package never hard-depends on Octane. `swarm:install:memory` now surfaces a confirmation note (and the manual `config/octane.php` equivalent) when it detects Octane.

### Documentation

- **Memory-as-tool recipe book (#131).** New [docs/memory-recipes.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory-recipes.md) is the pattern companion to the [Recall and Remember tools](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#recall-and-remember-tools) reference — the "here's how people actually use this" cookbook that anchors the memory contracts to real, copy-paste shipping patterns. Five worked recipes, each built on the tools' real extension hooks (so each is a `make:memory-tool`-scaffoldable subclass) and stating a problem, code, and when-to-use guidance: **per-user scoped recall** (override `Recall::visibleEntries()` to filter to `auth()->id()`'s keys, so the model can't read across users), **tenant-isolated memory** (the honest mechanism — partition by swarm class or enforce a tenant-aware `MemoryPropagationPolicy` — reinforcing the existing warning that `swarm` scope is shared across every tenant of a class), **policy-enforced custom Recall** (bake a scope/key allow-list into the tool via `resolveScope()` + `visibleEntries()` so the read boundary survives prompt injection), **recall + redact for compliance** (bind a `MemoryCapturePolicy` returning `CaptureDecision::Redact` so PII an agent `Remember`s never lands unredacted and later `Recall`s read back `[redacted]`), and **sub-agent with memory continuity** (make the `agent` scope addressable by overriding `agent()`, giving a reusable sub-agent state that persists across runs). Cross-links the tool reference ([docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#recall-and-remember-tools)), the generator ([docs/generators.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/generators.md#makememory-tool)), and the capture-policy and compliance guides; registered in the docs index and cross-linked from [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#see-also).

### Testing

- **Rollback schema tests assert table presence instead of `--step` counts (#157).** `MemoriesSchemaTest`, `MemorySnapshotsSchemaTest`, and `RunIdForeignKeysTest` no longer hard-code `migrate:rollback --step N` counts — they roll back by locating each migration and asserting the table is actually gone, so adding a new migration no longer silently breaks an unrelated rollback assertion. Test-only change — no `src/` behavior change.
- **Coverage and mutation CI memory limit raised to 1G (#179).** The `tests`, `nightly`, and `mutation` workflows run their coverage/mutation passes with `memory_limit=1G` so the growing suite — the v0.11 memory-tool topology matrix and streaming fixtures — no longer risks OOM under coverage instrumentation. CI-only change.

## v0.10.0 - 2026-06-04

Propagation + operator surface — MemoryPropagationPolicy controlling what workers see, CapturePolicy redaction at memory-write, CLI operator commands (inspect/dump/purge), Pulse memory metrics, and the compliance audit guide. Builds on the v0.9.0 memory foundation.

> **Breaking for custom drivers.** Non-breaking for applications on the documented public surface, but **code that implements the `SnapshotsMemory` contract directly** (custom or companion persistence drivers) must add the new `allForRun()` method and the `snapshot()` third parameter, or it fatals at class declaration. See [UPGRADING.md](UPGRADING.md#upgrading-to-v0100).

### Added

- **`MemoryPropagationPolicy` for worker visibility (#119).** New `BuiltByBerry\LaravelSwarm\Contracts\MemoryPropagationPolicy` contract decides which memory entries a worker agent sees when it is invoked — by scope, key prefix, age, or any custom rule. A policy declares which scopes to gather via `scopes()` (so it never loads a scope it ignores) and filters/orders the gathered candidates via `present()`. The runners resolve the agent-visible view through the policy at the shared snapshot chokepoint, so the frozen `MemorySnapshot` mirrors exactly what the policy returns: the sequential (incl. streaming), parallel, hierarchical/static-hierarchical, and durable/queued paths all inherit it. `DefaultPropagationPolicy` presents the Run-scoped view only, preserving pre-v0.10 behavior exactly — and because no package code writes to the Conversation/Agent/Swarm scopes during a run, the default view is byte-identical to what runners froze before this contract existed. Override globally by binding the contract or via the `swarm.memory.propagation_policy` config key (`SWARM_MEMORY_PROPAGATION_POLICY` env), or per swarm with the new `#[PropagationPolicy(MyPolicy::class)]` attribute (resolved through the container). **Semantic break:** a custom policy can change what downstream agents see even though the public API is unchanged; see `UPGRADING.md` for the default-preserves-v0.9 guarantee. The `SnapshotsMemory::snapshot()` method gains a `?array $entries = null` third parameter so runners can hand the recorder the policy-filtered view. Two-argument *calls* remain compatible (the parameter is optional), but classes that *implement* `SnapshotsMemory` **must** add the parameter — PHP rejects the old two-argument signature as incompatible at class declaration, so third-party drivers fatal until updated (a required signature change, like the `allForRun()` addition in #122; see `UPGRADING.md`). See [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#propagation-policy) for examples.
- **`swarm:memory:inspect` operator CLI (#122).** Displays the frozen `MemorySnapshot` for a run — exactly what the agent saw at invocation time, plus any tool-call inputs/outputs recorded during the invocation. Required `<run-id>` argument; `--step=N` selects a specific step (omit to list every step recorded for the run); `--format=table|json` controls output (default `table`); `--scope=run|conversation|agent|swarm` filters the entries view. Routes reads through the `SnapshotsMemory` contract, so it works uniformly across any binding the host application chooses; the cache-driver path surfaces a clear configuration hint instead of an empty result. Successful reads dispatch a new `BuiltByBerry\LaravelSwarm\Events\Memory\MemoryInspected` event and emit a `command.memory.inspect` audit category with the lookup parameters and snapshot count so app-level audit listeners can record operator access to frozen memory views (failed reads do not dispatch). The `SnapshotsMemory` contract gains an `allForRun(string $runId): array<int, MemorySnapshot>` method — additive surface for v0.10.0; companion / third-party drivers implementing the contract must add this method (see `UPGRADING.md` for the migration). The default `table`/`json` views surface the snapshot's persisted `recorded_at`/`updated_at` row timestamps. Pairs with `swarm:memory:dump` for full-run exports; see `docs/memory.md` for examples.
- **`swarm:memory:dump` full-run export (#123).** New Artisan command that exports the complete memory + snapshot trail for a run — or a conversation — as a stable, machine-readable envelope, built for audit packets, legal/DSAR handoff, and third-party debugging where handing an outsider raw DB access is not an option. It is strictly read-only. Takes a single `id` argument; because a run id and a conversation id are both bare UUIDs and indistinguishable by format, the subject is resolved by probe — `swarm_run_histories` first (the FK-backed canonical table), then Conversation-scoped `swarm_memories`. An id that matches **both** is refused rather than guessed; `--as=run|conversation` forces the interpretation (and skips probing for deterministic scripting). `--format=json|ndjson` (default `json`; NDJSON streams one header record, then one record per entry, then one per snapshot for large exports and jq); `--include-snapshots` embeds each snapshot's full `entries` + `tool_calls` payload (default is references-only — step index, timestamps, counts); `--output=FILE` writes to a file instead of stdout. The envelope carries a `schema_version` (`1.0`) so consumers can pin the contract, and a `scopes_included` field declaring which memory scopes the top-level `entries` array covers: a run export carries only **Run-scoped** entries (Agent/Swarm-scoped memory keys on an agent/swarm id, not a run id, so it cannot be filtered by run) — read `scopes_included` before certifying a run export as a complete subject-access response. Conversation expansion: Swarm records no run↔conversation link in v0.10 (the runtime exposes no conversation handle), so a conversation export carries its Conversation-scoped entries plus whatever runs a bound `BuiltByBerry\LaravelSwarm\Contracts\ConversationRunResolver` resolves — the bundled `NullConversationRunResolver` resolves to none and the envelope reports `runs_expanded: false` (plus the resolver class and any `skipped_runs`) so the export is honestly self-describing; applications bind their own resolver to light up run expansion with no breaking change. Like `swarm:memory:inspect`, the command routes reads through the `MemoryStore`/`SnapshotsMemory` contracts and surfaces a configuration hint instead of a misleadingly partial export when persistence runs in `cache` mode. Successful exports dispatch a new `BuiltByBerry\LaravelSwarm\Events\Memory\MemoryDumped` event and emit a `command.memory.dump` audit category recording what left the system (subject, counts, format, output target, the requesting OS user, and an optional `--reason`) so app-level audit listeners can capture the extraction (failed exports do not dispatch). See [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#exporting-a-full-run-with-swarmmemorydump) for the envelope schema and [docs/compliance-audit.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/compliance-audit.md#exporting-an-audit-packet) for the audit workflow.
- **`swarm:memory:purge` retention enforcement (#124).** New Artisan command that prunes `swarm_memories` rows older than per-scope retention windows configured under `swarm.memory.retention.days` (`run`, `conversation`, `agent`, `swarm`). Supports `--dry-run` for preview, `--scope=<value>` to limit a run to a single scope, `--keep-snapshots` to skip the `swarm_memory_snapshots` cascade, and `--pause=<ms>` to throttle between delete batches on large tables (default `0` — no pause). Honors `swarm.retention.prevent_prune` so regulated deployments can suppress destructive deletes without disabling the audit trail. Dispatches a new `MemoryPurged` event with per-scope counts and the criteria the operator ran with (retention windows, scope filter, snapshot flag, dry-run flag, ISO-8601 cutoffs per scope) so app-level audit listeners can record what was removed (or, in dry-run mode, what would have been removed). The `MemoryPurged` criteria also carries a `prevent_prune` flag so audit listeners can distinguish a suppressed run from a genuine zero-delete run. Emits a `command.memory.purge` audit category via the package audit dispatcher. Adds a `(scope, created_at)` index to `swarm_memories` (new migration) so retention sweeps stay fast on large memory tables. Scheduler wiring documented in `docs/advanced-setup.md`; retention guidance lives in the new `docs/compliance-audit.md` stub (the full guide ships under #126).
- **Pulse memory metrics card and recorder (#125).** New `<livewire:swarm.memory />` card and companion `SwarmMemoryMetrics` recorder surface entry-count per scope, average write bytes, recall hit/miss rate, and average snapshot bytes/entries — the early-warning signals operators tune retention and capture policy against. Sampling is configurable via `swarm.pulse.memory.sample_rate` (default `1.0`; `SWARM_PULSE_MEMORY_SAMPLE_RATE` env override). The `swarm:install:pulse` sub-installer now registers the new recorder and offers the card; re-run with `--force` to adopt it in an existing install. Recorder dispatches are driven by the bundled `CacheMemoryStore`, `DatabaseMemoryStore`, and `DatabaseMemorySnapshotRecorder` — see [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#pulse-observability) for tuning guidance.
- **`MemoryCapturePolicy` redaction at memory-write (#121).** New `BuiltByBerry\LaravelSwarm\Contracts\MemoryCapturePolicy` contract decides, at the write boundary, whether each memory entry is persisted as-is, redacted, or dropped — by `MemoryScope` and key. It is the write-side counterpart to the audit `CapturePolicy`: redaction here keeps PII out of memory entirely, so it never reaches a frozen `MemorySnapshot`. The decision returns the existing `CaptureDecision` enum — `Full` persists unchanged, `Redact` structurally redacts scalars to the `SwarmCapture::REDACTED` sentinel (preserving array shape and keys, matching the audit path), and `Skip` drops the entry (no row written, no `MemoryWritten` event). Enforcement lives in a new `RedactingMemoryStore` decorator applied via `$this->app->extend(MemoryStore::class, …)`, so it wraps **whatever** `MemoryStore` is bound — the bundled drivers or a custom/companion driver a consumer registers — and the single chokepoint can't be bypassed by rebinding the store; reads return already-redacted values, giving the propagation view and frozen snapshots redaction parity with no separate pre-snapshot pass. Each non-`Full` decision is observable: a `Redact` write dispatches a new `MemoryRedacted` event (alongside `MemoryWritten`) and a `Skip` dispatches a new `MemoryWriteSkipped` event (both address-only, no value); `Skip` leaves any pre-existing entry untouched. Redaction covers the entry value only — metadata and keys are persisted unchanged. Like `CapturePolicy`, a policy never receives the value (only scope + key), so it cannot couple to payload shape or leak unredacted data. `DefaultMemoryCapturePolicy` returns `Full` for every write, preserving pre-v0.10 behavior exactly — **this is a sibling contract, not a change to `CapturePolicy`, so there is no implementor break.** Bind a custom policy via the `swarm.memory.capture_policy` config key (`SWARM_MEMORY_CAPTURE_POLICY` env) or the container. `SwarmFake::interceptMemoryCapturePolicy()` installs a recording policy for tests. See [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#capture-policy-write-time-redaction) and [docs/compliance-audit.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/compliance-audit.md#memory-capture-policy) for examples. (The bundled write-time chokepoint decides per scope + key; threading live `RunContext`/`Actor` into the decision and a per-swarm attribute are reserved for a future release.)
- **`RemembersRunContext` trait for Conversational agents (#120).** New opt-in `BuiltByBerry\LaravelSwarm\Concerns\RemembersRunContext` trait: add it to a `laravel/ai` agent that also implements `Laravel\Ai\Contracts\Conversational`, and its `messages()` renders the active swarm run's propagation-policy memory view as laravel/ai `Message[]` — so the agent sees the run's shared context as a real conversation (which laravel/ai prepends before the new user turn) instead of only the flattened prompt string. The view is built through the same `AgentVisibleMemoryView` the runners use, so it honors the swarm's `MemoryPropagationPolicy` (filtering + canonical order) and the `MemoryCapturePolicy` redaction — `messages()` can never surface more than `swarm:memory:inspect` shows. Each presented entry becomes one message, prefixed with its key; the role defaults to `assistant` and is configurable globally via `swarm.memory.run_context_messages.role` (`SWARM_MEMORY_RUN_CONTEXT_ROLE` env) or per agent by overriding `runContextMessageRole()`. Override `mergeRunContextMessages()` to blend the run-context messages with the agent's own history. The runners publish the active run around every agent invocation — sequential (incl. streaming), parallel, hierarchical/static-hierarchical (incl. streaming), and durable — via a new internal `BuiltByBerry\LaravelSwarm\Support\ActiveRunContext` handle: a process-local stack holding the live `RunContext`, cleared in a `finally` so it never leaks past a run. Cross-process workers re-establish it explicitly from the forwarded run-context payload (and the durable branch advancer from its loaded context), so nothing is ever written to `Illuminate\Support\Facades\Context` — the run's input and memory cannot leak into log records or queued-job payloads, and there is no observable change for agents that don't use the trait. Because the handle holds the live context the runner froze its snapshot from, `messages()` reproduces that step's snapshot exactly. Outside a swarm the trait is a graceful no-op (empty `messages()`). **Not a breaking change** — opt-in trait, no implementor break. Out of the box the rendered conversation reflects what the application writes to Run memory; enable per-step output capture (#163, also in this release) to render a turn-by-turn transcript automatically. `ActiveRunContext` and `RunContextMemoryReader` are `@internal`. The trait owns `messages()`, so it cannot be combined with laravel/ai's `RemembersConversations` (both define `messages()`); use `mergeRunContextMessages()` to combine sources. See [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#reading-run-memory-inside-an-agent-with-remembersruncontext) for usage and [docs/compliance-audit.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/compliance-audit.md#what-an-agent-can-see) for the redaction guarantee.
- **Per-step output capture and `ConversationPropagationPolicy` (#163).** The runners now persist each step's output to Run scope under the reserved key `swarm:step.{n}.output`, so a run accumulates a turn-by-turn record with no application wiring — the gap that left `RemembersRunContext` (#120) rendering empty under the default policy. The write lands at the shared `SwarmStepRecorder::completed()` chokepoint, so every path inherits it: sequential (incl. streaming), parallel, hierarchical/static-hierarchical (incl. streaming), and durable/queued. Capture is **opt-in (disabled by default)** and gated by the new `swarm.memory.capture_step_output` config (`SWARM_MEMORY_CAPTURE_STEP_OUTPUT` env); the write flows through the same `MemoryCapturePolicy` → snapshot → retention path as any Run-scoped entry. Enabling it persists agent outputs to your memory store, so review your Run retention (`swarm.memory.retention.days.run`) and `MemoryCapturePolicy` before turning it on. Captured values are stored **full-fidelity** — not truncated by `swarm.limits.max_output_bytes` (unlike artifacts/history/final output) so the audit record stays complete; manage volume via retention, not truncation. The keys are **reserved**: `DefaultPropagationPolicy` now excludes them, so capturing step output never changes what a non-trait agent sees — the default view (and the snapshots frozen under it) stays byte-for-byte unchanged. **Not a breaking change** (the recorder's `@internal` `SwarmStepRecorder` gains a config dependency, resolved through the container — no consumer action). New opt-in `BuiltByBerry\LaravelSwarm\Memory\ConversationPropagationPolicy` surfaces the step outputs as an ordered transcript — the policy to pair with `RemembersRunContext`. It shows the transcript only by default; set `swarm.memory.conversation_view.include_run_memory` (`SWARM_MEMORY_CONVERSATION_INCLUDE_RUN_MEMORY` env) to also append the rest of the Run-scoped view. Select it globally via `swarm.memory.propagation_policy` or per swarm with `#[PropagationPolicy(ConversationPropagationPolicy::class)]`; the container resolves the configured `include_run_memory` flag either way. **Visibility model:** because a snapshot freezes the policy view *before* each agent runs, step `k` sees only steps `0..k-1` (never its own, never the final step), and under the default policy the step keys are excluded from snapshots/`swarm:memory:inspect` entirely — they are always in raw Run memory, so `swarm:memory:dump`, `Swarm::memory()->get(...)`, and retention/purge see them. Reach for `swarm:memory:dump`, not `inspect`, for audit evidence of step outputs (the compliance guide, #126, documents the audit workflow). New `BuiltByBerry\LaravelSwarm\Memory\SwarmMemoryKeys` (`@internal`) is the single source of truth for the reserved key shape. See [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md#per-step-output-capture-and-the-conversation-transcript).

### Changed

- **`MemoryRead` carries a `hit` boolean (#125).** The event now exposes whether the underlying lookup returned a stored entry or missed. Existing listeners keep working — the parameter defaults to `false` so listener-side construction and third-party drivers that have not been updated still type-check and behave conservatively.
- **`MemoryWritten` carries an optional `bytes` field (#125).** Approximate JSON byte size of the persisted `value` + `metadata`, populated at write time by the bundled stores. Defaults to `null` so listener-side construction and third-party drivers remain source-compatible.
- **`MemorySnapshotted` carries optional `bytes` and `entryCount` fields (#125).** The bundled `DatabaseMemorySnapshotRecorder` populates both at persistence time. Both default to `null` for source-compatible third-party drivers.

### Documentation

- **Audit-grade memory + snapshot guide (#126).** [docs/compliance-audit.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/compliance-audit.md) grows from a stub into the full runbook for regulated workloads: how the memory capture policy (#121), propagation policy (#119), frozen snapshots, retention (#124), and audit-packet export (#123) compose to satisfy PII redaction at the boundary, agent-visibility bounds, deterministic replay (#118/#127), retention enforcement, and DSAR-style export. Adds a controls-to-requirements map, a `swarm:memory:inspect` replay-and-inspection section, worked HIPAA-aware and SOX-aware example configurations (capture policy + retention + legal-hold), and an "audit packet" checklist of the four artifacts an auditor expects. Cross-linked from [docs/memory.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md).

### Testing

- **Scope-isolation + propagation policy suite (#127).** New cross-cutting compliance suites under `tests/Feature/Memory/ScopeIsolation/` and `tests/Feature/Memory/Propagation/` prove the memory scoping and propagation guarantees end-to-end — the testing counterpart to the replay-determinism evidence (#118). The scope-isolation tests assert that Run scope never leaks between concurrent runs (simulated as runs with distinct ids, grouped per run via the snapshot recorder), Conversation scope isolates per conversation id (and is never surfaced at runtime, documenting the deliberate v0.10 gap where the runtime exposes no conversation handle), Agent scope is per-agent-class, and Swarm scope is per swarm-class. The propagation tests assert each of the four runners enforces its policy: the live sequential, parallel, and hierarchical runners (via the snapshot-recorder spy) and the durable `DurableBranchAdvancer` (via the real `DatabaseMemorySnapshotRecorder`, reading the frozen snapshot back from disk — the same channel the replay suite uses), under both the `DefaultPropagationPolicy` (Run-only) and a custom restrictive allow-list policy that gathers every scope but presents a single key. A further test pins the `RemembersRunContext` trait paired with `ConversationPropagationPolicy` to render only policy-permitted memory (transcript-only by default, the rest of Run memory when `include_run_memory` is enabled, and only the allow-listed entry under the restrictive policy). The suites are tagged into a new `compliance` Pest group (`composer test:compliance`, also wired as a discrete CI step) alongside the replay-determinism suite, so both run as the release compliance gate. Test-only change — no `src/` behavior changes.
- **Operator-command audit-category coverage (#162).** Adds assertions across the `swarm:memory:inspect`, `swarm:memory:dump`, and `swarm:memory:purge` suites pinning the `command.memory.*` audit categories the operator surface emits — successful operations record the expected category and payload (subject/counts/format, the per-scope purge counts and criteria), and the deliberately silent paths (failed export, cache driver, missing table) emit no category — so the audit-egress contract for the memory operator commands is regression-locked. Test-only change — no `src/` behavior changes.

## v0.9.1 - 2026-05-24

### Changed

- **Widen `laravel/ai` constraint to `^0.6 || ^0.7`.** Allows installation alongside Laravel AI v0.7.0 while remaining compatible with v0.6.x for consumers not yet ready to move. No code changes were required — none of the APIs Swarm depends on (streaming events, response shapes, tool call data structures, the `Lab` enum, `FakePendingDispatch`) changed in v0.7.0. The two v0.7.0 breaking changes (OpenAI strict mode now opt-in; stricter embeddings/reranking validation) do not touch any surface Swarm owns.

## v0.9.0 - 2026-05-23

Memory Foundation — first-class scoped, snapshot-replayable memory subsystem with RunContext consolidation. Foundation for v0.10.0 propagation/operator surface and v0.11.0 memory-as-tool DX. Vector-backed recall ships as the `laravel-swarm-memory-vector` companion package.

### Added

- **`SwarmMemory` contract, `DatabaseMemoryStore`, `CacheMemoryStore`, and `Swarm` facade integration (#108).** Foundation of the v0.9.0 memory subsystem. Introduces the `SwarmMemory` contract as the central read/write authority for scoped, key-value memory in a swarm run. Four memory scopes: `MemoryScope::Run` (bound to a `runId`, frozen for replay), `MemoryScope::Conversation` (spans multiple runs on the same conversation handle), `MemoryScope::Agent` (per-agent-class within a run), and `MemoryScope::Swarm` (shared across all runs of a swarm class). Two store implementations ship: `DatabaseMemoryStore` (persists to `swarm_memories` via Eloquent, first-class `MemoryEntry` value objects, event dispatch) and `CacheMemoryStore` (Laravel Cache-backed ephemeral store, zero-migration path for smaller workloads). Both stores are injected with `MemoryEventDispatcher` to emit lifecycle events. `SwarmMemory` is bound in the container as a singleton resolved by `SwarmServiceProvider::resolvePersistenceStore()` — `database` driver → `DatabaseMemoryStore`; any other driver → `CacheMemoryStore`. `NullMemoryStore` ships for test isolation. The `Swarm` facade gains a `memory()` helper returning the resolved `SwarmMemory` instance. `MemoryScope`, `MemoryEntry`, `MemoryKey`, and related value objects form the type vocabulary used throughout the subsystem.
- **Two new database tables: `swarm_memories` and `swarm_memory_snapshots` (#109, #110).** `swarm_memories` stores individual scoped memory entries: `scope` (enum), `scope_id` (polymorphic owner), `run_id` (nullable FK → `swarm_run_histories.run_id` for Run-scope cascade-delete on run completion), `key`, `value` (JSON), `type` (PHP type tag), `expires_at`, and timestamps. `swarm_memory_snapshots` captures frozen point-in-time views at agent invocation: `run_id` (FK → `swarm_run_histories.run_id`), `step_index`, `snapshot` (JSON array of entries), `created_at`. Composite unique on `(run_id, step_index)` ties each snapshot to exactly one step without a literal composite FK to `swarm_run_steps`. Both tables are published as standard package migrations and registered in the `swarm.tables` config map. Run `php artisan migrate` on the database persistence driver to add both tables. The `swarm:install:memory` sub-installer verifies their presence at setup time.
- **Memory snapshot mechanism — frozen Run-scope view at agent invocation (#111).** `DatabaseMemorySnapshotRecorder` captures a serialized snapshot of all `MemoryScope::Run` entries for a given `runId` before each agent invocation and writes it to `swarm_memory_snapshots`. Wired into all four durable runners (`DurableSequentialStepAdvancer`, `DurableBranchAdvancer`, `DurableHierarchicalCoordinator`, `DurableStaticHierarchicalCoordinator`) via the `SwarmMemorySnapshotRecorder` binding. `NullSnapshotsMemory` ships for non-durable and cache-backed paths; missing-table errors are narrowed to `QueryException` on table-not-found and swallowed gracefully so non-durable runs are unaffected.
- **Durable replay reads from frozen snapshot — `MemoryReplayCoordinator` and `ReplaySwarmMemory` (#112, #142).** When a durable agent retries after a crash, `MemoryReplayCoordinator::during()` wraps the agent invocation and installs a `ReplaySwarmMemory` decorator — a frozen, read-only view of the snapshot recorded at the original invocation — as a per-invocation override on the run's `ActiveRunContext` frame (in v0.12.0 #192 this replaced the original container-binding swap so concurrent in-process runs cannot read each other's frozen view). The agent sees the same `MemoryScope::Run` state it saw before the crash, regardless of any memory mutations made between the failed attempt and the retry (for example, observability writes, operator corrections, or concurrent agents). The coordinator handles all three durable topologies: `DurableBranchAdvancer` (parallel), `DurableSequentialStepAdvancer`, and `DurableHierarchicalCoordinator::runStep()`. The frozen-view override is always cleared in a `finally` block for exception safety. `ReplayMode` enum controls the policy: `FrozenView` (default) — serve the frozen snapshot; `FreshExecution` — bypass the decorator and pass live memory through. Configure globally via `swarm.memory.replay_mode` (env `SWARM_MEMORY_REPLAY_MODE`) or per-swarm via `#[MemoryReplay(mode: ReplayMode::FreshExecution)]`. `ReplayDriftException` and `SnapshotFrozenException` ship for v0.10.0 operator-surface and as programmer-safety guards on frozen-view writes.
- **Memory lifecycle events (#115).** Four events dispatched by the store layer on every memory operation: `MemoryWritten` (on `put()`), `MemoryRead` (on `get()`), `MemoryForgotten` (on `forget()`; carries an `existed` flag so listeners can distinguish no-op forgets from actual removals), and `MemorySnapshotted` (on snapshot record). All four extend `MemoryEvent` and carry `scope`, `scopeId`, `key`, and a timestamp. Subscribe via standard Laravel event listeners in `EventServiceProvider` or `AppServiceProvider::boot()`. Events are dispatched through `MemoryEventDispatcher` injected into both stores.
- **`php artisan swarm:install:memory` sub-installer (#114).** Targeted setup command for the v0.9.0 memory subsystem. Verifies the `swarm_memories` and `swarm_memory_snapshots` tables are present (offering to run `php artisan migrate --force` when they are absent, or warning when `--skip-migrate` is set); prints the effective memory driver (checks `swarm.memory.driver` first, falls back to `swarm.persistence.driver`, mirroring `SwarmServiceProvider::resolvePersistenceStore()`); prints the current `SWARM_MEMORY_REPLAY_MODE` with a one-line explainer so the operator confirms their replay strategy before shipping; and cross-links to `swarm:health`, `docs/memory.md`, and the `#[MemoryReplay]` attribute. Unlike `swarm:install:durable`, a non-`database` driver produces a warning rather than a refusal — `CacheMemoryStore` is a valid ephemeral workload. `SWARM_MEMORY_REPLAY_MODE=frozen_view` is seeded into `.env` by the main `swarm:install` orchestrator (not this sub-installer) as part of its global env-seeding pass. Flags: `--migrate` / `--skip-migrate` for non-interactive control; `--no-interaction` defaults to skip-and-warn rather than migrate. Registered in `SwarmServiceProvider`; wired into `swarm:install` as default-on (suppressible via `--without-memory`). `SWARM_MEMORY_REPLAY_MODE` added to `InstallCommand::ENV_DEFAULTS`. Eight tests in `tests/Installer/InstallMemoryCommandTest.php` cover: success path, idempotency, cache-driver warning (exits 0), per-subsystem `swarm.memory.driver` override, missing-tables warning under `--skip-migrate`, `--migrate` flag runs migrations and reports tables present, `--no-interaction` skips without prompting, custom `replay_mode` output, and next-step hints. Documented in `docs/getting-started.md` (sub-installer list + non-interactive example) and `docs/advanced-setup.md` (new `## Set up Swarm Memory` section with replay-mode table and manual migration steps).
- **`docs/memory.md` — Swarm Memory keystone reference (#116).** New page covering the full memory subsystem: four-scope hierarchy (Run / Conversation / Agent / Swarm), `SwarmMemory` contract read/write API with examples, `MemoryEntry` and `MemoryScope` value object reference, store drivers (`DatabaseMemoryStore` / `CacheMemoryStore` / custom), all five lifecycle events (`MemoryWritten`, `MemoryRead`, `MemoryForgotten`, `MemorySnapshotted`, `MemoryScopeOutOfSnapshot`) with listener examples, snapshot mechanism and `MemorySnapshot` value object, replay semantics (`frozen_view` vs `fresh_execution`) including the `#[MemoryReplay]` per-swarm attribute, the binding-restore constraint on `MemoryReplayCoordinator::during()`, and the RunContext ArrayAccess write-through bridge. Cross-linked from `README.md`, `docs/README.md`, `docs/getting-started.md`, and `docs/advanced-setup.md`.
- **Crash-resume replay-determinism test suite (#118).** `tests/Feature/Memory/ReplayDeterminismTest.php` proves the frozen-snapshot guarantee end-to-end across all three durable topologies: Sequential, Parallel, and Hierarchical. Each test dispatches a durable swarm, writes a known value to `MemoryScope::Run`, lets the spy agent crash on attempt 1 (recording what it saw), mutates memory in between, time-travels past the retry backoff, recovers, and asserts the retry agent sees the original frozen value — not the mutated one. A fourth test covers the `FreshExecution` opt-out anti-test (asserts the mutated value is visible under `ReplayMode::FreshExecution`). 1,110 tests / 4,307 assertions green.

### Changed

- **`RunContext` now implements `ArrayAccess` and writes through to `SwarmMemory` (Run scope) (#113).** `RunContext::mergeData()` — the path all internal mutation goes through — now mirrors each key into `SwarmMemory` via `put(MemoryScope::Run, $runId, $key, $value)` in addition to updating the in-memory `$data` array. `RunContext` itself implements `ArrayAccess` so callers can use it as a direct memory accessor: `$context['my-key'] = 'value'` and `$context['my-key']` work transparently alongside the existing `mergeData()` and fluent builder API. The in-memory cache (`$data`) is retained for prompt-compose performance (hot path) and inter-step relays; write-through is silently skipped when no `SwarmMemory` binding is present (null-bind tolerance — POPO test setups keep working). This change is **non-breaking**: an audit of `src/` found zero direct `$context->data['x'] = ...` mutations — all internal state changes already route through `mergeData()`. Consuming code requires no changes. The `$data` and `$metadata` arrays remain as the primary in-memory state containers in v0.9.x; a future v1.0 release will promote `SwarmMemory` as the sole state source and remove them.

## v0.8.0 - 2026-05-21

One-command install. A new `swarm:install` orchestrator plus four targeted sub-installers (`swarm:install:durable`, `swarm:install:audit`, `swarm:install:pulse`, `swarm:install:examples`) cut the read-the-docs-and-hand-wire-five-things ritual down to a single Artisan command, and a curated runnable starter example pack ships so a fresh Laravel app is up and dispatching swarms inside a minute. New concrete `LogChannelSwarmAuditSink` (the zero-config dev/staging sink the audit installer binds), new `BuiltByBerry\LaravelSwarm\Testing\ScriptedAgent` provider-free agent base class (the starter examples extend it; `make:swarm:agent` scaffolds it), and a polished `make:swarm:swarm` + `make:swarm:agent` generator pair with topology-aware stubs that match the starter pack. The legacy `make:swarm` keeps working as a deprecated alias. Getting Started and Advanced Setup docs rewritten around the new install flow. No migration changes. No breaking changes.

### Added

- **`php artisan swarm:install` main interactive installer (#85).** New orchestrator command — the single entry point an operator runs after `composer require builtbyberry/laravel-swarm`. Walks the user through Swarm setup with `laravel/prompts` (`select` for the persistence driver choice, `confirm` for every sub-installer offer), publishes `config/swarm.php` via a direct file copy (sidestepping `vendor:publish`'s boot-time destination capture so the installer works inside the test harness from #92), seeds the canonical Swarm `.env` keys (`SWARM_PERSISTENCE_DRIVER`, `SWARM_TOPOLOGY`, `SWARM_TIMEOUT`, `SWARM_MAX_AGENT_STEPS`, `SWARM_AUDIT_FAILURE_POLICY`, the four `SWARM_CAPTURE_*` toggles) plus safe defaults additively to `.env` and `.env.example` (operator-overridden values are left untouched; missing keys are appended under a `# Laravel Swarm — added by swarm:install` header), runs `php artisan migrate --force` on the database persistence path or scaffolds a `LaravelSwarm::ignoreMigrations()` call into `AppServiceProvider::register()` (cache-only path, sentinel-fenced with `// swarm:install — cache-only persistence; do not edit between markers` so re-runs are no-ops, using the same `BODY_INDENT` + relaxed-regex pattern `InstallAuditCommand` established post-#102), warns to stderr via `$this->output->getErrorStyle()->writeln(...)` when `QUEUE_CONNECTION=sync` (refuses nothing — mutating `config/queue.php` is out of scope by design), then offers and dispatches each sub-installer via `$this->call('swarm:install:durable', $args)` etc., forwarding `--no-interaction` through. Sub-installer dispatch honors `--with-<name>` / `--without-<name>` flags for CI use, defaults to "yes" interactively for audit / examples (and durable when the database persistence driver was chosen), gates `swarm:install:pulse` on `class_exists(\Laravel\Pulse\Pulse::class)` so Pulse-absent hosts never see the offer, and forwards `--all` to `swarm:install:examples` under `--no-interaction` so the sub-installer does not refuse its "pass --all or --example" precondition. Closing "you're ready" panel emits a per-step summary plus next-step pointers (`swarm:health`, `make:swarm:swarm`, `docs/getting-started.md`). Idempotent by default — a second `--no-interaction` run is a byte-for-byte no-op (proven via `assertSecondRunIsNoOp()` from the #92 harness) for both the database and cache-only persistence paths. `--force` re-publishes `config/swarm.php` in place. Eleven feature tests in `tests/Installer/InstallCommandTest.php` cover the happy path, cache-only scaffold, both idempotency contracts, `.env`-override preservation, `--persistence` validation, the sync-queue warning, `--with-examples` / `--with-audit` dispatch (verified via on-disk effects of the sub-installers, not output scraping), the Pulse-absent silent skip (via a `PulseAbsentInstallCommand` subclass that overrides the detection method), and `--force` overwrite. Registered in `SwarmServiceProvider::commands()` as `BuiltByBerry\LaravelSwarm\Commands\Install\InstallCommand`. Documented at the top of the README Installation section as the recommended path; the legacy manual flow is retained as an "Advanced setup" subsection. The full `docs/getting-started.md` rewrite lands in #93.
- **`php artisan swarm:install:pulse` sub-installer (#88).** New targeted installer that wires up the Laravel Pulse integration without hand-edits. Detects Pulse via `class_exists(\Laravel\Pulse\Pulse::class)` (no `composer show` shell-out) and refuses with an actionable copy-paste hint when Pulse is missing (`composer require laravel/pulse` → `vendor:publish` → `migrate`). Confirms `config/pulse.php` is published and refuses with a publish hint when it is not. Inserts the `SwarmRuns` and `SwarmStepDurations` recorders inside the existing `recorders` array via balanced-bracket scan (not regex), fenced with `// swarm:install:pulse recorders — managed` sentinels. Publishes the stock Pulse dashboard view to `resources/views/vendor/pulse/dashboard.blade.php` if absent, then injects the `<livewire:swarm.runs />`, `<livewire:swarm.steps />`, and `<livewire:swarm.audit-outbox />` cards inside a `{{-- swarm:install:pulse cards --}}` managed block immediately before the closing `</x-pulse>` tag. Card selection via interactive `multiselect` (laravel/prompts) or `--cards=runs,steps,audit-outbox` (with validation that surfaces unknown card names); `--no-interaction` defaults to all three. Each mutated file is copied to `<file>.bak` exactly once before the first write — re-running with `--force` rewrites the managed blocks in place but never clobbers the pre-install backup. Idempotent by default: a clean re-run with no `--force` detects both managed-block sentinels and exits 0 with no file mutations (proven byte-level by the installer test harness's `assertSecondRunIsNoOp()`). Registered in `SwarmServiceProvider`. Documented as the new "Quick Setup" section at the top of `docs/pulse.md` (manual two-edit instructions retained below for operators who prefer to install by hand). Feature tests in `tests/Installer/InstallPulseCommandTest.php` cover the refusal-when-Pulse-absent path (using a test-only subclass that overrides the detection method), the refusal-when-config-not-published path, `--cards` validation, the happy path on a clean skeleton (default cards + recorders + dashboard publication + `.bak`), `--cards=runs,steps` restricting the dashboard tags written, default-mode idempotency, and the `--force` rewrite + `.bak`-preservation contract.
- **Runnable starter example pack at `stubs/examples/` (#89).** Three curated, end-to-end runnable starter examples that the upcoming `swarm:install:examples` command (#90) will copy into a user's app: `sequential-blog-pipeline` (the three-agent hello world — outline → draft → polish, in-memory `prompt()`), `parallel-research-fanout` (three scouts run concurrently on the same task, demonstrating Parallel topology + container-resolvable agents + fan-out / join), and `durable-approval-workflow` (the showcase — two-step sequential swarm in durable mode with a `RoutesDurableWaits` checkpoint between the steps, resumed by a `policy_decision` signal). Each example ships as a complete `app/Ai/Swarms/<Name>/`, `app/Ai/Agents/<Name>/`, and `app/Console/Commands/SwarmExample<Name>Command.php` tree plus a per-example README; the namespace uses a `{{ rootNamespace }}` placeholder so the installer (#90) can rewrite to the user's `App\` namespace. Index lives at `stubs/examples/README.md`. Each runner registers a `swarm:example:<name>` artisan command. Smoke tests in `tests/Feature/Examples/` render the stubs into a temp directory under a test-only namespace and run them against the real `SwarmRunner` / `DurableSwarmManager` so the shipped stubs are proven runnable on every CI pass. Docs published as new `docs/examples.md`, cross-linked from `docs/README.md`. The existing 14 read-the-README reference examples under `examples/` are unaffected.
- **`BuiltByBerry\LaravelSwarm\Testing\ScriptedAgent` abstract base class (#89).** Runnable, provider-free agent that returns scripted text so starter examples, smoke tests, and "show the shape" demos execute end-to-end without configuring a Laravel AI provider or burning API credit. Subclasses implement `instructions()` and `reply(string $prompt): string`; the shipped `prompt()` wraps the reply in a standard `AgentResponse`. `stream()`, `queue()`, and the three broadcast helpers raise with a clear message pointing callers at the right next step (use a `Promptable` agent with `Agent::fake()`). Lives under `src/Testing/` alongside `SwarmFake` and `FakeDurableSwarmManager`.
- **`swarm:install:examples` sub-installer (#90).** New Artisan command that copies the curated starter example pack (#89) from the package's `stubs/examples/` directory into the host Laravel app, rewriting the `{{ rootNamespace }}` (and legacy `{{ namespace }}`) placeholder in every PHP file to the host app's PSR-4 root read from `composer.json` (`App\` by default; non-`App\` PSR-4 layouts pointed at `app/` are detected automatically). Auto-discovers available examples by scanning the bundled stubs directory and reads each one's one-line description from its `README.md`, so a new starter dropped under `stubs/examples/<name>/` shows up in the picker with no installer change required. Interactive mode uses `laravel/prompts` `multiselect()` to pick one, several, or every example; CI / scripted use is covered by `--example=<name>` (repeatable, single-shot), `--all` (install everything), and `--force` (overwrite existing files in the host app); `--no-interaction` requires one of `--all` or `--example`, errors loudly otherwise. The full example tree is preserved on copy — `app/Ai/Swarms/<Name>/`, `app/Ai/Agents/<Name>/`, and `app/Console/Commands/SwarmExample<Name>Command.php` — so Laravel 11+ Artisan auto-discovery picks the runner commands up on the next boot without touching `routes/console.php`. The package-internal `stubs/examples/<name>/README.md` files are deliberately not copied; they remain reference material inside the package, not noise in the user's `app/` tree. Skipping is per-example and additive: if `app/Ai/Swarms/SequentialBlogPipeline/BlogPipeline.php` already exists, the installer warns and leaves the on-disk file untouched while still installing the other selected examples in the same run. Idempotent by default (a second invocation with no `--force` is a byte-level no-op on every file in the skeleton). Prints "you can now run" hints with the exact `php artisan swarm:example:<name>` command for each freshly-installed example. Registered in `SwarmServiceProvider`; lives under the new `src/Commands/Install/` namespace alongside the other v0.8.0 sub-installers. Documented in `docs/examples.md` as the recommended install path. Tests at `tests/Installer/InstallExamplesCommandTest.php` exercise discovery, namespace rewriting (default `App\` plus a custom `Acme\Platform\` PSR-4 root), refusal on existing files, `--force` overwrite, idempotency double-run, unknown-example rejection, non-interactive flag enforcement, the `--all`-vs-`--example` mutual exclusion, and the runnable-hint output.
- **`make:swarm:swarm` and `make:swarm:agent` generators (#91).** Split the v0.7-era single `make:swarm` generator into two dedicated commands so the generator surface matches the two kinds of class an app actually writes. `make:swarm:swarm <Name>` scaffolds a swarm class under `app/Ai/Swarms/` and accepts `--topology=sequential|parallel|hierarchical|static-hierarchical` (default sequential; prompts interactively when omitted on a TTY, defaults silently to sequential under `Artisan::call()` or CI so scripts stay scriptable). `make:swarm:agent <Name>` is brand new — it scaffolds an agent under `app/Ai/Agents/` extending `BuiltByBerry\LaravelSwarm\Testing\ScriptedAgent` (the same shape the starter examples in `stubs/examples/` use), with `instructions()` and `reply()` carrying TODO markers pointing at the swap-to-`Promptable` upgrade path for plugging in a real LLM. Both generators ship publishable stubs (`swarm.stub`, `swarm.parallel.stub`, `swarm.hierarchical.stub`, `swarm.static-hierarchical.stub`, `swarm.agent.stub`) under the existing `swarm-stubs` publish tag and check `base_path('stubs/')` for a customized copy before falling back to the shipped version. Stubs were rewritten so generated code is visually consistent with the runnable starter examples in `stubs/examples/` — same class header docblocks, same `agents()` return type, same `// new \App\Ai\Agents\…` placeholder shape. Documented in new `docs/generators.md` (linked from `docs/README.md`); `docs/sequential.md`, `docs/parallel.md`, `docs/static-hierarchical-topology.md`, `docs/public-surface.md`, and the README were updated to use the new commands.
- **`swarm:install:audit` sub-installer (#87).** New targeted installer that wires the audit pipeline into a host application in a single command. Without it, audit users have to discover that the default `SwarmAuditSink` binding is `NoOpSwarmAuditSink` (silent discard), write the sink binding by hand, and remember the four optional extension contracts (`SwarmAuditSigner`, `ActorResolver`, `CapturePolicy`, `SinkFailureHandler`) that turn on the regulated-deployment behaviors. The installer scaffolds a `SwarmAuditSink` binding into `app/Providers/AppServiceProvider::register()` behind unique `// swarm:install:audit — managed bindings` sentinel comments (so re-runs are no-ops), accepts `--sink=readable|noop|custom` to pick the binding shape (default `readable` interactively, `custom` under `--no-interaction` so CI runs do not silently route evidence to the application log), confirms the `swarm_audit_outbox` table is present (and offers to run `php artisan migrate` when it is not, on the database persistence driver), prints the current `SWARM_AUDIT_FAILURE_POLICY` and `SWARM_CAPTURE_*` flags with one-line explainers so the operator sees what is being recorded before shipping, and cross-links to `swarm:audit:status`, `swarm:audit:reconcile`, and `swarm:trace` for verification. Three optional flags (`--with-signer`, `--with-actor-resolver`, `--with-capture-policy`) emit additional TODO-marker bindings for regulated deployments. Refuses cleanly when AppServiceProvider is missing or its `register()` method body cannot be located. Registered in `SwarmServiceProvider`, with full feature coverage via the installer test harness (`tests/Installer/InstallAuditCommandTest.php`).
- **`php artisan swarm:install:durable` sub-installer (#86).** Targeted setup command for the durable execution runtime — drops the read-the-docs-and-hand-wire-five-things ritual that durable adopters previously faced. The command (a) verifies `swarm.persistence.driver` is `database` and refuses with an actionable error when it is `cache`, (b) probes the durable runtime tables (`swarm_durable_runs`, `swarm_durable_outbox`) and offers to run `php artisan migrate --force` when they are absent (or warns when `--skip-migrate` is set), (c) appends a managed scheduler block to `routes/console.php` registering `Schedule::command('swarm:relay')->everyMinute()`, `swarm:recover` (every five minutes), and `swarm:prune` (daily) — guarded by an idempotency marker (`// swarm:install:durable schedule entries — managed; do not edit`) and a per-line presence check so it never duplicates entries the user wired by hand, (d) inspects `QUEUE_CONNECTION` and refuses on `sync` (bypassable with `--allow-sync-queue` for local experiments only), and (e) prints copy-paste worker snippets for plain `queue:work`, the `config/horizon.php` supervisor `queue` list, and a Forge/Supervisor `.conf` block. Flags: `--queue=<name>` overrides the printed queue name (defaults to the configured `swarm.durable.queue.name` or the package convention `swarm-durable`); `--migrate`/`--skip-migrate` make the migration step explicit for non-interactive use; `--allow-sync-queue` opts in to the local-only sync path; `--no-interaction` skips prompts and warns when migrations are pending. Out of scope by design: installing Horizon, writing to `config/queue.php`, or spawning worker processes. Ships with a feature test suite under `tests/Installer/InstallDurableCommandTest.php` (eight tests via the v0.8.0 installer test harness, #92) covering the success path, double-run idempotency, both refusal paths, the sync-queue bypass, the `--queue` override, missing-tables warning, and the "user already wired schedule entries" merge case. Registered in `SwarmServiceProvider::commands()` as `BuiltByBerry\LaravelSwarm\Commands\Install\InstallDurableCommand`; documented in `docs/durable-execution.md` as the new Quick Setup entry point.
- **`BuiltByBerry\LaravelSwarm\Audit\LogChannelSwarmAuditSink` concrete sink.** Log-channel-backed `SwarmAuditSink` implementation that writes every audit record as a structured log entry (`swarm.audit.<category>`) to the configured Laravel log channel (defaults to `audit`, falls back to the default channel when `audit` is not configured). Ships as the concrete class the `swarm:install:audit --sink=readable` installer binds — replacing an earlier draft that mistakenly pointed the binding at the `ReadableSwarmAuditSink` extension contract (an interface, not instantiable). Implements only `SwarmAuditSink`, not `ReadableSwarmAuditSink`, because log channels are not queryable; `swarm:trace` degrades gracefully when this sink is bound. Lives under `src/Audit/` alongside `NoOpSwarmAuditSink`. Production deployments should still ship a bounded backend (database, queue, SIEM export); this sink is the zero-config dev/staging default.
- **Shared installer command test harness at `tests/Installer/` (#92).** New `BuiltByBerry\LaravelSwarm\Tests\Installer\InstallerTestCase` base class that materializes a minimal Laravel-shaped scratch skeleton (`config/`, `routes/console.php`, `app/Providers/AppServiceProvider.php`, `.env`, `composer.json`, plus the standard `database/`, `resources/`, `storage/`, `bootstrap/`, `public/`, `tests/` directories) into a temp directory per test, re-points the booted testbench application at it via `$this->app->setBasePath(...)` so `app_path()` / `config_path()` / `base_path()` resolve into the fixture, and tears the directory down on `tearDown()` for full isolation and parallel safety. Ships ergonomic helpers — `runInstaller()`, `assertInstallerFailsWith()`, `assertFileContains()`, `assertEnvKey()`, `assertScheduleEntry()`, `assertProviderBinding()`, `writeSkeletonFile()`, `skeletonPath()`, `snapshotSkeleton()` — plus a fluent idempotency double-run check (`runInstaller(...)->twice()->assertSecondRunIsNoOp()`) that hashes every file in the skeleton before/after and fails loudly on any byte-level drift. Includes a `NoOpInstallerCommand` fixture and end-to-end smoke test (`tests/Installer/NoOpInstallerSmokeTest.php`) plus eleven self-tests covering every helper (`tests/Installer/InstallerTestCaseHelpersTest.php`). The harness uses lightweight filesystem fixtures only — no new `composer require-dev` entries beyond the already-present `orchestra/testbench`. Wired into the default `composer test` lane and the `Installer` PHPUnit testsuite; downstream consumers documented in `tests/Installer/README.md`. Foundational infrastructure for #85, #86, #87, #88, and #90 — no public swarm-runtime surface change.

### Changed

- **`make:swarm` is now a deprecated alias for `make:swarm:swarm` (#91).** Running it continues to produce a swarm class under `app/Ai/Swarms/` exactly as before — no shape change, no flag change, no behavior change — but it now prints a deprecation notice on stderr pointing callers at `make:swarm:swarm` (for swarms) and `make:swarm:agent` (for agents). Existing scripts, docs, and tutorials keep working. The alias is slated for removal in a future major release; track #91 for the deprecation window.
- **Getting Started and Advanced Setup docs rewritten around `swarm:install` (#93).** New `docs/getting-started.md` is the canonical new-user landing page: a single-command install via `swarm:install`, post-install verification with `swarm:health`, and a five-minute walkthrough of running the `sequential-blog-pipeline` starter from #89 end-to-end with no API key. New `docs/advanced-setup.md` preserves the manual flow as a stable appendix — it covers the manual equivalent of every step the installer performs (config publish, env seeding, database vs. cache persistence with the `LaravelSwarm::ignoreMigrations()` scaffold pattern, scheduler entries for `swarm:relay` / `swarm:recover` / `swarm:prune`, audit sink binding, Pulse recorder + dashboard registration, and copying the starter examples) for environments where the installer cannot run. README Installation section now points at both docs for further reading and at the per-feature Quick Setup sections (`swarm:install:durable`, `swarm:install:audit`, `swarm:install:pulse`, `swarm:install:examples`) for the targeted sub-installers. Cross-link audit pass added a one-paragraph "`swarm:install` is the broader entry point" pointer to the top of each Quick Setup section in `docs/durable-execution.md`, `docs/audit-evidence-contract.md`, `docs/pulse.md`, and `docs/examples.md`. `docs/configuration.md` now leads with `swarm:install` and demotes the bare `vendor:publish --tag=swarm-config` invocation to a manual fallback. `docs/README.md` index gains entries for both new docs at the top of the Getting Started section. The legacy 6-step bash block in the README is gone — the manual flow lives in `docs/advanced-setup.md` now. No public-surface change, no migration change, no breaking change.

## v0.7.0 - 2026-05-20

Developer experience, test coverage, and one new operator forensics surface. One new opt-in public-surface contract (`ReadableSwarmAuditSink`) and one new Artisan command (`swarm:trace`). No migration changes. No breaking changes.

### Added

- **`swarm:trace <run_id>` audit-chain reconstruction CLI + `ReadableSwarmAuditSink` contract (#44).** New read-only Artisan command that walks a single run's audit chain end-to-end by merging three sources into a chronological timeline: sink-side records via the new opt-in `BuiltByBerry\LaravelSwarm\Contracts\ReadableSwarmAuditSink` extension contract (`forRun(string $runId): iterable<array>`), pending and dead-letter rows from `swarm_audit_outbox` with attempt counts and `last_error`, and the lifecycle entry from the bound `RunHistoryStore`. Default output is a human-readable timeline table; `--json` mirrors the `swarm:audit:status` / `swarm:audit:reconcile` shape so the same monitoring scrapers can consume it; `--include-payloads` attaches the full evidence envelope per record (off by default — payloads can be large); `--limit=N` (default 1000) bounds sink-side reads so a long-running run cannot exhaust memory in the command's in-memory sort (outbox and history rows are bounded by the run itself and not subject to the limit). The contract is intentionally opt-in: the shipped `NoOpSwarmAuditSink` does not implement it and existing custom sinks remain valid. When the bound sink is `NoOpSwarmAuditSink` or does not implement `ReadableSwarmAuditSink`, the command degrades to outbox + history only and surfaces a clear `degraded: true` flag and per-source note explaining the limitation. Same graceful degradation when the audit outbox is unavailable (cache persistence driver, missing table). The command is read-only and never mutates audit state. The command unseals encrypted-at-rest data on output (`last_error` always; full payload under `--include-payloads`) — in regulated environments do not redirect to durable storage; see `docs/audit-evidence-contract.md` "Security and retention". Registered in `SwarmServiceProvider` and added to `docs/public-surface.md` under Artisan Commands and Audit Extension Points; full read contract documented in `docs/audit-evidence-contract.md` under a new "Reading the Audit Chain" section.
- **`SwarmFake` intercepts for the v0.4 audit-extension contracts (#42).** Three new static helpers — `SwarmFake::interceptCapturePolicy()`, `interceptSinkFailureHandler()`, and `interceptSwarmAuditSigner()` — swap the container binding for the corresponding contract to a recording decorator and return a recorder with first-class assertion methods (`assertCaptured`, `assertCapturedDecision`, `assertCapturedWith`, `assertSinkFailureRouted`, `assertSinkFailureRoutedAs`, `assertSigned`, plus `Never*` variants). Each decorator wraps an optional delegate so existing policy / handler / signer logic still drives behavior; the recorder only captures inputs, the routed decision, and the resulting payload. Replaces the v0.4.3 workaround-pattern documentation; `docs/testing.md` "Testing Audit Extension Points" gains a new leading section covering the intercepts and how they preserve `SwarmFake`'s "doesn't touch the dispatcher" design property — recording happens when the real dispatcher resolves the contract from the container during a non-faked run, so `SwarmFake` itself never constructs or invokes the dispatcher.
- **`RunContext::fake()` test helper for ad-hoc test setup (#43).** New named constructor on the public `RunContext` value object that returns a context with sensible test defaults (deterministic run id `"fake-run-id"`, empty input, no actor). Override any slot via the `$overrides` array (`run_id`, `input`, `data`, `metadata`, `artifacts`, `actor` — the latter delegates to the existing `withActor()` builder and accepts `Actor | Authenticatable | "type:id" | "id" string | null`). Composes cleanly with the existing fluent builders (`->withActor()`, `->withLabels()`, `->mergeData()`, etc.) so rich test setups stay one fluent chain instead of three. Documented in `docs/testing.md` with a worked example bridging `RunContext::fake()` into `SwarmFake` assertions. Pure additive — zero changes to existing public methods.
- **End-to-end audit-chain test with mid-flight signer rotation (#41).** New `tests/Feature/AuditChainEndToEndTest.php` exercises the full chain (enqueue → drain attempt → transient failure → re-attempt → eventual success or dead-letter) through the real `SwarmAuditDispatcher` and `DatabaseAuditOutbox` rather than unit-testing the components in isolation. Four parameterized scenarios cover happy-path replay and full chain-to-dead-letter, each in both `encrypt_at_rest=true` and `=false` modes; the K1 signature is asserted to persist across rotation to K2, `attempts` progression is verified, `last_error` sealing-at-rest is verified via `SwarmPersistenceCipher::open()` for storage-shape neutrality, and the dead-letter transition's `Log::error` is asserted to carry the K1 signature in the final state. Locks down the chain-integrity properties (signature stability, attempt-count progression, retention enforcement) as one cohesive regression story.
- **Process-concurrency coverage for audit outbox SKIP LOCKED (#40).** New `tests/ProcessConcurrency/AuditOutboxConcurrencyTest.php` proves that two parallel `DatabaseAuditOutbox::drain()` calls each claim a disjoint subset of pending rows and that a single stale reservation is reclaimed by exactly one worker — guarantees the existing SQLite-bound regression tests cannot prove. Tagged `skip-locked-real-db` so it skips cleanly on the testbench in-memory SQLite (which honors neither cross-process state nor `FOR UPDATE SKIP LOCKED`) and is exercised against a real MySQL/Postgres connection via the new `composer test:process-concurrency:real-db` lane and a new `.github/workflows/tests-real-db.yml` matrix job. The default CI lane (`test:process-concurrency:ci`) excludes the group under `--fail-on-skipped` so SQLite-only CI keeps passing while the real-DB lane enforces the lock contract end-to-end.
- **Regression coverage for the audit evidence envelope `schema_version` bump rule (#76).** New `tests/Unit/Audit/EvidenceSchemaVersionTest.php` asserts that every audit category emitted in `src/` (37 categories, excluding telemetry-only `stream.event` / `broadcast.event`) carries `schema_version === EvidenceEnvelope::SCHEMA_VERSION` after dispatch through `SwarmAuditDispatcher`. Additional canaries assert the constant is `"2"` (guarding against an inadvertent further bump without coordinated CHANGELOG / UPGRADING / docs updates), that the deprecated `SwarmAuditDispatcher::SCHEMA_VERSION` mirror tracks the envelope constant, and that a caller-supplied `schema_version` cannot override the envelope's enriched value. A full audit pass across `src/`, `tests/`, `examples/`, and `database/` found zero stale `"1"` emitters — the codebase was already clean; this commit is pure regression coverage to keep it that way.

### Changed

- **`CONTRIBUTING.md` refresh for v0.5+ patterns (#47).** New "Audit pipeline contributions" section covers the bind-a-contract-in-the-container extension pattern across all six audit contracts (`ActorResolver`, `CapturePolicy`, `SwarmAuditSigner`, `SinkFailureHandler`, `SwarmAuditSink`, `AuditOutbox`), the additive-vs-`schema_version`-bump rule for envelope changes (with the v0.4→v0.5 `command.*` actor-unification as the reference example), and the dispatcher routing contract including the `MAX_HANDLER_ITERATIONS = 5` runaway guard and cache-driver degrade behavior. New "Stability Surface" section documents the `@internal` PHPDoc convention, when to ask before extending public surface, and the Pulse component pattern (Recorders are public surface; Livewire/Support are `@internal`). New "Test Tier Expectations" section codifies the `Unit` / `Feature` / `ProcessConcurrency` lanes — including a "Writing `tests/ProcessConcurrency/*` worker closures" subsection that documents the two non-obvious traps the package's own audit-outbox concurrency test hit during development: closure scope class (Pest auto-generated `P\Tests\…` classes do not exist in child PHP processes spawned by the process driver — define worker closures in free functions, not inline; `static` alone is not enough) and child container bootstrap (testbench's child Laravel boots without the package being tested — worker closures that need swarm container bindings must call `app()->register(SwarmServiceProvider::class)` and set the minimum config the binding chain requires).
- **`docs/public-surface.md` refresh for v0.5- and v0.6-era audit surface (#75).** Listed surface that landed with the v0.5 audit outbox and v0.6 operator commands but had not made it into the public-surface table: all five `SinkFailureDecision` cases (`Queue` and `DeadLetter` added in v0.5 alongside the audit outbox), the `AuditOutbox` contract, the `AuditDrainResult` response value object, the `swarm:audit:status` and `swarm:audit:reconcile` v0.6 operator commands, the `--audit` / `--durable` focus flags on `swarm:health`, and the `--type=audit` lane on `swarm:relay`. v0.7-era additions (`swarm:trace`, `ReadableSwarmAuditSink`) were added in #44 itself.

## v0.6.0 - 2026-05-20

Operator UX, developer experience, and test coverage on top of the v0.5 audit outbox foundation. No new public-surface contracts. No migration changes. No breaking changes.

### Added

- **`swarm:audit:status` summary command (#37).** New read-only Artisan command that surfaces the audit outbox at a glance for operators triaging from the CLI; reports counts (pending / reserved / stale_reserved / dead_letter), an age-distribution histogram, the top-5 dead-letter categories, the oldest pending and dead-letter rows, and the configured retention window alongside the next-prune count. `--json` mirrors the `SwarmHealthCommand` shape so the same monitoring scrapers consume both. Degrades cleanly on cache persistence by skipping with an informational note instead of querying a table that does not exist.
- **`swarm:audit:reconcile` forensic CLI (#36).** New operator-driven Artisan command for dead-letter triage; defaults to `list` mode and gains `--show=<id>` (display a single row with its sealed payload unsealed for human review), `--requeue=<id>` (re-enqueue a dead-letter record for one more relay pass), and `--dismiss=<id> --reason="..."` (permanently dismiss a record with a mandatory operator-supplied reason). Supports `--json`, `--force` (required for mutations under `--json`), `--limit`, and `--status` flags. Pending rows can be listed or shown but the relay owns their lifecycle — mutations are dead-letter-only.
- **`command.audit_reconcile` audit category.** Emitted on every `swarm:audit:reconcile` requeue, dismiss, and show action so triage is itself chain-of-custody evidence; payload carries `action`, `target_id`, `target_category`, `target_run_id`, `prior_attempts`, `reason` (required on dismiss, optional on requeue, omitted on show), `target_created_at`, `target_age_seconds`, and `target_payload_digest` (sha256 hex over the stored payload bytes, present on dismiss only so a dismissal can be cross-checked against a forensic backup without unsealing). Enumerated in `docs/audit-evidence-contract.md` as a frozen category. Custom `SwarmAuditSink` implementations that allowlist categories or schema-validate payloads must add `command.audit_reconcile` to their allowlist — without it, operator triage actions are silently dropped, exactly the records that exist to survive scrutiny.
- **`swarm.audit-outbox` Pulse Livewire card (#38).** New operator-facing dashboard card showing dead-letter count (red alarm if > 0), pending count, stale-pending count (amber alarm if > 0), oldest pending and dead-letter ages, and the configured retention setting; mirrors the `SwarmRuns` / `SwarmSteps` card layout already shipped by the package. Renders a neutral state with zero DB queries on cache persistence so dashboards do not error out under the unsupported driver. Documented in `docs/pulse.md` alongside the existing cards.
- **Operator runbook at `docs/operator-runbook-audit-outbox.md` (#45).** Scenario-driven 3am-triage walkthrough across five sections: dead-letter triage decision tree, stale-pending decision tree, sink-permanently-broken procedure, retention decision tree per regulatory regime (21 CFR Part 11, SOC 2, HIPAA — deliberately defers regime-specific retention guidance to compliance officers rather than asserting it), and forensic reconstruction (forward marker for `swarm:trace` in v0.7). Cross-linked from the README Production Checklist, `docs/maintenance.md`, and the `docs/README.md` index so operators discovering the package from any entry point find the runbook.
- **v0.5 audit-chain walkthroughs in `examples/durable-compliance-review/` and `examples/privacy-capture/` (#46).** `durable-compliance-review` gains a full simulated-outage scenario with baseline config, a `RecoveringSinkDemo` fixture that fails then heals, `swarm:audit:status` and `swarm:health --audit` output samples, recovery via `swarm:relay --type=audit`, and dead-letter triage via `swarm:audit:reconcile --show/--requeue/--dismiss`. `privacy-capture` gains a smaller "v0.5 Audit Chain For Redacted Evidence" section covering what `failure_policy=queue` means for redacted payloads and the privacy implications of `--show` on sealed outbox rows.
- **Integration test coverage for the v0.5 audit outbox flow (#39).** New `tests/Feature/AuditOutboxIntegrationTest.php` covering three end-to-end scenarios: DB-backed failing-sink → outbox → replay → dead_letter; cache-backed log-and-swallow fallback; and cross-lane `swarm:relay` draining both durable and audit lanes in a single pass. Extracted the existing `CountingThrowingSink` fixture from `tests/Unit/Audit/SinkFailureHandlerTest.php` into `tests/Fixtures/CountingThrowingSink.php` for reuse across the suite.

## v0.5.0 - 2026-05-19

### Added

- **Audit outbox + queue/dead-letter failure policies (#20).** Sink failures can now be persisted to the new `swarm_audit_outbox` table and retried via `swarm:relay --type=audit`. The relay command drains both the durable lane and the audit lane in a single pass (or each independently with `--type=step` / `--type=audit`). `SinkFailureDecision` gains `Queue` and `DeadLetter` cases. `ConfiguredSinkFailureHandler` recognizes `queue` and `dead_letter` failure-policy values in addition to the v0.4 `swallow` / `log` / `halt`. `swarm.audit.outbox.max_attempts` (default 5) controls how many retry passes a record gets before moving to the dead-letter status. `command.relay` evidence gains `audit_replayed_count` and `audit_dead_lettered_count` fields. Dead-letter transitions emit `Log::error` so monitoring stacks can alert on undelivered audit evidence. The `payload` and `last_error` columns are sealed when `swarm.persistence.encrypt_at_rest` is enabled.
- **Opt-in audit outbox retention.** `swarm.audit.outbox.dead_letter_retention_days` (env `SWARM_AUDIT_OUTBOX_DEAD_LETTER_RETENTION_DAYS`, default `null`) controls automatic pruning of dead-letter records via `swarm:prune`. Default null preserves all dead-letter rows indefinitely so regulated callers do not silently erase compliance evidence. Pending and reserved rows are never pruned.
- **Audit outbox health checks.** `swarm:health` runs two new checks by default: pending staleness (relay running?) and dead-letter count (any undelivered evidence?). New `--audit` flag runs only the audit checks for focused incident investigation. Both checks skip silently on the cache persistence driver where the outbox is unavailable.

### Changed

- **BREAKING (audit defaults):** `swarm.audit.failure_policy` defaults to `queue` (was `swallow` in v0.4) (#20). When a bound `SwarmAuditSink` throws, failed evidence is now persisted to the audit outbox for retry instead of silently dropped. On database persistence, run `php artisan migrate` to create `swarm_audit_outbox` and schedule `swarm:relay` (the existing schedule drains both lanes). On cache persistence the dispatcher detects the unavailable outbox and falls back to log-and-swallow automatically. Set `SWARM_AUDIT_FAILURE_POLICY=swallow` to restore v0.4 behavior.
- **BREAKING (audit envelope):** `EvidenceEnvelope::SCHEMA_VERSION` bumps from `"1"` to `"2"` (#30). The bump signals a shape change on `command.*` evidence: the legacy top-level `actor` literal (`'actor' => 'artisan'`) is removed from `command.pause`, `command.resume`, `command.cancel`, `command.recover`, and `command.relay` payloads. Actor identity now flows through the standard `metadata.actor` slot as an `Actor` value object array, matching how every other category (`run.*`, `step.*`, `durable.*`) already exposes it. `swarm:prune` evidence, which previously carried no actor at all, now also emits `metadata.actor`. See `UPGRADING.md` v0.5.0 block for the migration walk-through.
- **REFACTOR (internal):** `SwarmRunner` (930 lines) decomposed into three focused collaborators (#21): `RunAuditEmitter` (centralizes run-level audit payload composition), `DispatchValidator` (dispatch-time validation), and `LeaseManager` (queue lease-seconds policy + durable coordination lease helpers). The class is `@internal` and the public API (`run`, `runQueued`, `stream`, `broadcast`, `queue`, `broadcastOnQueue`, `dispatchDurable`, `resumeQueuedHierarchicalAfterJoin`) is unchanged.

## v0.4.3 - 2026-05-19

### Added

- `SwarmFake` gains three new actor assertions (#34): `assertDispatchedWithActor(Actor|string|callable)`, `assertDispatchedWithAnyActor()`, and `assertNeverDispatchedWithActor()`. Helpers inspect every dispatch bucket (run, queue, durable, stream) for a `RunContext` whose `metadata.actor` matches. Bare-string and structured-array tasks never carry an actor — pass an explicit `RunContext::fromTask($task)->withActor(...)` when you want the binding to be visible to `SwarmFake`.
- New `## Testing Audit Extension Points` section in `docs/testing.md` documents the three patterns for testing the four v0.4 audit-extension contracts (`CapturePolicy`, `SinkFailureHandler`, `SwarmAuditSigner`, `ActorResolver`): unit-test the contract directly, bind a recording `SwarmAuditSink` for end-to-end audit checks, or use `'halt'` failure policy to assert run-level halt behavior. Worked examples reference the package's own `tests/Unit/Audit/` suite.
- New `## Asserting Actor Binding` section in `docs/testing.md` walks through the three new SwarmFake assertions with code samples, including the `Context::add('swarm:actor', ...)` + explicit `withActor()` pattern for tests that bridge the Laravel Context facade and SwarmFake.

### Changed

- Reframed the original #34 issue scope. The issue asked for assertions on all four v0.4 audit extension contracts, but only `Actor` has a dispatch-time signal SwarmFake can observe — the other three are runtime concerns inside the audit dispatcher, a path SwarmFake intentionally skips. The new docs section captures the three contracts' actual test patterns instead of pretending SwarmFake covers them.

## v0.4.2 - 2026-05-19

### Fixed

- Durable retry handler and branch advancer now log caught exceptions instead of swallowing them silently (#1). Previously, any exception thrown inside an agent's `prompt()` call (or any tool side-effect, broadcast dispatch, etc.) was caught and either rescheduled for retry or marked as a terminally failed branch with no entry in the application log, `failed_jobs`, or anywhere else — producing symptoms identical to transient LLM API failures and making the root cause invisible without reading the package source.
  - `DurableRetryHandler::scheduleRunRetryIfAllowed` and `scheduleBranchRetryIfAllowed` now emit `Log::warning('Durable swarm {step,branch} failed — scheduling retry.', [...])` before scheduling, with `run_id`, `retry_attempt`, `max_attempts`, `next_retry_at`, `exception` class, and `message` (plus `branch_id` / `agent_class` on the branch path).
  - `DurableBranchAdvancer` now emits `Log::error('Durable swarm branch failed — retries exhausted or non-retryable.', [...])` before calling `markBranchFailed`, with the same fields. The run-level terminal failure path already rethrows via `DurableStepAdvancer`, so failed-jobs / Laravel exception handler observability is already present there; the branch path was the silent one because its catch block returns normally after the failure.
- Both `DurableRetryHandler` and `DurableBranchAdvancer` now accept a constructor-injected `Psr\Log\LoggerInterface`. Container auto-resolution handles existing wiring; no service-provider changes required for application code.

## v0.4.1 - 2026-05-19

### Fixed

- `durable.*` audit categories now source `swarm_class` and `topology` from the durable run row instead of optional `RunContext::metadata` mirrors (#28). Previously these fields were typed `string|null` and would emit `null` whenever metadata was absent; they are now guaranteed non-null on all six `durable.*` categories (`durable.completed`, `durable.failed`, `durable.cancelled`, `durable.paused`, `durable.checkpointed`, `durable.checkpointed_hierarchical`). The change is implemented via two new helpers on `DurableRunContext` (`swarmClassFor()`, `topologyFor()`) that delegate to the existing `requireRun()` row lookup. Sinks that previously branched on null no longer need that branch.
- `command.relay` audit events with `status: "error"` now include `exception_class` (#32). The frozen schema in `docs/audit-evidence-contract.md` has documented this field since v0.4.0 but the emit in `SwarmRelayCommand` was missing it — the doc and the code now match.
- `durable.cancelled` audit events now include `duration_ms` (#33), bringing the cancelled category into parity with `durable.completed` and `durable.failed`. Computed via the existing `DurableRunContext::durationMillisecondsFor()` helper.
- `webhook.signal_received` audit events now include `swarm_class` (#29), bringing the category into parity with the sibling `webhook.start_*` categories. The field is plumbed through the new optional `swarmClass` property on `DurableSignalResult` — the property is nullable for backward compatibility with the public `FakeDurableSwarmManager` test fake, but is always populated in the production webhook path.

### Changed

- `docs/audit-evidence-contract.md` frozen schema updated: dropped `string|null` annotations on `durable.*` `swarm_class` and `topology`, added `duration_ms` to `durable.cancelled`, added `swarm_class` to the `webhook.signal_received` envelope. All marked with `(since v0.4.1)` so sinks know when the new shape became reliable.

## v0.4.0 - 2026-05-18

### Added

- **Actor / identity binding for audit evidence (#14).** New `BuiltByBerry\LaravelSwarm\Audit\Actor` value object (immutable id/type/name/metadata with `Actor::system()`, `Actor::user($authenticatable)`, and `Actor::fromAny()` named constructors). New `ActorResolver` contract bound by default to `DefaultActorResolver`, which reads `Context::get('swarm:actor')` first (survives queue serialization), then falls back to `auth()->user()`, then null. Resolution happens once at every dispatch entry point (`run`, `queue`, `broadcastOnQueue`, `dispatchDurable`, `stream`) so attribution captures dispatch-time identity rather than worker-time. The resolved actor is stored under the reserved `metadata.actor` key, which `EvidenceEnvelope` now emits on every audit record regardless of the configured allowlist. New `RunContext::withActor(Actor|Authenticatable|string|null)` fluent setter overrides the bound resolver. New `swarm.audit.actor.required` config flag (env `SWARM_AUDIT_ACTOR_REQUIRED`, default `false`) — when `true`, runs without a resolvable actor throw `MissingActorException` at entry. Regulated callers (21 CFR Part 11, SOC 2) enable the flag and bind actor via `Context::add('swarm:actor', $actor)` before dispatch.
- **`CapturePolicy` contract for declarative capture decisions (#15).** New `BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy` (multi-method: `inputs`, `outputs`, `artifacts`, `activeContext` — each taking `?RunContext` and `?Actor`). New `CaptureDecision` enum (`Full | Redact | Skip`). New `BooleanCapturePolicy` bound by default; reads the existing `swarm.capture.*` booleans and returns `Full` when true, `Redact` when false — preserves v0.3 capture behavior exactly. Custom policies bind via `$this->app->bind(CapturePolicy::class, MyPolicy::class)` and make per-run decisions with context and actor visibility. `SwarmCapture` is refactored to delegate every capture decision to the bound policy; the public v0.3 surface (`input()`, `output()`, `context()`, `step()`, `capturesInputs()`, etc.) is unchanged so all 17+ existing injection sites continue to work.
- **`SinkFailureHandler` contract with halt support (#16).** New `BuiltByBerry\LaravelSwarm\Contracts\SinkFailureHandler` returns a `SinkFailureDecision` enum (`Swallow | RetryInline | Halt`). New `ConfiguredSinkFailureHandler` bound by default maps the existing `swarm.audit.failure_policy` config values plus a new `'halt'` value (alongside existing `'swallow'` and `'log'`). When the handler returns `Halt`, the dispatcher throws `AuditSinkHaltedException`, which carries the new `HaltsSwarmExecution` marker interface — `SwarmRunner` detects the marker and surfaces the halt as a deliberate run-level failure rather than swallowing it as an audit concern. The dispatcher retry loop is capped at `SwarmAuditDispatcher::MAX_HANDLER_ITERATIONS = 5` to prevent runaway loops from buggy custom handlers; exceeding the cap throws a `SwarmException` with the original sink failure as `$previous`. `Queue` and `DeadLetter` decision cases are reserved for v0.5 alongside the audit outbox.
- **`SwarmAuditSigner` contract for tamper-evident evidence (#13).** New `BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSigner` is invoked in the dispatcher after envelope enrichment and before sink emit. No default binding — when no signer is bound, the dispatcher emits payloads unchanged (v0.3 behavior preserved). Custom signers attach cryptographic signatures (HMAC, ECDSA, chain-signed hashes) to every audit record; implementations must not mutate or remove existing keys, only add signature fields. Signing failures route through the same `SinkFailureHandler` as sink failures, so callers who want strict halt-on-signing-failure set `swarm.audit.failure_policy=halt`. Signing scope (entire payload vs canonical subset), algorithm, and chain-signing semantics are implementation concerns.
- **Audit evidence envelope schema freeze.** `docs/audit-evidence-contract.md` now formally commits to the v0.x envelope shape: `schema_version`, `category`, `occurred_at`, plus the enumerated category-specific correlation fields. Additive changes (new fields, new categories) ship within the v0.x line; breaking shape changes increment `schema_version` and land in a future minor with a per-version UPGRADING block. Sinks that parse strictly should switch on `schema_version`.
- **`@internal` PHPDoc applied across the codebase.** 93 internal classes marked: runners, persistence stores, jobs, dispatchers, telemetry helpers, support utilities, Pulse Livewire components, and routing internals. Public surface (Facades, contracts, value objects, response DTOs, events, exceptions, Artisan commands, Pulse Recorders, `SwarmServiceProvider`, `RunContext`) deliberately left unmarked and committed to per the new `## Stability and the public API` section in `UPGRADING.md`. Consumers can now grep `@internal` to distinguish package internals from the stability surface.

### Changed

- `SwarmAuditDispatcher` constructor signature changed: now takes `(SwarmAuditSink, ConfigRepository, SinkFailureHandler, ?SwarmAuditSigner)` — `LoggerInterface` is no longer injected directly (it moves into `ConfiguredSinkFailureHandler`). The dispatcher is marked `@internal`; application code that resolves it via the container is unaffected.
- `SwarmCapture` constructor signature changed: now takes `(ConfigRepository, CapturePolicy)`. The class is marked `@internal`; container-resolved usage is unaffected.
- `SwarmRunner` constructor adds an `ActorResolver` dependency. The runner is marked `@internal`; container-resolved usage is unaffected.
- `composer.json` `extra.branch-alias.dev-main` bumped from `0.3.x-dev` to `0.4.x-dev`.

### Deprecated

- The four `swarm.capture.*` boolean config keys (`capture.inputs`, `capture.outputs`, `capture.artifacts`, `capture.active_context`) are deprecated in favor of binding a custom `CapturePolicy`. The booleans remain functional through `BooleanCapturePolicy` and are scheduled for removal in v0.5 with a per-version UPGRADING block.

## v0.3.5 - 2026-05-18

### Added

- `swarm:health --durable` now proactively checks `SWARM_CAPTURE_ACTIVE_CONTEXT` and reports `failed` when the env var is not enabled. Queued and durable dispatch require active-context capture; the runner has always thrown `SwarmException` at dispatch when it is missing, but the misconfiguration is now caught at preflight rather than at the first live run. CI/CD pipelines that gate on `swarm:health --durable` exit code may newly exit `1` in environments where the env was implicitly relied on but unset — see [UPGRADING.md](UPGRADING.md#swarmhealth---durable-now-fails-on-missing-swarm_capture_active_context).
- New `docs/app-key-rotation.md`: runbook covering the encryption asymmetry between sealed operational rows and unaffected audit evidence, the drain-then-rotate and in-place re-encryption strategies, and how retention windows interact with key rotation. Cross-linked from `docs/configuration.md`, `docs/persistence-and-history.md`, and the docs index.
- New `docs/metadata-allowlist-governance.md`: governance doc covering metadata vs capture payloads, named anti-patterns (raw user identifiers, regulated product names, authentication material, high-cardinality free text, mutable PII buckets), and the allowlist review checklist. Cross-linked from `docs/audit-evidence-contract.md`, `docs/observability-correlation-contract.md`, and the docs index.
- `.github/workflows/nightly.yml`: informational nightly job runs the full suite against `laravel/framework:dev-main` with as-aliased `illuminate/*` packages so Composer accepts them against the package's `^13.0` constraints. Marked `continue-on-error: true`; surfaces upstream churn without gating PR CI. README gets a dedicated nightly status badge.
- `.github/workflows/mutation.yml`: daily Pest mutation testing job via `pestphp/pest-plugin-mutate` (already a Pest 4 transitive). Runs at 07:17 UTC plus `workflow_dispatch` for on-demand. 120-minute timeout cap; `continue-on-error: true`. A gating threshold via `--min` will land in a follow-up once baseline scores stabilise.

### Changed

- README production checklist surfaces `swarm:relay` alongside `swarm:recover` and `swarm:prune` with frequency, purpose, and a cross-link to `docs/durable-execution.md`. Operators wiring durable swarms from the README no longer have to discover separately that the outbox drain command must be scheduled.
- README and UPGRADING document the `minimum-stability: dev` / `prefer-stable: true` propagation requirement explicitly, the rationale (`laravel/ai` is pre-1.0 and ships dev-tagged releases), and the plan to drop the requirement when `laravel/ai` reaches 1.0.
- `examples/README.md` clarifies that example files are reference-only and must be copied into the consuming application's namespace before use. Previously the autoload behavior was implied but never stated.
- CI enforces an 80% line-coverage floor via the new `composer test:coverage:ci` script (Pest `--coverage --min=80`). Local `composer test:coverage` is left unchanged so iteration is not slowed by an enforced threshold. The 80% floor is set deliberately below currently measured coverage so the gate enforces rather than aspires; raise it deliberately as the suite grows.
- `composer test:mutation` swapped from `infection/infection` to Pest's native mutation plugin (`pestphp/pest-plugin-mutate`). Infection 0.33's auto-generated PHPUnit config emits the legacy `<filter>` element, which Pest 4 rejects — producing a false negative even when every test passes. The Pest-native path integrates with the existing test runner and removes the XML mismatch.

### Fixed

- `tests/Feature/SwarmRecoverCommandTest.php`: applied missed Pint formatting.

## v0.3.4 - 2026-05-15

### Added

- `make:swarm` now scaffolds all four topologies (sequential, parallel, hierarchical, static-hierarchical). Previously only sequential and static-hierarchical were supported.
- `make:swarm` now prompts interactively for topology when run from a TTY without `--topology`. Pass `--topology=sequential` to preserve the previous non-interactive behavior in scripts. Non-interactive callers (`Artisan::call()`, piped stdin) continue to default to sequential.
- New published stubs: `swarm.hierarchical.stub` and `swarm.parallel.stub` — available via `php artisan vendor:publish --tag=swarm-stubs`.
- `swarm:recover` now warns when outbox rows are aging past the staleness threshold without being relayed. Surfaces the message "N outbox row(s) aging past Xs without being relayed — is swarm:relay scheduled?" to help operators detect an unscheduled relay.
- Full documentation audit: 9 new reference docs (`introduction.md`, `sequential.md`, `parallel.md`, `execution-modes.md`, `events.md`, `run-context.md`, `artifacts.md`, `error-handling.md`, `configuration.md`), 4 expanded docs (`pulse.md`, `guardrails.md`, `durable-execution.md`, `observability-logging-tracing.md`), new `examples/static-hierarchical-content-swarm/` example, and a restructured `docs/README.md` with audience-based navigation.

### Changed

- Package homepage and Packagist documentation link now point to the new documentation site at https://swarm.builtbyberry.com. `composer.json` `homepage` was updated and a new `support.docs` entry was added. README adds a documentation-site badge, a top-of-file callout, and promotes the docs site to the first bullet in the metadata list; the in-repo `docs/README.md` is now labeled "In-repo docs" and recommended for offline use.

## v0.3.3 - 2026-05-15

### Added

- **StaticHierarchical topology** (`Topology::StaticHierarchical`): eliminates the coordinator LLM
  call when routing is static. Swarms carry `#[Topology(TopologyEnum::StaticHierarchical)]`,
  implement the new `HasRoutePlan` contract, and return a fixed route-plan array from `plan()`.
  Supports `prompt()`, `run()`, `queue()` (in_process), and `stream()`. `dispatchDurable()` is
  unsupported in v1 and throws before any infrastructure check fires.
  - Sequential worker nodes always stream live text deltas.
  - Parallel groups in `stream()` use `concurrent` mode by default (branches run via
    `ConcurrencyManager`; the sequential tail streams live) or `sequential` mode (each branch
    streams in declaration order). Controlled by `#[StreamParallelBranches('concurrent'|'sequential')]`
    on the swarm class, or the `swarm.static_hierarchical.stream_parallel_branches` config key
    (`SWARM_STATIC_HIERARCHICAL_STREAM_PARALLEL_BRANCHES`).
  - Same parallel groups, `with_outputs` named-output synthesis, DAG validation, and `MaxAgentSteps`
    enforcement as hierarchical. `MaxAgentSteps` counts worker nodes only — there is no coordinator
    step.
  - Swarm response and `SwarmCompleted` metadata include `topology`, `route_plan_start`,
    `executed_node_ids`, `executed_agent_classes`, `parallel_groups`, `executed_steps`, and
    `execution_mode`. `coordinator_agent_class` is intentionally absent.
  - Documentation: `docs/static-hierarchical-topology.md`.

## v0.3.2 - 2026-05-13

### Changed

- Test suite verified against `laravel/ai` v0.6.8. Two test fixtures were relying on an implicit per-class agent fake fallback removed in v0.6.8; they now explicitly fake all agents in the swarm.

### Added

- `swarm:relay --max-attempts=N`: limits the number of drain iterations when used with `--drain-until-empty`. Without this flag the loop continues only while there is real progress; with it, the loop also retries through batches of pure transient failures up to N times total, making it suitable for clearing backlogs during a recovering queue outage. Iterations run consecutively with no sleep — size N accordingly.
- `swarm:health --durable` outbox staleness check now reports three states: "no pending rows" (ok), "N pending rows, relay appears active" (ok), and "N rows aging past {threshold}s — is swarm:relay scheduled?" (warning). Previously the check was binary ok/warning with a single threshold.
- `swarm.durable.relay.stale_warning_threshold_seconds` config key (`SWARM_DURABLE_RELAY_STALE_WARNING_THRESHOLD_SECONDS`). `0` falls back to `2 × reservation_timeout_seconds` (backwards-compatible default).
- Static "Relay scheduling" note row added to `swarm:health --durable` output. Reminds operators that `swarm:relay` must be scheduled. Status is `note` (informational only; does not affect exit code).
- `swarm:health --durable` now includes an **Outbox queue routing** check: warns when outbox rows reference a `queue_connection` not present in `config/queue.php`. Rows with an unknown connection are permanently skipped at drain time; this surfaces them before they accumulate silently.
- `DrainResult` gains two new fields: `claimed` (rows reserved in phase 1) and `reclaimed` (subset whose `reserved_at` was already set, indicating a prior relay worker did not complete dispatch). Both default to `0` (backwards-compatible). Custom `DurableOutbox` implementations may populate these fields when returning `DrainResult`; applications that only consume the result need no changes.
- `swarm:relay` audit payload now includes `claimed_count` and `reclaimed_count` alongside the existing `dispatched_count`, `skipped_count`, and `failed_count`.
- `swarm.limits.max_metadata_bytes` config key (`SWARM_MAX_METADATA_BYTES`; `null` = uncapped). Enforced via `SwarmPayloadLimits::checkMetadata()` at run start in `SwarmRunner` and `DurableSwarmStarter`. The `truncate` overflow policy does not apply to metadata; only `fail` fires when the limit is exceeded.
- Documented recommended queue topology patterns in `docs/maintenance.md`: minimal (single queue), durable sequential (separate worker pool), and durable with parallel branches (third pool to prevent saturation deadlock on saturated step queues).
- Added `## Metadata Governance` section to `docs/audit-evidence-contract.md` covering the allowlist approach, custom sink redaction example, and scope clarification (sink-layer only; does not affect `RunContext` or database capture).

### Fixed

- `swarm:relay` / `DatabaseDurableOutbox::drain()` reported a false green when all entries in a batch failed transiently (queue driver down): `total()` returned 0, `--drain-until-empty` exited, and the command printed "No pending outbox entries were found." The new `DrainResult::$failed` counter tracks transient failures separately; the command now exits with status 1 and a descriptive warning when unresolved transient failures remain at exit, and the "no pending entries" message is only printed when the outbox is genuinely empty.
- `DatabaseDurableOutbox::drain()` silently rerouted entries with an unknown `queue_connection` to the application default queue instead of treating them as permanently invalid. An unknown stored connection name is now an `UnexpectedValueException` (row deleted, reported, counted as `skipped`) — the same contract as an unknown `dispatch_type`. The previous behaviour undermined queue-isolation guarantees.
- `DatabaseDurableOutbox::dispatchEntry()` blindly cast missing or non-integer `step_index` payload fields to `(int)` (giving step 0) and missing or empty `branch_id` fields to `(string)` (giving `''`). Both cases are now validated and throw `UnexpectedValueException` when the required field is absent or the wrong type, correctly treating the row as permanently invalid rather than dispatching the wrong job.

## v0.3.1 - 2026-05-12

### Fixed

- `swarm:relay` / `DatabaseDurableOutbox::reserve()` threw `BadMethodCallException: Call to undefined method Builder::skipLocked()` on Laravel 13 with Postgres or MySQL. `FOR UPDATE SKIP LOCKED` must be expressed as a string passed to `->lock()` — there is no chainable `skipLocked()` method on `Illuminate\Database\Query\Builder`. ([#3](https://github.com/builtbyberry/laravel-swarm/issues/3))

## v0.3.0 - 2026-05-12

### Added

- **Transactional outbox for durable dispatch:** `DurableOutbox` contract and `DatabaseDurableOutbox`
  implementation write outbox rows atomically inside checkpoint, branch-wait, and retry transactions.
  `swarm:relay` (new Artisan command) drains and dispatches them; it must be scheduled
  (`Schedule::command(‘swarm:relay’)->everyMinute()`). Two-phase drain (claim with `SKIP LOCKED`,
  dispatch, batched delete) prevents duplicate jobs under concurrent relay workers. Per-entry error
  isolation means a single bad row cannot poison the batch. Fixes the parallel-topology join-boundary
  stall (GitHub issue #2).
- `swarm:relay` Artisan command: drains the durable outbox and dispatches queued jobs. Options:
  `--type=step|branch` (filter by dispatch type), `--limit=N` (default 100, max 10 000),
  `--drain-until-empty` (loop until the outbox is clear). Run `swarm:relay --help` for details.
- `swarm:health --durable` now includes an **Outbox relay** check: warns when unclaimed or
  stale-reserved outbox rows are older than 2× `swarm.durable.relay.reservation_timeout_seconds`,
  helping detect a stalled relay or a relay worker that crashed mid-dispatch.
- `swarm:prune` now prunes orphaned `swarm_durable_outbox` rows (rows whose parent run has expired
  and been pruned but whose outbox entry was not cascade-deleted, e.g. reserved rows that expired).
- Migration `2026_05_11_000002_optimize_swarm_durable_outbox_indexes.php`: replaces the composite
  `swarm_outbox_drain_idx` with two targeted indexes—`(available_at, id)` for unfiltered drains and
  `(dispatch_type, available_at, id)` for type-filtered drains—plus a PostgreSQL partial index on
  `(available_at, id) WHERE reserved_at IS NULL`.
- **Guardrails v1:** `SwarmInputGuardrail`, `SwarmStepGuardrail`, `SwarmOutputGuardrail`, optional
  `DefinesGuardrails::guardrails()`, centralized `SwarmGuardrailRunner`, `GuardrailViolation`
  (`policyCode`, `reason`, `metadata`, `scope`, `::block()`),
  `config/swarm.php` `guardrails.*` (including child inheritance and parallel sync policy), wiring through
  `SwarmRunner`, durable starters, sequential/parallel/hierarchical/stream/durable paths, and
  `MissingQueueLeaseSchemaException` for missing queued-lease columns (distinct from runtime
  `LostSwarmLeaseException`). Documentation: `docs/guardrails.md`. Feature and unit tests under
  `tests/Feature/Guardrails*.php`, `tests/Unit/Runners/SwarmGuardrailRunnerTest.php`,
  `tests/Unit/Exceptions/GuardrailViolationTest.php`.

### Changed

- **Breaking:** `DurableOutbox::drain()` now returns `DrainResult` (`Responses\DrainResult`) instead
  of `int`. `DrainResult` exposes `dispatched` (entries queued successfully), `skipped` (permanently
  invalid entries deleted without dispatch), and `total()`. Custom `DurableOutbox` implementations
  must update their return type and return a `new DrainResult(dispatched: $n, skipped: $m)` instance;
  applications that only inject the contract need no changes.
- `DrainResult` lives in the `Responses\` namespace, not `Contracts\`.
- `DatabaseDurableOutbox::drain()` now uses a two-catch dispatch loop: `UnexpectedValueException`
  signals a permanently invalid row (unknown `dispatch_type`, non-array or malformed JSON payload) —
  the entry is reported via `report()`, deleted immediately, and counted in `skipped`. Any other
  `Throwable` is treated as transient — the entry retains `reserved_at` and is re-claimable after the
  reservation timeout.
- `DatabaseDurableOutbox::drain()` collects dispatched IDs and issues a single batched `WHERE IN`
  DELETE at the end of each loop iteration instead of one DELETE per dispatched entry.
- `command.relay` audit event field renamed from `dispatched` to `dispatched_count`; the failure-path
  event now also includes `dispatched_count` and `skipped_count` reflecting entries processed before
  the error.
- `DurableRunRecorder::checkpointSequential` and `checkpointHierarchical` accept an optional
  `?callable $withTransaction` that is invoked inside the DB transaction before commit, enabling
  atomic checkpoint + outbox writes. This is an `@internal` API used by collaborators only.
- `DurableHierarchicalCoordinator::checkpointBranchWait` similarly accepts `?callable $withTransaction`
  for atomic branch-wait + outbox enqueue.
- `DurableRetryHandler` now enqueues zero-delay retries inside the retry transaction rather than after
  it, closing the crash window between retry state commit and dispatch.
- `DurableLifecycleController::resume` now uses the freshly loaded post-resume run row for queue
  routing instead of the stale pre-resume snapshot.
- `DurableRecoveryCoordinator::recover` `$dispatchStep` and `$dispatchBranch` parameters are now
  required (no default closures). This is an `@internal` change.
- `QueuedHierarchicalDurableCoordinator` delegates `validateStepTimeoutSeconds` to `DurableRunContext`
  instead of maintaining a duplicate copy.
- `GuardrailViolation` uses a `policyCode` property instead of `code`, avoiding collision with PHP’s
  inherited `Exception::$code`.

### Fixed

- `swarm:health --durable` outbox relay check now detects stale-reserved rows — entries claimed by a
  relay worker that crashed mid-dispatch — in addition to unclaimed rows. Previously a crashed relay
  appeared healthy for up to the full reservation timeout window.
- `DurableRetryHandler::scheduleBranchRetryIfAllowed` now wraps its state change in a transaction,
  consistent with the run retry path. Fixes a narrow window where a branch retry state change could
  be written without the corresponding outbox enqueue completing atomically.
- Output-phase guardrail violations are handled inside `SwarmRunner::runWithExecutionMode()`’s primary
  `try` so failures call `historyStore->fail`, emit `SwarmFailed`, and merge safe guardrail metadata—same
  as other orchestration failures (previously `finalizeSuccessfulSwarmExecution()` sat outside that
  `try`, so `GuardrailViolation` could escape without lifecycle handling). The queued hierarchical
  resume-after-join success path wraps finalization the same way.
- `queue()` and `broadcastOnQueue()` now persist a preflight failure row and dispatch `SwarmFailed`
  when an input guardrail blocks at dispatch time (previously the violation was thrown without any
  history or event being written).
- `dispatchDurable()` now persists a preflight failure row and dispatches `SwarmFailed` when an input
  guardrail blocks before the durable transaction runs (previously the violation escaped without any
  history row).
- Stream input guardrails now fire eagerly at `stream()` call time, before `StreamableSwarmResponse`
  is constructed. Previously they ran lazily inside the generator and only fired when the caller began
  iterating, leaving a window where a blocked stream was returned without any history or event written.
- `own_global_and_parent` child-inheritance mode now logs a `warning` (via injected `LoggerInterface`)
  when the parent swarm class cannot be found or resolved from the container, instead of silently
  dropping parent guardrails.

## v0.2.0 - 2026-05-05

### Added

- Durable workflow controls: native wait/signal, pause/resume/cancel/recover,
  progress, labels/details, child swarms, authenticated webhooks, webhook
  idempotency retention, and operator commands including `swarm:inspect`,
  `swarm:progress`, `swarm:signal`, and `swarm:health`.
- Durable runtime hardening: multi-wait timeout recovery, retry dispatch
  deduplication, configurable durable job tries/timeouts/backoff, coordinated
  hierarchical parallel execution for `queue()` via `multi_worker`, durable
  state side tables, and database-level run-id foreign keys.
- Enterprise evidence and telemetry hooks: `SwarmAuditSink`,
  `SwarmTelemetrySink`, schema-versioned evidence envelopes, lifecycle and
  operator evidence categories, queue timing telemetry, stream/broadcast event
  telemetry, and metadata allowlists.
- Persistence and retention controls: `swarm:prune --dry-run`,
  `swarm.retention.prevent_prune`, database encrypt-at-rest sealing with
  `sw0:` prefixes, decrypt failure policy configuration, and cache/database
  readiness probes.
- Release-quality guardrails: `LaravelSwarm::ignoreMigrations()`, PHPStan level
  7, coverage and process-concurrency CI lanes, serializing concurrency test
  coverage, and `composer test:process-concurrency`.
- Webhook callback auth is now a release-ready driver. `callback` supports
  native callables, invokable classes resolved through the container, and
  `Class@method` strings resolved through the container; only strict `true`
  authorizes a request.

### Changed

- **Breaking:** `swarm.capture.inputs`, `outputs`, `artifacts`, and
  `active_context` now default to **false**. Enable the needed
  `SWARM_CAPTURE_*` values for persisted prompts/outputs; queued and durable
  execution require `active_context=true`.
- **Breaking (extend-only):** `DatabaseContextStore`, `DatabaseRunHistoryStore`,
  and `DatabaseDurableRunStore` constructors now accept
  `SwarmPersistenceCipher`; custom subclasses or manual construction must pass
  the cipher from the container.
- `SwarmPersistenceCipher` now injects `Psr\Log\LoggerInterface`; decrypt
  failures follow `swarm.persistence.decrypt_failure_policy`
  (`null_with_log`, `legacy`, or `throw`) instead of always returning opaque
  ciphertext.
- Durable step advancement internals were decomposed into focused collaborators
  while preserving public manager, job, event, response, and persistence
  contracts.
- Completed database run-history context now seals `context.input`, and
  `SequentialStreamRunner` now writes history before context to satisfy FK
  ordering.
- GitHub Actions now covers stable-latest and lowest dependency lanes for the
  PHP 8.5 / Laravel 13 support range, with coverage, Pint, PHPStan, and
  process-concurrency checks.

### Documentation

- Reworked the README and examples around a Laravel-style learning path:
  install, create a swarm, run it, choose an execution mode, then add
  production operations.
- Added a documentation index and public surface coverage matrix mapping swarm
  methods, responses, attributes, testing helpers, durable manager operations,
  Artisan commands, and extension points to their canonical guides.
- Expanded durable waits/signals, retries/progress, child swarms, and webhooks
  into full user guides with prerequisites, copy-paste examples, edge cases,
  testing notes, and related documentation.
- Added focused examples for stream broadcasting, durable waits/signals, durable
  retries/progress/child swarms, and durable webhook ingress.
- Added a flagship human-in-the-loop support review example showing durable
  waits, app-owned broadcast notifications, review endpoints, signal handling,
  and frontend pseudocode.
- Added or expanded guides for upgrading, durable runtime architecture,
  workflow operations, durable webhooks, observability logging/tracing,
  observability correlation, audit evidence, operational query contracts,
  persistence/privacy, migration/FK safety, and production maintenance.
- Clarified Composer stability expectations for `laravel/ai`, release
  discipline, README badges, Packagist guidance, and human contributor entry
  points.
- Removed internal package-review notes from distributed documentation; release
  docs now include only user-facing and contributor-facing package guidance.

### Security

- Hardened durable webhook token auth so blank configured tokens cannot match
  blank bearer tokens.
- `auth.driver=none` fails during route registration outside `local` and
  `testing`, unsupported webhook auth drivers fail during route registration,
  and callback auth now fails closed for blank, malformed, missing, or
  non-callable callback configuration.

## v0.1.10 - 2026-05-01

### Documentation

- Documented dependency and upgrade expectations for PHP, Laravel, and
  `laravel/ai` in `README.md` and `AGENTS.md` (integration testing after Composer
  bumps; changelog covers Swarm-owned changes only).
- Added `CONTRIBUTING.md` with contributor workflow, maintainer ownership,
  review expectations, and release discipline guidance.

### Added

- **Coordinated hierarchical parallel for `queue()`:** optional
  `swarm.queue.hierarchical_parallel.coordination` (`in_process` default,
  `multi_worker` opt-in) and `#[QueuedHierarchicalParallelCoordination]` for
  per-swarm overrides. Multi-worker mode reuses durable branch storage, leases,
  join, `AdvanceDurableBranch`, `ResumeQueuedHierarchicalSwarm`, cancel, and
  `swarm:recover`; public lifecycle metadata stays `execution_mode: queue`.
- Migration adding `coordination_profile` to `swarm_durable_runs` (indexed;
  default `step_durable`) plus `CoordinationProfile` enum.
- `ClaimsQueuedRunExecution::acquireQueuedRunContinuationLease()` for resuming
  the primary history lease after a parallel join.

### Changed

- `DatabaseDurableRunStore::recoverable()` excludes
  `queue_hierarchical_parallel` coordination rows so recovery does not dispatch
  `AdvanceDurableSwarm` for queue-only coordination parents.

## v0.1.9 - 2026-04-29

### Added

- Added Laravel AI-style swarm stream broadcast helpers:
  `broadcast()`, `broadcastNow()`, and `broadcastOnQueue()`. These helpers are
  sequential-only and broadcast typed swarm stream events rather than lifecycle
  events for every topology.
- Documented and tested broadcast transport failures, including pre-terminal
  failures that fail run history and terminal delivery failures that leave
  completed swarm history intact while failing the helper or queued job.

## v0.1.8 - 2026-04-29

### Breaking / Contract Changes

- Added `StreamEventStore::forget(string $runId)` so replay stores can
  invalidate already-written events when replay persistence is disabled after a
  partial write failure. Custom `StreamEventStore` implementations must add this
  method.

### Added

- Added `docs/streaming.md` as the canonical `stream()` guide and cross-linked it
  from the README, persistence, testing, structured input, examples, and agent
  context.
- Added `swarm.streaming.replay.failure_policy` /
  `SWARM_STREAM_REPLAY_FAILURE_POLICY` with `fail` as the default and
  `continue` as an opt-in mode for continuing live streams when replay
  persistence fails.

### Fixed / Hardened

- Hardened persisted stream replay failure handling so `fail` marks the live run
  failed coherently, while `continue` discards partial replay events before
  continuing without persisted replay for that response.

## v0.1.7 - 2026-04-28

### Added

- Added a composite replay lookup index on `swarm_stream_events(run_id, id)`
  to keep replay scans ordered and efficient as event volumes grow
- Added typed streamed event coverage for final-agent non-text upstream events:
  `swarm_text_end`, `swarm_reasoning_delta`, `swarm_reasoning_end`,
  `swarm_tool_call`, and `swarm_tool_result`
- Added a dedicated `SequentialStreamRunner` orchestration path to separate
  sequential streaming flow from non-stream execution paths

### Changed

- Updated persistence/history documentation to explicitly state that
  `swarm.limits.max_output_bytes` applies to persisted replay event payloads in
  addition to step/history and lifecycle event output surfaces
- Documented streaming overflow `fail` behavior so operators know earlier
  deltas can be emitted before terminal events are omitted after overflow
- Updated streaming docs and examples with the expanded event schema and
  provenance-first replay behavior for upstream final-agent streamed events

### Fixed / Hardened

- Removed duplicate streamed step-end output limit application by deriving
  `SwarmStepEnd` output from the existing recorded step output path
- Hardened streaming tests with resilient agent-based assertions and added
  coverage for replay payload limits and overflow fail replay behavior
- Preserved upstream event IDs and timestamps for typed final-agent streamed
  events in replay payloads
- Hardened streamed reasoning/tool payload redaction by preserving keys while
  replacing values with `[redacted]` when output capture is disabled

## v0.1.6 - 2026-04-26

### Added

- Added database-backed durable operational state for application-owned
  inspectors, dashboards, operators, and future connectors
- Added durable runtime columns for execution mode, route start/current node,
  completed node IDs, node states, failure metadata, attempts, lease
  timestamps, recovery counters, operator control timestamps, timeout state,
  queue routing, and terminal timing
- Added persisted hierarchical route plan and route cursor visibility for
  active durable runs so inspectors can report route progress while recovery
  still has the raw data it needs
- Added durable runtime node-state tracking for coordinator, sequential step,
  worker, completed, failed, paused, cancelled, and leased states
- Added durable runtime inspection coverage for active and terminal durable
  runs through the existing durable store surface

### Changed

- Documented durable runtime inspection as neutral durable operational state for
  application-owned dashboards, operators, and future connectors
- Added the `DurableRunStore::find()` documentation path for durable runtime
  inspection while keeping `SwarmHistory` as the stable history surface
- Changed terminal hierarchical durable runs to retain an inspection-safe route
  projection instead of the raw active route plan
- Clarified that cache-backed persistence does not provide the durable runtime
  inspection surface
- Updated durable execution, persistence/history, and hierarchical routing docs
  to describe active route-plan sensitivity and terminal route projection
  behavior

### Fixed / Hardened

- Redacted durable runtime failure metadata through the existing capture policy
  before persisting run failure and node failure state
- Removed the one-off `RecordsDurableRunFailureMetadata` capability contract and
  folded redacted failure metadata into the durable store contract
- Hardened terminal durable completion, failure, and cancellation so route-plan
  projection replacement and durable node-output deletion happen atomically
- Hardened terminal hierarchical durable records so worker prompts, finish
  literal output, and node metadata are not retained after completion, failure,
  or cancellation
- Deleted intermediate durable node-output rows at terminal states while
  retaining sanitized route/cursor/node inspection state
- Made durable recovery scans pure queries and moved recovery bookkeeping to an
  explicit `markRecoveryDispatched()` call after redispatch succeeds
- Guarded recovery bookkeeping so stale recovery results cannot mutate terminal
  durable runs
- Preserved existing history inspection APIs while adding the durable runtime
  inspection surface additively

## v0.1.5 - 2026-04-26

### Added

- Added durable hierarchical execution through `dispatchDurable()` using a
  persisted route plan and route cursor
- Added durable hierarchical node-output persistence with one row per node
  output instead of a growing runtime JSON blob
- Added targeted durable hierarchical node-output reads for `with_outputs` and
  finish-node `output_from` dependencies

### Changed

- Extended durable execution support from sequential swarms to sequential and
  hierarchical swarms
- Hierarchical durable parallel groups execute branch workers sequentially in
  declaration order for v1 while keeping the same parallel-safe validation
  rules as synchronous hierarchical execution
- Split durable checkpoint persistence into an internal recorder so the durable
  manager owns orchestration flow while checkpoint, terminal, pause, resume, and
  artifact persistence stay transactionally grouped
- Added an upgrade note for the `swarm_contexts.input` `longText` migration:
  large production tables should run package migrations during a maintenance
  window, and rolling this column back to `text` can fail once long prompts have
  been stored

### Fixed / Hardened

- Hardened durable hierarchical checkpoints so route cursor advancement,
  context persistence, node-output persistence, artifact persistence, history
  sync, and durable `next_step_index` advancement commit atomically
- Hardened terminal durable completion, failure, and cancellation so runtime
  route plans, route cursors, and durable node-output rows are cleared together
  with terminal history/context persistence
- Hardened durable pause and resume so runtime state and history cannot drift if
  history sync fails
- Preserved accumulated usage across durable hierarchical jobs before
  checkpointing the next step
- Redacted durable hierarchical cursor data from captured terminal history and
  context when output capture is disabled
- Hydrated persisted hierarchical route plans defensively with package-level
  `SwarmException` messages when runtime state is malformed, including invalid
  control references and output dependencies

### Documentation

- Updated durable execution, hierarchical routing, structured input, maintenance,
  README, and example documentation for durable hierarchical support
- Documented that durable fan-out/fan-in remains out of scope for this release

## v0.1.4

### Breaking / Contract Changes

- Laravel 13 is now enforced through explicit `illuminate/*:^13.0` component constraints
- Structured task arrays, explicit context data, context metadata, and persisted artifact payloads must now be plain data only: strings, integers, floats, booleans, null, and arrays containing only those values
- Objects, enums, closures, resources, `JsonSerializable`, and `Stringable` values are rejected at queue and persistence boundaries instead of being serialized or cast
- Invalid global or per-store persistence drivers now fail clearly instead of silently falling back to cache
- Sequential, parallel, hierarchical, and streamed swarms with no agents now throw a `SwarmException` instead of returning successful empty or unchanged responses
- `#[Timeout]`, `#[MaxAgentSteps]`, and `SWARM_DURABLE_STEP_TIMEOUT` values must be positive integers
- Parallel swarm agents must be container-resolvable by class; parallel execution resolves agents inside Laravel Concurrency workers instead of capturing configured agent instances
- Hierarchical swarms now require unique worker classes after the coordinator
- `queue()` now validates topology, timeout, max steps, empty agents, parallel resolvability, and hierarchical worker uniqueness before dispatching

### Added

- Added durable sequential execution with `dispatchDurable()`, `DurableSwarmResponse`, durable runtime storage, one-step-per-job advancement, and recovery-safe checkpointing
- Added durable pause, resume, cancel, and recover commands, plus `DurableSwarmManager` controls for application UIs
- Added coordinator-driven hierarchical DAG routing with validated worker, parallel, and finish nodes
- Added capture privacy controls for inputs and outputs using `SWARM_CAPTURE_INPUTS`, `SWARM_CAPTURE_OUTPUTS`, and `[redacted]` event/persistence values
- Added durable runtime table migration and configuration for durable queue routing, step timeout, and recovery grace
- Added a migration changing `swarm_contexts.input` to `longText`
- Added Larastan/PHPStan configuration and `larastan/larastan` as a required development quality gate
- Added GitHub Actions CI for Pest, Larastan/PHPStan, and Pint
- Added release-ready examples for sequential, queued, streamed, tested, parallel, hierarchical, durable, privacy-sensitive, run-inspector, and operations-dashboard swarm patterns

### Changed

- Replaced the full `laravel/framework` runtime Composer constraint with explicit Laravel 13 Illuminate component constraints
- Reworked hierarchical execution from placeholder routing into a validated route-plan runtime with explicit coordinator schema expectations
- Updated package migration publishing to use Laravel 13's migration publishing path while continuing to auto-load package migrations
- Updated repository packaging metadata with `.gitattributes`, a stronger `.gitignore`, Composer branch aliasing, and package-style lock-file hygiene
- Changed database context writes to use the same normalized `RunContext::toArray()` shape as cache-backed context persistence
- Changed database context persistence to use `updateOrInsert()` instead of an exists-then-insert flow
- Updated parallel execution to capture scalar task and class data only before resolving each agent in the concurrency worker
- Redacted terminal persisted context snapshots, failure messages, events, and automatic artifacts according to capture settings while keeping live agent handoff and returned responses unchanged
- Improved Pulse run and step metrics aggregation and documented how Pulse complements application-owned lifecycle dashboards

### Fixed / Hardened

- Hardened artifact persistence with strict payload normalization for both cache and database repositories, including clear failures for non-array metadata and invalid nested metadata values
- Hardened prune behavior for missing package tables, terminal `cancelled` rows, durable runtime rows, and active-run preservation
- Hardened durable lease ownership, recovery, duplicate step handling, startup rollback, and invalid persisted step timeout handling
- Hardened queued execution so invalid swarm definitions fail before dispatch and duplicate database-backed deliveries do not corrupt terminal state
- Hardened capture behavior so disabled capture settings apply consistently to persisted inspection surfaces and failure events
- Hardened structured input reconstruction so queued payloads remain plain data when workers rebuild `RunContext`
- Hardened parallel and hierarchical parallel execution so missing concurrency results throw instead of fabricating successful empty outputs
- Expanded test coverage across durable execution, hierarchical routing, privacy capture, persistence boundaries, pruning, queue fail-fast behavior, Pulse metrics, and artifact normalization

### Documentation

- Added durable execution, hierarchical routing, maintenance, persistence/history, structured input, testing, and Pulse documentation updates for the new runtime contracts
- Added explicit privacy and data-capture documentation covering raw prompt/output storage, `[redacted]`, automatic artifacts, failure messages, terminal context snapshots, and metadata caveats
- Added queue and durable worker guidance for Laravel queue timeouts, `retry_after`, and provider-call duration
- Added application run-inspector and operations-dashboard examples based on real Laravel usage patterns
- Updated README guidance around Laravel Swarm's positioning, queue semantics, durable execution, streaming, persistence, events, examples, and release contracts

## v0.1.3

- Hardened lightweight queued swarm execution with lease-based retry recovery so duplicate deliveries do not strand or replay active database-backed runs
- Removed pre-v1 queued `then()` / `catch()` callbacks and tightened queued lifecycle behavior around lease-safe failure handling and event integrity
- Added prune-based retention hardening across database-backed history, context, and artifact stores, including active-run protection and safe handling of custom configured table names
- Improved database-backed queued install safety with clearer lease-column validation errors for partially migrated history tables
- Expanded queueing and persistence coverage around retries, pruning, lease loss, custom table names, and schema validation failure modes
- Updated the README and maintenance/persistence docs to clarify the lightweight queue contract, event-listener guidance, and database retention behavior

## v0.1.2

- Added durable database-backed persistence for swarm context, artifacts, and run history
- Added auto-loaded package migrations, optional migration publishing, and configurable persistence driver resolution with per-store overrides
- Replaced the hierarchical placeholder with coordinator-driven `route()` execution and explicit routed-agent validation errors
- Hardened queued swarm behavior around container resolution, callback fluency, queue-safe workflow definitions, and pending-dispatch chaining
- Clarified and strengthened sequential streaming behavior, including failure handling, known usage preservation, and completion-state fidelity
- Improved lifecycle observability with populated `SwarmStarted` execution modes and normalized completion metadata across run paths
- Expanded feature and unit coverage for queueing, streaming, persistence, lifecycle events, hierarchical routing, and fake interception
- Rewrote and expanded the README around workflow positioning, configuration, queue semantics, testing, and lifecycle behavior

## v0.1.1

- Rewrote the package documentation around the Laravel-native public API with explicit `run()`, `queue()`, and `stream()` usage
- Added the initial `CHANGELOG.md` and tightened extension-point contract comments and stub comments
- Removed the hardcoded package version from `composer.json` so Git tags define releases cleanly
- Fixed sequential swarm streaming after the execution-policy cleanup by removing a stale execution-mode reference
- Preserved run context handling for queued swarm jobs after the public API simplification

## v0.1.0

- Added `make:swarm` scaffolding for swarm classes in `App\Ai\Swarms`
- Added sequential, parallel, and hierarchical swarm runners
- Added explicit public execution verbs with `run()`, `queue()`, and `stream()`
- Added queue support for background swarm execution
- Added swarm-level streaming for sequential topologies
- Added testing fakes and assertion helpers for swarm runs and queued dispatches
- Added structured swarm responses, lifecycle events, and persistence hooks for context, artifacts, and run history
