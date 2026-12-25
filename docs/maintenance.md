# Maintenance

Laravel Swarm's database-backed persistence uses prune-based TTL retention.

`ttlSeconds` is still applied when context, artifacts, run history, and
persisted stream replay rows are written, but database records remain queryable
until you prune expired rows.

Swarm tables are **operational workflow storage**. Pruning **deletes** expired
rows; it does not meet immutable audit-log expectations by itself.

For regulated environments, Laravel Swarm provides a first-class audit evidence
contract. Bind `SwarmAuditSink` in your service provider to receive stable,
normalized evidence records from run lifecycle, step lifecycle, durable state
transitions, operator commands, wait/signal flows, webhook idempotency paths,
and prune/recover operations. See
[Audit Evidence Contract](audit-evidence-contract.md) for the full reference,
payload schema, and production checklist.

## Pruning Expired Records

Use the built-in prune command to remove expired records from the swarm
database tables:

```bash
php artisan swarm:prune
```

Preview how many rows would be deleted **without** deleting:

```bash
php artisan swarm:prune --dry-run
```

Dry-run prints the same category totals as a normal prune (prefixed with “Would
prune”) so operators can judge impact before scheduling aggressive retention.

To disable **destructive** pruning entirely (for example when retention is
handled elsewhere), set `SWARM_PREVENT_PRUNE=true` or
`swarm.retention.prevent_prune` to true in config. Scheduled `swarm:prune`
then exits successfully without deleting rows. **`--dry-run` still runs** so you
can inspect counts while pruning is disabled.

The command prunes the history, context, artifact, stream replay, durable
runtime, durable node state, durable run state, durable node-output, durable
branch, signal, wait, label, detail, progress, child-run, durable webhook
idempotency, and callback delivery tables, plus expired native-input operational
envelopes, in bounded chunks to avoid long-running table locks on large
datasets. Native-input cleanup deletes only Swarm-promoted files. An envelope is retained for cleanup recovery if
its payload cannot be decrypted, its configured disk is unavailable, or a
Swarm-owned file cannot be deleted. The command prints the retained count, records
it as `counts.native_inputs_retained` in the `command.prune` audit event, and logs a
warning with the envelope ID and run ID without logging payload content.

Restore the referenced disk and delete permissions or restore the encryption key,
then rerun `swarm:prune`. Laravel's encrypter honors `APP_PREVIOUS_KEYS`, which can
keep old ciphertext readable during key rotation. `swarm:health` warns while
expired native-input envelopes remain unpruned. There is no force-discard option;
if recovery is impossible, use an application-controlled administrative process to
review and remove the retained rows and any referenced Swarm-owned files.

Queue backend records and `failed_jobs` are outside `swarm:prune`. Manage failed
jobs with Laravel's `queue:prune-failed`, `queue:forget`, or `queue:flush`.

Laravel Swarm protects active runs across persistence stores. While a run is
`pending`, `running`, `waiting`, or `paused`, its history, context, artifact,
stream replay, durable runtime, durable node state, durable run state,
node-output, and branch rows are not pruned, even if their retention window has
elapsed.

The rows of a child swarm's run that has ended are also kept while its parent is
unfinished and has not been told the outcome, except its native inputs, which telling the
parent does not need. `swarm:recover` tells it, and the next prune removes them. The rows of
a completed parent are kept, with the same exception, while one of its child swarms,
recorded by v0.30.0 or later, has not started: until `swarm:recover` starts or fails that
child, and for `swarm.durable.recovery.grace_seconds` after a worker claims it. A child whose
input cannot be decrypted keeps them until the key is restored. This applies to the bundled
database store and its subclasses.

History pruning only removes expired terminal rows (`completed`, `failed`, and
`cancelled`). Context and artifact pruning skip rows that belong to active runs.
Durable runtime pruning removes terminal runtime rows once their matching
history row is expired.

Durable webhook idempotency pruning removes rows tied to expired terminal run
history. It also removes stale no-run `failed` or `reserved` rows using
`swarm.durable.webhooks.idempotency_ttl`, which is configured through
`SWARM_WEBHOOK_IDEMPOTENCY_TTL`. Completed rows with a `run_id` remain aligned
with durable history retention.

`swarm:prune` is schema-aware. If the history table is missing, the command
skips all pruning because active-run safety depends on history. If history
exists but the context, artifact, or durable runtime table is missing, the
command skips that table role and reports the skip while pruning the tables
that are present. If the durable branch table is missing, branch pruning is
silently skipped so environments that have not run the durable branch migration
can still prune older persistence tables.

If you override `swarm.tables.*`, the prune command respects those configured
table roles directly. It does not rely on default table-name patterns to decide
which rows are safe to delete.

### Foreign-key constraints and prune order

The package migration
`2026_05_04_000001_add_run_id_foreign_keys_to_swarm_tables` adds `ON DELETE CASCADE`
foreign keys from its child tables to their parent (`swarm_run_histories` for
the history family, `swarm_durable_runs` for the durable family). The later
`swarm_native_inputs.run_id` and `swarm_callback_deliveries.run_id` columns are
indexed without foreign keys and are pruned explicitly. The prune command
deletes parents before constrained children, so the cascade fires on
already-targeted rows and does not produce orphan rows or constraint errors.

`swarm_durable_runs.parent_run_id` and `swarm_durable_webhook_idempotency.run_id`
use `ON DELETE SET NULL` so a pruned parent does not block child-run or
idempotency-record retention. `swarm_durable_child_runs.child_run_id` has **no
foreign key**: once the parent has been told the outcome, the referenced durable run
may be pruned on its own retention timeline without affecting the parent's child-run
registry.

**Custom table names:** If you publish and rename any of these tables, your
published migration copies must include the equivalent `ON DELETE CASCADE` /
`ON DELETE SET NULL` constraints. Without them, orphan rows can accumulate once
the default FKs are removed from the original table names.

## Migration Notes

Laravel Swarm's package migrations are intentionally simple Laravel migrations.
For most applications the swarm persistence tables are operational tables with
short retention windows, so standard package migration workflows are enough.

**Opting out of migration autoloading**

The package loads its migrations automatically by default regardless of the configured persistence driver. If your application uses only the `cache` persistence driver and you do not want the swarm tables created, call `LaravelSwarm::ignoreMigrations()` from `AppServiceProvider::register()`:

```php
use BuiltByBerry\LaravelSwarm\LaravelSwarm;

public function register(): void
{
    LaravelSwarm::ignoreMigrations();
}
```

This follows the same idiom as Cashier, Sanctum, Passport, Horizon, and Telescope. The `swarm-migrations` publish tag remains available regardless, so the migrations can still be published and customized if needed.

If you later switch to the `database` persistence driver, remove the `ignoreMigrations()` call and run `php artisan migrate`. Alternatively, publish the migrations with `php artisan vendor:publish --tag=swarm-migrations` and manage them from your application's migration directory.

The v0.1.5 migration widens `swarm_contexts.input` from `text` to `longText` so
structured and durable prompts are not truncated by database context
persistence. On a heavily populated MySQL or MariaDB table, even a widening
change can take a table lock depending on engine and version. Run package
migrations during a normal maintenance window if you already have high-volume
swarm context data.

The rollback narrows that column back to `text`. Do not roll it back after
storing prompts larger than the database `text` limit unless you have already
pruned or exported those rows.

## Scheduling

If you are using the database persistence driver in production, schedule the
prune command in Laravel's scheduler:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('swarm:prune')->daily();
```

Use `swarm:health` in deployment checks to verify the configured context,
artifact, history, and stream replay stores before application traffic reaches
swarm execution:

```bash
php artisan swarm:health
```

Before enabling top-level parallel live streaming, exercise its actual
provider-free child bootstrap and authenticated loopback transport:

```bash
php artisan swarm:health --parallel-streaming
```

Require the `Parallel live streaming` row to report `ok`. The check validates
the effective branch/frame/cancellation limits and cannot be combined with the
audit-only option. After the writer is enabled, bare `swarm:health` runs it too.

For deployments using `dispatchDurable()` or coordinated multi-worker
hierarchical queueing, include the durable runtime tables:

```bash
php artisan swarm:health --durable
```

#### Governed-by-default checks

Because the single-agent and inline front doors run governed by default,
`swarm:health` also verifies (on every bare invocation — no flag required) that
the governance wiring behind that promise is intact. Each check follows the same
row shape as the persistence checks (`component`, `driver`, `store`, `status`,
`details`) and is included in `--json` output:

- **Guardrails** — every globally-configured ref in
  `swarm.guardrails.input` / `.step` / `.output` resolves from the container,
  the same resolution path the runner takes at run time. `ok` when they all
  resolve (or none are configured); `failed` when a ref is neither a
  container-resolvable class name nor an object instance, since it would
  otherwise throw mid-run.
- **Audit sink** — reports which `SwarmAuditSink` is bound. A real sink is `ok`.
  The default `NoOpSwarmAuditSink` — which discards all evidence — is surfaced
  as a `note` (not a failure), because discarding evidence is a valid choice for
  non-regulated apps. Bind a real sink (or run `swarm:install:audit`) to retain
  audit evidence.
- **Capture policy** — the bound `CapturePolicy` resolves from the container.
  `ok` when it resolves; `failed` when the binding is broken, since a run would
  throw the first time it made a capture decision.

These checks touch only the container (no database), so they are cheap and safe
to run in every deployment check. They are skipped under `--audit`, which is
scoped to the audit-outbox checks only.

If you are using durable execution, also schedule the relay and recovery commands:

```php
use Illuminate\Support\Facades\Schedule;

// Required: drain the durable outbox so steps/branches are dispatched after each checkpoint.
Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));

// Safety net: redispatch runs that were checkpointed but never received a queue job.
Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

### Command overlap leases

The scheduler mutex is defense in depth: it covers only scheduler-launched
copies, uses Laravel's scheduler cache store, and skips the event before the
command can emit `command.recover` or `command.relay` audit evidence. Every
shipped example derives the scheduler expiry from the command lease, rounding up
to Laravel's whole-minute scheduler unit. This keeps shortened and lengthened
leases aligned and avoids Laravel's 24-hour scheduler default after a hard crash.
Scheduled execution becomes eligible when that rounded-up scheduler mutex
expires; direct command invocation is eligible at the exact command-lease expiry.

Each command also acquires finite atomic leases from
`swarm.commands.overlap.store` (`SWARM_COMMAND_OVERLAP_STORE`; `null` uses the
default cache store). `swarm.commands.overlap.lease_seconds` defaults to 3600.
`swarm:recover` holds its lease for the whole sweep, so set the duration longer
than the worst-case recovery sweep — with
`swarm.durable.parallel.max_concurrent_branches` set, that sweep also reconciles
every run holding branches, outside `--limit`, so count those runs too; `swarm:relay` holds a lane's lease for one
drain batch (below), so it must also exceed the worst-case single batch. Work that
outlives its lease is no longer protected from overlap, while a hard-crashed
process becomes startable when the lease expires. A lane's lease is not renewed
while its batch runs, and a drain that hangs cannot be interrupted from inside the
relay, so `swarm:relay` warns instead: when a lane's batch took more than half its
lease, and again, more loudly, when it took longer than the lease and another relay
could have drained that lane alongside it. Raise the lease above the slowest batch
or lower `--limit` when you see either. Array, null, failover, and non-lock-capable
stores fail before any sweep. File locks cover processes on one host only;
multi-host deployments require a shared atomic store such as Redis, Memcached,
DynamoDB, or database cache. When `swarm:recover` finds its lease held it warns,
records `status: skipped_overlap`, exits non-zero, and performs no sweep;
`swarm:relay` contention is per lane, as described next.

`swarm:relay` takes one lease per outbox lane rather than one for the whole
command: `durable` (shared by `--type=step`, `branch` and `queued_resume`),
`audit`, and `callback`. A lane's lease is held only while that lane drains one
batch, so relays that select different lanes run side by side, and a slow audit
or callback drain never holds up another relay's step dispatch. Two relays that
select the same lane still exclude each other. The lane lease keys are
`swarm:commands:relay:durable`, `swarm:commands:relay:audit` and
`swarm:commands:relay:callback` (`swarm:recover` uses `swarm:commands:recover`).
A relay that is hard-killed mid-batch leaves its lane's key held until the lease
expires. To free it sooner, make sure no relay is draining that lane, then run
`php artisan swarm:relay --release-lease=durable` (or `audit`, `callback`). It
releases that one lane's lease whoever holds it and drains nothing; it asks first
unless you pass `--force`, reports a lane that is not held, and records a
`command.relay_lease_release` audit event. Releasing the lease of a relay that is
still running lets a second relay drain the same lane alongside it, so check
first. These key names are an operational detail, not a stable API. Within one invocation the
selected lanes still drain one after another: a bare `swarm:relay` waits for its
own audit batch before its next durable batch, which is why a split schedule
(below) is the way to keep step dispatch on its own cadence.

When another invocation holds a lane this one selected, that lane's remaining
batches are skipped for this run — the holder may not finish the backlog (its
`--type` filter or `--limit` can differ), so the next scheduled run picks it up.
The other selected lanes still drain. The command warns as soon as it sees the
held lane, records the lane in the `contended_lanes` field of the
`command.relay` audit event, and exits non-zero. Only when every selected lane
is held does it record `status: skipped_overlap` and drain nothing.

#### Split-cadence relay schedule

To keep step dispatch fast and run audit and callback relay on a slower cadence,
schedule the lanes as two entries instead of one bare `swarm:relay`:

```php
Schedule::command('swarm:relay --type=step --type=branch --type=queued_resume')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
Schedule::command('swarm:relay --type=audit --type=callback')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

Keep `--type=queued_resume` in the fast entry. The queued hierarchical resume job
is only ever dispatched by the relay — [eager dispatch](configuration.md#durable-eager-dispatch)
does not push it — so leaving it out of the fast entry would leave
`queue()` `multi_worker` joins waiting on the slow cadence, or on nothing at all.
The scheduler mutex is keyed on the full command string, so the two entries do
not share one.

Running the audit/callback entry less often than every minute has two effects
to plan for. Terminal workflow callbacks are only delivered by the relay, so
they wait up to that interval. And `swarm:health` warns about callback and audit
rows that have waited longer than twice the reservation timeout (120 seconds by
default), so on a five-minute entry it would warn on a healthy relay. Raise
`SWARM_CALLBACKS_STALE_WARNING_THRESHOLD_SECONDS` above the interval (for
example `360` for five minutes). The audit staleness warning has no key of its
own: it reuses `SWARM_DURABLE_RELAY_STALE_WARNING_THRESHOLD_SECONDS`, which also
sets the durable outbox aging warning. Either raise that too, accepting a later
durable warning, or keep `--type=audit` on an every-minute entry and slow only
`--type=callback`. Do not also schedule a bare `swarm:relay` beside the pair: it
selects every lane, contends with both entries, and exits non-zero.

#### Daemon relay

`swarm:relay --daemon` runs the relay as one long-lived process instead of a
scheduled command, the same way `queue:work` replaces `queue:work --once` on a
cron. It boots the framework once, then drains every selected lane once per
cycle and sleeps between cycles, so a fast polling cadence no longer costs a
framework boot per tick.

**Choosing daemon or schedule.** With
[eager dispatch](configuration.md#durable-eager-dispatch) on, steps on
connections that eagerly push steps and branches reach the queue as they commit
and the relay is only their recovery sweep: an `everyMinute()` schedule entry is
enough and needs no process supervisor. The relay still delivers `sync` and
`deferred` continuations, running each inside its own cycle, and queued
hierarchical join resumes remain relay-driven, so for those the relay cadence
governs delivery. Run the daemon when you still want sub-minute polling — for
example to deliver terminal callbacks or replay audit evidence within seconds,
for `sync` or `deferred` continuations, or because eager dispatch is off —
without paying for a boot every second. An idle daemon
still polls: every selected lane takes and releases its lease and runs one
empty claim query about every `max_sleep_ms` (3 s by default), around twenty
times the load of an `everyMinute()` entry. Raise `max_sleep_ms` or narrow
`--type` to cut that idle database and lock-store load, at the cost of slower
pickup of rows the relay is the only path for.

**How a cycle works.** Each cycle drains each selected lane once (`--limit`
rows per lane), each under its own [lane lease](#command-overlap-leases), taken
for that lane's batch and released before the next lane and before any sleep.
A lane another relay holds is skipped for that cycle only and retried on the
next; it does not stop the daemon or change its exit code. After a cycle that
moved durable or callback rows the daemon sleeps
`swarm.durable.relay.daemon.min_sleep_ms` (100 ms by default). After any other
cycle — idle, audit-lane replays only, transient failures only, or a held lane —
the sleep grows by `backoff_multiplier` (2) up to `max_sleep_ms` (3000 ms). See
[Durable Relay](configuration.md#durable-relay) for the keys.

**Evidence.** A daemon cycle that moved or failed durable or callback rows, or
found a lane held, emits one `command.relay` event describing that cycle. Idle
cycles and cycles whose only work was in the audit lane emit nothing, so a
failing audit sink cannot keep the daemon replaying its own evidence (an
audit-only cycle is still printed to the console). The daemon also records its
own lifecycle as `command.relay_daemon` events: `started` once its options
validate, `paused` and `resumed` around maintenance mode (below), and `stopped`
with its `reason` (`signal`, `restart`, `max_time`, `memory`, or `error` with
`exception_class`). See the [Audit Evidence Contract](audit-evidence-contract.md).
A daemon killed outright (`SIGKILL`, an out-of-memory kill, a lost host) records
no `stopped` event, and idle cycles stay silent, so a `started` with no later
`stopped` means either a running daemon or a killed one: watch the process
through your supervisor, and keep `swarm:health --durable` in your monitoring,
whose stale-row warnings (`swarm.durable.relay.stale_warning_threshold_seconds`)
are the signal that no relay is draining.

**Maintenance mode.** Like `queue:work`, the daemon pauses while the application
is in maintenance mode (`php artisan down`): it drains nothing and takes no lane
lease, backs its sleep off to `max_sleep_ms`, and drains again once the
application is up. A paused daemon still stops on a signal, `queue:restart`,
`--max-time` and `--memory`. It prints one line and emits one
`command.relay_daemon` event as it pauses and as it resumes. Run it with
`--force` to keep draining during maintenance. Scheduled relays already skip
maintenance mode through Laravel's scheduler unless you mark the entry
`evenInMaintenanceMode()`.

**Stopping and restarting.** The daemon requires the `pcntl` extension and
refuses to start without it.

- `SIGTERM` or `SIGINT` lets the current cycle finish — every remaining selected
  lane's batch and that cycle's reporting — then exits 0 with every lease
  released. A stop during the idle sleep is acted on within about 500 ms once the
  process is back in its loop; a read of the restart key that is in progress (below)
  finishes first.
- `php artisan queue:restart` stops it too, exactly as it stops `queue:work`. The
  daemon reads Laravel's `illuminate:queue:restart` key from the application's
  **default cache store** (`cache.default`) — not from
  `swarm.commands.overlap.store` — so the deploy process and the daemon must
  share that store's storage and prefix. An `array` or `null` default cache, a
  file cache inside the release directory, or a `cache.prefix` that changes per
  release all mean `queue:restart` never reaches the daemon: restart it through
  your supervisor (`SIGTERM`) instead, which always works. `queue:restart` does
  not wake a sleeping daemon; it is noticed at the next check, after the current
  cycle and up to `max_sleep_ms` later.
- `--max-time=N` stops it after `N` seconds and `--memory=MB` once memory use
  reaches `MB` megabytes (default 128), both in the style of `queue:work`; `0`
  disables either. They are checked between cycles, never mid-drain.

Every one of these stops exits 0. The daemon exits non-zero only for a genuine
failure: invalid options or configuration, missing `pcntl`, an exception
escaping a drain (audited as a `command.relay` `status: error`, then rethrown), or
a failure reading the `queue:restart` key from the default cache store (no
`command.relay` event, as with `queue:work`). Either exception also records a
`command.relay_daemon` `stopped` event with `reason: error`. Code **and
configuration** are loaded once at start, so restart the daemon on every deploy
and after changing any `swarm.*` setting.

A Supervisor program for the daemon:

```ini
[program:swarm-relay]
command=php /var/www/app/artisan swarm:relay --daemon --max-time=3600
autostart=true
autorestart=true
startsecs=0
startretries=100
stopsignal=TERM
stopwaitsecs=60
numprocs=1
user=forge
redirect_stderr=true
stdout_logfile=/var/www/app/storage/logs/swarm-relay.log
```

`autorestart=true` is required, not optional: `--max-time`, `--memory` and
`queue:restart` all stop the daemon with exit code 0 so that Supervisor starts a
fresh one, and Supervisor's default `autorestart=unexpected` treats exit 0 as
"finished" and would leave the relay stopped. `startsecs=0` and a high
`startretries` matter as much: an outage of the database or of the overlap
lease store makes every drain throw, so each restarted daemon exits within a
second. With Supervisor's defaults (`startsecs=1`, `startretries=3`) that marks
the program `FATAL` after three tries and Supervisor stops restarting it, so the
relay stays down after the outage clears. If `supervisorctl status` ever shows
the program `FATAL`, start it again with `supervisorctl start swarm-relay`.

Size `stopwaitsecs` for the whole
cycle a stop waits for: the worst-case batch time of every selected lane added
together, plus that cycle's audit sink write, plus your default cache store's
read timeout, plus 0.5 s and a margin. The same applies to any other host's stop
grace period — Docker's `docker stop` (10 s) and Kubernetes'
`terminationGracePeriodSeconds` (30 s) are often shorter. A daemon killed in the
middle of a batch leaves that lane's lease held until
`swarm.commands.overlap.lease_seconds` expires (3600 s by default): the restarted
daemon warns on every cycle that the lane is held and skips it, and with eager
dispatch off its durable runs wait. To free the lane sooner, run
`swarm:relay --release-lease=<lane>` as described under
[Command overlap leases](#command-overlap-leases).

Run exactly one daemon per set of lanes across **all** your hosts, not one per
host: `numprocs=1` only limits a single machine. A Supervisor program deployed to
every app server, or a background process on a platform running several
replicas, starts one daemon per machine, and the extra daemons only contend for
the same leases. Put the daemon on one server, or on a single-replica worker. To run step dispatch and audit/callback work on separate cadences,
run two programs with disjoint `--type` selections, as in the
[split-cadence schedule](#split-cadence-relay-schedule).

**Adopting and rolling back.** Start the daemon first and confirm it drains
(its console output, or `command.relay` events), then remove the schedule
entry for the same lanes. Do not leave both: every cycle that meets the
scheduled run's lease is skipped for that lane and emits a `command.relay`
event. To roll back, put the schedule entry back first, then stop the daemon,
so no lane is left without a relay. While the two overlap, a scheduled run that
meets the daemon's lease exits 1 and records `contended_lanes` (or
`skipped_overlap`); that is expected, so keep the overlap to a tick or two and
expect those exits if you alert on the scheduled command's exit code.

#### When the relay stops on a deferred row

On a `deferred` durable connection the relay runs each step inside its own drain,
apart from the application's other `defer()` callbacks. If the installed
`laravel/framework`, or a custom `DeferredCallbackCollection` binding or
subclass, does not let it do that safely, the relay stops instead of delivering
the row. It does not run the job's deferred callback, and it disarms that
callback so nothing later in the process runs it either. It reports
`DeferredIsolationUnsupportedException`. The message starts `swarm:relay cannot
safely deliver deferred outbox entry`, names the framework version and the
reason (with the collection class where one is involved), and identifies the accepting queue connection when the push exposes it.
That name is read from the queue that accepted the push, so for a failover
connection it is the member that took the job. The exception's `connection`
property carries the same name, `entryId` the row and `result` what the drain
did before it stopped. If `connection` is `null`, use the routing section below.

The run still drains the other selected lanes (audit and callback) once, then
fails: a one-shot run exits 1, and a daemon stops with reason `error` at the end
of that cycle. Earlier successes of the stopped batch were deleted while the
relay still owned their reservations. Earlier skips and transient failures are
counted in the exception's `result`. The affected row and the rest of the batch
stay reserved. After `swarm.durable.relay.reservation_timeout_seconds` a later
run reclaims them and stops again on the same row, so continuations on that
connection stay stalled until the cause is removed. A run that encounters the
stop attempts only one batch in each remaining selected lane. To clear a larger
audit or callback backlog without encountering the durable stop, run
`swarm:relay --type=audit --type=callback --drain-until-empty`.

To recover, do one of these and restart the relay:

- Remove the cause: run a `laravel/framework` version the relay supports (pin
  back or upgrade it), or remove the custom `DeferredCallbackCollection` binding
  or subclass.
- Point the connection the exception names at a worker-backed driver. Changing
  `swarm.durable.queue.connection` routes only new runs, because each row keeps
  the connection it was stored with.

##### Which connection a stored row's job goes to

Use this section when the exception cannot name the accepting connection. The
relay first validates the connection stored on the row. An unknown stored name
causes the row to be reported, skipped and deleted before a queued-resume
override is applied. For a row that passes validation, Laravel selects the
connection when the relay pushes the job.

1. For a queued resume, any `swarm.queue.hierarchical_parallel.resume.connection`
   other than `null` replaces the row's stored connection, and any
   `swarm.queue.hierarchical_parallel.resume.name` other than `null` replaces its
   stored queue name. An empty override (`''` or `'0'`) replaces the stored value
   with none.
2. The effective connection name (other than `''` or `'0'`, which mean none) is
   the job's own connection, and Laravel uses it.
3. With no connection set on the job, Laravel checks `Queue::route()` for its
   class, parent classes, interfaces and traits, in that order. The first match
   supplies the connection. A queue-only match uses `queue.default`. Either
   match ends the connection lookup without consulting a forward.
4. With no class route, Laravel checks `Queue::forward()` for the queue set on
   the job. This is the stored queue name or, for a queued resume, the effective
   queue name from step 1. `null`, `''` and `'0'` leave the job's queue unset. A
   forward that supplies only a destination queue leaves the connection choice
   at `queue.default`.
5. Laravel's queue manager uses `queue.default` when the selected connection is
   absent or falsy, including `''` and `'0'`.
6. A failover connection tries its members in order until a push succeeds. If a
   member is itself a failover connection, apply the same rule inside it. For a
   deferred stop, repoint the individual deferred connection that accepted the
   push.

#### Rolling deploys

During a rolling deploy, processes still on the previous release take the old
single relay lease (`swarm:commands:relay`) while upgraded processes take the
lane leases, so an old and a new relay can drain the same lane at the same time
until the deploy completes. No flag is needed. With the bundled database outboxes
on MySQL or PostgreSQL, each claim runs `FOR UPDATE SKIP LOCKED`, so the two
relays claim disjoint batches. Delivery keeps the existing at-least-once
contract: a reservation that goes stale while its batch is still being
delivered can be reclaimed by the other relay, exactly as after a crashed relay.
For durable rows that can queue a duplicate job, which the existing advance
guards turn into a no-op. For terminal callbacks the claim token fences row
ownership and settlement but cannot deduplicate what the callback does, so a
callback may run more than once or overlap itself — callbacks must already be
idempotent under the callback contract. Audit replay is likewise at-least-once
to the sink. SQLite has no `SKIP LOCKED` and is single-host; do not rely on
contention-free concurrent drains there.

Rolling back below this release opens the same window in reverse. If you had
moved to the split-cadence schedule, return to a single bare `swarm:relay` entry
first: on the old single lease the two entries contend again, and one of them
records `skipped_overlap` and exits non-zero on every overlapping tick. The
`contended_lanes` field also disappears from `command.relay` events.

By default `swarm:relay` must run — on a schedule, or continuously as a
[daemon](#daemon-relay) — at least as frequently as you want checkpointed
steps to advance. Do not schedule it more often than every minute to make steps
start sooner: turn on [eager dispatch](configuration.md#durable-eager-dispatch)
instead, which queues each step as its checkpoint commits on connections that
eagerly push steps and branches, and keep the relay on `everyMinute()` as the
recovery sweep there. Eager dispatch shortens step and branch latency on
connections that eagerly push them. With `sync`, `deferred`, or a failover path
that can reach either before a terminal member, relay cadence governs delivery.
Queued hierarchical join resumes also wait for the relay. The default limit is
100 rows per run; pass `--limit` to tune, or `--drain-until-empty` to clear a
backlog in a single invocation. Without the relay scheduled, durable runs stall
at the first step (with eager dispatch on, only lost pushes and relay-driven
work stall, except on `sync` and `deferred`, where every later step and branch does,
and `swarm:health --durable` reports them after twice the reservation timeout).
A scheduled relay can take a lane between a manual `--drain-until-empty` run's
batches, which skips that lane for the rest of the run and exits non-zero:
select the backlogged lane with `--type` or pause its schedule entry, and re-run
until the command exits 0.

The same `swarm:recover` loop redispatches **coordinated queue hierarchical parallel** joins (`coordination_profile = queue_hierarchical_parallel` on `swarm_durable_runs`): stale `waiting` parents with terminal branch rows release to `pending` and, in the same transaction, write an outbox row for `ResumeQueuedHierarchicalSwarm`, which the next `swarm:relay` run pushes. Branch rows are recovered the same way as durable parallel branches. A join recovery releases is delivered only by `swarm:relay` (or, for step-durable runs, by eager dispatch), so schedule the relay alongside `swarm:recover`. The loop also continues a coordinated queue run whose first parallel group was never saved; the workers before that group run again. See [Hierarchical Routing](hierarchical-routing.md#queue).

`swarm:recover` is not a cleanup task like pruning. It is the safety net for
durable runs that were checkpointed successfully but never dispatched their next
step because a worker crashed or exited at the wrong moment. For durable
parallel work, recovery also releases waiting parents whose branch rows are all
terminal, covering the crash window between a branch checkpoint and parent join
dispatch.
For durable run waits, recovery releases timed-out waits back to pending so the
next durable step can observe a timeout outcome.

**Two intentional exceptions to the outbox guarantee:**

- **Step 0 (`dispatchDurable()`)** — The very first job (advancing step 0) is
  dispatched inline, not through the outbox. The run row doesn't exist yet at
  dispatch time, so there is no FK target for an outbox row. If the worker
  crashes between the run-creation transaction committing and the queue driver
  accepting the job, `swarm:recover` picks up the stuck `pending` run and
  redispatches it on the next poll.

- **Ordinary `swarm:recover` redispatches**: Recovery pushes already-committed
  overdue work directly, including queued-hierarchical resumes with an expired
  history lease. If a push is lost, that work remains eligible for a later sweep.

A **waiting join released by recovery** is not an exception: recovery makes that
state change itself, so it commits the release and the continuation's outbox row
together, like every other join release. Its queued-hierarchical resume is pushed
by the next relay run, like normal queued-hierarchical join releases. Its
step-durable continuation is pushed after commit when eager dispatch is enabled
on a connection that eagerly pushes steps and branches (not the `sync` or
`deferred` drivers or a failover chain that can reach either; see
[Durable Eager Dispatch](configuration.md#durable-eager-dispatch)); otherwise it
also waits for the relay. A failed eager
push leaves the reserved row for the relay after the reservation timeout.

Prune-based retention is complementary to queue design, not a substitute for
it. The built-in lightweight queue mode is a good fit for normal background
jobs, but very long-running workflows may still outgrow the practical limits of
a single queued job. For those workflows, use `dispatchDurable()` instead of
stretching `queue()` beyond what one job should own.

### Recommended queue topology

Three opinionated patterns from simplest to most isolated. Choose the one that matches your deployment.

**Minimal** — single queue, suitable for development or non-durable use:

```bash
php artisan queue:work --queue=default
```

When to use: no durable execution, or a short-lived pilot where worker isolation is not yet needed.

**Durable sequential** — dedicated queue and worker pool for durable work:

```bash
# Application workers
php artisan queue:work --queue=default --timeout=60

# Durable workers — timeout must exceed swarm.durable.step_timeout + swarm.durable.job.timeout_margin_seconds (default 360s)
php artisan queue:work --queue=swarm-durable --timeout=400 --tries=3
```

Set `SWARM_DURABLE_QUEUE=swarm-durable`. The queue connection `retry_after` must exceed the worker `--timeout`; set it in `config/queue.php` for the connection your durable queue uses.

When to use: any production durable workflow. Keeps durable step jobs off the application queue so a slow AI step does not delay unrelated background work.

**Durable with parallel branches** — adds a third pool for branch jobs:

```bash
php artisan queue:work --queue=default --timeout=60
php artisan queue:work --queue=swarm-durable --timeout=400 --tries=3
php artisan queue:work --queue=swarm-branches --timeout=400 --tries=3
```

Set `SWARM_DURABLE_PARALLEL_QUEUE=swarm-branches`. Without this separation, branch jobs queue behind sequential step jobs on the same connection. On a saturated step queue, branches can never start — a deadlock that silently stalls the entire parallel group.

When to use: parallel or hierarchical durable swarms in production.

## Audit outbox

If you are responding to a page, see the
[Operator Runbook: Audit Outbox Triage](operator-runbook-audit-outbox.md).
This section is the reference; the runbook is the decision tree.

Since v0.5.0, `SWARM_AUDIT_FAILURE_POLICY` defaults to `queue` and audit
sink failures are persisted to a new `swarm_audit_outbox` table for retry
through the same `swarm:relay` schedule that handles durable dispatches.

### Migration and scheduling

On database persistence, run `php artisan migrate` to create the
`swarm_audit_outbox` table. The existing relay schedule covers all three lanes
(or split it per lane — see [Split-cadence relay schedule](#split-cadence-relay-schedule)):

```php
Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

To drain a single lane during focused recovery:

```bash
php artisan swarm:relay --type=audit    # audit only
php artisan swarm:relay --type=callback # callback delivery only
php artisan swarm:relay --type=step --type=branch    # durable only
```

On cache persistence the audit outbox is unavailable and the dispatcher
falls back to log-and-swallow automatically; no migration required.

### Callback delivery lane

When terminal workflow callbacks are enabled, the same scheduled
`swarm:relay` invocation drains their delivery records. Use
`swarm:relay --type=callback` for focused recovery. Route delivery jobs with
`swarm.callbacks.queue.connection` / `.name`. A failed dispatch or callback is
eligible again after `swarm.callbacks.retry_backoff_seconds`; only a delivery
job that acquires the current claim token consumes an attempt. A worker must
consume the configured callback queue/connection; `swarm:health` reports an
undefined configured connection as a failure when callbacks are enabled and a
note when disabled. Set
`swarm.callbacks.reservation_timeout_seconds` above queue delay plus the longest
callback execution, because an expired lease can overlap a still-running
callback.

`swarm.callbacks.enabled` stops new registration and delivery that has not
started. Existing rows still settle with their terminal run, remain as a paused
backlog, and resume after re-enablement. `swarm:health` reports counts while
disabled and warns on aged eligible work, stale pending reservations, stale
deliveries, and dead letters. `swarm:prune` removes eligible callback rows before
their expired run history and never removes a `delivering` row. A positive
`swarm.callbacks.dead_letter_retention_days` can remove dead letters sooner;
null disables age-based pruning but does not preserve a row after its run history
expires. Positive outbox readiness is cached per process; absent or transiently
unreadable schema is re-probed. Restart long-lived workers after callback schema
or table-name changes, and stop or restart them before running the callback down
migration. See
[Terminal workflow callbacks](error-handling.md#terminal-workflow-callbacks) for
the complete operating and rollback contract.

### Health checks

`swarm:health` runs two audit-outbox checks on every invocation by default:

- **Staleness** — warns on two distinct backlog signals, reported separately:
  *stale-reserved* pending rows (the relay claimed a row but died mid-flight, so
  its `reserved_at` aged past 2× the relay reservation timeout) and
  *aged-unclaimed* pending rows (the relay has never claimed them — `reserved_at`
  is `NULL` — and their `created_at` aged past
  `swarm.durable.relay.stale_warning_threshold_seconds`, default 2× the
  reservation timeout). Either warning means `swarm:relay` is not draining: the
  stale-reserved case points at a relay dying mid-cycle, the aged-unclaimed case
  at a relay that is unscheduled, misrouted, or starved before it ever claims.
- **Dead-letter count** — any non-zero count of `status='dead_letter'`
  rows. For Part 11 / regulated callers, every dead-letter row is a
  compliance signal: an audit event that was supposed to land in the sink
  but never will without operator reconciliation. The dispatcher also
  emits `Log::error` at the moment of transition so log aggregators can
  alert on it.

Use `swarm:health --audit` to run only the audit checks during incident
investigation. Both checks skip silently on the cache persistence driver.

### Retention

Dead-letter records persist indefinitely by default
(`swarm.audit.outbox.dead_letter_retention_days = null`). This is the
audit-safe default — deleting unreconciled audit evidence before the
operator reviews it erases compliance signal. High-volume installs can
opt in to a retention window:

```bash
SWARM_AUDIT_OUTBOX_DEAD_LETTER_RETENTION_DAYS=90
```

With retention set, `swarm:prune` deletes dead-letter rows whose
`last_attempted_at` is older than the configured window. Pending and
reserved rows are never pruned by this lane (the relay owns their
lifecycle). `swarm.retention.prevent_prune=true` overrides as usual.

See [Audit Evidence Contract](audit-evidence-contract.md) for the full
retry, encryption-at-rest, and signer-rotation behavior.

### Forensic triage: `swarm:audit:reconcile`

`swarm:audit:reconcile` is the operator command for inspecting and
reconciling rows that the relay has either failed or dead-lettered. It
requires the database persistence driver; on cache the command exits
non-zero with a clear error.

Four sub-modes (mutually exclusive):

```bash
# List pending and dead_letter rows (capped at --limit, default 50)
php artisan swarm:audit:reconcile
php artisan swarm:audit:reconcile --status=dead_letter --limit=200

# Inspect a single row, including unsealed payload and last_error
php artisan swarm:audit:reconcile --show=42

# Reset a dead_letter row to pending so the relay re-attempts emission.
# attempts is zeroed; last_error is preserved as forensic evidence.
php artisan swarm:audit:reconcile --requeue=42 --reason="sink restored"

# Permanently delete a dead_letter row. --reason is REQUIRED — audit
# evidence cannot be discarded without a chain-of-custody justification.
php artisan swarm:audit:reconcile --dismiss=42 --reason="duplicate of r-7"
```

Pending rows can be listed and shown but cannot be requeued or
dismissed; the relay owns their lifecycle. Both `--requeue` and
`--dismiss` prompt for confirmation; use `--force` for scripted
recovery. Every sub-mode accepts `--json` for automation. When
scripting a loop with `--json`, also pass `--force` to confirm
requeue/dismiss; without it the command exits with a `force_required`
error envelope rather than silently aborting.

Every requeue or dismiss emits a `command.audit_reconcile` audit record
carrying `action`, `target_id`, `target_category`, `target_run_id`,
`prior_attempts`, and `reason` **before** mutating the row. `--show`
emits the same category with `action=show` and no payload contents so
reads are counted in the audit chain. Dismiss emits also include a
`target_payload_digest` (sha256 hex of the stored payload bytes) so the
deleted row can be tied back to a forensic backup of the table without
unsealing. If the audit emit fails outright (for example under
`failure_policy=halt`), the row is left untouched. Under the default
`queue` policy, the reconcile record is itself enqueued for retry —
evidence is preserved in the outbox even when the sink is unavailable.

## High-volume dashboards

Swarm database tables are sized for operational throughput. List and aggregation
queries should use **run history** plus **typed durable columns** and
**satellite tables** (labels, waits, signals, progress, child runs, branches,
`swarm_durable_run_state`, `swarm_durable_node_states`).
Avoid driving dashboards from SQL filters or sorts on arbitrary JSON paths in
checkpoint side tables or the main durable row; that pattern scales poorly and
fights indexing.

**Cache-backed persistence does not participate in the durable operational query
contract** — there are no durable tables to index or join. Monitored production
deployments that rely on `swarm:recover`, `swarm:inspect`, or dashboard queries
over durable rows must use the `database` driver.

See [Operational query contract](durable-execution.md#operational-query-contract)
in `docs/durable-execution.md` for package-maintained surfaces, supported
predicates, Pulse behavior, projection patterns, and anti-patterns.

For read-heavy reporting without impacting writers, point dashboards at a
**read replica** or an **application-owned projection** fed by lifecycle events
(see the durable execution doc); the package does not ship built-in table
partitioning.

## Durable storage growth and archival

Durable execution spreads state across `swarm_durable_runs` (scheduler and lease
columns), `swarm_durable_run_state` (route plan and run-level failure / retry
policy), `swarm_durable_node_states` (per-node snapshots), and existing side
tables for branches, waits, signals, and node outputs. **Prune expired history**
on a schedule so terminal rows and their companion durable tables are reclaimed;
`swarm:prune` already targets these roles in bounded batches.

For regulated or long-retention environments, **pruning is not an audit archive**:
export terminal history, context, artifacts, and any durable side rows you need
for compliance before TTL expiry, or stream lifecycle events into an
append-only application store.

**Partitioning** (for example by time or tenant) is not built into the package.
If a single logical table outgrows comfortable maintenance windows after pruning
and archival, plan an application-specific partitioning or archival tier before
expecting database-native partitioning alone to solve throughput.

When you add **application-owned** covering indexes on swarm tables in very large
databases, prefer your engine’s **online / concurrent** index build options (for
example PostgreSQL `CREATE INDEX CONCURRENTLY` or MySQL/InnoDB online DDL) and run
them in a controlled window; package migrations use standard Laravel index
creation and may take stronger locks on huge tables than a hand-tuned rollout.

## Release Checklist

Before cutting a release tag, work through the checklist in [CONTRIBUTING.md § Release Discipline](../CONTRIBUTING.md#release-discipline).

## Production Checklist

For production database persistence:

- schedule `swarm:prune`
- schedule `swarm:relay` (required for durable execution, queued audit retry,
  and enabled terminal workflow callbacks; one schedule drains all three lanes)
- schedule `swarm:recover` when using durable execution
- treat pruning, relay, and recovery as required operating discipline for
  database-backed durable workflows, not optional cleanup
- use a dedicated queue for durable workflows that should not compete with
  ordinary application jobs
- set the queue worker timeout above the longest expected provider call for one
  step, and at or above the durable job timeout (`swarm.durable.step_timeout` +
  `swarm.durable.job.timeout_margin_seconds`)
- set the queue connection `retry_after` above the worker timeout and above
  `swarm.durable.step_timeout` (and therefore above the durable advance job
  timeout, which adds the configured margin on top of the step window)
- tune durable advance job retries with `swarm.durable.job.tries` and
  `swarm.durable.job.backoff_seconds` (`SWARM_DURABLE_JOB_TRIES`,
  `SWARM_DURABLE_JOB_BACKOFF_SECONDS`) so transient failures do not fall back to
  queue-worker defaults silently
- keep retention windows short for high-volume or sensitive workflows
- disable automatic artifact capture for cost-sensitive or regulated workflows
  unless step-output artifacts are required for inspection
- monitor run count, step count, artifact count, table growth, and run latency
  after launch

For a conservative enterprise pilot, start with one sequential durable workflow
using lower-sensitivity data, a dedicated queue, short retention, and
conservative capture settings. Hierarchical durable workflows are supported, but
they introduce coordinator prompts, route plans, and intermediate node outputs
as runtime state. Do not begin with broad rollout across document-heavy or
approval-critical workflows until storage growth, recovery behavior, and
operator procedures have been proven in production-like use.

## CI monitoring and release proof

Laravel Swarm ships two scheduled GitHub Actions workflows with different
failure policies. The moving-development nightly is a hard pull-request and
pre-tag proof. The daily mutation workflow is informational: it gates no pull
request, and a low score does not fail it. A run that ends without a score does
fail. The maintainer reviews both weekly as part of
release-readiness and again before tagging any release.

### Nightly Laravel 13.x moving branch

`.github/workflows/nightly.yml`

- **Purpose.** Canary against the exact official branch head of
  `laravel/framework:13.x-dev`, with the latest stable `laravel/ai` 1.x
  release. Surfaces breaking framework changes before a tagged Laravel release
  reaches the package's supported version matrix. Laravel AI's unreleased 1.x
  branch is not tested, so a `laravel/ai` change first shows up on the
  stable-latest lanes once it is tagged.
- **What it runs.** `composer test:ci` (the Unit, Feature, and Installer suites
  across four concurrent ParaTest workers, with a fresh worker for every
  parallel test-file assignment, followed by the database-heavy `ci-serial`
  provider-tool group in a fresh non-parallel Pest process),
  `composer test:process-concurrency:ci`,
  `composer analyse`, `composer test:compliance`, and `composer lint` on PHP
  8.5 against the moving dependency set.
- **Trigger.** Every pull request, daily at 06:17 UTC, and on
  `workflow_dispatch`. Pull requests prove the candidate before merge. After
  an authorized release-branch merge, run it once against `main`; that
  successful post-main run is required before tagging.
- **Owner and cadence of review.** The maintainer reviews failures weekly
  during release-readiness, and rechecks before cutting a release.
- **What to do when it fails.** A pull-request failure blocks merge; a
  post-main failure blocks tagging. Open the failing run and read the output
  from the failed test, analysis, compliance, or lint gate. Re-run once when
  the evidence points to transient network or package-source failure. If the
  failure reproduces, file an issue tagged `laravel-canary` with the pinned
  Laravel commit and resolved Laravel AI release, the failing gate, and the
  affected package code, then keep the release gate closed until the
  incompatibility or workflow defect is resolved.

  Per-file worker startup is intentionally slower than persistent workers. It
  prevents suite growth or file-order changes from carrying accumulated process
  state into a later test file, so maintainers should treat a proposal to raise
  `--max-batch-size` as a reliability change that requires fresh no-coverage and
  Xdebug proof on the complete current suite. The hosted `ci-serial` exclusion
  is equally deliberate: exact P8 runs isolated exit 139 to
  `ProviderToolPreservationTest` inside fresh ParaTest workers across four
  Xdebug rows and the coverage-disabled moving-development row, without proving
  a PHP, framework, database, or coverage-driver root cause. `composer test:ci`
  and `composer test:coverage:ci` therefore exclude only that named group from
  ParaTest and require it to pass immediately afterward in a fresh serial
  process with a bounded 512 MB PHP memory limit. The coverage percentage uses
  the complete source filter and the
  parallel non-`ci-serial` execution data; serial verification is not merged
  into that report. Do not remove either half or lower the 80% floor.

#### Coverage memory

PHPUnit's coverage data lists every test that executed each line. Pest merges
those lists from all workers, writes them to a file and loads the file back for
the `--min` check while still holding the first copy, so the gate's memory grew
with the number of tests rather than with the source. `composer test:coverage:ci`
sets `SWARM_COVERAGE_COMPACT=1`, which turns on
`tests/Support/Coverage/CompactCoverageExtension.php`: each worker reduces a
line's list to one entry before writing its coverage file.
Covered, uncovered and non-executable lines stay distinct, so the percentage and
the 80% floor are unaffected.

- **Leave it off** for anything that needs to know which test covered a line:
  mutation testing, an HTML report, or `composer test:coverage`.
- **It uses php-code-coverage classes marked `@internal`**, so a PHPUnit update
  can break it. Pest's parallel run then exits 1 after reporting every test as
  passed, with no message. Remove the `<extensions>` block from `phpunit.xml` and
  run the command again to confirm that the extension is the cause.

### Daily Pest mutation

`.github/workflows/mutation.yml`

- **Purpose.** Tracks test-quality trend over time by mutating covered source
  and verifying the affected tests fail. Surfaces test gaps that line coverage
  alone hides. Replaced Infection in v0.3.5.
- **What it runs.** `composer test:mutation`, which invokes
  `vendor/bin/pest --mutate --coverage --parallel --covered-only` on PHP 8.5
  with Xdebug, the same hosted coverage driver as the ordinary coverage gate.
  Wall time is hours, not minutes, which is why it runs daily on a schedule
  rather than per PR.
- **Trigger.** Daily at 07:17 UTC and on `workflow_dispatch`. Timeout is 240
  minutes so the slower Xdebug-backed baseline can finish and report a usable
  score instead of being cancelled at the former two-hour ceiling.
- **Owner and cadence of review.** The maintainer reviews the mutation score
  trend weekly during release-readiness. There is no per-PR signal to react
  to.
- **What to do when it fails.** Two failure modes:
  - **Job error** (composer install, failing tests, timeout, infrastructure).
    The run shows as failed and has no score. Pest runs the covering tests
    before it mutates anything, so one failing test ends the run. Fix the test,
    or re-run manually for an infrastructure error. If it persists, treat it as
    a workflow bug.
  - **Surviving mutants reported.** Open the run output and read the surviving
    mutations. For each, decide whether the gap warrants a new test case, an
    assertion strengthening, or an explicit ignore comment. Do not chase a
    perfect score; the goal is a stable or rising trend.

### Raising the Pest mutate `--min` floor

The mutation workflow does not enforce a minimum mutation score today. Adding
`--min=<score>` to `composer test:mutation` would turn surviving-mutant counts
into a hard failure.

Raise the floor only after the baseline is stable. The criteria:

- The unfloored mutation score has held at or above the candidate floor for
  **four consecutive weekly reviews**.
- No recent surviving mutant reflects an intentional test gap that the
  maintainer is unwilling to close.
- The candidate floor is set **at least five points below the current stable
  score** so a single new uncovered branch does not immediately turn the
  workflow red.

When those hold, set `--min=<floor>` in the `test:mutation` composer script
and note the change in `CHANGELOG.md` under the release that adopts it.
Keep the job in its own scheduled workflow for one additional release after
introducing a floor, so a regression surfaces as a red badge rather than a
blocked merge. Do not add `continue-on-error`: it turns that badge green.
Promote to a blocking job only after the floor has held through a full release
cycle.
