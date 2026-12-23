# Persistence And History

For native provider activity, capture, storage, replay and attempt semantics, see
[provider-tool events](provider-tool-events.md).

For final and per-step sources, capture rules, and migration requirements, see [citation evidence](citations.md).

For bounded native response fields on completed steps, capture-shaped storage,
and schema/rollback requirements, see [native step results](native-step-results.md).


Laravel Swarm can persist three kinds of run data:

- context
- artifacts
- run history
- stream replay events

This gives you a consistent way to inspect what happened during a swarm run
after it finishes.

## Operational Records Versus Compliance Archives

Database persistence tables are **mutable operational records**. Rows expire by
TTL, can be updated during execution, and are removed when `swarm:prune` runs;
they are **not** an immutable audit trail by default. For regulated retention or
append-only evidence, mirror what you need using Laravel Swarm lifecycle events,
your own persistence layer, or archival pipelines (for example object storage
with legal hold, SIEM export, or organization-managed audit databases).

## What Gets Stored

Persisted context includes the task input, structured data, metadata, and
artifacts attached to the run.

Persisted run history includes the swarm class, topology, status, steps,
output, usage, and completion metadata.

Usage reports in individual steps/checkpoints retain the original provider keys
and values. Run aggregates use native `input_tokens`/`output_tokens` or historical
`prompt_tokens`/`completion_tokens` without renaming one into the other. Each
optional category remains `null` when any contributing report leaves it unknown;
numeric zero remains zero. Mixed or unclassifiable accounting exposes all seven
supported counter keys as null. This affects accounting availability, not workflow
completion or persisted outputs. See the exact
[usage and upgrade rules](../UPGRADING.md#usage-accounting-and-stored-evidence).

Persisted stream replay events are opt-in. When enabled, Laravel Swarm stores
the exact typed events yielded by `stream()` so the same progress timeline can
be played back later by run ID.

With database-backed history, completed steps are stored in the normalized
`swarm_run_steps` table and assembled back into the same `steps` array returned
by `SwarmHistory`, `RunHistoryStore::find()`, and console commands. Legacy rows
that still have inline `steps` JSON remain readable.

When output capture is enabled, Laravel Swarm also creates an automatic
`agent_output` artifact for each completed agent step. That output can appear in
several places: the step history, the final history output, the run context's
artifact list, and the artifact repository table or cache entry. This
duplication is intentional so each inspection surface is useful on its own, but
teams with sensitive prompts or outputs should review capture and database
sealing settings below before persisting customer or regulated data.

Run history also includes timing fields for inspection and duration
calculations:

- `started_at`
- `finished_at`
- `updated_at`

Durable runs continue to write to the same run history surface. That means
inspection commands and `SwarmHistory` still work even when execution is
checkpointed across many jobs.

## Inspecting Run History In Application Code

Use the `SwarmHistory` facade or service when you want to query persisted runs:

```php
use App\Ai\Swarms\ArticlePipeline;
use BuiltByBerry\LaravelSwarm\Facades\SwarmHistory;

$run = SwarmHistory::find($runId);

$latest = SwarmHistory::latest();

$completed = SwarmHistory::forSwarm(ArticlePipeline::class)
    ->withStatus('completed')
    ->limit(10)
    ->get();
```

## Replaying Stream Events

For execution-oriented streaming guidance (event types, topology constraints,
failures, and timeouts), see [Streaming](streaming.md).

`stream()` responses are replayable in memory after they complete, matching
Laravel AI's stream response behavior. Persisted replay is separate and is
stored only when enabled globally or on a specific stream response:

```php
return ArticlePipeline::make()
    ->stream(['topic' => 'Laravel queues'])
    ->storeForReplay();
```

Replay stored events later through `SwarmHistory`:

```php
return SwarmHistory::replay($runId);
```

`SwarmHistory::replay($runId)` returns a lazy stream response. Database-backed
replay reads events in stored order as the response is iterated instead of
loading the full event set up front. If the original stream failed, replay
emits the stored events through `swarm_stream_error` and completes without
re-throwing the original exception.

Persisted replay keeps the same typed stream timeline Laravel Swarm emitted,
including final-agent non-text events such as `swarm_text_end`,
`swarm_reasoning_delta`, `swarm_reasoning_end`, `swarm_tool_call`,
`swarm_tool_result`, and the tool-input events (`swarm_tool_input_start`,
`swarm_tool_input_delta`, `swarm_tool_input_error`).
For upstream streamed final-agent events, persisted typed replay preserves the
upstream event IDs and timestamps so replay records keep source provenance.
When output capture is disabled, output-bearing fields in text/reasoning/tool
event payloads are redacted in both live and replayed streams. For function-tool
payloads, redaction preserves argument/result keys while replacing values with
`[redacted]`. Streamed tool-input fragments are raw arguments text, so redaction
withholds them whole (`null`, `payload_status` `redacted`). [Provider-tool data](provider-tool-events.md#capture-and-bounds)
withholds arbitrary keys and values together, with explicit `redacted` availability.

## Application Run Inspector

Most production UIs need more than a history query. A useful run detail page
usually combines:

- run history for status, output, steps, usage, timing, and failure details
- context for the current or terminal run snapshot
- artifacts for stored step outputs and explicit application artifacts
- durable state when the run came from `dispatchDurable()`
- a short-lived pending record for queued runs that have not started yet

`SwarmHistory` remains the stable history surface for every execution mode. For
durable runs, database-backed persistence also exposes a durable runtime record
with operational state such as route progress, node state, leases, attempts,
operator controls, recovery markers, and failure metadata. Use that runtime
record as an additional inspection surface for active and terminal durable runs.
Durable labels, details, waits, signals, progress records, child swarm lineage,
`swarm_durable_run_state` (route plan and run-level failure / retry policy), and
`swarm_durable_node_states` (per-node execution snapshots) live in companion
runtime tables so dashboards can filter and inspect runs without parsing
prompts or route plans on the hot durable row.

```php
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;

$runtime = app(DurableRunStore::class)->find($runId);
```

During execution, writes to this operational surface are coordinated by
`DurableSwarmManager` and its internal collaborators (not ad-hoc writes from
application code). For how those pieces fit together, see
[Durable Runtime Architecture](durable-runtime-architecture.md).

This durable operational state is only available with database-backed durable
execution. Cache-backed persistence keeps recent history visibility, but it does
not provide the durable runtime table or durable leases.

Laravel Swarm intentionally keeps those stores focused instead of shipping a
package-owned dashboard API. Compose them in application code into the stable
JSON shape your UI needs.

See [Run Inspector](../examples/run-inspector/README.md) for a controller and
service example.

## Inspecting Run History In The Console

Laravel Swarm also includes read-only inspection commands:

```bash
php artisan swarm:status
php artisan swarm:status --run-id=<run-id>
php artisan swarm:history --swarm="App\\Ai\\Swarms\\ArticlePipeline" --status=completed --limit=10
php artisan swarm:inspect <run-id> --json
php artisan swarm:progress <run-id>
```

Use `swarm:status` for a quick current view. Use `swarm:history` when you
want filtered history. Use `swarm:inspect` and `swarm:progress` for durable
operator state.

## Choosing A Persistence Driver

Laravel Swarm supports both cache-backed and database-backed persistence.

Set the global persistence driver in `config/swarm.php`:

```php
'persistence' => [
    'driver' => 'database', // or 'cache'
    /*
     * When the global driver or a per-store override is `database`, this
     * defaults to true: sensitive string columns are sealed with Laravel's
     * encrypter (APP_KEY). See "Encryption at rest" under Privacy And Data Capture.
     */
    'encrypt_at_rest' => true, // or false / env('SWARM_ENCRYPT_AT_REST')
],
```

Individual stores can override the global driver if needed:

```php
'history' => [
    'driver' => 'database',
],
'artifacts' => [
    'driver' => 'cache',
],
'streaming' => [
    'replay' => [
        'enabled' => false,
        'driver' => 'database',
        'failure_policy' => 'fail', // or 'continue'
    ],
],
```

Per-store drivers should only be set when you intentionally want an override.
If you published `config/swarm.php` from an older package version, verify that
the `context`, `artifacts`, `history`, and `streaming.replay` driver values are not hardcoded to
`cache`, or they will override `swarm.persistence.driver`.

When `streaming.replay.failure_policy` is `continue`, live streaming continues
after a replay write failure, but any replay events already written for that run
are discarded so `SwarmHistory::replay($runId)` cannot return a partial stream.

### Cache

The cache driver is lightweight and works well when you want recent run
visibility without durable storage. It respects the configured TTL values.

> **Note:** If a process is killed mid-run, a stale `running` entry may remain
> visible in cache-backed history until the underlying record expires. Use the
> database driver when inspection accuracy matters.

### Database

The database driver is the better choice when you want durable inspection data.
It stores run data in package-managed tables and preserves the same read shape
as the cache-backed stores.

The package migrations are loaded automatically. Run `php artisan migrate` to
create the swarm tables if you have not already done so.

Database-backed history does not have the stale-index behavior described above.
It is usually the better fit for production inspection and auditability.

For queued runs, the database-backed history store uses lease-based ownership
to guard against duplicate queue deliveries replaying the same swarm work while
another worker still owns the run.

Coordinated **queue hierarchical parallel** (`multi_worker`) uses the same lease
fields while the primary history row is `waiting` and sets metadata
`queue_hierarchical_waiting_parallel` until branches join; continuation uses
`acquireQueuedRunContinuationLease` before `ResumeQueuedHierarchicalSwarm` runs.
That lease is taken only while the run's durable coordination row is `pending`,
that is, released to its join, or not yet past its first parallel group (then only
once that row's own lease has expired); any other delivery is a stray or a duplicate and
does nothing. See the
[troubleshooting checklist](hierarchical-routing.md#troubleshooting-stuck-coordinated-queue-runs).

Durable execution also requires the database driver. Durable runtime state is
stored separately from run history, but the public inspection surface remains
the same history, context, and artifact records.

Recoverable native `UserMessage` input uses the dedicated
`swarm.tables.native_inputs` operational table (default `swarm_native_inputs`).
Jobs and contexts carry only its opaque reference; prompt text, attachment
locators, recipient bindings, and invocation options live in the sealed payload.
This operational storage is required independently of capture settings.

Database TTL is prune-based retention. Expired rows remain queryable until you
run the prune command described in [Maintenance](maintenance.md).

### Encryption at rest (database persistence)

When `swarm.persistence.driver` or any per-store driver override is `database`,
`swarm.persistence.encrypt_at_rest` defaults to **true**. Laravel Swarm then
seals selected sensitive **string** columns written by database-backed stores
(for example persisted context `input`, run history final `output` and per-step
agent I/O, durable branch input and output, hierarchical node outputs, child
durable run outputs plus top-level `input` inside stored `context_payload` JSON, and
the whole context kept in `recovery_input` for a child that has to be recovered)
using Laravel’s encrypter and your application `APP_KEY`—the same family of
primitive as encrypted Eloquent casts. Stored values are prefixed (`sw0:`) so
older plaintext rows remain readable. In `recovery_input` that prefix follows a
`v1:retained:` marker.

Native operational envelopes are stricter: `swarm_native_inputs.payload` must be
`sw0:` sealed and is rejected if plaintext or undecryptable. This prevents a
recoverable worker from treating legacy plaintext as authorized attachment state.

Queued `InvokeSwarm` and `BroadcastSwarm` commands are a separate inventory.
They are always encrypted with `APP_KEY` in the queue backend and `failed_jobs`,
regardless of the persistence driver or `swarm.persistence.encrypt_at_rest`.
Laravel can read them with keys in `APP_PREVIOUS_KEYS`. Durable, resume,
compaction, and callback jobs carry only identifiers and are not encrypted by
this boundary. Failed-job retention uses `queue:prune-failed`, `queue:forget`,
or `queue:flush`, not `swarm:prune`.

Set `SWARM_ENCRYPT_AT_REST=false` only when you intentionally rely on
database- or infrastructure-level encryption instead of application-layer
sealing. Rotating `APP_KEY` without a re-encryption plan leaves existing sealed
rows unreadable; treat key rotation like any other encrypted-at-rest data.
See [APP_KEY Rotation](app-key-rotation.md) for the full runbook, including
the asymmetry between operational rows and audit evidence.

This feature does **not** replace transparent database encryption (TDE),
volume encryption, or an immutable compliance archive. It reduces exposure if
the database files or backups leak without the application key.

When encryption at rest is enabled, `RunHistoryStore::findMatching` skips SQL
JSON-path prefilters on persisted context (ciphertext is not equality-stable in
SQL). PHP-side `PersistedRunContextMatcher` filtering still applies after rows
are loaded.

While a run is still `running`, Laravel Swarm keeps the run coherent across
history, context, and artifact storage. Active database-backed runs are not
partially pruned out of one store while they are still in flight.

Laravel Swarm always loads its package migrations through the service provider.
The default swarm tables are created during normal application migrations even
when your current persistence driver is `cache`. This keeps local and
production migration behavior predictable. If you do not want the default table
names, publish the migrations and update them to match `swarm.tables.*`.

The native-input table is pruned with its execution deadline. Cleanup removes
only Swarm-promoted files; application-owned files are never deleted, and a row
is retained when any owned-file deletion fails so the locator can be retried.

## Privacy And Data Capture

Swarm prompts and outputs often contain customer text, documents, or other
sensitive data. Shipped defaults are **conservative**: `swarm.capture.inputs`,
`outputs`, `artifacts`, and `active_context` default to **false** in
`config/swarm.php`, so full prompts, agent outputs, automatic step artifacts, and
rich active context snapshots are **not** persisted or emitted in capture-shaped
fields unless you opt in. That reduces accidental PII in history, context, and
events when you turn on database persistence.

**Opt in** when you want full inspection data (for example internal tooling or
non-production environments):

```php
'capture' => [
    'inputs' => true,
    'outputs' => true,
    'artifacts' => true,
    'active_context' => true,
],
```

Or with environment variables:

```bash
SWARM_CAPTURE_INPUTS=true
SWARM_CAPTURE_OUTPUTS=true
SWARM_CAPTURE_ARTIFACTS=true
SWARM_CAPTURE_ACTIVE_CONTEXT=true
```

When input capture is disabled, event payloads and persisted step history keep
their normal shape but replace captured input fields with `[redacted]`.
Persisted run history also stores a redacted context snapshot, including the
context `input` field and structured task data.

When output capture is disabled, event payloads and persisted step history keep
their normal shape but replace captured output fields with `[redacted]`.
Laravel Swarm also skips automatic `agent_output` artifact persistence and
redacts terminal context output fields such as `last_output`. For hierarchical
runs, terminal history redaction also covers hierarchical node outputs and the
durable route cursor snapshot.

When artifact capture is disabled, Laravel Swarm keeps captured input and output
text according to the input/output capture settings, but skips automatic
`agent_output` artifact persistence and omits artifact payloads from lifecycle
events and persisted context snapshots.

Capture settings do not change agent handoff behavior and do not change the
`SwarmResponse` returned to the current PHP process. They control what Laravel
Swarm emits and persists for later inspection.

`active_context` controls the runtime context store used while a swarm is in
flight. When it is `false`, synchronous and streamed swarms store a redacted
runtime context snapshot instead of raw task state.

**Queued (`queue()`) and durable (`dispatchDurable()`) execution require raw
active runtime context** so workers can continue or recover the run. With the
shipped default `active_context` **false**, those modes **fail before dispatch**
with a clear configuration error. Set `swarm.capture.active_context` to `true`
(or `SWARM_CAPTURE_ACTIVE_CONTEXT=true`) for any app that uses queued or durable
swarms; you can still leave `inputs`, `outputs`, and `artifacts` capture disabled
if you want redacted history while keeping worker-safe runtime context.

A durable child swarm's input is also kept until the child finishes, so recovery can
start a child whose worker died first. That copy needs `active_context` and has its
own setting, `swarm.durable.child_swarms.retain_input` (on by default); turn it off to
keep no copy. See
[Durable child swarms](durable-child-swarms.md#a-worker-that-dies-before-starting-the-child).

This setting is not encryption and it is not a replay mechanism.
Use input/output/artifact capture settings to control terminal history, stream
replay, and event capture.

When either input or output capture is disabled, failed run history keeps the
original exception class but stores `[redacted]` as the exception message.
`SwarmFailed` events receive the same redacted exception message and expose the
original exception class on `exceptionClass`. The exception thrown back to the
caller remains the original exception so application control flow and logs
outside Laravel Swarm are not altered.

Queued and durable execution keep raw context in the runtime context store while
a run is active because workers need that state to continue the workflow. When a
run reaches a terminal state, Laravel Swarm overwrites that context store entry
with a redacted snapshot when capture is disabled.

Durable hierarchical runs also keep route plans, route cursors, neutral node
state, durable branch state, and per-node outputs in durable runtime storage
while the run is active. Active route plans can contain worker prompts because
recovery needs the raw route. Laravel Swarm replaces terminal route plans with
an inspection-safe projection after completion, failure, or cancellation, and
deletes durable node-output rows.

Durable parallel parents may be `waiting` while branch jobs own independent
leases. Treat `waiting` as active operational state for retention and
inspection. Recovery can release a waiting parent to its join step after every
branch row is terminal, and operator pause, resume, and cancel commands are
handled at that branch boundary.

Capture flags cover captured inputs, captured outputs, automatic artifacts,
terminal context snapshots, durable runtime failure metadata, persisted failure
messages, and failure event messages. They do not redact active route plans or
developer-supplied metadata. Treat metadata as operational data only and do not
put secrets, raw prompts, or provider payloads in it.

To enforce a hard limit on metadata size, set `SWARM_MAX_METADATA_BYTES` (`swarm.limits.max_metadata_bytes`).

## Payload Limits

Laravel Swarm can reject or truncate large payloads before they are written to
persisted context, history, artifacts, or lifecycle events:

```php
'limits' => [
    'max_input_bytes' => 100_000,
    'max_output_bytes' => 250_000,
    'overflow' => 'fail', // or 'truncate'
],
```

Input limits are checked before `prompt()`, `queue()`, `stream()`, or
`dispatchDurable()` starts execution. Queued and durable dispatches, and
explicit `RunContext` values in any execution mode, check the serialized runtime
context payload so large data, metadata, or artifacts cannot bypass the
configured input limit.

Input limits always fail before execution when the configured size is exceeded.
Laravel Swarm does not truncate task input or runtime context before handing it
to agents.

Output limits apply to captured output surfaces, including run history output,
step output, lifecycle event payloads, and persisted stream replay event
payloads. If output capture is disabled, output limit checks do not run because
Laravel Swarm persists and emits `[redacted]` instead of the provider output.

The default limit values are `null`, which keeps existing behavior. When a
limit is configured, the default output overflow strategy is `fail`.
Truncation is opt-in for captured output only and adds metadata such as
`output_truncated`, `output_original_bytes`, and `output_stored_bytes` to the
persisted step or completion record.

When overflow strategy is `fail` during streaming, Laravel Swarm can emit
earlier deltas before the oversized terminal payload is detected. In that case,
the stream fails and terminal events after the failure point are not emitted or
persisted for replay.

Payload limits are storage and event guardrails. They do not hard-cancel an
in-flight provider request, limit third-party SDK buffering, or cap the
temporary PHP memory used while an agent response is being produced.

## Production Cost And Privacy Tradeoffs

Database-backed history stores completed steps in a normalized table instead of
rewriting one growing JSON document on every step. That reduces write
amplification, but it does not make persistence free. A completed step can still
write run history, the active context snapshot, and automatic artifacts.

The package defaults already minimize persisted prompts and outputs. For
cost-sensitive or regulated production, keep `inputs`, `outputs`, and `artifacts`
off unless you explicitly need them for support or analytics. When you need
step output in history without persisting full prompts, a common pattern is
outputs on, inputs off, artifacts off—still tune to your data classification.

Any application using **`queue()` or `dispatchDurable()`** must set
`active_context` **true** regardless of the other capture flags.

```php
'capture' => [
    'inputs' => false,
    'outputs' => true,
    'artifacts' => false,
    'active_context' => true, // required for queue() and dispatchDurable()
],
```

Queued and durable execution persist active runtime context by design so workers
can continue or recover a run. Terminal redaction can overwrite the context
snapshot after completion, but it does not mean raw active runtime state was
never stored while the run was in flight.

Payload limits protect persisted history, context, artifacts, and lifecycle
event payloads. They are not provider memory limits, token generation limits, or
third-party SDK buffering controls.

## Custom Table Names

If you change `swarm.tables.*`, Laravel Swarm will use those table names at
runtime.

Database history uses both `swarm.tables.history` and
`swarm.tables.history_steps`. If you customize the history table name, customize
the normalized step table name as well.

`swarm.tables.native_inputs` must also match the native-input migration. Deploy
that additive table and the `swarm_contexts.native_input_ref` column before
enabling native admissions on any worker.

If you publish the package migrations, update the table names there as well so
your schema matches your runtime configuration.

Most applications can use the package persistence defaults without customizing
the storage contracts directly. If you use queued or durable swarms, enable
`active_context` in config or environment variables so dispatch is permitted.
