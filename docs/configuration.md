# Configuration Reference

The Laravel Swarm configuration file controls every aspect of the package — topologies, execution modes, persistence, capture, limits, observability, and durable execution. The recommended way to publish it is via the bundled installer; `swarm:install` handles the publish step (along with `.env` seeding, migrations, and sub-installer wiring) in one pass. The `vendor:publish` invocation below remains supported for manual setups — see [Advanced Setup](advanced-setup.md) for the full manual flow.

---

## Publishing Config

`swarm:install` publishes `config/swarm.php` as part of its first-run flow. To publish manually:

```bash
php artisan vendor:publish --tag=swarm-config
```

The published file appears at `config/swarm.php` in your application. Most options can be overridden with `SWARM_*` environment variables without re-publishing.

---

## Core

Top-level settings that apply to every swarm run regardless of topology or execution mode.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.topology` | string | `sequential` | `SWARM_TOPOLOGY` | Default topology used when a swarm class does not declare `#[Topology]`. Values: `sequential`, `parallel`, `hierarchical`. |
| `swarm.timeout` | int | `300` | `SWARM_TIMEOUT` | Best-effort orchestration deadline in seconds. Ordinary modes check before/between steps. Process-backed top-level parallel streaming enforces the absolute deadline while multiplexing and terminates local branch processes, but cannot guarantee cancellation of remote provider effects already accepted. |
| `swarm.max_agent_steps` | int | `10` | `SWARM_MAX_AGENT_STEPS` | Maximum number of agent steps per run. A sequential or parallel swarm with more agents than this throws a `SwarmException` before its first agent runs; hierarchical swarms fail when a run would exceed it. |
| `swarm.retention.prevent_prune` | bool | `false` | `SWARM_PREVENT_PRUNE` | When `true`, `swarm:prune` skips all destructive deletes (scheduled pruning becomes a no-op). Use in regulated deployments that manage retention outside the package. `--dry-run` still reports counts when this is enabled. |

---

## Scheduled Commands

Controls the command-owned finite leases used by `swarm:relay` and
`swarm:recover`. `swarm:recover` holds one lease for its whole sweep.
`swarm:relay` holds one lease per outbox lane — `durable` (step, branch and
queued_resume), `audit`, `callback` — and only while that lane drains a batch, so
relays selecting different lanes never block each other (see
[Command overlap leases](maintenance.md#command-overlap-leases) for the
split-cadence schedule this allows). Scheduler examples derive their whole-minute
mutex expiry from the same lease duration.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.commands.overlap.store` | string\|null | `null` | `SWARM_COMMAND_OVERLAP_STORE` | Atomic cache-lock store for `swarm:relay` and `swarm:recover`; `null` uses `cache.default`. Array, null, failover, and non-lock-capable stores fail loud. File covers one host only; multi-host deployments require a shared store. |
| `swarm.commands.overlap.lease_seconds` | int | `3600` | `SWARM_COMMAND_OVERLAP_LEASE_SECONDS` | Finite command lease, applied to the `swarm:recover` lease and to each `swarm:relay` lane lease. Must be positive and longer than the worst-case recovery sweep and single relay drain batch. Direct invocation becomes startable at exact expiry; recommended scheduler mutexes round the duration up to whole minutes. A command that outlives the lease is no longer protected. |

---

## Persistence

Controls the primary persistence driver and at-rest encryption behavior. Changing the driver requires migrating existing data manually.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.persistence.driver` | string | `cache` | `SWARM_PERSISTENCE_DRIVER` | Primary persistence driver for context, artifacts, and history. Values: `cache`, `database`. |
| `swarm.persistence.encrypt_at_rest` | bool | `false` (cache) / `true` (database) | `SWARM_ENCRYPT_AT_REST` | When any database persistence driver is active, designated sensitive string columns (prompts, agent outputs, branch I/O, etc.) are sealed with Laravel's encrypter (`APP_KEY`). Defaults to `true` when `SWARM_PERSISTENCE_DRIVER` or any sub-driver is `database`. Set to `false` only when relying on database-level or volume-level encryption instead. |
| `swarm.persistence.decrypt_failure_policy` | string | `null_with_log` | `SWARM_PERSISTENCE_DECRYPT_FAILURE_POLICY` | What happens when decrypting a `sw0:`-prefixed column fails (wrong or rotated `APP_KEY`, corrupt rows). `null_with_log` — log a warning and return `null` for that field. `legacy` — return stored bytes unchanged (surfaces ciphertext strings). `throw` — rethrow the decryption exception. Unrecognized values are treated as `null_with_log`. The audit relay does not use this policy: it dead-letters a row it cannot decrypt, under every value. |
| `swarm.persistence.warn_on_invalid_decrypt_failure_policy` | bool | `true` | `SWARM_WARN_ON_INVALID_DECRYPT_FAILURE_POLICY` | When `true`, logs once per worker if `decrypt_failure_policy` is set to an unrecognized value. Disable to avoid extra log lines in strict environments. |
> **Note:** JSON columns (context data, metadata, artifacts) remain structured JSON in the database; `encrypt_at_rest` seals designated string columns only. Do not store secrets inside JSON payloads unless your application encrypts them separately.

> **Key rotation:** Rotating `APP_KEY` without re-encrypting existing rows leaves them undecipherable. Plan key rotation with your operational model. See [APP_KEY Rotation](app-key-rotation.md) for the runbook.

---

## Native Inputs

Native Laravel AI `UserMessage` admission is default-off. Existing admitted
references remain readable when the writer flag is disabled so workers can drain
before rollback.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.native_inputs.enabled` | bool | `false` | `SWARM_NATIVE_INPUTS_ENABLED` | Admit new native message input. Enable only after migrations and v1 readers are present on every worker. |
| `swarm.native_inputs.disk` | string\|null | `null` | `SWARM_NATIVE_INPUTS_DISK` | Private disk used for Swarm-promoted local/base64 files and approved stored references. Required for recoverable attachments. |
| `swarm.native_inputs.retention_seconds` | int | `86400` | `SWARM_NATIVE_INPUTS_RETENTION_SECONDS` | Envelope retention and execution deadline. Size beyond the longest queue plus durable recovery window. |
| `swarm.native_inputs.max_attachments` | int | `8` | `SWARM_NATIVE_INPUTS_MAX_ATTACHMENTS` | Maximum attachment count admitted for one native message. |
| `swarm.native_inputs.max_attachment_bytes` | int | `10485760` | `SWARM_NATIVE_INPUTS_MAX_ATTACHMENT_BYTES` | Maximum bytes admitted for each locally readable or configured-disk attachment. |
| `swarm.native_agent_settings.enabled` | bool | `false` | `SWARM_NATIVE_AGENT_SETTINGS_ENABLED` | Admit new v2 per-run tool, message-history and conversation settings. Requires `swarm.native_inputs.enabled=true`; existing v2 references remain readable while this layered writer is disabled. Enable only after every worker has v2 readers. |
| `swarm.native_agent_settings.max_messages` | int | `100` | `SWARM_NATIVE_AGENT_SETTINGS_MAX_MESSAGES` | Maximum seeded `withMessages()` entries per recipient. Values are clamped to the inclusive range 1–1,000; zero, negative, and non-numeric values normalize to 1. |
| `swarm.native_agent_settings.max_message_bytes` | int | `1048576` | `SWARM_NATIVE_AGENT_SETTINGS_MAX_MESSAGE_BYTES` | Maximum total encoded bytes across seeded `withMessages()` entries per recipient. Values are clamped to the inclusive range 1 byte–16 MiB; zero, negative, and non-numeric values normalize to 1 byte. |
| `swarm.native_agent_settings.tool_factories` | array | `[]` | none | Application-owned stable identifier to `NativeAgentToolFactory` class map. Factories expand once at admission into sealed reconstructible tool references. |
| `swarm.tables.native_inputs` | string | `swarm_native_inputs` | `SWARM_NATIVE_INPUTS_TABLE` | Operational envelope table. A custom name requires a matching published migration. |

Recoverable native input also requires database persistence and
`swarm.persistence.encrypt_at_rest=true`. Ownership authorization, explicit
recipient selection, rollout, and rollback are documented in
[Native messages and attachments](native-inputs.md).

---

## Context, Artifacts, and History Stores

Sub-driver overrides for individual stores. By default each store inherits from `swarm.persistence.driver`. Set a specific env var to route that store to a different driver.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.context.driver` | string\|null | `null` (inherits) | `SWARM_CONTEXT_DRIVER` | Storage driver for `RunContext` data. `null` inherits from `swarm.persistence.driver`. |
| `swarm.context.ttl` | int | `3600` | `SWARM_CONTEXT_TTL` | Cache TTL in seconds for context entries when using the cache driver. |
| `swarm.context.store` | string\|null | `null` | `SWARM_CONTEXT_STORE` | Named cache store to use for context (e.g. `redis`). `null` uses the default cache store. |
| `swarm.context.prefix` | string | `swarm:context:` | `SWARM_CONTEXT_PREFIX` | Cache key prefix for context entries. |
| `swarm.artifacts.driver` | string\|null | `null` (inherits) | `SWARM_ARTIFACTS_DRIVER` | Storage driver for run artifacts. `null` inherits from `swarm.persistence.driver`. |
| `swarm.artifacts.store` | string\|null | `null` | `SWARM_ARTIFACTS_STORE` | Named cache store for artifacts. `null` uses the default cache store. |
| `swarm.artifacts.prefix` | string | `swarm:artifacts:` | `SWARM_ARTIFACTS_PREFIX` | Cache key prefix for artifact entries. |
| `swarm.history.driver` | string\|null | `null` (inherits) | `SWARM_HISTORY_DRIVER` | Storage driver for run history and step records. `null` inherits from `swarm.persistence.driver`. |
| `swarm.history.store` | string\|null | `null` | `SWARM_HISTORY_STORE` | Named cache store for history entries. `null` uses the default cache store. |
| `swarm.history.prefix` | string | `swarm:history:` | `SWARM_HISTORY_PREFIX` | Cache key prefix for history entries. |
| `swarm.history.index_prefix` | string | `swarm:index:` | `SWARM_HISTORY_INDEX_PREFIX` | Cache key prefix for history index entries. |
| `swarm.history.latest_prefix` | string | `swarm:index:latest` | `SWARM_HISTORY_LATEST_PREFIX` | Cache key prefix for the latest-run index. |

---

## Capture

Controls what is persisted into history, context, and response payloads. Defaults are conservative — opt in when you need full prompts and outputs stored. Treat prompts, outputs, and tool payloads as sensitive whenever capture is enabled.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.capture.inputs` | bool | `false` | `SWARM_CAPTURE_INPUTS` | Persist the swarm's input prompt/task into run history. |
| `swarm.capture.outputs` | bool | `false` | `SWARM_CAPTURE_OUTPUTS` | Persist the final agent output into run history. With this off, streamed function-tool and reasoning payloads redact values to `[redacted]` while preserving keys. [Provider-tool payloads](provider-tool-events.md#capture-and-bounds) withhold the entire structure, including keys, as `data_status=redacted` with `data=[]`. |
| `swarm.capture.artifacts` | bool | `false` | `SWARM_CAPTURE_ARTIFACTS` | Persist step artifacts into the artifact store. |
| `swarm.capture.active_context` | bool | `false` | `SWARM_CAPTURE_ACTIVE_CONTEXT` | Persist the active `RunContext` data snapshot into run history. |

> See [persistence-and-history.md](persistence-and-history.md) for full capture behavior and redaction rules.

---

## Provider-tool payloads

Native provider-tool activity uses the existing output capture policy. These
settings bound captured JSON data; event identity envelopes remain ordered even
when data is withheld. See [availability and bounds](provider-tool-events.md#capture-and-bounds).

| Key | Type | Default | Hard ceiling |
| --- | --- | --- | --- |
| `swarm.provider_tools.max_event_bytes` | int | `65536` | 1 MiB per event |
| `swarm.provider_tools.max_step_bytes` | int | `262144` | 16 MiB per streamed step |
| `swarm.provider_tools.max_depth` | int | `32` | 64 nested levels |

Negative integer settings clamp to zero, non-integers use defaults, and values
above the ceilings clamp to those ceilings. Withheld data reports `partial` with
reason `limit`; these settings do not cap event count. There are no environment
variable aliases for these keys.

---

## Citations

Bounds the provider citation evidence kept for each agent invocation. Whole
sources are retained until either limit is reached; evidence cut by a limit is
reported as partial with the reason `limit`. These keys have no environment
variables; set them in a published `config/swarm.php`. See
[Citations](citations.md).

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.citations.max_count` | int | `256` | — | Maximum citation records kept per invocation. |
| `swarm.citations.max_bytes` | int | `262144` | — | Maximum encoded bytes of citation evidence kept per invocation. |

## Native step results

Completed steps expose a bounded native Laravel AI response projection. These
limits apply before process/queue serialization and before persistence. See
[Native Step Results](native-step-results.md) for the field inventory, capture
behavior, and hard ceilings.

| Key | Type | Default | Env Var |
| --- | --- | --- | --- |
| `swarm.native_results.max_bytes` | int | `262144` | `SWARM_NATIVE_RESULTS_MAX_BYTES` |
| `swarm.native_results.max_event_bytes` | int | `4096` | `SWARM_NATIVE_RESULTS_MAX_EVENT_BYTES` |
| `swarm.native_results.max_generation_steps` | int | `64` | `SWARM_NATIVE_RESULTS_MAX_GENERATION_STEPS` |
| `swarm.native_results.max_tool_statuses` | int | `256` | `SWARM_NATIVE_RESULTS_MAX_TOOL_STATUSES` |
| `swarm.native_results.max_structured_depth` | int | `32` | `SWARM_NATIVE_RESULTS_MAX_STRUCTURED_DEPTH` |
| `swarm.native_results.max_structured_items` | int | `4096` | `SWARM_NATIVE_RESULTS_MAX_STRUCTURED_ITEMS` |
| `swarm.native_results.max_reasoning_bytes` | int | `65536` | `SWARM_NATIVE_RESULTS_MAX_REASONING_BYTES` |

Values clamp to the hard ceilings documented in the guide. A limited result is
explicitly marked `partial`; the projector never stores a truncated JSON string.

---

## Native tool failures

What a failing native tool does to a swarm run. `propagate` keeps Swarm's
documented contract — the handler's own exception surfaces and the run fails — on
every supported `laravel/ai` version. `recover` defers to `laravel/ai`, which
from v1.4.0 reports the failure and returns it to the model so the agent can
carry on.

| Key | Type | Default | Env Var |
| --- | --- | --- | --- |
| `swarm.native_tool_failure_policy` | string | `propagate` | `SWARM_NATIVE_TOOL_FAILURE_POLICY` |

Anything that is not a string is treated the same as an unrecognised value —
`SWARM_NATIVE_TOOL_FAILURE_POLICY=false` arrives as a boolean, for instance.

Accepted values are `propagate` and `recover`, matched case-insensitively. An
unrecognised value falls back to `propagate` rather than throwing. `swarm:health`
reports the effective policy and says when the configured value was not
recognised, so the fallback is visible rather than silent — the read itself stays
quiet because it happens inside the failure path.

[Error Handling](error-handling.md#native-tool-failures) is the single reference
for the rest: that the policy covers swarm runs only, when a failing tool does
not fail the run (a tool throwing *inside* a nested sub-agent is one such case,
and is distinct from a sub-agent's own run failure, which `laravel/ai` v1.4.1
changed), the preconditions under which
`propagate` holds, where the value is read from (parallel branches, queue workers
and `config:cache` each matter), and what `recover` changes besides the control
flow.

---

## Limits

Hard limits on payload sizes. All limits default to `null` (uncapped). Enforced at run start across all execution modes.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.limits.max_input_bytes` | int\|null | `null` | `SWARM_MAX_INPUT_BYTES` | Maximum size of the run input payload in bytes. `null` means uncapped. |
| `swarm.limits.max_output_bytes` | int\|null | `null` | `SWARM_MAX_OUTPUT_BYTES` | Maximum size of the final output payload in bytes. `null` means uncapped. |
| `swarm.limits.max_metadata_bytes` | int\|null | `null` | `SWARM_MAX_METADATA_BYTES` | Maximum size of the run metadata array when JSON-encoded, in bytes. `null` means uncapped. Only the `fail` overflow strategy applies to metadata; `truncate` is not supported for structured arrays. |
| `swarm.limits.overflow` | string | `fail` | `SWARM_LIMIT_OVERFLOW` | What happens when a limit is exceeded. `fail` — throw an exception before the run starts. `truncate` — truncate the payload to the limit (not applicable to metadata). |

---

## Guardrails

Guardrails validate input, each agent step, and final output. They are not orchestration middleware. See [guardrails.md](guardrails.md) for implementing guardrail classes.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.guardrails.input` | array | `[]` | — | Array of input guardrail class names applied before the swarm runs. |
| `swarm.guardrails.step` | array | `[]` | — | Array of step guardrail class names applied after each agent step. |
| `swarm.guardrails.output` | array | `[]` | — | Array of output guardrail class names applied to the final swarm output. |
| `swarm.guardrails.child_inheritance` | string | `own_and_global` | `SWARM_GUARDRAILS_CHILD_INHERITANCE` | How child swarms inherit guardrails. `own_and_global` — global config entries plus the swarm's own `DefinesGuardrails::guardrails()`. `own_global_and_parent` — also merges parent swarm guardrails when `parent_run_id` resolves via history. |
| `swarm.guardrails.parallel_failure_policy` | string | `existing` | `SWARM_GUARDRAILS_PARALLEL_FAILURE_POLICY` | Applies to sync `ParallelRunner` only; durable queued parallel branches fall back to `existing`. `existing` — validate each branch immediately before that branch's step is recorded. `batch_validate_before_record` — validate every parallel output before any step completion row is written. |

Guardrail classes are registered in the config array, not via env vars. Example:

```php
'guardrails' => [
    'input'  => [App\Swarm\Guardrails\ProfanityGuardrail::class],
    'step'   => [App\Swarm\Guardrails\StepSizeGuardrail::class],
    'output' => [App\Swarm\Guardrails\OutputPiiGuardrail::class],
],
```

---

## Static Hierarchical

Controls behavior specific to the `StaticHierarchical` topology.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.static_hierarchical.stream_parallel_branches` | string | `concurrent` | `SWARM_STATIC_HIERARCHICAL_STREAM_PARALLEL_BRANCHES` | How parallel groups behave when a static hierarchical swarm is streamed. `concurrent` — branches run via `ConcurrencyManager` (no live text deltas from branches; sequential nodes after the join stream normally). `sequential` — branches stream one at a time in declaration order; sequential nodes after the join stream normally. |

---

## Hierarchical

Controls behavior specific to the dynamic `Hierarchical` topology when streamed (v0.15.0+). See the [Streaming Substrate Author Guide](streaming-substrate-author-guide.md).

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.hierarchical.stream_parallel_branches` | string | `concurrent` | `SWARM_HIERARCHICAL_STREAM_PARALLEL_BRANCHES` | How parallel groups behave when a dynamic hierarchical swarm is streamed, independent of the static-hierarchical key of the same name. `concurrent` — branches run via `ConcurrencyManager` (no live text deltas from branches). `sequential` — branches stream one at a time in declaration order. `#[StreamParallelBranches]` overrides this per swarm. |

---

## Queue

Queue connection and name used for `queue()` execution and hierarchical parallel coordination.
The jobs behind `queue()` and `broadcastOnQueue()` always encrypt their command
with `APP_KEY`; there is no Swarm config opt-out. A valid key is required for
sync and test queues too. See
[Encrypted queued swarm payloads](../UPGRADING.md#encrypted-queued-swarm-payloads).

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.queue.connection` | string\|null | `null` | `SWARM_QUEUE_CONNECTION` | Laravel queue connection for queued swarm jobs. `null` uses the application's default queue connection. |
| `swarm.queue.name` | string\|null | `null` | `SWARM_QUEUE` | Queue name for queued swarm jobs. `null` uses the connection's default queue. |
| `swarm.queue.tries` | int | `1` | `SWARM_QUEUE_TRIES` | Number of attempts for `InvokeSwarm` and `BroadcastSwarm` jobs. Defaults to `1` regardless of the worker's `--tries` flag — a retry restarts the full swarm run (no checkpoint), re-dispatching all tools and re-spending LLM tokens. Raise only if your swarms are idempotent and the token cost of a full restart is acceptable. Does **not** affect durable advance jobs (`AdvanceDurableSwarm`/`AdvanceDurableBranch`), which derive their tries from `swarm.durable.job.tries`. |
| `swarm.queue.timeout` | int\|null | `null` | `SWARM_QUEUE_TIMEOUT` | Queue worker timeout (seconds) for queued swarm jobs. `null` inherits the worker's `--timeout` — a package-level default would kill legitimately long LLM runs. Set explicitly only when you need a hard ceiling. |
| `swarm.queue.hierarchical_parallel.coordination` | string | `in_process` | `SWARM_QUEUE_HIERARCHICAL_PARALLEL_COORDINATION` | How hierarchical parallel route nodes coordinate when dispatched with `queue()`. `in_process` — parallel groups execute sequentially in declaration order within the same job. `multi_worker` — branches are dispatched as separate jobs and coordinated across workers (requires database-backed persistence and durable tables). |
| `swarm.queue.hierarchical_parallel.connection` | string\|null | `null` | `SWARM_QUEUE_HIERARCHICAL_PARALLEL_CONNECTION` | Queue connection for hierarchical parallel coordination jobs. |
| `swarm.queue.hierarchical_parallel.name` | string\|null | `null` | `SWARM_QUEUE_HIERARCHICAL_PARALLEL_NAME` | Queue name for hierarchical parallel coordination jobs. |
| `swarm.queue.hierarchical_parallel.branch.connection` | string\|null | `null` | `SWARM_QUEUE_HIERARCHICAL_PARALLEL_BRANCH_CONNECTION` | Queue connection for individual parallel branch jobs. |
| `swarm.queue.hierarchical_parallel.branch.name` | string\|null | `null` | `SWARM_QUEUE_HIERARCHICAL_PARALLEL_BRANCH_NAME` | Queue name for individual parallel branch jobs. |
| `swarm.queue.hierarchical_parallel.resume.connection` | string\|null | `null` | `SWARM_QUEUE_HIERARCHICAL_PARALLEL_RESUME_CONNECTION` | Queue connection for the resume-after-join job. |
| `swarm.queue.hierarchical_parallel.resume.name` | string\|null | `null` | `SWARM_QUEUE_HIERARCHICAL_PARALLEL_RESUME_NAME` | Queue name for the resume-after-join job. |

---

[ResumeQueuedHierarchicalSwarm](../src/Jobs/ResumeQueuedHierarchicalSwarm.php)
uses [ConfiguresDurableAdvanceJob](../src/Jobs/Concerns/ConfiguresDurableAdvanceJob.php)
for retries, backoff and timeout; ordinary `swarm.queue.tries` / `timeout` do not
configure it.

## Callbacks

Queue and durable terminal callbacks require database persistence and are
delivered by `swarm:relay --type=callback`. Stream `catch()` runs in-process and
does not use these settings.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.callbacks.enabled` | bool | `false` | `SWARM_CALLBACKS_ENABLED` | Registration and delivery kill switch. Boolean strings such as `off` and `no` are false. Earlier rows still settle while disabled and resume after re-enablement. |
| `swarm.callbacks.queue.connection` | string\|null | `null` | `SWARM_CALLBACKS_QUEUE_CONNECTION` | Queue connection for callback delivery jobs; `null` uses the application default. |
| `swarm.callbacks.queue.name` | string\|null | `null` | `SWARM_CALLBACKS_QUEUE` | Queue name for callback delivery jobs; `null` uses the connection default. |
| `swarm.callbacks.max_attempts` | int | `5` | `SWARM_CALLBACKS_MAX_ATTEMPTS` | Delivery acquisitions allowed before dead-lettering. Relay reservations and queue-dispatch attempts do not consume this count. |
| `swarm.callbacks.reservation_timeout_seconds` | int\|null | `null` | `SWARM_CALLBACKS_RESERVATION_TIMEOUT_SECONDS` | Delivery lease; `null` uses `swarm.durable.relay.reservation_timeout_seconds` (default `60`). Set above queue delay plus the longest callback execution. |
| `swarm.callbacks.retry_backoff_seconds` | int | `60` | `SWARM_CALLBACKS_RETRY_BACKOFF_SECONDS` | Delay after callback or queue-dispatch failure before another relay claim is eligible; clamped to at least 1 second. |
| `swarm.callbacks.stale_warning_threshold_seconds` | int | `0` | `SWARM_CALLBACKS_STALE_WARNING_THRESHOLD_SECONDS` | Age at which eligible work warns in `swarm:health`; `0` means twice the effective reservation timeout. |
| `swarm.callbacks.dead_letter_retention_days` | int\|null | `null` | `SWARM_CALLBACKS_DEAD_LETTER_RETENTION_DAYS` | Positive days allow age-based dead-letter pruning. With `null`, dead letters remain until their terminal run history expires; non-delivering callback rows are then pruned with that run. |

Callbacks are delivered at least once. Keep them idempotent and schedule the
relay whenever this feature is enabled.

## Streaming / Replay

Controls HTTP protocol projection, process-backed parallel streaming, and the
optional persisted replay feature. Each is disabled by default. See
[Streaming](streaming.md) for the typed event/replay contract and
[Vercel and AG-UI protocol projection](native-chat-protocols.md) for the native
HTTP adapter, deployment checklist, and exact privacy limits.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.streaming.native_protocols.enabled` | bool | `false` | `SWARM_NATIVE_CHAT_PROTOCOLS_ENABLED` | Enables explicit Vercel and AG-UI projection on `StreamableSwarmResponse`. This does not create a route or bypass application authorization. Rebuild cached configuration and recycle long-lived application workers when changing it. |
| `swarm.streaming.native_protocols.final_agent_live` | bool | `false` | `SWARM_NATIVE_CHAT_PROTOCOLS_FINAL_AGENT_LIVE` | Opt-in. When `true`, the `FinalAgent` projection of a live sequential stream sends the final step's text (and its tool input, when `swarm.streaming.tool_input.enabled` is also on) as they arrive when no step or output guardrail applies. `false` (the default) buffers the whole answer until the workflow succeeds. Persisted replay always buffers. Rebuild cached configuration and recycle long-lived application workers when changing it. See [Vercel and AG-UI protocol projection](native-chat-protocols.md#choose-a-projection). |
| `swarm.streaming.tool_input.enabled` | bool | `false` | `SWARM_STREAMING_TOOL_INPUT` | Opt-in. Stream the tool input `laravel/ai` v1.4.2+ reports while a model writes a tool call's arguments, as `swarm_tool_input_start` / `_delta` / `_error`. Off, those events are skipped: nothing is streamed, stored, broadcast or counted toward `swarm.context_growth`. See [Tool input as it is written](streaming.md#tool-input-as-it-is-written). |
| `swarm.streaming.parallel.enabled` | bool | `false` | `SWARM_PARALLEL_STREAMING_ENABLED` | Enables real top-level parallel live multiplexing. Requires Laravel's `process` concurrency driver and loopback process transport; unsupported drivers fail before agent invocation and never masquerade buffered completion as streaming. |
| `swarm.streaming.parallel.max_branches` | int | `32` | `SWARM_PARALLEL_STREAMING_MAX_BRANCHES` | Maximum branch processes admitted to one parallel live stream. This is not a raw file-descriptor or application-wide ceiling: every branch uses multiple pipes/sockets, and overlapping requests multiply the total. Runtime range: 1–256. |
| `swarm.streaming.parallel.max_frame_bytes` | int | `2097152` | `SWARM_PARALLEL_STREAMING_MAX_FRAME_BYTES` | Maximum encoded bytes for one atomic branch event or terminal frame. Events are never split. Runtime range: 1 KiB–4 MiB. |
| `swarm.streaming.parallel.cancel_grace_milliseconds` | int | `250` | `SWARM_PARALLEL_STREAMING_CANCEL_GRACE_MILLISECONDS` | Grace period before active sibling processes are forcibly stopped after branch failure, deadline, protocol failure, or consumer abandonment. Runtime range: 0–10000 ms. |
| `swarm.streaming.replay.enabled` | bool | `false` | `SWARM_STREAM_REPLAY_ENABLED` | When `true`, all streamed swarm runs are automatically stored for replay via `SwarmHistory::replay($runId)`. Can also be enabled per-run with `storeForReplay()`. |
| `swarm.streaming.replay.driver` | string\|null | `null` (inherits) | `SWARM_STREAM_REPLAY_DRIVER` | Storage driver for stream replay events. `null` inherits from `swarm.persistence.driver`. |
| `swarm.streaming.replay.failure_policy` | string | `fail` | `SWARM_STREAM_REPLAY_FAILURE_POLICY` | What happens when writing a replay event fails. `fail` — the stream fails (default). `continue` — the failure is swallowed and partial replay is unavailable. |
| `swarm.streaming.replay.store` | string\|null | `null` | `SWARM_STREAM_REPLAY_STORE` | Named cache store for stream replay events. `null` uses the default cache store. |
| `swarm.streaming.replay.prefix` | string | `swarm:stream:` | `SWARM_STREAM_REPLAY_PREFIX` | Cache key prefix for stream replay entries. |

---

## Compaction

Controls the background compactor that bounds the hot causal log by graduating sealed history to cold storage (v0.15.0+, database driver only). The `swarm:compact` command is **not** auto-scheduled — see the [Streaming Substrate Operator Runbook](operator-runbook-streaming-substrate.md).

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.compaction.lease_seconds` | int | `300` | `SWARM_COMPACTION_LEASE_SECONDS` | How long a per-run compaction lease is held. The lease expires naturally if the job process dies, so a crashed compaction self-heals on the next sweep. |

---

## Context Growth

Governs a streaming run's hot working set by declared intent (v0.15.0+). An author declares a `#[ContextGrowthPolicy]`; the operator supplies the budget. The budget and hard-cap default to `null` (inert) — the package imposes no number unless you set one. See the [Streaming Substrate Author Guide](streaming-substrate-author-guide.md#context-growth-policy).

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.context_growth.policy` | string | `degrade_to_cold` | `SWARM_CONTEXT_GROWTH_POLICY` | Framework default growth-policy rung when a swarm declares no `#[ContextGrowthPolicy]`. Cumulative ladder: `ignore` → `warn` → `degrade_to_cold` → `backpressure` → `refuse`. |
| `swarm.context_growth.budget_events` | int\|null | `null` (inert) | `SWARM_CONTEXT_GROWTH_BUDGET_EVENTS` | Soft budget in hot stream events (every streamed event counts, including each text and tool-input delta). `null` leaves the policy inert; supplying a number activates the default `degrade_to_cold` behaviour unless an author declares another rung. Measured per stream segment (resets when a run resumes in a fresh process). |
| `swarm.context_growth.hard_cap_events` | int\|null | `null` (disabled) | `SWARM_CONTEXT_GROWTH_HARD_CAP_EVENTS` | Absolute ceiling that clamps author intent — a breach refuses the run regardless of declared policy (even `ignore`). Best-effort governance, not a correctness invariant. |
| `swarm.context_growth.backpressure_delay_ms` | int | `250` | `SWARM_CONTEXT_GROWTH_BACKPRESSURE_DELAY_MS` | Bounded delay inserted at a step boundary under the `backpressure` rung. Clamped to a safe maximum. |

---

## Durable

Settings for `dispatchDurable()` execution. Durable runs are database-backed and checkpointed, allowing them to survive worker restarts. See [durable-execution.md](durable-execution.md) for full durable execution behavior.

### Core Durable Settings

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.step_timeout` | int | `300` | `SWARM_DURABLE_STEP_TIMEOUT` | Maximum seconds a single durable step may run before the job times out. The actual queue job timeout is `step_timeout + job.timeout_margin_seconds`. |

### Durable Stream Batching

For `#[DurableStreaming]` runs, write text, reasoning and tool-input deltas to
`swarm_stream_events` as one multi-row `INSERT` per batch instead of one per event.
A node's first event and every event that is not a delta are still written at
once. See [Batched causal-log writes](durable-execution.md#batched-causal-log-writes)
for what a reader of the table sees, and when.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.stream_batching.enabled` | bool | `false` | `SWARM_DURABLE_STREAM_BATCHING` | Turn batching on. Off writes every event as its own `INSERT`, as before. |
| `swarm.durable.stream_batching.max_events` | int | `50` | `SWARM_DURABLE_STREAM_BATCHING_MAX_EVENTS` | Most deltas per batch, 1–100. The cap keeps one statement under SQLite's older 999-variable limit. |
| `swarm.durable.stream_batching.max_bytes` | int | `262144` | `SWARM_DURABLE_STREAM_BATCHING_MAX_BYTES` | Most encoded payload bytes per batch. Keep it well under the database packet limit. A single larger event is written on its own. |
| `swarm.durable.stream_batching.max_age_ms` | int | `250` | `SWARM_DURABLE_STREAM_BATCHING_MAX_AGE_MS` | Longest span of emission time one batch holds. It is checked as events arrive, with no timer, so deltas held while a provider is silent wait for its next event. `0` writes held deltas on every next delta. |

### Durable Job Settings

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.job.tries` | int | `3` | `SWARM_DURABLE_JOB_TRIES` | Number of attempts for `AdvanceDurableSwarm` and `AdvanceDurableBranch` jobs before they are marked failed. |
| `swarm.durable.job.timeout_margin_seconds` | int | `60` | `SWARM_DURABLE_JOB_TIMEOUT_MARGIN_SECONDS` | Seconds added to `step_timeout` to compute the queue job's hard timeout. Gives the step room to clean up before the job is killed. |
| `swarm.durable.job.backoff_seconds` | array | `[10, 30, 60]` | `SWARM_DURABLE_JOB_BACKOFF_SECONDS` | Retry backoff delays in seconds as a comma-separated string (e.g. `10,30,60`). Zero values are filtered out. |

### Durable Parallel Settings

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.parallel.failure_policy` | string | `collect_failures` | `SWARM_DURABLE_PARALLEL_FAILURE_POLICY` | How parallel branch failures are handled in durable runs. `collect_failures` — all branches run to completion; failures are collected and the run fails after all branches finish. |
| `swarm.durable.parallel.max_concurrent_branches` | int\|null | `null` | `SWARM_DURABLE_PARALLEL_MAX_CONCURRENT_BRANCHES` | Cap on how many branches of one step-durable hierarchical fan-out are admitted and unfinished at once. `null` (or an empty value) is unlimited: every branch is dispatched at the fan-out, as before. Set to `N`, the first `N` branches are dispatched and the rest are held; each time a branch finishes, one held branch is released into its slot. Must be a positive integer — anything else throws when a durable run starts. Requires the bundled database run store and outbox on one connection. Per fan-out, not global: choose `N` below your branch-queue workers and size the swarm timeout for the longer fan-out. See [Capping branch fan-out](durable-execution.md#capping-branch-fan-out). |
| `swarm.durable.parallel.queue.connection` | string\|null | `null` | `SWARM_DURABLE_PARALLEL_QUEUE_CONNECTION` | Queue connection for durable parallel branch jobs. `null` falls back to `swarm.durable.queue.connection`. |
| `swarm.durable.parallel.queue.name` | string\|null | `null` | `SWARM_DURABLE_PARALLEL_QUEUE` | Queue name for durable parallel branch jobs. |

### Durable Queue Settings

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.queue.connection` | string\|null | `null` | `SWARM_DURABLE_QUEUE_CONNECTION` | Queue connection for durable advance jobs. `null` leaves the job's connection unset. See [Which connection a stored row's job goes to](maintenance.md#which-connection-a-stored-rows-job-goes-to). |
| `swarm.durable.queue.name` | string\|null | `null` | `SWARM_DURABLE_QUEUE` | Queue name for durable advance jobs. |

### Durable Recovery

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.recovery.grace_seconds` | int | `300` | `SWARM_DURABLE_RECOVERY_GRACE_SECONDS` | How many seconds a durable run must be stalled before `swarm:recover` considers it eligible for recovery. Prevents re-dispatching runs that are still actively processing. Also how long a worker that claimed a child swarm has to create its run before `swarm:recover` fails the child, and, with the bundled store, how long after a child's run ends before it delivers an outcome nobody recorded. |

### Durable Relay

The transactional outbox relay (`swarm:relay`) drains `swarm_durable_outbox` rows and dispatches the corresponding queue jobs. **You must schedule this command, or run it as a daemon (`swarm:relay --daemon`, below), for durable execution to advance:**

```php
// routes/console.php
Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
```

Without the relay, durable runs stall permanently after the first step completes.

To poll faster than once a minute without a framework boot per tick, run
`swarm:relay --daemon` under a process supervisor instead of the schedule entry:
one long-lived process that drains every selected lane once per cycle and sleeps
adaptively between cycles. It requires `pcntl`, stops gracefully on `SIGTERM`,
`SIGINT` and `queue:restart` (read from the default cache store), and supports
`--max-time` and `--memory` like `queue:work`. See
[Daemon relay](maintenance.md#daemon-relay) for choosing between the two, a
Supervisor example, and deploy guidance.

On the `sync` and `deferred` queue drivers, and on a `failover` connection that
reaches one of them, the relay runs each step or branch inside its own drain.
On `deferred`, it runs the pushed job apart from the application's other
`defer()` callbacks, which stay pending, and deletes the row only after the job
has run. Size the reservation timeout for the whole inline batch: keep
`swarm.durable.relay.reservation_timeout_seconds` (default `60`) above `--limit`
times the slowest inline step, or lower `--limit` for these connections (see
[Concurrent relays](#concurrent-relays)). A duplicate skips a step that another
worker still leases or that has already advanced. A step that outlives its
execution lease can run again.

The relay reads a stored queue connection name as Laravel does: `''` and `'0'`
store no name, so the job goes where Laravel routes it at dispatch (see
[Which connection a stored row's job goes to](maintenance.md#which-connection-a-stored-rows-job-goes-to)),
`'null'` is the null driver, and a connection the queue manager has already
resolved is used even after its configuration is removed.
Only a name the relay can neither configure nor find already connected is
reported, skipped and deleted. A dotted name is followed through
`queue.connections` as Laravel does, and is treated as unknown unless it leads
to a connection's configuration (an array with a `driver` key): a stored
`redis.driver` (a driver string) or `failover.connections` (a list of names) is
unknown; `tenant.fast` under a `tenant` group is a connection.

If the relay cannot safely identify or isolate a deferred delivery, it stops the batch without running the job's deferred callback and throws `DeferredIsolationUnsupportedException`, which names the framework version and identifies the accepting queue connection when the push exposes it. Earlier successful rows are cleaned up under their reservation fence, and the run drains the other selected lanes before it fails. The affected and unprocessed rows are reclaimed after the reservation timeout, and the relay stops again on the same row until the cause is removed. See [When the relay stops on a deferred row](maintenance.md#when-the-relay-stops-on-a-deferred-row) for the recovery steps.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.relay.reservation_timeout_seconds` | int | `60` | `SWARM_DURABLE_RELAY_RESERVATION_TIMEOUT_SECONDS` | How long a relay worker's claim on an outbox entry is valid. Entries whose `reserved_at` is older than this are treated as abandoned and become eligible for re-claim by the next relay run. |
| `swarm.durable.relay.limit` | int | `100` | `SWARM_DURABLE_RELAY_LIMIT` | Maximum outbox entries drained per relay invocation, or per lane per cycle under `--daemon`. The `--limit` option on `swarm:relay` overrides this at runtime, capped at 10,000. |
| `swarm.durable.relay.daemon.min_sleep_ms` | int | `100` | `SWARM_DURABLE_RELAY_DAEMON_MIN_SLEEP_MS` | `swarm:relay --daemon` only. Sleep after a cycle that moved durable or callback rows, and the start of idle backoff. Whole milliseconds, at least 1. |
| `swarm.durable.relay.daemon.max_sleep_ms` | int | `3000` | `SWARM_DURABLE_RELAY_DAEMON_MAX_SLEEP_MS` | `swarm:relay --daemon` only. Ceiling for the idle sleep: the longest a new row waits for the next idle cycle to start, and roughly how long `queue:restart` takes to be noticed. Whole milliseconds, from `min_sleep_ms` to 60000. |
| `swarm.durable.relay.daemon.backoff_multiplier` | float | `2.0` | `SWARM_DURABLE_RELAY_DAEMON_BACKOFF_MULTIPLIER` | `swarm:relay --daemon` only. Factor the idle sleep grows by after each cycle that moved no durable or callback rows (idle, audit-only, transient failures, or a held lane). From 1 to 10. |
| `swarm.durable.relay.stale_warning_threshold_seconds` | int | `0` | `SWARM_DURABLE_RELAY_STALE_WARNING_THRESHOLD_SECONDS` | How old an unclaimed outbox row must be before `swarm:health` reports a warning — applies to both the durable outbox (`swarm:health --durable`) and the audit outbox (checked on bare `swarm:health`). `0` uses `2 × reservation_timeout_seconds` as the threshold. |
| `swarm.durable.relay.skip_idle_run_evidence` | bool | `false` | `SWARM_DURABLE_RELAY_SKIP_IDLE_RUN_EVIDENCE` | Opt-in. A scheduled or one-shot `swarm:relay` run emits `command.relay` only when the durable or callback lane moved or failed rows or a lane was held, as a daemon cycle does. Idle and audit-lane-only runs emit nothing, so a failing audit sink under `failure_policy=queue` stops collecting one `command.relay` row per run; a drain that throws still emits one with `status: error`. Off keeps one event per run. |

### Concurrent relays

When two drains reach the same lane on MySQL or PostgreSQL, each claim uses
`FOR UPDATE SKIP LOCKED` to select unlocked rows. Call `drain()` outside an
application transaction, as `swarm:relay` does, so the claim commits before
queue pushes or sink calls begin. An outer rollback can otherwise make work
that already reached the queue or sink eligible again. Size
`swarm.durable.relay.reservation_timeout_seconds` above the longest **whole
batch**. For callbacks, `swarm.callbacks.reservation_timeout_seconds` overrides
that setting when configured. Allow for queue delay and callback execution too.

If a reservation expires mid-batch, another drain can dispatch or emit the
same row. Drains stamp reservations after selecting the rows and compare that
stamp during cleanup. This comparison assumes synchronized worker clocks and
consistent database session time zones. A late audit failure still increments
the surviving row's attempts and records its error. Only the drain that owns
the reservation can release it or dead-letter the row after a failed emit.
A duplicate durable job skips work that another worker still leases or that
has already advanced.
A step that outlives `swarm.durable.step_timeout` can still execute again under
the existing recovery rules. An audit sink can receive the same evidence twice.
A callback can execute twice, including concurrently if its delivery lease
expires while the closure is running. Make callbacks idempotent.

SQLite has no `SKIP LOCKED`. It allows one writer at a time. Overlapping claim
transactions can raise `database is locked`; the failed claim rolls back and the
error propagates. A later relay invocation can claim any remaining eligible
rows. The reservation still protects a committed claim while its batch runs,
until the reservation expires.

### Durable Child Swarms

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.child_swarms.retain_input` | bool | `true` | `SWARM_DURABLE_RETAIN_CHILD_INPUT` | Keep the input a parent gives a child swarm until the child finishes, so `swarm:recover` can start a child whose worker died before starting it. Separate from `swarm.capture.inputs`, which controls what history, events and inspection record; also needs `swarm.capture.active_context`. Off: no copy is stored and such a child is failed after `swarm.durable.recovery.grace_seconds`. See [Durable child swarms](durable-child-swarms.md#a-worker-that-dies-before-starting-the-child). |

### Durable Eager Dispatch

By default a durable step or branch reaches the queue only when `swarm:relay`
drains its outbox row, so the time between one step finishing and the next one
starting is bounded by the relay schedule. Do not schedule the relay every
second to shorten that: turn on eager dispatch instead and keep the relay on
`everyMinute()` as the recovery sweep on connections that eagerly push steps
and branches.

Eager dispatch shortens step and branch latency on connections that eagerly
push them. With `sync`, `deferred`, or a failover path that can reach either
before a terminal member, relay cadence governs delivery. Queued hierarchical
join resumes also wait for the relay.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.eager_dispatch` | bool | `false` | `SWARM_DURABLE_EAGER_DISPATCH` | Push the next advance job as soon as the transaction that wrote its outbox row commits, instead of waiting for the relay. Covers durable steps and branches and `queue()` `multi_worker` hierarchical branches; the queued hierarchical resume job stays relay-driven. |

With the flag on:

- The outbox row is still written in the same transaction as the checkpoint, but
  already reserved, so the relay leaves it alone. The pushed job deletes the row
  as soon as it holds its lease.
- The relay becomes the recovery sweep. If a push is lost (a process killed
  between commit and push, a queue outage), the row's reservation goes stale and
  the next relay run reclaims and dispatches it. Recovery therefore takes
  `reservation_timeout_seconds` plus up to one relay interval. Keep `swarm:relay`
  scheduled.
- The reservation clock starts when the row is written, not when the job is
  pushed. A job that waits in the queue longer than `reservation_timeout_seconds`
  can be pushed a second time by the relay. The execution lease and cursor
  guard duplicate jobs as described above. Raising the
  timeout means fewer duplicates under a queue backlog, but slower recovery of a
  lost push and slower health detection.
- A pushed job deletes its row only once it holds its lease, so a job that finds
  nothing to do (a cancelled, paused or already-advanced run, or a duplicate)
  leaves its row for the relay to reclaim and dispatch once more as a no-op. The
  `command.relay` audit event (see
  [Audit Evidence Contract](audit-evidence-contract.md)) reports these, and lost
  or late pushes, as `direct_reclaimed_count`, separately within
  `reclaimed_count`: `reclaimed_count` minus `direct_reclaimed_count` is the
  relay-health signal. The `swarm:relay` console output does not print either.
- `swarm:health --durable` reports a reserved row as pending only once its latest
  reservation is older than twice `reservation_timeout_seconds`, so a lost eager
  push shows up there after up to 2× the timeout. A relay attempt that fails
  renews the reservation and restarts that window.
- `signal()`, `resume()` and a finished child swarm's parent release now include a
  queue push on the calling request's path, after its transaction commits. A push
  that fails is reported and left to the relay, but a hung queue connection
  blocks the caller until the driver times out, so give the queue connection a
  bounded timeout (for example Redis `read_timeout`).
- `queue()` `multi_worker` hierarchical runs get their branches pushed on commit,
  but the job that resumes the run after the branches join is still delivered by
  the relay, so those runs keep up to one relay interval at the join.
- Nothing is pushed eagerly on the `sync` or `deferred` queue drivers, or on a
  `failover` connection whose push can reach either of them: on `sync` a push
  would run the whole run inline, one step inside the next, and on `deferred` it
  would wait for the end of the request or command. These rows wait for the
  relay to push them. When a sync or deferred member accepts the push, the job
  runs inside the relay's drain. When a worker-backed member accepts it, a
  worker runs the job. On these connections the relay cadence governs delivery
  even with eager dispatch on. Size the
  reservation timeout for the whole inline batch. A duplicate skips a step that
  another worker still leases or that has already advanced. A step that outlives
  its execution lease can run again.
- A failover push tries its `connections` in order and moves on only when one
  throws, so a `background` or `null` member (whose push does not throw) ends
  the chain, and a `sync` or `deferred` member after it keeps the push eager.
  Connection names are read as Laravel reads them, as in
  [Durable Relay](#durable-relay).
- The `background` driver is still pushed eagerly: the job runs in a process
  started after the response, not on a worker.
- A driver registered with `Queue::extend()` is not recognised, whatever queue
  it builds, and neither is a `Queue::route()` or `Queue::forward()` that sends a
  job without its own connection elsewhere.
- After a deploy or rollback, restart queue workers as usual. Jobs queued by the
  new code and run by old workers simply never delete their row; the relay
  reclaims it after the timeout and dispatches a duplicate that does nothing. No
  data is lost and there is no schema change.

### Durable Webhooks

Webhook support for durable runs allows external systems to deliver signals and results via HTTP. See [durable-webhooks.md](durable-webhooks.md) for full webhook configuration and signing.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.durable.webhooks.enabled` | bool\|string | `false` | `SWARM_WEBHOOKS_ENABLED` | Enable the webhook routes for durable run signal delivery. |
| `swarm.durable.webhooks.prefix` | string | `swarm/webhooks` | `SWARM_WEBHOOKS_PREFIX` | URL prefix for registered webhook routes. |
| `swarm.durable.webhooks.idempotency_ttl` | int | `3600` | `SWARM_WEBHOOK_IDEMPOTENCY_TTL` | How long (in seconds) webhook idempotency keys are retained to prevent duplicate delivery processing. |
| `swarm.durable.webhooks.auth.driver` | string | `signed` | `SWARM_WEBHOOK_AUTH_DRIVER` | Authentication driver for incoming webhooks. `signed` — HMAC signature verification. `token` — bearer token verification. `callback` — custom PHP callable for auth logic. |
| `swarm.durable.webhooks.auth.secret` | string\|null | `null` | `SWARM_WEBHOOK_SECRET` | HMAC secret for the `signed` auth driver. |
| `swarm.durable.webhooks.auth.token` | string\|null | `null` | `SWARM_WEBHOOK_TOKEN` | Bearer token for the `token` auth driver. |
| `swarm.durable.webhooks.auth.signature_header` | string | `X-Swarm-Signature` | `SWARM_WEBHOOK_SIGNATURE_HEADER` | HTTP header name carrying the HMAC signature. |
| `swarm.durable.webhooks.auth.timestamp_header` | string | `X-Swarm-Timestamp` | `SWARM_WEBHOOK_TIMESTAMP_HEADER` | HTTP header name carrying the request timestamp for replay-attack prevention. |
| `swarm.durable.webhooks.auth.tolerance_seconds` | int | `300` | `SWARM_WEBHOOK_TOLERANCE_SECONDS` | Maximum age (in seconds) of a signed webhook request before it is rejected as a replay. |
| `swarm.durable.webhooks.auth.callback` | string\|null | `null` | `SWARM_WEBHOOK_AUTH_CALLBACK` | Fully-qualified class or callable string for the `callback` auth driver. |

---

## Observability

Controls the telemetry sink that exports structured correlation payloads. Bind `SwarmTelemetrySink` in your service container to route records to logs, metrics, or tracing adapters. The default binding (`NoOpSwarmTelemetrySink`) discards all records. See [observability-logging-tracing.md](observability-logging-tracing.md) for sink implementation and correlation contract details.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.observability.enabled` | bool | `true` | `SWARM_OBSERVABILITY_ENABLED` | Master switch for the telemetry pipeline. When `false`, no records are sent to the sink. `stream.event` and `broadcast.event` direct hooks still respect this flag. |
| `swarm.observability.listen_to_events` | bool | `true` | `SWARM_OBSERVABILITY_LISTEN_EVENTS` | When `false`, lifecycle and package queue job telemetry event listeners are not registered. `stream.event` and `broadcast.event` direct hooks still fire when `enabled` is `true`. |
| `swarm.observability.failure_policy` | string | `swallow` | `SWARM_OBSERVABILITY_FAILURE_POLICY` | What happens when the telemetry sink throws. `swallow` — silently discard (default). `log` — record via application logger, then continue. Sink failures never propagate into swarm execution. |
| `swarm.observability.metadata_allowlist` | array | `[]` | `SWARM_OBSERVABILITY_METADATA_ALLOWLIST` | Comma-separated list of run metadata keys forwarded to telemetry payloads. Only listed keys are included. Empty list means no metadata is forwarded. |
| `swarm.observability.categories.include` | array\|null | `null` | — | When set, only telemetry records in the listed categories are forwarded to the sink. `null` includes all categories. |
| `swarm.observability.categories.exclude` | array\|null | `null` | — | When set, telemetry records in the listed categories are dropped before reaching the sink. `null` excludes nothing. |

`categories.include` and `categories.exclude` are set directly in the config array (no env var):

```php
'observability' => [
    'categories' => [
        'include' => ['swarm.run', 'swarm.step'],
        'exclude' => null,
    ],
],
```

---

## Pulse

Pulse recorders and dashboard cards ship in the
[`builtbyberry/laravel-swarm-pulse`](https://github.com/builtbyberry/laravel-swarm-pulse)
companion package; core does not read this key. See [Pulse](pulse.md) and
[Memory](memory.md).

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.pulse.memory.sample_rate` | float | `1.0` | `SWARM_PULSE_MEMORY_SAMPLE_RATE` | Share of memory events the companion's memory metrics recorder samples, clamped to `0.0`–`1.0`. `0.0` disables sampling. |

## Audit

Controls the audit evidence sink. Bind `SwarmAuditSink` in your service container to route package-owned audit evidence to an append-only store, SIEM export, or queue listener. The default binding (`NoOpSwarmAuditSink`) discards all evidence. See [audit-evidence-contract.md](audit-evidence-contract.md) for sink implementation details.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.audit.failure_policy` | string | `queue` | `SWARM_AUDIT_FAILURE_POLICY` | What happens when the audit sink throws. `swallow` — silently discard. `log` — log via the application logger, then continue. `queue` (default) — enqueue the failed record to the audit outbox for retry via `swarm:relay`. `dead_letter` — route the failed record to the outbox dead-letter status (no retry). `halt` — log and halt the swarm run. Only `queue` and `dead_letter` use the audit outbox table. `halt` is the one policy that propagates into run execution. This policy governs **both** sink failures and audit-signing failures — a signer that omits `signature_algorithm` when `signature` is set is treated as a signing failure and routed through this same handler. See [Audit Signing](audit-evidence-contract.md#audit-signing). |
| `swarm.audit.redact_exception_messages` | bool | `true` | `SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES` | Redact exception **messages** embedded in audit sink-failure / signing / outbox log paths. Provider/driver/tool exception messages can carry prompt fragments or PII. When `true` (default), the message logs as `[redacted]` unless capture already permits failure free-text (`swarm.capture.inputs` **and** `swarm.capture.outputs` both enabled). Set `false` to always log the raw message regardless of capture. The exception **class/type is always logged** either way. Also covers the audit relay's dead-letter log entry and what it passes to `report()`. See [Redaction and Capture Alignment](audit-evidence-contract.md#redaction-and-capture-alignment). |
| `swarm.audit.metadata_allowlist` | array | `[]` | `SWARM_AUDIT_METADATA_ALLOWLIST` | Comma-separated list of run metadata keys forwarded to audit evidence payloads. Only listed keys are included. |

---

## Memory

Controls the memory subsystem introduced in v0.9.0. Memory stores scoped values (Run, Conversation, Agent, and Swarm scopes) and captures per-step snapshots for deterministic crash-resume replay. See [Swarm Memory](memory.md) for the full subsystem reference.

| Key | Type | Default | Env Var | Description |
|-----|------|---------|---------|-------------|
| `swarm.memory.replay_mode` | string | `frozen_view` | `SWARM_MEMORY_REPLAY_MODE` | Controls what memory an agent sees when a step is retried after a crash. `frozen_view`: the agent re-executes against the `MemoryScope::Run` entries frozen at the original invocation, with its own buffered writes overlaid. After invocation, guardrails, and step recording succeed, buffered writes and forgets are saved through the live store in order. `fresh_execution`: the agent re-executes against live memory with no snapshot guard; use only when idempotency is guaranteed externally. Override per swarm class with the `#[MemoryReplay]` attribute. |
| `swarm.memory.tools.agent_scope` | bool | `false` | `SWARM_MEMORY_TOOLS_AGENT_SCOPE` | Gates agent bindings made by `Recall::forAgent()`, `Remember::forAgent()`, or `swarmMemoryTools(agentScope: true)`. While false, those bindings do not make Agent scope addressable. A subclass that overrides `agent()` is not governed by this key, and Recall visibility still depends on the propagation policy. |

```env
# .env — override the global default
SWARM_MEMORY_REPLAY_MODE=frozen_view
```

```php
// config/swarm.php
'memory' => [
    'replay_mode' => env('SWARM_MEMORY_REPLAY_MODE', 'frozen_view'),
],
```

---

## Tables

Table name overrides for all database-backed stores. If you change these,
publish and update the package migrations unless the row states that the
package migration honors the configured name.

| Key | Default Table | Env Var |
|-----|---------------|---------|
| `swarm.tables.contexts` | `swarm_contexts` | `SWARM_CONTEXTS_TABLE` |
| `swarm.tables.artifacts` | `swarm_artifacts` | `SWARM_ARTIFACTS_TABLE` |
| `swarm.tables.history` | `swarm_run_histories` | `SWARM_RUN_HISTORIES_TABLE` |
| `swarm.tables.history_steps` | `swarm_run_steps` | `SWARM_RUN_HISTORY_STEPS_TABLE` |
| `swarm.tables.stream_events` | `swarm_stream_events` | `SWARM_STREAM_EVENTS_TABLE` |
| `swarm.tables.memories` | `swarm_memories` | `SWARM_MEMORIES_TABLE` |
| `swarm.tables.memory_snapshots` | `swarm_memory_snapshots` | `SWARM_MEMORY_SNAPSHOTS_TABLE` |
| `swarm.tables.stream_step_checkpoints` | `swarm_stream_step_checkpoints` | `SWARM_STREAM_STEP_CHECKPOINTS_TABLE` |
| `swarm.tables.durable` | `swarm_durable_runs` | `SWARM_DURABLE_RUNS_TABLE` |
| `swarm.tables.durable_node_states` | `swarm_durable_node_states` | `SWARM_DURABLE_NODE_STATES_TABLE` |
| `swarm.tables.durable_run_state` | `swarm_durable_run_state` | `SWARM_DURABLE_RUN_STATE_TABLE` |
| `swarm.tables.durable_node_outputs` | `swarm_durable_node_outputs` | `SWARM_DURABLE_NODE_OUTPUTS_TABLE` |
| `swarm.tables.durable_branches` | `swarm_durable_branches` | `SWARM_DURABLE_BRANCHES_TABLE` |
| `swarm.tables.durable_signals` | `swarm_durable_signals` | `SWARM_DURABLE_SIGNALS_TABLE` |
| `swarm.tables.durable_waits` | `swarm_durable_waits` | `SWARM_DURABLE_WAITS_TABLE` |
| `swarm.tables.durable_labels` | `swarm_durable_labels` | `SWARM_DURABLE_LABELS_TABLE` |
| `swarm.tables.durable_details` | `swarm_durable_details` | `SWARM_DURABLE_DETAILS_TABLE` |
| `swarm.tables.durable_progress` | `swarm_durable_progress` | `SWARM_DURABLE_PROGRESS_TABLE` |
| `swarm.tables.durable_child_runs` | `swarm_durable_child_runs` | `SWARM_DURABLE_CHILD_RUNS_TABLE` |
| `swarm.tables.durable_webhook_idempotency` | `swarm_durable_webhook_idempotency` | `SWARM_DURABLE_WEBHOOK_IDEMPOTENCY_TABLE` |
| `swarm.tables.durable_outbox` | `swarm_durable_outbox` | `SWARM_DURABLE_OUTBOX_TABLE` |
| `swarm.tables.callback_deliveries` | `swarm_callback_deliveries` (the package migration honors the configured name) | `SWARM_CALLBACK_DELIVERIES_TABLE` |
| `swarm.tables.cold_archives` | `swarm_cold_archives` | `SWARM_COLD_ARCHIVES_TABLE` |

Table names are honored by all database repositories at runtime.

---

## Common Configuration Patterns

### Local Development

Prioritizes debuggability: use the cache driver so no database migrations are required, disable encryption, and turn all capture flags on so prompts and outputs are visible in run history.

```php
# .env (local)
SWARM_PERSISTENCE_DRIVER=cache
SWARM_ENCRYPT_AT_REST=false
SWARM_CAPTURE_INPUTS=true
SWARM_CAPTURE_OUTPUTS=true
SWARM_CAPTURE_ARTIFACTS=true
SWARM_CAPTURE_ACTIVE_CONTEXT=true
SWARM_OBSERVABILITY_ENABLED=true
SWARM_STREAM_REPLAY_ENABLED=true
```

### Production Minimum

Database persistence with encryption enabled, conservative capture (nothing stored by default), and observability active. Run `swarm:prune` on a schedule to manage retention.

```php
# .env (production)
SWARM_PERSISTENCE_DRIVER=database
SWARM_ENCRYPT_AT_REST=true
SWARM_CAPTURE_INPUTS=false
SWARM_CAPTURE_OUTPUTS=false
SWARM_CAPTURE_ARTIFACTS=false
SWARM_CAPTURE_ACTIVE_CONTEXT=false
SWARM_OBSERVABILITY_ENABLED=true
SWARM_OBSERVABILITY_FAILURE_POLICY=swallow
SWARM_AUDIT_FAILURE_POLICY=queue
```

Schedule in `routes/console.php`:

```php
Schedule::command('swarm:prune')->daily();
```

### Full Durable Production

Everything from the production minimum, plus the durable relay scheduled, recovery enabled, and webhook authentication configured. See [durable-execution.md](durable-execution.md) for full setup steps.

```php
# .env (durable production)
SWARM_PERSISTENCE_DRIVER=database
SWARM_ENCRYPT_AT_REST=true

# Durable relay
SWARM_DURABLE_RELAY_LIMIT=200
SWARM_DURABLE_RELAY_RESERVATION_TIMEOUT_SECONDS=60

# Recovery
SWARM_DURABLE_RECOVERY_GRACE_SECONDS=300

# Webhook auth (if accepting external webhook signals)
SWARM_WEBHOOKS_ENABLED=true
SWARM_WEBHOOK_AUTH_DRIVER=signed
SWARM_WEBHOOK_SECRET=your-secret-here
SWARM_WEBHOOK_TOLERANCE_SECONDS=300
```

Schedule in `routes/console.php`:

```php
Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
Schedule::command('swarm:prune')->daily();
```

The scheduler mutexes cover scheduler-launched copies only. The commands also
use the `swarm.commands.overlap.*` finite lease for every invocation; see
[Command overlap leases](maintenance.md#command-overlap-leases).

### High-Volume

Route durable advance jobs, parallel branches, and hierarchical coordination to dedicated queues and connections so they do not compete with your application's default queue workers. Use table name prefixes if you need to isolate swarm tables from other package tables in the same database.

```php
# .env (high-volume)
SWARM_QUEUE_CONNECTION=redis-swarm
SWARM_QUEUE=swarm-default

SWARM_DURABLE_QUEUE_CONNECTION=redis-swarm
SWARM_DURABLE_QUEUE=swarm-durable

SWARM_DURABLE_PARALLEL_QUEUE_CONNECTION=redis-swarm
SWARM_DURABLE_PARALLEL_QUEUE=swarm-parallel

SWARM_QUEUE_HIERARCHICAL_PARALLEL_CONNECTION=redis-swarm
SWARM_QUEUE_HIERARCHICAL_PARALLEL_NAME=swarm-hierarchical
SWARM_QUEUE_HIERARCHICAL_PARALLEL_BRANCH_CONNECTION=redis-swarm
SWARM_QUEUE_HIERARCHICAL_PARALLEL_BRANCH_NAME=swarm-branches
SWARM_QUEUE_HIERARCHICAL_PARALLEL_RESUME_CONNECTION=redis-swarm
SWARM_QUEUE_HIERARCHICAL_PARALLEL_RESUME_NAME=swarm-resume

# Optional: isolate table names with a prefix
SWARM_DURABLE_RUNS_TABLE=app_swarm_durable_runs
SWARM_DURABLE_OUTBOX_TABLE=app_swarm_durable_outbox
```

Ensure dedicated queue workers are running for each queue name:

```bash
php artisan queue:work redis-swarm --queue=swarm-durable,swarm-parallel,swarm-hierarchical,swarm-branches,swarm-resume,swarm-default
```
