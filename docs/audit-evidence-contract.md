# Audit Evidence Contract

Laravel Swarm emits structured audit evidence records from the swarm runtime,
operator commands, durable wait/signal flows, and webhook idempotency paths.
Evidence is routed through the `SwarmAuditSink` contract, which defaults to a
no-op implementation. Applications bind a custom sink to route evidence into an
append-only store, queue listener, SIEM export, or object-storage archive.

## Quick Setup

Run the targeted installer to scaffold the audit pipeline wiring:

```bash
php artisan swarm:install:audit
```

`swarm:install:audit` is also dispatched automatically by the broader
[`swarm:install`](./getting-started.md) entry point — if you are setting
up the package for the first time, start there and let it offer the audit
wiring as one step in the full install. Use the targeted command
directly when you are adding the audit sink to an application that
already has Laravel Swarm installed.

The command writes a `SwarmAuditSink` binding into your
`app/Providers/AppServiceProvider::register()` behind clearly marked sentinel
comments (re-runs are no-ops), prints the current
`SWARM_AUDIT_FAILURE_POLICY` and `SWARM_CAPTURE_*` flags with one-line
explainers so you can see what is being recorded, confirms the
`swarm_audit_outbox` table is present on the database persistence driver, and
cross-links to `swarm:audit:status`, `swarm:audit:reconcile`, and
`swarm:trace` for verification.

Flags:

- `--sink=readable|noop|custom` — pick the sink shape to bind. `readable` is
  log-channel-backed (great for dev/staging; production should ship a bounded
  backend); `noop` makes the silent-default binding explicit; `custom` emits
  a TODO marker pointing at where you will plug your own sink in.
- `--with-signer`, `--with-actor-resolver`, `--with-capture-policy` —
  scaffold optional `SwarmAuditSigner`, `ActorResolver`, and `CapturePolicy`
  stub bindings for regulated deployments.

### Non-interactive defaults

Under `--no-interaction`, the installer chooses safe-but-explicit defaults
rather than the friendly interactive defaults. This avoids "the installer
succeeded" footguns in CI/IaC provisioning:

- `--sink` defaults to `custom` (TODO marker, no working sink) instead of
  `readable`. Silent log-routing of audit evidence in CI is the wrong
  default; the installer forces the operator to make a deliberate choice.
- `--with-signer`, `--with-actor-resolver`, `--with-capture-policy` all
  default to `false`. Pass them explicitly to scaffold the optional
  extension stubs.

For unattended provisioning, pass the desired sink explicitly:

```bash
php artisan swarm:install:audit --no-interaction --sink=readable
```

The sections below cover the contract surface that this command wires up.

## Operational Storage vs Audit Evidence

Swarm database tables are **operational workflow storage** — they use TTL-based
retention and can be pruned. They are not an immutable compliance archive.
Audit evidence is a separate concern:

- **Operational tables** store run state, steps, context, and durable cursors.
  They are queryable until pruned and support the runtime.
- **Audit evidence** captures what happened and when in a stable, append-only
  payload stream. Evidence is owned and retained by the application.

True immutability, legal hold, retention lock, and chain-of-custody controls
are application or infrastructure responsibilities. The Swarm audit evidence
contract provides the raw material for building those systems.

## Enabling and Configuring the Sink

Bind your implementation in your service provider before the swarm runtime
is exercised:

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;

$this->app->bind(SwarmAuditSink::class, MyAppAuditSink::class);
```

The contract is a single `emit(string $category, array $payload): void` method.
Every emitted payload includes `schema_version`, `category`, and `occurred_at`
merged in automatically by `SwarmAuditDispatcher`.

### Failure Policy

Sink exceptions are routed through a `SinkFailureHandler` (see [Sink Failure
Handler](#sink-failure-handler) below). The default handler reads
`swarm.audit.failure_policy` (`SWARM_AUDIT_FAILURE_POLICY`):

| Policy        | Behavior                                                                                                                       |
|---------------|--------------------------------------------------------------------------------------------------------------------------------|
| `swallow`     | Silently discard the exception.                                                                                                |
| `log`         | Record the exception via the application logger, then continue.                                                                |
| `queue`       | Persist the failed record to the audit outbox for retry via `swarm:relay --type=audit` (default since v0.5.0).                 |
| `dead_letter` | Persist the failed record directly to the `dead_letter` status (no retry).                                                     |
| `halt`        | Log the exception, then throw `AuditSinkHaltedException` to fail the run.                                                      |

`swallow`, `log`, `queue`, and `dead_letter` keep swarm execution isolated
from audit-write failures. `halt` is opt-in for regulated workloads that
must not continue when evidence cannot be emitted.

When a sink, signer, or outbox operation throws, the failure handler logs the
exception. Provider, driver, and tool exception messages can carry prompt
fragments or PII, so the **free-text message is gated through the capture
authority** while the exception **class is always logged**. By default
(`swarm.audit.redact_exception_messages` = `true`,
`SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES`), the message is logged as `[redacted]`
unless capture already permits failure free-text (`swarm.capture.inputs` and
`swarm.capture.outputs` both enabled). Set
`SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES=false` to always log the raw message
regardless of capture. The same rule covers the audit relay: when
`swarm:relay --type=audit` dead-letters a record because the sink threw, the
log entry's `last_error` is `[redacted]` with a `class` key, and `report()`
receives a `SwarmException` naming the class instead of the original. The
sealed `last_error` column keeps the full message; read it with
`swarm:audit:reconcile --show=<id>`. See [Redaction and Capture
Alignment](#redaction-and-capture-alignment) below.

## Audit Outbox

When `failure_policy` is `queue` or `dead_letter` (the v0.5 default is
`queue`), failed evidence records are persisted to the `swarm_audit_outbox`
table. The `swarm:relay --type=audit` lane (or bare `swarm:relay`, which
drains the durable, audit, and callback lanes) re-emits pending records through the
bound sink. The retry contract:

- `pending` records are re-attempted up to
  `swarm.audit.outbox.max_attempts` (default 5).
- Each transient failure increments `attempts`, persists the truncated
  exception message to `last_error`, and releases the reservation so the
  row is re-claimable after the reservation timeout
  (`swarm.durable.relay.reservation_timeout_seconds`, shared with the
  durable lane).
- When `attempts` reaches `max_attempts`, the row transitions to
  `dead_letter` status. The package emits `Log::error` at the moment of
  transition with `category`, `run_id`, `attempts`, and `last_error` so
  monitoring stacks can alert on undelivered audit evidence.
- The exception: a row whose sealed `payload` cannot be decrypted (for example
  after `APP_KEY` changed) moves to `dead_letter` on its first attempt with
  `last_error` `decrypt_failed`, whatever `max_attempts` or
  `decrypt_failure_policy` is. It is never sent to the sink, and its payload is
  left unchanged. See [APP_KEY Rotation](app-key-rotation.md#audit-outbox-rows).
- On cache persistence, the audit outbox is unavailable and the dispatcher
  degrades to log-and-swallow with a warning log. No data loss is silent.

### Encryption at rest

The `payload` and `last_error` columns are sealed via the same
`SwarmPersistenceCipher` flow used by other database-backed persistence
stores when `swarm.persistence.encrypt_at_rest` is enabled (the default
when any database driver is active). Drained records are unsealed before
re-emission so sinks observe the original payload regardless of storage
encryption.

### Retention

Dead-letter rows are preserved indefinitely by default
(`swarm.audit.outbox.dead_letter_retention_days = null`). Regulated callers
should treat dead-lettered records as compliance evidence (an audit event
that was supposed to land in the sink but never will) and reconcile them
explicitly before pruning. Operators with high-volume retention obligations
can opt in to automatic pruning via `swarm:prune` by setting
`SWARM_AUDIT_OUTBOX_DEAD_LETTER_RETENTION_DAYS` to a positive integer N;
the prune lane then deletes dead-letter rows where `last_attempted_at` is
older than N days. Pending and reserved rows are never pruned by this lane.

### Signer rotation

`SwarmAuditSigner` (when bound) signs the payload at the moment of the
original emit attempt. Records that fail and land in the outbox carry the
signature produced under the key in effect at enqueue time. The outbox
re-emits the **original signed payload** on replay — it does not re-sign
under whatever key is currently bound. Sinks that verify signatures across
a key-rotation window must accept old keys for at least the duration of
the longest expected outbox backlog (typically bounded by
`max_attempts × reservation_timeout`).

If your signer opts in via `IdentifiesSigningKey`, the dispatcher stamps `signature_key_id`
onto the envelope at that same original emit — **exactly once, at sign time**,
never on the drain path. The stored envelope carries that id verbatim through
enqueue → drain → replay, so `signature_key_id` always names the key that
produced the record's *original* signature even if the signer rotated between
enqueue and drain. A sink resolving which key to verify against SHOULD read
`signature_key_id` to pick the right key first, but MUST retain its try-all
fallback across the rotation window: because the id is stamped **outside** the
signed content, a corrupted or wrong id could otherwise fail a legitimately
signed record. Treat a `signature_key_id` mismatch as tamper only *after* the
try-all fallback also fails to verify. This keeps the id a non-authoritative
selection hint — it can never turn a valid record invalid (fallback still
verifies it) and can never enable forgery (a wrong key simply fails to
verify). See [Audit Signing](#audit-signing).

### Health visibility

`swarm:health` runs two audit outbox checks by default:

- **Staleness:** pending rows whose `reserved_at` aged past 2× the relay
  reservation timeout produce a `warning` — a signal that `swarm:relay` is
  not running.
- **Dead-letter count:** any non-zero count of `dead_letter` rows produces
  a `warning` — a Part 11 compliance signal that requires reconciliation.

Use `swarm:health --audit` to run only the audit checks for focused
incident investigation.

## Evidence Payload Schema

Every payload is an array with the following invariant fields:

| Field            | Type   | Notes                                    |
|------------------|--------|------------------------------------------|
| `schema_version` | string | Currently `"3"`. Increments on breaking changes to the stable payload shape. |
| `category`       | string | Event category (see below).              |
| `occurred_at`    | string | ISO-8601 timestamp of the emission.      |

Additional fields depend on the category. Correlation fields present in every
category that carries them are listed below.

### Common Correlation Fields

| Field            | Present when                          |
|------------------|---------------------------------------|
| `run_id`         | All run, step, durable, wait, and signal categories. |
| `parent_run_id`  | Set when the run was spawned as a child run. |
| `swarm_class`    | FQCN of the swarm.                    |
| `topology`       | `sequential`, `parallel`, `hierarchical`, or `static_hierarchical`. |
| `execution_mode` | `run`, `queue`, `stream`, or `durable`. |
| `status`         | Current outcome of the event.         |

## Evidence Categories

### Run Lifecycle

| Category        | Description                                                  |
|-----------------|--------------------------------------------------------------|
| `run.started`   | A swarm run was started (synchronous, queued, streamed, or durable). |
| `run.completed` | A swarm run completed successfully.                          |
| `run.failed`    | A swarm run failed with an exception.                        |

`run.failed` includes `exception_class` and `duration_ms`.
`run.completed` includes `duration_ms`.

### Step Lifecycle

| Category          | Description                                         |
|-------------------|-----------------------------------------------------|
| `step.started`    | An individual agent step began execution.           |
| `step.completed`  | An individual agent step completed.                 |

Both include `step_index` and `agent_class`.
`step.completed` includes `duration_ms`, `metadata_keys`, and allowlisted
`metadata`.

### Native Input Release

| Category                | Description                                                    |
|-------------------------|----------------------------------------------------------------|
| `native_input.released` | A native `UserMessage` invocation was released to a recipient. |

The payload contains `run_id`, `recipient`, `attachment_count`, boolean
`provider_override`, `model_override`, and `timeout_override`, boolean
`tools_configured` with `tool_count`, boolean `messages_configured` with
`message_count`, and `conversation_mode` (`none`, `start`, or `continue`). It
contains no prompt text, attachment contents, tool configuration, or message
history.

### Terminal Callback Delivery

| Category             | Description                                                        |
|----------------------|--------------------------------------------------------------------|
| `callback.delivered` | A queue or durable terminal callback completed and its row was removed. |

The record is emitted only after the delivery row is deleted. It contains
`delivery_id` (int), `run_id` (string), `slot` (string), and `attempts` (int).
It never includes the closure, terminal context, callback result, or exception
message. In the audit evidence contract, callback dead letters are log-only;
there is no callback dead-letter evidence category. This is an additive
category and does not change `schema_version`; sinks must tolerate unknown
categories.

### Durable State Transitions

| Category                         | Description                                                |
|----------------------------------|------------------------------------------------------------|
| `durable.checkpointed`           | Sequential durable run advanced to the next step.          |
| `durable.checkpointed_hierarchical` | Hierarchical durable run advanced to the next node.     |
| `durable.paused`                 | Durable run was paused at a step boundary.                 |
| `durable.pause_requested`        | Pause was requested via operator command or API. `immediately_paused: bool` indicates whether the run paused immediately or at next boundary. |
| `durable.resumed`                | Durable run was resumed from paused state.                 |
| `durable.cancelled`              | Durable run was cancelled at a step boundary.              |
| `durable.cancel_requested`       | Cancel was requested. `immediately_cancelled: bool` indicates whether the run cancelled immediately. |
| `durable.completed`              | Durable run finished successfully.                         |
| `durable.failed`                 | Durable run failed. Includes `exception_class`, `timed_out`, and `duration_ms`. |

### Durable Wait and Signal

| Category          | Description                                                       |
|-------------------|-------------------------------------------------------------------|
| `wait.created`    | A durable wait was registered. Includes `wait_name`, `reason`, and `timeout_seconds`. |
| `signal.received` | A signal arrived. Includes `signal_name`, `accepted`, `duplicate`, and `status`. |

`accepted: true` means the open wait of that name closed with this signal. The
run continues only when nothing else holds it: not while it is paused (it
continues when it is resumed), while another wait is open, or while it is
waiting on its branches. `accepted: false` means no open wait accepted it: the
run had no open wait of that name, or it was paused and the signal was sent
inside a database transaction or to a store without atomic acceptance. The
signal is recorded but did not advance execution. See
[Signals While Paused](durable-waits-and-signals.md#signals-while-paused).

### Operator Commands

| Category          | Description                                                    |
|-------------------|----------------------------------------------------------------|
| `command.pause`   | `swarm:pause` was invoked for a run.                           |
| `command.resume`  | `swarm:resume` was invoked for a run.                          |
| `command.cancel`  | `swarm:cancel` was invoked for a run.                          |
| `command.recover` | `swarm:recover` was invoked. Includes `recovered_count` and `recovered_run_ids` (with `swarm.durable.parallel.max_concurrent_branches` set, this includes runs whose held branches the sweep released). `status: skipped_overlap` means another invocation held the finite command lease; the command exited non-zero without sweeping. |
| `command.relay`   | `swarm:relay` completed or failed. Always includes `dispatched_count`, `skipped_count`, `failed_count`, `claimed_count` (rows reserved in phase 1), `reclaimed_count` (of those, rows with a stale prior reservation), `types`, `limit`, `drain_until_empty`, `max_attempts` (null when not set), and `attempts` (number of drain iterations executed). As of v0.5.0, also always includes `audit_replayed_count` (audit records successfully re-emitted through the bound sink during this drain) and `audit_dead_lettered_count` (audit records that exhausted `swarm.audit.outbox.max_attempts` during this drain and moved to dead-letter status). As of v0.28.0 it also always includes `callback_dispatched_count` and `callback_dead_lettered_count`. As of v0.29.0 it also always includes `direct_reclaimed_count`: the part of `reclaimed_count` that are eager-dispatch entries reclaimed for the first time (a lost push, a queue wait longer than the reservation timeout, or a pushed job that found nothing to do). `reclaimed_count` minus `direct_reclaimed_count` is the relay-health signal. Also as of v0.29.0 it always includes `contended_lanes`: the lanes (`durable`, `audit`, `callback`, always in that order) this run found held by another invocation's per-lane lease before it ended; such a lane's remaining batches were skipped and the command exited non-zero. A lane the run never reached (for example after an exception) is not listed; `[]` means no contention was observed. A partially contended run reports its normal status below with a non-empty `contended_lanes`. Status values: `dispatched` (at least one durable entry, audit record, or callback delivery was dispatched, no transient failures at exit); `skipped` (only permanently invalid or dead-lettered entries processed, none dispatched); `skipped_overlap` (every selected lane was held by another invocation; no outbox was drained and the command exited non-zero); `none_found` (every lane this run drained was empty); `transient_failure` (one or more entries could not be dispatched due to a transient error — `failed_count` is > 0, entries remain in the outbox for reclaim); `error` (an unhandled exception escaped the drain loop — includes `exception_class`). Note: `exception_class` is present only on `status: "error"` events. Individual `run_id`s of permanently deleted rows (counted in `skipped_count`) are not in the audit payload — they are in the application error tracker via `report()`, where the exception message includes the outbox entry ID. Cross-reference by entry ID for post-incident reconstruction. Under `swarm:relay --daemon` (v0.29.0+), the event describes one daemon **cycle**, not an invocation: it is emitted once for each cycle that moved or failed durable or callback rows or found a lane held, and never for an idle cycle or a cycle whose only work was in the audit lane. Such an event carries `drain_until_empty: false`, `max_attempts: null`, `attempts: 1` and that cycle's counts (including any audit-lane counts from the same cycle); a cycle that found every selected lane held reports `attempts: 0` and `status: skipped_overlap`, as a fully contended one-shot run does. In a daemon event a lane in `contended_lanes` was skipped for that cycle only — the daemon keeps running and its exit code is unaffected. An exception escaping a daemon drain emits `status: error` for that cycle. The field set is unchanged. With `swarm.durable.relay.skip_idle_run_evidence` on (opt-in, off by default), a scheduled or one-shot run follows the daemon's rule: it emits `command.relay` only when the durable or callback lane moved or failed rows or a selected lane was held, so idle and audit-lane-only runs emit nothing; an `error` is always emitted. |
| `command.relay_daemon` | `swarm:relay --daemon` changed state (v0.29.0+). `status` is `started` (once its options validate), `paused` (the application entered maintenance mode; nothing is drained until it is up), `resumed` (maintenance mode ended), or `stopped`. Always includes `types`, `lanes` (the selected lanes: `durable`, `audit`, `callback`), `limit`, `force` (whether `--force` keeps it draining in maintenance mode), `max_time` and `memory` (0 means no limit). `paused`, `resumed` and `stopped` also include `cycles` (drain cycles run so far); `stopped` also includes `reason` (`signal`, `restart`, `max_time`, `memory`, or `error`) and `ran_seconds`, and on `reason: error` `exception_class`. A daemon killed outright emits no `stopped`. A daemon that fails validation emits nothing. |
| `command.relay_lease_release` | `swarm:relay --release-lease=<lane>` ran (v0.29.0+). Includes `lane`, `lease_key` and `force`. `status` is `released` (the lane's lease was held and was force-released), `not_held` (nothing to release), or `failed` (with `exception_class`; the exception is rethrown). Declining the confirmation emits nothing. |
| `command.prune`   | `swarm:prune` completed. Includes `dry_run`, `prevent_prune`, `status`, and `counts` (row counts per table), including the v0.28 `callback_deliveries` and `native_inputs` keys. |
| `command.audit_reconcile` | Emitted on every `--requeue`, `--dismiss`, or `--show` of an audit outbox row by `swarm:audit:reconcile` (v0.6.0+). Chain-of-custody for operator triage actions. `--show` emits with `action=show` and no `payload` contents — reads are at least counted. `--dismiss` includes `target_payload_digest` (sha256 of the stored payload bytes) so the deleted row can be tied back to a forensic backup of the table without unsealing it. |

All command categories carry actor identity under `metadata.actor` as an
`Actor` value object array — typically `{id: "artisan", type: "system"}`.
Prior to v0.5.0 this was emitted as a top-level `actor: "artisan"` literal;
that field is no longer set. See `UPGRADING.md` v0.5.0 for the migration.

Failed pause, resume, cancel, and recover attempts emit the same command
category with `status: "failed"` and `exception_class`, then rethrow so console
behavior remains unchanged.

### Webhook Idempotency

| Category                  | Description                                            |
|---------------------------|--------------------------------------------------------|
| `webhook.start_accepted`  | Start webhook reserved a new run.                      |
| `webhook.start_duplicate` | Start webhook returned a duplicate (idempotency hit).  |
| `webhook.start_conflict`  | Start webhook rejected due to conflicting request hash.|
| `webhook.start_in_flight` | Start webhook rejected because another request is in flight. |
| `webhook.start_failed`    | Start webhook encountered an exception. Includes `exception_class`. |
| `webhook.signal_received` | Signal webhook processed an inbound signal.            |

All webhook categories include `swarm_class`, `has_idempotency_key`, and
`status`. Start categories also include `run_id` where available.

## Redaction and Capture Alignment

Evidence payloads respect the same capture policy as the rest of the runtime.
Raw prompt text and agent outputs are **not** included in any evidence payload.
Arbitrary run and step metadata values are default-deny: audit evidence includes
`metadata_keys` for top-level diagnostics and includes `metadata` values only for
top-level keys configured in `swarm.audit.metadata_allowlist`
(`SWARM_AUDIT_METADATA_ALLOWLIST`, comma-separated). Nested allowlisting is not
supported; if you allowlist a top-level key, its value is emitted as-is.

For example:

```php
'audit' => [
    'metadata_allowlist' => ['tenant_id', 'workflow_type'],
],
```

### Exception messages on failure paths

Audit sink-failure, signing, and outbox log paths route the exception's
free-text message through the same capture authority as the rest of the
runtime, because provider/driver/tool exception messages can embed prompt
fragments or PII. The exception **class/type is always preserved** for
diagnosability; only the message is gated.

```php
'audit' => [
    // Default true: redact audit-path exception messages unless capture
    // permits failure free-text (swarm.capture.inputs && swarm.capture.outputs).
    // Set false to always emit the raw message regardless of capture.
    'redact_exception_messages' => env('SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES', true),
],
```

With the default (`true`), the logged message is `[redacted]` unless capture
already permits failure free-text. This is a safe-production default: audit
failure logs never leak un-redacted exception text into an ungoverned log sink.

## Versioning

The `schema_version` field began at `"1"` for the v0.4 line, bumped to
`"2"` in v0.5.0 alongside the `command.*` actor-envelope unification, and
bumped to `"3"` in v0.12.0 when `CaptureDecision::Skip` became true per-field
omission (a `Skip` now omits the key / persists `NULL` instead of emitting
`[redacted]`; see `UPGRADING.md`). When any stable payload field is removed or
its type changes, `schema_version` will increment and the change will be
documented in the changelog.

Adding new optional fields does not increment `schema_version`. Applications
should handle unknown keys gracefully.

### Tolerant validation during a bump

A `schema_version` bump lands with a rolling-deploy window: for a short period,
sinks receive payloads carrying both the previous and the current value. The
supported-versions policy is **the current value plus the previous value**; a
value is dropped from the in-band set two minors after the release that
introduced its successor (i.e. two minors after it stopped being emitted), since
by then no supported rolling-deploy window can still be emitting it. (History:
`"1"` in v0.4, `"2"` in v0.5.0, `"3"` since v0.12.0 — so `"1"` and `"2"` are long
past the window and no longer in-band.)

Sinks that branch on `schema_version` do not need to hard-code this accept-list.
`BuiltByBerry\LaravelSwarm\Audit\SinkEnvelopeValidator` ships it, **derived** from
the envelope's version history (`EvidenceEnvelope::SCHEMA_VERSION_HISTORY` plus
`CURRENT_MINOR`) rather than a hand-maintained list — so the next bump
automatically widens the window to accept both the new and previous value for
its two-minor life, then closes it, with no code edit to the accept-list:

```php
use BuiltByBerry\LaravelSwarm\Audit\SinkEnvelopeValidator;

SinkEnvelopeValidator::acceptsSchemaVersion('3');          // true (current)
SinkEnvelopeValidator::acceptsSchemaVersion('1');          // false (aged out)
SinkEnvelopeValidator::supportedVersions();                // ['3'] today; ['4','3'] for two minors after a "3"->"4" bump
```

A sink can quarantine anything out-of-band instead of trusting a stale or
foreign envelope:

```php
use BuiltByBerry\LaravelSwarm\Audit\SinkEnvelopeValidator;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;

final class TolerantAuditSink implements SwarmAuditSink
{
    public function emit(string $category, array $payload): void
    {
        $version = (string) ($payload['schema_version'] ?? '');

        if (! SinkEnvelopeValidator::acceptsSchemaVersion($version)) {
            // Out-of-band: route to a quarantine/dead-letter path and alert
            // rather than persisting an envelope this release does not know how
            // to read. Do not silently drop compliance evidence.
            $this->quarantine($category, $payload);

            return;
        }

        // ...persist the in-band payload to your append-only store.
    }
}
```

This helper is a **sink-side convenience only** — the dispatcher does not
consult it, and strict-version sinks that pin a single value remain valid. Use
it to opt in to the package's tolerant accept-list instead of maintaining your
own.

> **Replaying a `Skip` stream.** Persisted stream events round-trip the omitted
> output as `null`, so iterating the raw events of a replay preserves the
> Skip-vs-empty distinction. The convenience `StreamedSwarmResponse` rebuilt from
> those events coerces a Skipped output to `''` (its `output` is a non-null
> `string`) and sets `metadata['output_skipped'] = true` on the response and on
> each affected step so consumers can still distinguish a deliberate omission
> from a genuinely empty output. This live-object flag is **not** part of the
> signed envelope and does not affect `schema_version`.

## Frozen Schema for the v0.x Line

The following envelope shape is frozen for the entire `0.x` release line.
Sinks that rely on these fields will continue to receive them, with the same
names and types, across every `0.x` release. A breaking change to any frozen
field — removal, rename, or type change — is reserved for a `schema_version`
bump and the `1.0` major boundary.

The frozen surface covers two things: the **envelope** that every payload
carries, and the **set of evidence categories** the package emits along with
their guaranteed correlation fields.

### Stability Promise

- The frozen envelope fields, the frozen list of category names, and the
  correlation fields enumerated below will not change within `0.x` without a
  `schema_version` bump.
- New categories may be added in any `0.x` minor release. Sinks MUST tolerate
  unknown categories.
- New optional fields may be added to existing categories in any `0.x` minor
  release. Sinks MUST tolerate unknown keys.
- Existing fields will not be removed, renamed, or repurposed within `0.x`.
- Pre-1.0 semver permits a `1.0` major bump to break the schema. The v0.x
  promise does not extend across the `1.0` boundary; the upgrade guide for
  `1.0` will enumerate any envelope changes alongside a `schema_version`
  increment.

### Frozen Envelope Fields

Every payload, in every category, carries the following top-level fields:

| Field            | Type   | Notes                                                                 |
|------------------|--------|-----------------------------------------------------------------------|
| `schema_version` | string | `"3"` as of v0.12.0 (was `"2"` in v0.5.0, `"1"` in v0.4). Bumps signal a breaking envelope change. |
| `category`       | string | One of the frozen category names below.                               |
| `occurred_at`    | string | ISO-8601 timestamp of the emission.                                   |

In addition, on every category whose emit site routes metadata through
`SwarmAuditDispatcher::metadata()` (run, step, durable runtime, and durable
checkpoint categories), the envelope carries:

| Field           | Type                  | Notes                                                                 |
|-----------------|-----------------------|-----------------------------------------------------------------------|
| `metadata_keys` | array&lt;string&gt;   | All original metadata key names, sorted. Always emitted.              |
| `metadata`      | array&lt;string, mixed&gt; | Allowlisted metadata values plus reserved keys. May be empty.    |

On signed records only, the dispatcher also stamps one optional field when the
bound signer opts in via `IdentifiesSigningKey` (see
[Audit Signing](#audit-signing)):

| Field               | Type   | Notes                                                                 |
|---------------------|--------|-----------------------------------------------------------------------|
| `signature_key_id`  | string | Present only when a signature is present AND an `IdentifiesSigningKey` signer's `keyId()` returns a non-empty, non-secret identifier. Names the key that produced the record's original signature; travels verbatim through the outbox. Dispatcher-owned (a signer MUST NOT set it in `sign()`). Omitted (never `null`) otherwise. |

This is an additive optional field, not a universal frozen field — it appears
only on signed records with a key id. It carries no `schema_version` bump under
the [forward-compat contract](#stability-promise) ("New optional fields may be
added… Sinks MUST tolerate unknown keys"). Unlike signer-supplied fields (which
are [not frozen](#what-is-not-frozen) and implementation-owned), the *name*
`signature_key_id` is package-standardized: the dispatcher stamps it from
`keyId()`, so every sink reads one field name regardless of which signer is
bound.

The `metadata` array always includes any reserved keys present on the run,
regardless of the configured allowlist. The reserved set is published as
`EvidenceEnvelope::RESERVED_METADATA_KEYS`. The reserved keys in `0.x` are
`actor` and (since v0.12.0) `conversation_id` — the conversation a run belongs
to, bound via `RunContext::withConversationId()`. Both are emitted as run
provenance so an audit can answer "who ran this, and as part of which
conversation" without the operator having to allowlist them. Because a reserved
key's **value** bypasses the allowlist, keep conversation ids opaque (non-PII),
the same guidance that applies to memory metadata generally. New reserved keys
may be added additively; the constant is the authoritative list. (Adding a
reserved key does not change the envelope shape, so it carries no
`schema_version` bump.)

`actor` is delivered in a single slot: `metadata.actor`. This is the same
across every category — run, step, durable runtime, webhook, and the
operator-command (`command.*`) events. The legacy top-level `actor` field
on `command.*` evidence (v0.4) was removed in v0.5.0 alongside the
`schema_version` bump from `"1"` to `"2"`. Sinks that previously read
`$payload['actor']` on `command.*` evidence must switch to
`$payload['metadata']['actor']`.

### Frozen Categories

The package emits the categories below today. Sinks may rely on these names
appearing across the `0.x` line; no frozen category will be renamed or
removed without a `schema_version` bump.

#### Run Lifecycle

| Category        |
|-----------------|
| `run.started`   |
| `run.completed` |
| `run.failed`    |

Correlation fields on every `run.*` event:

| Field            | Type   | Notes                                                          |
|------------------|--------|----------------------------------------------------------------|
| `run_id`         | string | The run identifier.                                            |
| `parent_run_id`  | string&#124;null | Set when the run was spawned as a child.               |
| `swarm_class`    | string | FQCN of the swarm.                                             |
| `topology`       | string | `sequential`, `parallel`, `hierarchical`, or `static_hierarchical`. |
| `execution_mode` | string | `run`, `queue`, `stream`, or `durable`.                        |
| `status`         | string | `started`, `completed`, or `failed`.                           |

Additional frozen fields by category:

| Category        | Additional frozen fields                       |
|-----------------|------------------------------------------------|
| `run.completed` | `duration_ms` (int)                            |
| `run.failed`    | `exception_class` (string), `duration_ms` (int) |

#### Step Lifecycle

| Category          |
|-------------------|
| `step.started`    |
| `step.completed`  |

Correlation fields on every `step.*` event:

| Field            | Type   | Notes                                                          |
|------------------|--------|----------------------------------------------------------------|
| `run_id`         | string |                                                                |
| `parent_run_id`  | string&#124;null |                                                      |
| `swarm_class`    | string |                                                                |
| `topology`       | string |                                                                |
| `execution_mode` | string |                                                                |
| `step_index`     | int    | Zero-based step index within the run.                          |
| `agent_class`    | string | FQCN of the agent that ran the step.                           |
| `status`         | string | `started` or `completed`.                                      |

Additional frozen fields by category:

| Category         | Additional frozen fields  |
|------------------|---------------------------|
| `step.completed` | `duration_ms` (int)       |

#### Native Input Release

| Category                |
|-------------------------|
| `native_input.released` |

Frozen fields on `native_input.released` evidence:

| Field                 | Type   | Notes                                      |
|-----------------------|--------|--------------------------------------------|
| `run_id`              | string | Run identifier.                            |
| `recipient`           | string | Topology-stable invocation recipient.      |
| `attachment_count`    | int    | Number of released attachments.            |
| `provider_override`   | bool   | Whether a provider override is present.    |
| `model_override`      | bool   | Whether a model override is present.       |
| `timeout_override`    | bool   | Whether a timeout override is present.     |
| `tools_configured`    | bool   | Whether tools were configured explicitly. |
| `tool_count`          | int    | Number of configured tools.                |
| `messages_configured` | bool   | Whether messages were configured.          |
| `message_count`       | int    | Number of configured messages.             |
| `conversation_mode`   | string | `none`, `start`, or `continue`.             |

#### Terminal Callback Delivery

| Category             |
|----------------------|
| `callback.delivered` |

Frozen fields on `callback.delivered` evidence:

| Field         | Type   | Notes                                      |
|---------------|--------|--------------------------------------------|
| `delivery_id` | int    | Removed callback delivery row identifier.  |
| `run_id`      | string | Settled workflow run identifier.           |
| `slot`        | string | Delivered terminal slot (`then` or `catch`). |
| `attempts`    | int    | Delivery acquisitions including this one.  |

The event is emitted after the row is removed and never includes the closure,
terminal context, callback result, or exception message. In the audit evidence
contract, dead letters are log-only and have no evidence category.

#### Durable Runtime

| Category                              |
|---------------------------------------|
| `durable.checkpointed`                |
| `durable.checkpointed_hierarchical`   |
| `durable.paused`                      |
| `durable.pause_requested`             |
| `durable.resumed`                     |
| `durable.cancelled`                   |
| `durable.cancel_requested`            |
| `durable.completed`                   |
| `durable.failed`                      |

Correlation fields on every `durable.*` event:

| Field            | Type             | Notes                                                          |
|------------------|------------------|----------------------------------------------------------------|
| `run_id`         | string           |                                                                |
| `parent_run_id`  | string&#124;null |                                                                |
| `swarm_class`    | string           | Sourced from the durable run row (non-null since v0.4.1).      |
| `topology`       | string           | Sourced from the durable run row (non-null since v0.4.1).      |
| `execution_mode` | string           | Always `durable` for these categories.                         |
| `status`         | string           | Category-specific status value.                                |

Additional frozen fields by category:

| Category                              | Additional frozen fields                                                            |
|---------------------------------------|-------------------------------------------------------------------------------------|
| `durable.checkpointed`                | `next_step_index` (int)                                                             |
| `durable.checkpointed_hierarchical`   | `next_step_index` (int)                                                             |
| `durable.pause_requested`             | `immediately_paused` (bool)                                                         |
| `durable.cancel_requested`            | `immediately_cancelled` (bool)                                                      |
| `durable.cancelled`                   | `duration_ms` (int) (since v0.4.1)                                                  |
| `durable.completed`                   | `duration_ms` (int)                                                                 |
| `durable.failed`                      | `exception_class` (string), `timed_out` (bool), `duration_ms` (int)                 |

#### Child Runtime

| Category                        |
|---------------------------------|
| `child.started`                 |
| `child.started_delivery_failed` |
| `child.completed`               |
| `child.failed`                  |

`child.started_delivery_failed` records that a `SwarmChildStarted` listener
threw after the child run was durably dispatched. The child remains
authoritative and the notification is not retried.

Frozen fields on `child.started_delivery_failed` evidence:

| Field                 | Type             | Notes                                                        |
|-----------------------|------------------|--------------------------------------------------------------|
| `parent_run_id`       | string&#124;null | Parent durable run identifier.                               |
| `child_run_id`        | string           | The already-dispatched child run identifier.                 |
| `child_swarm_class`   | string           | FQCN of the dispatched child swarm.                          |
| `exception_class`     | string           | FQCN of the exception thrown by the application listener.    |
| `exception_message`   | string&#124;null | Capture-gated listener message; `[redacted]` when disabled.   |

#### Durable Wait and Signal

| Category          |
|-------------------|
| `wait.created`    |
| `signal.received` |

Correlation fields on every `wait.created` and `signal.received` event:

| Field            | Type   | Notes                                                          |
|------------------|--------|----------------------------------------------------------------|
| `run_id`         | string |                                                                |
| `swarm_class`    | string |                                                                |
| `topology`       | string |                                                                |
| `execution_mode` | string |                                                                |
| `status`         | string | Category-specific status value.                                |

Additional frozen fields by category:

| Category          | Additional frozen fields                                                            |
|-------------------|-------------------------------------------------------------------------------------|
| `wait.created`    | `wait_name` (string), `reason` (string&#124;null), `timeout_seconds` (int&#124;null) |
| `signal.received` | `signal_name` (string), `accepted` (bool), `duplicate` (bool)                       |

#### Operator Commands

| Category          |
|-------------------|
| `command.pause`   |
| `command.resume`  |
| `command.cancel`  |
| `command.recover` |
| `command.relay`   |
| `command.relay_daemon` |
| `command.relay_lease_release` |
| `command.prune`   |
| `command.audit_reconcile` |

Every `command.*` event carries:

| Field             | Type   | Notes                                                                                  |
|-------------------|--------|----------------------------------------------------------------------------------------|
| `status`          | string | Category-specific status value.                                                        |
| `metadata.actor`  | array  | `Actor` value object array — for emits from the bundled commands, `{id: "artisan", type: "system", name: null, metadata: []}`. Prior to v0.5.0 this was a top-level `actor: "artisan"` string; that field is no longer set. |

Additional frozen fields by category:

| Category          | Additional frozen fields                                                                                          |
|-------------------|-------------------------------------------------------------------------------------------------------------------|
| `command.pause`   | `run_id` (string). `exception_class` (string) when `status: "failed"`.                                            |
| `command.resume`  | `run_id` (string). `exception_class` (string) when `status: "failed"`.                                            |
| `command.cancel`  | `run_id` (string). `exception_class` (string) when `status: "failed"`.                                            |
| `command.recover` | `target_run_id` (string&#124;null), `target_swarm_class` (string&#124;null). On success or `skipped_overlap`: `recovered_count` (int), `recovered_run_ids` (array&lt;string&gt;). On failure: `exception_class` (string). |
| `command.relay`   | `types` (array&lt;string&gt;), `limit` (int), `drain_until_empty` (bool), `max_attempts` (int&#124;null), `attempts` (int), `dispatched_count` (int), `skipped_count` (int), `failed_count` (int), `claimed_count` (int), `reclaimed_count` (int), `audit_replayed_count` (int, v0.5.0+), `audit_dead_lettered_count` (int, v0.5.0+), `callback_dispatched_count` (int, v0.28.0+), `callback_dead_lettered_count` (int, v0.28.0+), `direct_reclaimed_count` (int, v0.29.0+), `contended_lanes` (array&lt;string&gt;, v0.29.0+). |
| `command.relay_daemon` | `types` (array&lt;string&gt;), `lanes` (array&lt;string&gt;), `limit` (int), `force` (bool), `max_time` (int), `memory` (int). `cycles` (int) on `paused`, `resumed` and `stopped`; `reason` (string) and `ran_seconds` (int) on `stopped`; `exception_class` (string) when `reason: "error"`. |
| `command.relay_lease_release` | `lane` (string), `lease_key` (string), `force` (bool). `exception_class` (string) when `status: "failed"`. |
| `command.prune`   | `dry_run` (bool), `prevent_prune` (bool), `counts` (array&lt;string, int&gt;, including `callback_deliveries` and `native_inputs` in v0.28.0+). |
| `command.audit_reconcile` | `action` (string, one of `requeue`, `dismiss`, `show`), `target_id` (int), `target_category` (string), `target_run_id` (string&#124;null), `prior_attempts` (int), `target_created_at` (ISO 8601 string), `target_age_seconds` (int). `reason` (string) is required on `dismiss`, optional on `requeue`, and omitted on `show`. `target_payload_digest` (sha256 hex string) is present on `dismiss` only — computed over the stored (sealed or plaintext fallback) payload bytes so an auditor can verify the deletion against a forensic backup without unsealing. v0.6.0+. |

#### Webhook Idempotency

| Category                  |
|---------------------------|
| `webhook.start_accepted`  |
| `webhook.start_duplicate` |
| `webhook.start_conflict`  |
| `webhook.start_in_flight` |
| `webhook.start_failed`    |
| `webhook.signal_received` |

Every `webhook.start_*` event carries:

| Field                 | Type             | Notes                                                |
|-----------------------|------------------|------------------------------------------------------|
| `swarm_class`         | string           | FQCN of the swarm bound to the webhook route.        |
| `has_idempotency_key` | bool             | Whether the request supplied `Idempotency-Key`.      |
| `status`              | string           | Category-specific status value.                      |

Additional frozen fields by category:

| Category                  | Additional frozen fields                                                  |
|---------------------------|---------------------------------------------------------------------------|
| `webhook.start_accepted`  | `run_id` (string)                                                         |
| `webhook.start_duplicate` | `run_id` (string&#124;null)                                               |
| `webhook.start_failed`    | `exception_class` (string)                                                |

The `webhook.signal_received` envelope is frozen with the following fields:
`run_id` (string), `swarm_class` (string, since v0.4.1), `signal_name` (string),
`accepted` (bool), `duplicate` (bool), `has_idempotency_key` (bool), and
`status` (string).

### What is Not Frozen

The frozen list above is deliberately narrow. The following are out of scope
for the `0.x` stability promise and may change without a `schema_version`
bump:

- Any field returned through `metadata_keys` and `metadata` beyond the
  reserved `actor` key. Application metadata shape is application-owned.
- The exact textual value of `status` strings on categories where the value
  is described as "category-specific" — the field is frozen, the precise
  enumeration is not. Status strings observed today are documented in the
  Evidence Categories tables above; treat unknown values as additive.
- Fields emitted by signers via `SwarmAuditSigner::sign()`. Signers compose
  alongside the frozen envelope; the signature shape is implementation-owned.
- The telemetry envelope emitted by `SwarmTelemetryDispatcher`. Telemetry is
  a sibling stream with its own categories and is not part of this contract.

### Version-Bump Path

When a breaking change to the frozen surface becomes necessary, the package
will:

1. Increment `EvidenceEnvelope::SCHEMA_VERSION` to the next integer (most
   recently `"3"` in v0.12.0).
2. Document the change in `CHANGELOG.md` and add a per-version migration
   block to `UPGRADING.md` enumerating which fields moved, which were renamed
   or removed, and how to read both shapes during a transitional period.
3. Land the bump on a minor or major release boundary as appropriate. A
   breaking envelope change inside `0.x` would land on a minor version
   (`0.N+1.0`) per pre-1.0 semver; a `1.0` release may bundle envelope
   changes with other breaking surfaces.

Sinks that parse the envelope strictly SHOULD switch on `schema_version`
before reading category-specific fields. Sinks that only forward the payload
verbatim do not need to switch.

## Implementing a Custom Sink

### Append-Only Database Table

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;

class DatabaseAuditSink implements SwarmAuditSink
{
    public function emit(string $category, array $payload): void
    {
        DB::table('swarm_audit_log')->insert([
            'category'       => $category,
            'run_id'         => $payload['run_id'] ?? null,
            'schema_version' => $payload['schema_version'],
            'occurred_at'    => $payload['occurred_at'],
            'payload'        => json_encode($payload),
            'created_at'     => now(),
        ]);
    }
}
```

### Queue Listener (fire-and-forget)

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;

class QueuedAuditSink implements SwarmAuditSink
{
    public function emit(string $category, array $payload): void
    {
        SendAuditEvidenceToSiem::dispatch($category, $payload);
    }
}
```

### Object Storage Archive

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;

class S3AuditSink implements SwarmAuditSink
{
    public function emit(string $category, array $payload): void
    {
        $runId = $payload['run_id'] ?? 'no-run-id';
        $name = hash('sha256', $category.'|'.$payload['occurred_at'].'|'.json_encode($payload));

        Storage::disk('s3-audit')->put(
            "swarm/evidence/{$category}/{$runId}/{$payload['occurred_at']}-{$name}.json",
            json_encode($payload),
        );
    }
}
```

## Audit Extension Points

The audit dispatcher exposes four container-bindable surfaces that compose
inside `SwarmAuditDispatcher::emit()`. Resolution order at run entry and emit
time is: actor resolves once, capture policy decides per category, the signer
(if bound) runs after envelope enrichment, and the failure handler arbitrates
any sink or signing exception.

### Actor Binding

An `Actor` is the identity attached to a swarm run. Every evidence record
includes the resolved actor under the reserved `metadata.actor` key, which is
emitted regardless of the configured metadata allowlist.

`BuiltByBerry\LaravelSwarm\Audit\Actor` is an immutable value object with
`id`, `type`, optional `name`, and optional `metadata`:

```php
use BuiltByBerry\LaravelSwarm\Audit\Actor;

$system = Actor::system('cron:nightly');
$user   = Actor::user(auth()->user());
$token  = Actor::fromAny('api_token:abc123');
$any    = Actor::fromAny($mixedInput); // Actor | Authenticatable | string
```

Resolution happens once at run entry through the `ActorResolver` contract:

```php
namespace BuiltByBerry\LaravelSwarm\Contracts;

interface ActorResolver
{
    public function resolve(): ?Actor;
}
```

The default binding, `BuiltByBerry\LaravelSwarm\Audit\DefaultActorResolver`,
reads `Context::get('swarm:actor')` first, then falls back to the
authenticated user, then returns `null`. The `Context` lookup is preferred
because Laravel context bindings survive queue serialization; the `auth()`
fallback only works inside a request.

Override the resolver to source identity from request state, signed job
payloads, API token introspection, or any other application-specific surface:

```php
use BuiltByBerry\LaravelSwarm\Contracts\ActorResolver;

$this->app->bind(ActorResolver::class, MyAppActorResolver::class);
```

Callers may also bind an actor directly on the `RunContext` before dispatch.
`RunContext::withActor()` takes precedence over the resolver:

```php
$context->withActor($user);
$context->withActor('api_token:abc123');
$context->withActor(Actor::system('billing-cron'));
```

The `metadata.actor` key is reserved on `EvidenceEnvelope::RESERVED_METADATA_KEYS`.
Reserved keys are always emitted on evidence and telemetry payloads regardless
of `swarm.audit.metadata_allowlist`. Applications cannot override this slot via
user-supplied metadata.

For regulated deployments that treat unattributed runs as a compliance
violation, set `swarm.audit.actor.required=true`
(`SWARM_AUDIT_ACTOR_REQUIRED=true`). A run entering the runner without a
resolvable actor then throws `MissingActorException`:

```php
'audit' => [
    'actor' => [
        'required' => true,
    ],
],
```

The default is `false` to preserve v0.3 behavior.

### Capture Policy

The capture policy decides, per category, whether captured inputs, outputs,
artifacts, and active context are stored as-is, redacted, or skipped. Policies
return a decision; they never see the captured payload itself, so policy code
cannot couple to payload shapes or leak the unredacted payload through its
own logging.

```php
namespace BuiltByBerry\LaravelSwarm\Contracts;

use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

interface CapturePolicy
{
    public function inputs(?RunContext $context = null, ?Actor $actor = null): CaptureDecision;

    public function outputs(?RunContext $context = null, ?Actor $actor = null): CaptureDecision;

    public function artifacts(?RunContext $context = null, ?Actor $actor = null): CaptureDecision;

    public function activeContext(?RunContext $context = null, ?Actor $actor = null): CaptureDecision;
}
```

`BuiltByBerry\LaravelSwarm\Audit\CaptureDecision` has three cases:

| Case     | Behavior                                                                 |
|----------|--------------------------------------------------------------------------|
| `Full`   | Store the payload as-is.                                                 |
| `Redact` | Store the payload structure with scalar values replaced by `SwarmCapture::REDACTED`. Keys and structure are preserved. |
| `Skip`   | **Omit the field entirely from the evidence surfaces** (since v0.12.0). The key is absent from persisted/emitted arrays (history steps, history context, lifecycle and stream events) and `NULL` on the nullable evidence columns (`swarm_run_steps.input`/`output`, `swarm_run_histories.output`). A failure under `Skip` omits the `error.message` key while keeping `error.class`. The operational active-context store (`swarm_contexts.input`) is runtime state required for durable resume and always retains the (encrypted) input — `Skip` never nulls it. (Through v0.4–v0.11, `Skip` behaved identically to `Redact`.) |

The default binding, `BuiltByBerry\LaravelSwarm\Audit\BooleanCapturePolicy`,
reads the existing `swarm.capture.*` booleans and returns `Full` when true /
`Redact` when false, preserving the legacy boolean behavior exactly. The
boolean policy never returns `Skip`, so only a custom policy can omit a field;
every `swarm.capture.*=false` install continues to see `[redacted]`.

Bind a custom policy to make decisions per-run with context and actor
visibility — for example, capture inputs only for runs initiated by service
accounts, or redact outputs whenever a tenant flag is present:

```php
use BuiltByBerry\LaravelSwarm\Audit\Actor;
use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy;
use BuiltByBerry\LaravelSwarm\Support\RunContext;

class TenantAwareCapturePolicy implements CapturePolicy
{
    public function inputs(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
    {
        return $actor?->type === 'system'
            ? CaptureDecision::Full
            : CaptureDecision::Redact;
    }

    public function outputs(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
    {
        return CaptureDecision::Redact;
    }

    public function artifacts(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
    {
        return CaptureDecision::Redact;
    }

    public function activeContext(?RunContext $context = null, ?Actor $actor = null): CaptureDecision
    {
        // The active context is operational runtime state (durable resume reads
        // its input). Return Full so durable/queued runs can persist and resume;
        // a non-Full decision redacts the run-history snapshot and is rejected
        // at dispatch for durable runs. `inputs` already controls whether the
        // input appears in the evidence/history projection.
        return CaptureDecision::Full;
    }
}
```

```php
$this->app->bind(CapturePolicy::class, TenantAwareCapturePolicy::class);
```

### Audit Signing

The signer slot runs inside `SwarmAuditDispatcher::emit()` after envelope
enrichment (`schema_version`, `category`, `occurred_at`, and any reserved
metadata such as `actor`) and before the payload is handed to the sink. No
signer is bound by default; the dispatcher emits enriched payloads as-is,
matching v0.3 behavior.

```php
namespace BuiltByBerry\LaravelSwarm\Contracts;

interface SwarmAuditSigner
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sign(string $category, array $payload): array;
}
```

Implementations MUST NOT mutate or remove existing keys. Signature fields are
added alongside the existing envelope — conventionally `signature`,
`signature_algorithm`, `signed_at`, and optionally `previous_signature_id` for
chain-signing trails. `signature_key_id` is **reserved and dispatcher-owned**
(see below): a signer MUST NOT set it in `sign()`; the dispatcher unsets any
signer-supplied value before stamping.

#### Exposing the key id

A signer that wants to name its key implements the opt-in
`IdentifiesSigningKey` companion interface. When its `keyId()` returns a
non-empty string, the dispatcher stamps it onto signed records as the
package-standardized `signature_key_id` field, so every sink reads one field
name for the verification-key hint regardless of which signer is bound:

```php
namespace BuiltByBerry\LaravelSwarm\Contracts;

interface IdentifiesSigningKey
{
    public function keyId(): ?string;
}
```

```php
use BuiltByBerry\LaravelSwarm\Contracts\IdentifiesSigningKey;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSigner;

class HmacAuditSigner implements IdentifiesSigningKey, SwarmAuditSigner
{
    public function __construct(
        private readonly string $key,
        private readonly string $keyId,
    ) {}

    public function sign(string $category, array $payload): array
    {
        $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES);

        return $payload + [
            'signature' => hash_hmac('sha256', $canonical, $this->key),
            'signature_algorithm' => 'hmac-sha256',
            'signed_at' => now()->toIso8601String(),
        ];
    }

    public function keyId(): ?string
    {
        return $this->keyId; // e.g. 'hmac-2026-07' — a key-version label
    }
}
```

`keyId()` returns a **NON-SECRET** identifier — an HMAC key id, a certificate
fingerprint, or a key-version label — never the key material. It is emitted
verbatim under the same exposure model as `signature_algorithm` and is **not**
routed through capture or redaction, so keep it non-secret.

The interface is opt-in and backward compatible: existing signers that
implement only `SwarmAuditSigner` keep working and are treated as if no key id
were available. Returning `null` or an empty string — or not implementing
`IdentifiesSigningKey` — omits `signature_key_id` entirely; the field is never
emitted as `null`. Because `signature_key_id` is dispatcher-owned, a value the
signer sets in `sign()` is unset before stamping, so an absent key id can never
leak a stray signer field. If `keyId()` throws (for example a transient
keystore or KMS lookup), the dispatcher treats it as absent and still emits the
already-verifiable record without the field — key-id resolution never demotes a
signed record into a signing failure. The dispatcher stamps the field **exactly
once, at the original sign time** (never on the outbox drain path), so it names
the key that produced the record's original signature and survives a rotation
between enqueue and replay (see [Signer rotation](#signer-rotation)).

`signature_key_id` is an unauthenticated routing hint, **not** itself attestable
provenance — the `signature` (verified against the key and
`signature_algorithm`) is what a compliance reader trusts. Treat the key id as a
convenience for selecting a verification key, never as evidence of who signed a
record.

Because the id is stamped **outside** the signed content, it is a
non-authoritative hint: a verifying sink SHOULD try the named key first but MUST
keep its try-all fallback (or treat a mismatch as tamper only after the fallback
fails). A wrong or corrupted id can never fail a legitimately signed record, and
can never enable forgery.

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSigner;

class HmacAuditSigner implements SwarmAuditSigner
{
    public function __construct(private readonly string $key) {}

    public function sign(string $category, array $payload): array
    {
        $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES);

        return $payload + [
            'signature' => hash_hmac('sha256', $canonical, $this->key),
            'signature_algorithm' => 'hmac-sha256',
            'signed_at' => now()->toIso8601String(),
        ];
    }
}
```

```php
$this->app->bind(SwarmAuditSigner::class, fn () => new HmacAuditSigner(
    config('app.swarm_signing_key'),
));
```

Signing scope, algorithm, canonicalization, and chain-signing semantics are
implementation concerns. A signer may also refuse to sign a given category by
returning the input payload unchanged:

```php
public function sign(string $category, array $payload): array
{
    if (! str_starts_with($category, 'run.')) {
        return $payload;
    }

    // ...sign run.* categories only
}
```

Signing failures route through the bound `SinkFailureHandler`. Strict
no-unsigned-evidence semantics are achieved by setting
`swarm.audit.failure_policy=halt` or by binding a custom handler that
inspects `$exception` to differentiate signing exceptions from sink
exceptions.

#### Verification is the sink's responsibility

Laravel Swarm signs evidence on emit but **never verifies a signature on
read** — there is no first-party path that re-checks a stored signature, by
design. The package cannot verify what it did not encode: the algorithm, key,
and canonical byte form are all yours. Verification is the symmetric half of
the immutability boundary described under
[compliance considerations](compliance-audit.md) — a sink that persists signed
records must re-verify `signature` against the stored `signature_algorithm`
(and your key) before trusting a record. `swarm:trace` is a forensic timeline,
not a cryptographic check.

To keep rotation possible, **persist `signature_algorithm` (and the
`signature_key_id`, when your signer implements `IdentifiesSigningKey`) alongside the
signature**, and accept old keys for at least the longest expected outbox
backlog (see [Signer rotation](#signer-rotation)). Because of
this, the dispatcher enforces one rule: if your signer adds a non-empty
`signature`, it must also add a non-empty `signature_algorithm`. A signature
without an algorithm name can never be re-verified after a key or algorithm
change, so it is treated as a signing failure and routed through your
`SinkFailureHandler` like any other signing failure. Returning the payload
unchanged (the per-category opt-out above) is unaffected.

How far that prevents an unverifiable record from being stored depends on your
`failure_policy`: under `halt` (the run aborts) or `swallow` (the record is
dropped) it never reaches the sink, so **compliance deployments that must never
persist an unverifiable record should use `halt`**. Under a `queue`/`dead-letter`
policy the record follows the [outbox](#audit-outbox) path and is delivered to
the sink on the next drain — the outbox replays the stored payload directly and
does not re-run this guard.

One subtle footgun the package does **not** police for you: canonicalization.
If the byte form your signer signs differs from the byte form your sink
verifies — key ordering, float formatting, Unicode escaping — verification
fails on untampered data. Pin a single canonical serialization on both sides.

### Sink Failure Handler

Sink and signing exceptions are arbitrated by the `SinkFailureHandler`
contract. The handler is the dispatcher's loop control: as long as it returns
`RetryInline`, the dispatcher retries the same emit synchronously.

```php
namespace BuiltByBerry\LaravelSwarm\Contracts;

use BuiltByBerry\LaravelSwarm\Audit\SinkFailureDecision;
use Throwable;

interface SinkFailureHandler
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(
        SwarmAuditSink $sink,
        string $category,
        array $payload,
        Throwable $exception,
    ): SinkFailureDecision;
}
```

`BuiltByBerry\LaravelSwarm\Audit\SinkFailureDecision` has three cases:

| Case          | Behavior                                                            |
|---------------|---------------------------------------------------------------------|
| `Swallow`     | Stop emitting; continue swarm execution.                            |
| `RetryInline` | Retry the same emit synchronously.                                  |
| `Halt`        | Throw `AuditSinkHaltedException` (carries `HaltsSwarmExecution`).   |

The default binding, `BuiltByBerry\LaravelSwarm\Audit\ConfiguredSinkFailureHandler`,
maps `swarm.audit.failure_policy` to a decision:

- `swallow` → `Swallow` (no logging).
- `log` → log via the application logger, then `Swallow`.
- `halt` → log via the application logger, then `Halt`.

Unknown policy values fall back to `Swallow` with a one-time warning, matching
the conservative posture of the v0.3 dispatcher. The default handler never
returns `RetryInline` — retry semantics are reserved for custom handlers.

`AuditSinkHaltedException` carries the `HaltsSwarmExecution` marker interface.
The runner detects the marker on caught exceptions and surfaces the halt as a
deliberate, attributable run-level failure — the history store records the
failure and the exception is rethrown to the dispatch caller. Reserve `Halt`
for regulated workloads that require no-unsigned-evidence or
no-unattributed-evidence semantics; the default audit configuration never
produces a halting exception.

The dispatcher caps retries at `SwarmAuditDispatcher::MAX_HANDLER_ITERATIONS = 5`.
A handler that returns `RetryInline` past that bound triggers a runtime
exception, preventing infinite loops from buggy custom handlers.

Custom handlers may inspect `$exception` to differentiate sink failures from
signing failures and route them through different paths:

```php
use BuiltByBerry\LaravelSwarm\Audit\SinkFailureDecision;
use BuiltByBerry\LaravelSwarm\Contracts\SinkFailureHandler;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use Throwable;

class TieredSinkFailureHandler implements SinkFailureHandler
{
    public function __construct(
        private readonly SinkFailureHandler $inner,
        private readonly TransientErrorClassifier $classifier,
    ) {}

    public function handle(
        SwarmAuditSink $sink,
        string $category,
        array $payload,
        Throwable $exception,
    ): SinkFailureDecision {
        if ($this->classifier->isTransient($exception)) {
            return SinkFailureDecision::RetryInline;
        }

        if ($exception instanceof SigningException) {
            return SinkFailureDecision::Halt;
        }

        return $this->inner->handle($sink, $category, $payload, $exception);
    }
}
```

```php
$this->app->bind(SinkFailureHandler::class, TieredSinkFailureHandler::class);
```

The `Queue` and `DeadLetter` cases land in v0.5 alongside the audit outbox
table and the `swarm:relay --type=audit` lane. Adding enum cases later is
non-breaking; handlers that return `Swallow`, `RetryInline`, or `Halt` today
remain valid.

## Reading the Audit Chain

Reconstructing a run's audit chain post hoc requires reading three stores:
the `RunHistoryStore` for the lifecycle record, the `swarm_audit_outbox` for
records that hit the failure path (pending and dead-letter), and the bound
`SwarmAuditSink` for records that were emitted successfully. `php artisan
swarm:trace <run_id>` walks all three and prints a chronological timeline,
annotated with the source (sink / outbox / history), status, and the attempt
count where one applies.

### `ReadableSwarmAuditSink` contract

The dispatcher writes through `SwarmAuditSink::emit()`, which is a one-way
fire-and-forget surface. Many production sinks (database tables, SIEM exports,
object-storage archives) already keep a queryable record of what was emitted;
opting in to `ReadableSwarmAuditSink` lets `swarm:trace` pull that record back
out:

```php
namespace BuiltByBerry\LaravelSwarm\Contracts;

interface ReadableSwarmAuditSink extends SwarmAuditSink
{
    /**
     * @return iterable<array<string, mixed>>
     */
    public function forRun(string $runId): iterable;
}
```

`forRun()` returns the sink-side portion of the run's audit chain. The shape
is intentionally loose so a custom sink can adapt without contortions — see
`src/Contracts/ReadableSwarmAuditSink.php` for the documented expectations
each returned record SHOULD carry (`category`, `occurred_at`, optional
`run_id` and `payload`).

Example for a sink writing to a `swarm_audit_records` database table:

```php
use BuiltByBerry\LaravelSwarm\Contracts\ReadableSwarmAuditSink;
use Illuminate\Support\Facades\DB;

final class DatabaseAuditSink implements ReadableSwarmAuditSink
{
    public function emit(string $category, array $payload): void
    {
        DB::table('swarm_audit_records')->insert([
            'category' => $category,
            'run_id' => $payload['run_id'] ?? null,
            'occurred_at' => $payload['occurred_at'],
            'payload' => json_encode($payload),
        ]);
    }

    public function forRun(string $runId): iterable
    {
        foreach (DB::table('swarm_audit_records')->where('run_id', $runId)->orderBy('occurred_at')->cursor() as $row) {
            yield [
                'category' => $row->category,
                'occurred_at' => $row->occurred_at,
                'run_id' => $row->run_id,
                'payload' => json_decode($row->payload, true),
            ];
        }
    }
}
```

Implementations should:

- **Stay read-only.** `swarm:trace` is a forensic tool; the contract must
  never mutate audit state.
- **Filter by `run_id`.** Returned records must belong to the requested run.
- **Prefer empty over throws.** Returning an empty iterable for an unknown
  run keeps the trace clean. Throwing is permitted for genuinely degraded
  conditions (sink unavailable, network failure) and surfaces as a
  per-source note in the timeline output, not a command failure.
- **Stream when convenient.** Generators are fine; the command iterates the
  result once and sorts in memory.

The contract is **opt-in**. The default `NoOpSwarmAuditSink` does not
implement it, and existing custom sinks that only implement `SwarmAuditSink`
remain valid. `swarm:trace` detects opt-out and degrades gracefully:

- **Default `NoOpSwarmAuditSink`** — the timeline includes history and
  outbox rows only, with a note explaining that the discarding sink cannot
  supply records.
- **Custom sink without `ReadableSwarmAuditSink`** — same degradation, with
  a note naming the sink class and pointing at the contract to opt in.
- **Outbox unavailable (cache driver)** — sink + history only, with a note
  recommending `swarm.persistence.driver=database` for full forensic
  reconstruction.

The `degraded: true` flag in the JSON output surfaces any of these states
so monitoring scrapers can flag incomplete traces.

### `swarm:trace` Output

```text
php artisan swarm:trace r-abc123
php artisan swarm:trace r-abc123 --json
php artisan swarm:trace r-abc123 --include-payloads
```

Default output is a human-readable table with one row per evidence record
(occurred-at timestamp, source, category, status, attempts, detail).
`--json` mirrors the `swarm:audit:status` and `swarm:audit:reconcile` shape
for scrapers. `--include-payloads` attaches the full envelope per record
(off by default — payloads can be large and the default summary is meant to
fit on a screen). `--limit=N` (default 1000) bounds sink-side reads so a
long-running run cannot exhaust memory; outbox and history rows are
bounded by the run itself and are not subject to this limit. The command
is read-only and never mutates the chain.

### Security and retention

`swarm:trace` is a **forensic tool** that **unseals** encrypted-at-rest
audit-outbox data on output:

- `last_error` is unsealed for the timeline regardless of flags. The
  truncated form (60 chars) appears in the human table; the full form
  appears under `--json`.
- The full sealed payload is unsealed and emitted only under
  `--include-payloads`. Off by default for exactly this reason.

In regulated environments (21 CFR Part 11, SOC 2, HIPAA) the unsealed
output should be treated like any other audit evidence export:

- **Do not redirect the output to durable storage** that lives outside
  your sealed audit store. Piping `--json` to a file, log aggregator, or
  monitoring scraper persists cleartext (including `last_error` and, with
  `--include-payloads`, full payloads) in a system that may not carry
  the same retention, access, or seal guarantees as your bound sink.
- **Operator access to `swarm:trace` should be gated** by the same
  controls that gate access to your audit sink itself. Running the
  command is read-only against audit state but produces an unsealed view
  of that state on stdout.
- **Treat triage output as transient.** Use the command interactively
  during incident response; do not embed it in automation pipelines that
  retain the output. The `command.audit_reconcile` audit category exists
  precisely so that mutating triage actions land as new sealed evidence;
  read-only forensics intentionally does not emit evidence of itself.

The command does **not** mutate the audit chain. No emit, no signature
re-issue, no outbox state change.

## Metadata Governance

Run metadata is developer-supplied and is not validated or sanitized by the package. By default, metadata values are excluded from audit and telemetry payloads — only key names are included. Use the controls below to decide exactly what reaches your sinks.

> See [Metadata Allowlist Governance](metadata-allowlist-governance.md) for the policy guide — what belongs in metadata, named anti-patterns (raw user identifiers, regulated product names, authentication material), and the review checklist to apply when extending the allowlist.

### Allowlist approach

Set a comma-separated list of allowed metadata key names. Only keys in the list will have their values included in the `metadata` field of sink payloads:

```env
SWARM_AUDIT_METADATA_ALLOWLIST=customer_id,workflow_type
SWARM_OBSERVABILITY_METADATA_ALLOWLIST=customer_id,workflow_type
```

The `metadata_keys` field (the array of all original key names) is always emitted regardless of the allowlist, so you know which keys were present without receiving any values. An empty allowlist (the default) means the `metadata` field in sink payloads is always an empty array.

### Custom sink redaction

For cases where dropping values is not enough — for example hashing a value rather than omitting it — implement a custom `SwarmAuditSink`:

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;

class RedactingAuditSink implements SwarmAuditSink
{
    public function emit(string $category, array $payload): void
    {
        if (isset($payload['metadata']['account_number'])) {
            $payload['metadata']['account_number'] = hash('sha256', $payload['metadata']['account_number']);
        }

        // forward $payload to your store
    }
}
```

Bind it in a service provider:

```php
$this->app->bind(SwarmAuditSink::class, RedactingAuditSink::class);
```

The same pattern applies to `SwarmTelemetrySink` via `SWARM_OBSERVABILITY_METADATA_ALLOWLIST`.

### Scope

These controls apply to **sink and telemetry payloads only**. They do not affect what is stored in `RunContext` at runtime or persisted to the database when `capture.active_context` is enabled. For storage-level protection, rely on the conservative capture defaults (all capture off by default) and `SWARM_ENCRYPT_AT_REST=true`.

## Production Checklist for Regulated Environments

- [ ] Bind a custom `SwarmAuditSink` implementation in a service provider.
- [ ] Choose an append-only target (database with `INSERT`-only grants, object
  storage, SIEM, or audit-log service).
- [ ] Set `swarm.audit.failure_policy` to `log` if silent failures are not
  acceptable in your compliance model, or `halt` if runs must hard-fail when
  evidence cannot be emitted.
- [ ] Set `swarm.audit.actor.required=true` if unattributed runs are a
  compliance violation, and bind an `ActorResolver` that sources identity
  from your authentication surface.
- [ ] Bind a `SwarmAuditSigner` if evidence records must be cryptographically
  signed before they reach the sink.
- [ ] If a `SwarmAuditSigner` is bound, set `swarm.audit.failure_policy=halt` (or
  bind a custom `SinkFailureHandler`) so an unverifiable record (missing
  `signature_algorithm`) cannot reach the sink via the outbox under `queue`/`dead_letter`.
- [ ] Bind a `CapturePolicy` if capture decisions need to vary per run or
  actor rather than via the static `swarm.capture.*` booleans.
- [ ] Confirm that your sink does not expose raw prompt/output content; evidence
  payloads never include them, but verify your sink does not add them.
- [ ] Configure `swarm.audit.metadata_allowlist` only for top-level metadata keys
  approved for evidence export.
- [ ] Implement a periodic test that emits a sentinel evidence record and
  verifies it arrives in your audit target.
- [ ] Establish a legal-hold workflow that protects archived evidence records
  from deletion independent of `swarm:prune` scheduling.
- [ ] Rotate `APP_KEY` in coordination with your encryption-at-rest plan for
  database-persisted operational rows; archived evidence payloads are not
  affected by key rotation.
