<?php

declare(strict_types=1);

use BuiltByBerry\LaravelSwarm\Enums\NativeToolFailurePolicy;
use BuiltByBerry\LaravelSwarm\Enums\Topology;
use BuiltByBerry\LaravelSwarm\Memory\DefaultMemoryCapturePolicy;
use BuiltByBerry\LaravelSwarm\Memory\DefaultPropagationPolicy;

$swarmPersistenceDriver = env('SWARM_PERSISTENCE_DRIVER', 'cache');
$swarmContextDriver = env('SWARM_CONTEXT_DRIVER');
$swarmArtifactsDriver = env('SWARM_ARTIFACTS_DRIVER');
$swarmHistoryDriver = env('SWARM_HISTORY_DRIVER');
$swarmStreamReplayDriver = env('SWARM_STREAM_REPLAY_DRIVER');
$swarmDatabasePersistenceEnabled = in_array('database', [
    $swarmPersistenceDriver,
    $swarmContextDriver,
    $swarmArtifactsDriver,
    $swarmHistoryDriver,
    $swarmStreamReplayDriver,
], true);

return [
    // Bound provider citation evidence per invocation; retain whole sources and
    // report partial evidence when either limit is reached.
    'citations' => [
        'max_count' => 256,
        'max_bytes' => 262144,
    ],

    // Safe, versioned projection of the Laravel AI response that completed each
    // step. These bounds apply independently of ordinary output limits and never
    // permit raw response objects or provider payloads to enter persistence.
    'native_results' => [
        'max_bytes' => (int) env('SWARM_NATIVE_RESULTS_MAX_BYTES', 262144),
        // Native-result bytes carried by one broadcastable stream event. The
        // hard 8 KiB ceiling leaves framing headroom for supported broadcasters.
        'max_event_bytes' => (int) env('SWARM_NATIVE_RESULTS_MAX_EVENT_BYTES', 4096),
        'max_generation_steps' => (int) env('SWARM_NATIVE_RESULTS_MAX_GENERATION_STEPS', 64),
        'max_tool_statuses' => (int) env('SWARM_NATIVE_RESULTS_MAX_TOOL_STATUSES', 256),
        'max_structured_depth' => (int) env('SWARM_NATIVE_RESULTS_MAX_STRUCTURED_DEPTH', 32),
        'max_structured_items' => (int) env('SWARM_NATIVE_RESULTS_MAX_STRUCTURED_ITEMS', 4096),
        'max_reasoning_bytes' => (int) env('SWARM_NATIVE_RESULTS_MAX_REASONING_BYTES', 65536),
    ],

    // What a failing native tool does to a swarm run.
    //
    // 'propagate' (default) keeps Swarm's documented contract on every
    // supported laravel/ai version: the handler's own exception surfaces at the
    // agent-execution boundary and the run fails. 'recover' defers to
    // laravel/ai, which from v1.4.0 reports the failure and hands the model
    // "The tool call failed: <message>" so the agent can carry on; on 1.3
    // laravel/ai has no such recovery, so 'recover' behaves as 'propagate'
    // there. An unrecognised value falls back to 'propagate'; `swarm:health`
    // reports the effective policy, so the fallback is visible rather than
    // silent.
    //
    // Scoped to swarm runs: agents your application prompts directly keep
    // laravel/ai's own behaviour. 'propagate' also holds only while the
    // ToolFailed dispatch reaches Swarm's listener, and under 'recover' the
    // tool's exception message reaches the model and the provider. Both the
    // preconditions and that exposure are documented once, in
    // docs/error-handling.md#native-tool-failures.
    'native_tool_failure_policy' => env('SWARM_NATIVE_TOOL_FAILURE_POLICY', NativeToolFailurePolicy::Propagate->value),

    // Bound arbitrary provider activity data, retaining identity with an explicit
    // partial/limit marker when data is withheld. Limits do not cap event count.
    'provider_tools' => [
        'max_event_bytes' => 65536, // JSON data bytes per event (hard ceiling 1 MiB).
        'max_step_bytes' => 262144, // Captured data bytes per streamed step (ceiling 16 MiB).
        'max_depth' => 32, // Nested data depth (hard ceiling 64); objects are unsupported.
    ],

    'topology' => env('SWARM_TOPOLOGY', Topology::Sequential->value),

    // Ordinary modes check this deadline at step boundaries. Process-backed parallel
    // streams also enforce it while multiplexing and terminate local branch processes;
    // neither path guarantees cancellation of remote provider work already accepted.
    'timeout' => (int) env('SWARM_TIMEOUT', 300),

    // A sequential or parallel swarm with more agents than this fails before its first agent runs.
    'max_agent_steps' => (int) env('SWARM_MAX_AGENT_STEPS', 10),

    /*
     * When true, swarm:prune skips destructive deletes (scheduled pruning no-ops).
     * Use for regulated deployments that manage retention outside the package.
     * Dry-run (--dry-run) still reports counts when this is enabled.
     */
    'retention' => [
        'prevent_prune' => filter_var(env('SWARM_PREVENT_PRUNE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'commands' => [
        'overlap' => [
            /*
             * Cache store used by the command-owned swarm:recover lease and the
             * per-lane swarm:relay leases (durable, audit, callback — each held
             * only while that lane drains). null uses cache.default. The store
             * must support atomic locks; array, null, and failover stores are
             * rejected because they cannot make the package's cross-process
             * guarantee. File locks cover one host only; multi-host deployments
             * must name a shared store such as Redis, Memcached, DynamoDB, or
             * database cache.
             */
            'store' => env('SWARM_COMMAND_OVERLAP_STORE'),

            /*
             * Finite lease duration. swarm:recover holds its lease for the whole
             * sweep; swarm:relay holds a lane's lease for one drain batch. Size
             * this above the worst-case recovery sweep and single relay drain
             * batch. A hard-crashed process becomes startable after this window;
             * an invocation that runs longer than the lease is no longer
             * protected from overlap.
             */
            'lease_seconds' => (int) env('SWARM_COMMAND_OVERLAP_LEASE_SECONDS', 3600),
        ],
    ],

    'persistence' => [
        'driver' => $swarmPersistenceDriver,
        /*
         * When any database persistence driver is active, sensitive string columns
         * (prompts, agent outputs, branch I/O, etc.) are sealed with Laravel's encrypter (APP_KEY).
         * Override with SWARM_ENCRYPT_AT_REST=false only when you rely solely on database-level encryption.
         */
        'encrypt_at_rest' => filter_var(
            env('SWARM_ENCRYPT_AT_REST', $swarmDatabasePersistenceEnabled),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
         * When decrypting sw0:-prefixed columns fails (wrong or rotated APP_KEY, corrupt rows):
         * null_with_log — log a warning without ciphertext, return null for that field (default).
         * legacy — return the stored bytes unchanged (previous package behavior; surfaces ciphertext strings).
         * throw — rethrow the decryption exception.
         * Unrecognized non-empty values are treated as null_with_log; see warn_on_invalid_decrypt_failure_policy.
         */
        'decrypt_failure_policy' => env('SWARM_PERSISTENCE_DECRYPT_FAILURE_POLICY', 'null_with_log'),
        /*
         * When true, log once per worker if decrypt_failure_policy is set to an unrecognized value
         * (effective policy remains null_with_log). Disable to avoid extra log lines in strict environments.
         */
        'warn_on_invalid_decrypt_failure_policy' => filter_var(
            env('SWARM_WARN_ON_INVALID_DECRYPT_FAILURE_POLICY', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        /*
         * JSON columns on persisted rows (for example context data/metadata/artifacts) remain
         * structured JSON in the database; encrypt_at_rest seals designated string columns only.
         * Do not store secrets inside JSON payloads unless your application encrypts them.
         */
    ],

    /*
     * Native Laravel AI UserMessage input is an additive, default-off rollout.
     * Enable only after this package's migration and v1 readers are present on
     * every worker. Recoverable/cross-process input requires database persistence,
     * encrypt_at_rest, and a private disk named below. Swarm-owned promoted files
     * use the same retention window as their sealed operational envelope.
     */
    'native_inputs' => [
        // Admit new UserMessage workflow input. Readers continue draining existing references when false.
        'enabled' => filter_var(env('SWARM_NATIVE_INPUTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        // Private disk for Swarm-promoted local/base64 files and approved stored references.
        'disk' => env('SWARM_NATIVE_INPUTS_DISK'),

        // Reader deadline for queued/durable work; keep longer than the maximum workflow lifetime.
        'retention_seconds' => (int) env('SWARM_NATIVE_INPUTS_RETENTION_SECONDS', 86400),

        // Admission ceiling across every attachment modality in one UserMessage.
        'max_attachments' => (int) env('SWARM_NATIVE_INPUTS_MAX_ATTACHMENTS', 8),

        // Per-file admission ceiling for locally readable and configured-disk files.
        'max_attachment_bytes' => (int) env('SWARM_NATIVE_INPUTS_MAX_ATTACHMENT_BYTES', 10485760),
    ],

    /*
     * Per-run Laravel AI tools, messages, and conversation bindings use the
     * sealed native-input envelope and require its base writer to be enabled.
     * The additional v2 writer flag lets a mixed fleet keep settings admission
     * off until every worker understands v2.
     */
    'native_agent_settings' => [
        // Admit new v2 settings envelopes. Readers continue draining existing v2 references when false.
        'enabled' => filter_var(env('SWARM_NATIVE_AGENT_SETTINGS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        // Seeded withMessages history per recipient; values clamp to 1..1,000.
        'max_messages' => (int) env('SWARM_NATIVE_AGENT_SETTINGS_MAX_MESSAGES', 100),

        // Encoded seeded-message bytes per recipient; values clamp to 1 byte..16 MiB.
        'max_message_bytes' => (int) env('SWARM_NATIVE_AGENT_SETTINGS_MAX_MESSAGE_BYTES', 1048576),

        // Stable application identifier => class implementing NativeAgentToolFactory.
        'tool_factories' => [],
    ],

    /*
     * Capture controls what is persisted into history, context, and response payloads.
     * Defaults are conservative: opt in when you want full prompts and outputs stored.
     */
    'capture' => [
        'inputs' => env('SWARM_CAPTURE_INPUTS', false),
        'outputs' => env('SWARM_CAPTURE_OUTPUTS', false),
        'artifacts' => env('SWARM_CAPTURE_ARTIFACTS', false),
        'active_context' => env('SWARM_CAPTURE_ACTIVE_CONTEXT', false),
    ],

    /*
     * Audit evidence routing. Bind SwarmAuditSink in your service container to route
     * package-owned audit evidence to an append-only store, SIEM export, or queue listener.
     * The default binding (NoOpSwarmAuditSink) discards all evidence.
     *
     * failure_policy controls what happens when the sink throws an exception:
     *   swallow     — silently discard.
     *   log         — record via application logger, then continue.
     *   queue       — persist the failed record to the audit outbox for retry
     *                 via swarm:relay --type=audit (default since v0.5; requires
     *                 the database persistence driver and the swarm_audit_outbox
     *                 migration — on cache driver the dispatcher degrades to
     *                 log-and-swallow).
     *   dead_letter — persist directly to the dead-letter status (no retry).
     *   halt        — throw AuditSinkHaltedException; the run fails.
     *
     * Sink failures never propagate into swarm execution under swallow, log,
     * queue, and dead_letter. Only halt is allowed to fail a run.
     *
     * actor.required: when true, runs entering the runner without a resolvable
     * Actor throw MissingActorException. Bind an Actor via $context->withActor()
     * before dispatch, Context::add('swarm:actor', $actor) inside a request, or
     * supply a custom ActorResolver in the container. Default false — set to
     * true for regulated deployments that treat unattributed runs as a
     * compliance violation.
     *
     * outbox.max_attempts: maximum re-emission attempts before a record moves
     * to the dead-letter status. Default 5.
     */
    'audit' => [
        'failure_policy' => env('SWARM_AUDIT_FAILURE_POLICY', 'queue'),
        /*
         * Redact exception messages embedded in audit sink-failure / signing
         * payloads and logs. Provider, driver, and tool exceptions can carry
         * prompt fragments or PII in their free-text message, so the default is
         * true (redact) for safe production behavior: the message collapses to
         * "[redacted]" unless capture already permits failure free-text
         * (swarm.capture.inputs && swarm.capture.outputs). The exception class
         * is always preserved for diagnosability. Set false to always emit the
         * raw message regardless of capture. Also covers the audit relay's
         * dead-letter log entry and what it passes to report().
         */
        'redact_exception_messages' => filter_var(env('SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES', true), FILTER_VALIDATE_BOOLEAN),
        'actor' => [
            'required' => filter_var(env('SWARM_AUDIT_ACTOR_REQUIRED', false), FILTER_VALIDATE_BOOLEAN),
        ],
        'metadata_allowlist' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('SWARM_AUDIT_METADATA_ALLOWLIST', '')),
        ))),
        'outbox' => [
            'max_attempts' => (int) env('SWARM_AUDIT_OUTBOX_MAX_ATTEMPTS', 5),
            /*
             * Retention window for dead-lettered audit records, in days. Default
             * null preserves dead-letter rows indefinitely so regulated callers
             * (FDA 21 CFR Part 11, SOC 2, etc.) do not silently erase compliance
             * evidence before reconciliation. Set to a positive integer to opt
             * into automatic pruning via `swarm:prune`. Pending and reserved
             * rows are never pruned by this policy.
             */
            'dead_letter_retention_days' => env('SWARM_AUDIT_OUTBOX_DEAD_LETTER_RETENTION_DAYS') !== null
                ? (int) env('SWARM_AUDIT_OUTBOX_DEAD_LETTER_RETENTION_DAYS')
                : null,
        ],
    ],

    /*
     * Observability telemetry routing. Bind SwarmTelemetrySink to export structured
     * correlation payloads to logs, metrics, or tracing adapters. The default binding
     * (NoOpSwarmTelemetrySink) discards all records.
     *
     * listen_to_events: when false, lifecycle and package queue job telemetry is not
     * subscribed; stream.event / broadcast.event direct hooks still respect "enabled".
     *
     * failure_policy: swallow | log — sink failures never propagate into swarm execution.
     */
    'observability' => [
        'enabled' => filter_var(env('SWARM_OBSERVABILITY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'listen_to_events' => filter_var(env('SWARM_OBSERVABILITY_LISTEN_EVENTS', true), FILTER_VALIDATE_BOOLEAN),
        'failure_policy' => env('SWARM_OBSERVABILITY_FAILURE_POLICY', 'swallow'),
        'metadata_allowlist' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('SWARM_OBSERVABILITY_METADATA_ALLOWLIST', '')),
        ))),
        'categories' => [
            'include' => null,
            'exclude' => null,
        ],
    ],

    'limits' => [
        'max_input_bytes' => env('SWARM_MAX_INPUT_BYTES'),
        'max_output_bytes' => env('SWARM_MAX_OUTPUT_BYTES'),
        /*
         * Maximum size of the run metadata array when JSON-encoded, in bytes.
         * null = uncapped (default). Enforced at run start across all execution modes.
         * The truncate overflow strategy does not apply to metadata (structured array);
         * only fail is supported when a limit is set.
         */
        'max_metadata_bytes' => env('SWARM_MAX_METADATA_BYTES'),
        'overflow' => env('SWARM_LIMIT_OVERFLOW', 'fail'),
    ],

    /*
     * Guardrails validate input, each agent step, and final output. They are not orchestration or middleware.
     *
     * child_inheritance:
     *   own_and_global — global config entries plus the swarm's DefinesGuardrails::guardrails().
     *   own_global_and_parent — also merge parent swarm guardrails when parent_run_id resolves via history.
     *
     * parallel_failure_policy (sync ParallelRunner only; durable queued parallel branches fall back to existing):
     *   existing — validate each branch immediately before that branch's step is recorded.
     *   batch_validate_before_record — validate every parallel output before any step completion row is written.
     */
    'guardrails' => [
        'input' => [],
        'step' => [],
        'output' => [],
        'child_inheritance' => env('SWARM_GUARDRAILS_CHILD_INHERITANCE', 'own_and_global'),
        'parallel_failure_policy' => env('SWARM_GUARDRAILS_PARALLEL_FAILURE_POLICY', 'existing'),
    ],

    'context' => [
        'driver' => $swarmContextDriver,
        'ttl' => (int) env('SWARM_CONTEXT_TTL', 3600),
        'store' => env('SWARM_CONTEXT_STORE'),
        'prefix' => env('SWARM_CONTEXT_PREFIX', 'swarm:context:'),
    ],

    'artifacts' => [
        'driver' => $swarmArtifactsDriver,
        'store' => env('SWARM_ARTIFACTS_STORE'),
        'prefix' => env('SWARM_ARTIFACTS_PREFIX', 'swarm:artifacts:'),
    ],

    'history' => [
        'driver' => $swarmHistoryDriver,
        'store' => env('SWARM_HISTORY_STORE'),
        'prefix' => env('SWARM_HISTORY_PREFIX', 'swarm:history:'),
        'index_prefix' => env('SWARM_HISTORY_INDEX_PREFIX', 'swarm:index:'),
        'latest_prefix' => env('SWARM_HISTORY_LATEST_PREFIX', 'swarm:index:latest'),
    ],

    'static_hierarchical' => [
        /*
         * How parallel groups behave when a static hierarchical swarm is streamed.
         * concurrent  — branches run via ConcurrencyManager (no live text deltas from branches);
         *               sequential nodes after the join stream normally.
         * sequential  — branches stream one at a time in declaration order;
         *               sequential nodes after the join stream normally.
         */
        'stream_parallel_branches' => env('SWARM_STATIC_HIERARCHICAL_STREAM_PARALLEL_BRANCHES', 'concurrent'),
    ],

    'hierarchical' => [
        /*
         * How parallel groups behave when a dynamic (Topology::Hierarchical) swarm
         * is streamed. The coordinator always runs synchronously; this controls the
         * streaming behaviour of the worker nodes once the plan is resolved.
         *
         * concurrent  — branches run via ConcurrencyManager (no live text deltas from branches);
         *               sequential nodes after the join stream normally.
         * sequential  — branches stream one at a time in declaration order;
         *               sequential nodes after the join stream normally.
         *
         * Override per swarm with the #[StreamParallelBranches] attribute.
         */
        'stream_parallel_branches' => env('SWARM_HIERARCHICAL_STREAM_PARALLEL_BRANCHES', 'concurrent'),
    ],

    'memory' => [
        /*
         * Controls how a durable swarm re-executes after a crash-resume.
         *
         * 'frozen_view'     — agents re-execute against the memory snapshot frozen
         *                     at the original invocation. Run-scope writes and forgets
         *                     are buffered, then saved after the retried step passes
         *                     invocation, guardrails, and recording. Recommended for
         *                     reproducible runs.
         *
         * 'fresh_execution' — agents re-execute against live memory with no snapshot
         *                     guard. Use only when idempotency is guaranteed externally.
         *
         * Override per swarm with the #[MemoryReplay(mode: ReplayMode::...)] attribute.
         */
        'replay_mode' => env('SWARM_MEMORY_REPLAY_MODE', 'frozen_view'),

        /*
         * The memory propagation policy: decides which memory entries an agent
         * sees when it is invoked, across scopes (run / conversation / agent /
         * swarm). The frozen MemorySnapshot mirrors exactly what this policy
         * returns, so it governs both what the agent reads and the audit record.
         *
         * The default (DefaultPropagationPolicy) presents the Run-scoped view
         * only, preserving pre-v0.10 behaviour. Bind a class implementing
         * BuiltByBerry\LaravelSwarm\Contracts\MemoryPropagationPolicy to widen
         * or reshape the view globally, or override per swarm with the
         * #[PropagationPolicy(MyPolicy::class)] attribute.
         */
        'propagation_policy' => env('SWARM_MEMORY_PROPAGATION_POLICY', DefaultPropagationPolicy::class),

        /*
         * Whether runners persist each step's output to Run scope under the
         * reserved key `swarm:step.{n}.output`. This is what lets the
         * RemembersRunContext trait (with ConversationPropagationPolicy) render
         * a real turn-by-turn conversation, and what audit exports surface as
         * the per-step record.
         *
         * **Disabled by default** — enabling it persists each agent's output to
         * the memory store (and, when a surfacing policy is active, into frozen
         * snapshots), so it expands what your application stores at rest. Before
         * enabling, decide on:
         *   - retention: Run-scoped rows are pruned by `swarm:memory:purge` per
         *     `swarm.memory.retention.days.run` (null = never; see below), so set
         *     a window if you don't want step outputs kept indefinitely;
         *   - redaction: a `MemoryCapturePolicy` (capture_policy) can redact or
         *     skip these keys at write time if outputs may contain PII.
         *
         * Captured values are stored full-fidelity (NOT truncated by
         * `swarm.limits.max_output_bytes`, unlike artifacts/history/final output)
         * so the audit record stays complete — manage volume via retention, not
         * truncation. The keys are hidden from the default agent view
         * (DefaultPropagationPolicy excludes them), so enabling this never
         * changes what a non-trait agent sees.
         */
        'capture_step_output' => filter_var(
            env('SWARM_MEMORY_CAPTURE_STEP_OUTPUT', false),
            FILTER_VALIDATE_BOOLEAN,
        ),

        /*
         * Tuning for ConversationPropagationPolicy — the opt-in policy that
         * surfaces the reserved step-output keys (above) as an ordered
         * transcript, intended to pair with the RemembersRunContext trait.
         *
         * 'include_run_memory' controls what else the policy shows alongside the
         * transcript:
         *   false (default) — transcript only: just the ordered step outputs,
         *                     for a clean turn-by-turn conversation.
         *   true            — transcript plus the rest of the Run-scoped view
         *                     (last_output, user-written keys). Richer, noisier.
         */
        'conversation_view' => [
            'include_run_memory' => filter_var(
                env('SWARM_MEMORY_CONVERSATION_INCLUDE_RUN_MEMORY', false),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],

        /*
         * Configuration for the RemembersRunContext trait
         * (Concerns\RemembersRunContext). Agents using the trait render the
         * active swarm's propagation-policy memory view as laravel/ai messages;
         * laravel/ai prepends them before the agent's new user turn.
         *
         * 'role' is the Laravel\Ai\Messages\MessageRole each rendered entry
         * carries: 'assistant' (default), 'user', or 'tool_result'. Override per
         * agent by overriding RemembersRunContext::runContextMessageRole().
         */
        'run_context_messages' => [
            'role' => env('SWARM_MEMORY_RUN_CONTEXT_ROLE', 'assistant'),
        ],

        /*
         * The memory capture policy: decides, at the write boundary, whether
         * each memory entry is persisted as-is, redacted, or dropped entirely —
         * by scope and key. This is the write-side counterpart to the audit
         * CapturePolicy (swarm.capture.*): redaction here keeps PII out of
         * memory entirely, so it never reaches a frozen MemorySnapshot.
         *
         * Decisions: CaptureDecision::Full persists the value unchanged;
         * ::Redact structurally redacts scalars to '[redacted]' (preserving
         * array shape); ::Skip drops the entry (no row, no MemoryWritten event).
         *
         * The default (DefaultMemoryCapturePolicy) returns Full for every write,
         * preserving pre-v0.10 behaviour exactly. Bind a class implementing
         * BuiltByBerry\LaravelSwarm\Contracts\MemoryCapturePolicy to redact or
         * drop sensitive entries globally.
         */
        'capture_policy' => env('SWARM_MEMORY_CAPTURE_POLICY', DefaultMemoryCapturePolicy::class),

        /*
         * The agent-facing Recall and Remember memory tools (Tools\Recall,
         * Tools\Remember). Both implement Laravel AI's Tool contract and drop
         * into any agent's tools() array. Recall reads through the active
         * propagation policy (it can only surface what the policy permits);
         * Remember writes through the capture policy (redaction is applied at
         * the write boundary). Scope ids are resolved from the active run, never
         * taken from the model, and the reserved `swarm:` key prefix is rejected.
         *
         * 'enabled' is the master switch for the HasSwarmMemoryTools concern:
         * agents using that trait expose the tools only when this is true, so
         * adding the trait is inert until you opt in app-wide. It does NOT force
         * the tools onto agents that attach them directly. **Disabled by
         * default** — granting an LLM read/write access to shared run memory is
         * an explicit decision: review your propagation and capture policies
         * first so an agent cannot read or persist anything you would not want
         * it to.
         *
         * 'recall' / 'remember' toggle each tool individually (both default on
         * once 'enabled' is true). The class names are resolved from the
         * container, so bind a subclass to customise a tool's description.
         *
         * 'agent_scope' lets a memory tool act as a specific agent, which
         * makes the agent scope addressable under that agent's class.
         * **Disabled by default**: that scope is shared across every run and
         * every tenant of the agent class, and nothing clears it when a run
         * ends. While it is off, binding a tool with forAgent() has no
         * effect, whether the HasSwarmMemoryTools trait does it or your own
         * code does. With it on, an agent using the trait must still ask
         * with swarmMemoryTools(agentScope: true). A subclass that overrides
         * agent() names its agent itself and is not governed by this key.
         * Which agents are shown agent-scope entries is decided separately,
         * by the swarm's propagation policy.
         */
        'tools' => [
            'enabled' => filter_var(
                env('SWARM_MEMORY_TOOLS_ENABLED', false),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'recall' => filter_var(
                env('SWARM_MEMORY_TOOLS_RECALL', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'remember' => filter_var(
                env('SWARM_MEMORY_TOOLS_REMEMBER', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'agent_scope' => filter_var(
                env('SWARM_MEMORY_TOOLS_AGENT_SCOPE', false),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],

        /*
         * Per-scope retention windows for `swarm:memory:purge`.
         *
         * Each value is the maximum age in days for entries in that scope —
         * rows whose `created_at` is older than `now() - N days` are eligible
         * for purge. `null` disables retention enforcement for that scope
         * (the default for every scope, so existing applications never lose
         * data without an explicit policy decision). The minimum enforceable
         * window is 1 day: a value below 1 (e.g. `0`) is treated as `null`
         * (disabled) and the command warns rather than purging everything.
         *
         * Scope hint:
         *   run          — bounded to a single swarm run; usually the shortest
         *                  window (PII-heavy step I/O via memory writes).
         *   conversation — multi-run conversation thread state.
         *   agent        — per-agent-class persistent state (preferences,
         *                  remembered knowledge); typically the longest window.
         *   swarm        — package- or workflow-wide shared state.
         *
         * The `swarm:memory:purge` Artisan command reads this map. Schedule it
         * via Laravel's scheduler once you have set windows that match your
         * compliance commitments — see docs/advanced-setup.md.
         */
        'retention' => [
            'days' => [
                'run' => env('SWARM_MEMORY_RETENTION_RUN_DAYS') !== null
                    ? (int) env('SWARM_MEMORY_RETENTION_RUN_DAYS')
                    : null,
                'conversation' => env('SWARM_MEMORY_RETENTION_CONVERSATION_DAYS') !== null
                    ? (int) env('SWARM_MEMORY_RETENTION_CONVERSATION_DAYS')
                    : null,
                'agent' => env('SWARM_MEMORY_RETENTION_AGENT_DAYS') !== null
                    ? (int) env('SWARM_MEMORY_RETENTION_AGENT_DAYS')
                    : null,
                'swarm' => env('SWARM_MEMORY_RETENTION_SWARM_DAYS') !== null
                    ? (int) env('SWARM_MEMORY_RETENTION_SWARM_DAYS')
                    : null,
            ],
            /*
             * When true (default), `swarm_memory_snapshots` rows owned by a
             * purged Run-scoped memory are removed in the same purge run.
             * Override per invocation with `--keep-snapshots`. Snapshot rows
             * are addressed by `run_id`; non-Run scopes never own snapshots,
             * so this flag only affects the Run scope's cascade.
             */
            'prune_snapshots' => filter_var(
                env('SWARM_MEMORY_RETENTION_PRUNE_SNAPSHOTS', true),
                FILTER_VALIDATE_BOOLEAN
            ),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Filesystem Agent Tools
    |--------------------------------------------------------------------------
    |
    | The agent-facing filesystem tools from Laravel AI (ReadFile, WriteFile,
    | ListFiles, DeleteFile, CopyFile, FileExists, GetFileMetadata, GetFileUrl).
    | They drop into any agent's tools() array via the HasSwarmFilesystemTools
    | concern, and every operation is scoped to a single configured Filesystem
    | disk — the model supplies only disk-relative paths and cannot traverse
    | outside the disk root.
    |
    | **Disabled by default, and inert without a disk.** Granting an LLM
    | read/write/delete access to a filesystem is a decision with real blast
    | radius, so BOTH switches must be set deliberately:
    |
    |   1. 'enabled' must be true (the HasSwarmFilesystemTools master switch).
    |   2. 'disk' must name a Filesystem disk. It has NO default — while it is
    |      null the concern returns no tools even when 'enabled' is true.
    |
    | Point 'disk' at a DEDICATED, sandboxed disk you provision for agent use
    | (a disk rooted in its own directory), never 'local' or 'public'. Whatever
    | that disk can reach, an agent wired with the write/delete tools can modify
    | or remove — scope the disk to the blast radius you are willing to accept.
    |
    | Each tool has its own toggle, and ALL eight default on once 'enabled' is
    | true — so enabling the feature to grant read access also grants the mutating
    | tools (write_file, delete_file, copy_file) unless you set them false. Leave
    | those three off for a read-only agent.
    |
    */
    'filesystem' => [
        'tools' => [
            'enabled' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_ENABLED', false),
                FILTER_VALIDATE_BOOLEAN,
            ),

            /*
             * The Filesystem disk every tool is bound to. No default: the tools
             * stay inert until you name a disk you have scoped for agent use.
             */
            'disk' => env('SWARM_FILESYSTEM_TOOLS_DISK'),

            'read_file' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_READ_FILE', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'write_file' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_WRITE_FILE', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'list_files' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_LIST_FILES', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'delete_file' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_DELETE_FILE', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'copy_file' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_COPY_FILE', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'file_exists' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_FILE_EXISTS', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'get_file_metadata' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_GET_FILE_METADATA', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'get_file_url' => filter_var(
                env('SWARM_FILESYSTEM_TOOLS_GET_FILE_URL', true),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
    ],

    'pulse' => [
        'memory' => [
            /*
             * Sample rate applied to the SwarmMemoryMetrics Pulse recorder
             * (entries per scope, write bytes, recall hit/miss, snapshot
             * bytes + entry counts). Values are clamped to [0.0, 1.0]:
             *
             *   1.0 — record every event (default; safe for low/moderate volume)
             *   0.1 — record ~10% of events (recommended for high-volume apps)
             *   0.0 — disable sampling entirely (recorder runs as a no-op)
             *
             * Sampling is uniform across writes, reads, and snapshots so the
             * averages stay statistically meaningful — they are the average of
             * a uniform random sample.
             */
            'sample_rate' => (float) env('SWARM_PULSE_MEMORY_SAMPLE_RATE', 1.0),
        ],
    ],

    'streaming' => [
        'native_protocols' => [
            /*
             * Default-off HTTP projection through Laravel AI's Vercel and AG-UI
             * encoders. Enable only after the application has chosen its
             * projection and added tenant authorization around persisted replay.
             */
            'enabled' => filter_var(env('SWARM_NATIVE_CHAT_PROTOCOLS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            /*
             * Opt-in. Off (the default): the FinalAgent projection buffers the whole
             * answer until the workflow succeeds (all or nothing). On: for a live
             * sequential stream it sends the final step's text (and tool input, when
             * swarm.streaming.tool_input.enabled is also on) as they arrive, the way a plain Laravel AI agent streams, when no step or
             * output guardrail can still reject it; a failure after that point ends
             * the stream with an error after the frames already sent. Persisted
             * replay always buffers.
             */
            'final_agent_live' => filter_var(env('SWARM_NATIVE_CHAT_PROTOCOLS_FINAL_AGENT_LIVE', false), FILTER_VALIDATE_BOOLEAN),
        ],
        /*
         * Opt-in. laravel/ai v1.4.2+ reports a tool call's input while the model
         * writes it (one event per fragment of the arguments). Off (the default):
         * Swarm skips those events, so streams, replay, broadcasts and the
         * context-growth event count are as before. On: they stream as
         * swarm_tool_input_start / _delta / _error, stored and broadcast like
         * other stream events, and count toward swarm.context_growth budgets.
         */
        'tool_input' => [
            'enabled' => filter_var(env('SWARM_STREAMING_TOOL_INPUT', false), FILTER_VALIDATE_BOOLEAN),
        ],
        /*
         * Default-off live multiplexing for parallel topology. This requires
         * Laravel's process concurrency driver plus local loopback sockets. It
         * never falls back to buffered completion: unsupported environments fail
         * before invoking an agent so callers can choose prompt() explicitly.
         */
        'parallel' => [
            'enabled' => filter_var(env('SWARM_PARALLEL_STREAMING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            // Maximum branch processes admitted to one live stream; each branch uses multiple descriptors.
            'max_branches' => (int) env('SWARM_PARALLEL_STREAMING_MAX_BRANCHES', 32),
            // Byte ceiling for one atomic branch event or terminal outcome frame; frames are never split.
            'max_frame_bytes' => (int) env('SWARM_PARALLEL_STREAMING_MAX_FRAME_BYTES', 2097152),
            // Grace before forcibly terminating sibling workers on failure/disconnect.
            'cancel_grace_milliseconds' => (int) env('SWARM_PARALLEL_STREAMING_CANCEL_GRACE_MILLISECONDS', 250),
        ],
        'replay' => [
            'enabled' => env('SWARM_STREAM_REPLAY_ENABLED', false),
            'driver' => $swarmStreamReplayDriver,
            'failure_policy' => env('SWARM_STREAM_REPLAY_FAILURE_POLICY', 'fail'),
            'store' => env('SWARM_STREAM_REPLAY_STORE'),
            'prefix' => env('SWARM_STREAM_REPLAY_PREFIX', 'swarm:stream:'),
        ],
    ],

    'queue' => [
        'connection' => env('SWARM_QUEUE_CONNECTION'),
        'name' => env('SWARM_QUEUE'),
        /*
         * Ordinary queued-job attempts default to one. Set SWARM_QUEUE_TRIES > 1 only when repeated
         * effects and additional provider costs are acceptable for your idempotent workflow.
         * See [ConfiguresQueuedSwarmJob](../src/Jobs/Concerns/ConfiguresQueuedSwarmJob.php) for consumers
         * of these settings, and [queue retry guidance](../docs/execution-modes.md#queue-retry--timeout).
         * For coordinated resume settings, follow the trait used by
         * [ResumeQueuedHierarchicalSwarm](../src/Jobs/ResumeQueuedHierarchicalSwarm.php).
         * SWARM_QUEUE_TIMEOUT is intentionally null (inherit worker --timeout) — a low package default
         * would kill legitimately long LLM runs; the safety concern is retries, not timeout.
         */
        'tries' => (int) env('SWARM_QUEUE_TRIES', 1),
        'timeout' => env('SWARM_QUEUE_TIMEOUT'),   // null = inherit worker --timeout
        /*
         * Hierarchical swarms dispatched with queue() can coordinate parallel route nodes across workers
         * when coordination is multi_worker (requires database-backed persistence and durable tables).
         */
        'hierarchical_parallel' => [
            'coordination' => env('SWARM_QUEUE_HIERARCHICAL_PARALLEL_COORDINATION', 'in_process'),
            'connection' => env('SWARM_QUEUE_HIERARCHICAL_PARALLEL_CONNECTION'),
            'name' => env('SWARM_QUEUE_HIERARCHICAL_PARALLEL_NAME'),
            'branch' => [
                'connection' => env('SWARM_QUEUE_HIERARCHICAL_PARALLEL_BRANCH_CONNECTION'),
                'name' => env('SWARM_QUEUE_HIERARCHICAL_PARALLEL_BRANCH_NAME'),
            ],
            'resume' => [
                'connection' => env('SWARM_QUEUE_HIERARCHICAL_PARALLEL_RESUME_CONNECTION'),
                'name' => env('SWARM_QUEUE_HIERARCHICAL_PARALLEL_RESUME_NAME'),
            ],
        ],
    ],

    /*
     * EXPERIMENTAL in v0.28: this feature and its keys may change or be removed in a
     * later 0.x release without a deprecation cycle.
     *
     * Terminal workflow callbacks: the queue/durable then() / catch() and stream
     * catch() conveniences. Stream catch() runs in-process and needs nothing here.
     * The queue/durable callbacks are persisted (as signed, sealed SerializableClosures)
     * and delivered at-least-once by `swarm:relay --type=callback`; schedule the relay
     * for them to fire. See [error handling](../docs/error-handling.md#terminal-workflow-callbacks).
     */
    'callbacks' => [
        /*
         * Off by default, and the operator kill switch. When false, then()/catch() on a
         * QueuedSwarmResponse or DurableSwarmResponse throw BadMethodCallException exactly
         * as before this feature existed, and the relay stops delivering already-registered
         * callbacks that have not passed the delivery-time flag check.
         * A delivery already past the kill-switch check may complete.
         * Terminal writes perform one indexed existence check
         * while disabled so rows registered before shutdown still settle atomically; the first
         * such write in a process also probes callback-table existence once. Callback-free writes
         * otherwise retain their pre-feature transaction behavior. Enabling requires database-backed persistence
         * (swarm.persistence.driver=database); under any other driver, registering a
         * callback fails closed rather than silently dropping it.
         * Callbacks are signed with APP_KEY, so every process that registers or delivers
         * one needs it: a process without it never runs a callback.
         */
        'enabled' => filter_var(env('SWARM_CALLBACKS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        /*
         * Optional queue routing for callback delivery jobs. Null uses the
         * application's default connection and queue.
         */
        'queue' => [
            'connection' => env('SWARM_CALLBACKS_QUEUE_CONNECTION'),
            'name' => env('SWARM_CALLBACKS_QUEUE'),
        ],
        /*
         * Maximum delivery attempts before a callback row moves to 'dead_letter' and
         * stops being re-claimed. Attempts count delivery jobs that acquire the row and
         * begin processing it, not relay reservations or queue-dispatch attempts.
         * Delivery is at-least-once; a callback must be idempotent.
         */
        'max_attempts' => (int) env('SWARM_CALLBACKS_MAX_ATTEMPTS', 5),
        /*
         * How long a callback lease remains current before another relay may reclaim it.
         * Null falls back to swarm.durable.relay.reservation_timeout_seconds (default
         * 60). Set this longer than the longest expected callback execution; an expired
         * lease may overlap a still-running callback under the at-least-once contract.
         */
        'reservation_timeout_seconds' => env('SWARM_CALLBACKS_RESERVATION_TIMEOUT_SECONDS') !== null
            ? (int) env('SWARM_CALLBACKS_RESERVATION_TIMEOUT_SECONDS')
            : null,
        /*
         * Delay before a queue-dispatch or callback failure becomes eligible for
         * another relay claim. Clamped to at least one second.
         */
        'retry_backoff_seconds' => max(1, (int) env('SWARM_CALLBACKS_RETRY_BACKOFF_SECONDS', 60)),
        /*
         * Age at which eligible unclaimed callback work warns in swarm:health. Zero
         * means twice the effective callback reservation timeout.
         */
        'stale_warning_threshold_seconds' => max(0, (int) env('SWARM_CALLBACKS_STALE_WARNING_THRESHOLD_SECONDS', 0)),
        /*
         * Retention window for dead-lettered callback rows, in days. Default null disables
         * age-based dead-letter pruning, but non-delivering rows are still removed when
         * their terminal run history expires. Set a positive integer to allow earlier
         * dead-letter pruning via `swarm:prune`. Registered/pending rows are never pruned
         * by this policy — orphaned rows for a terminal run are pruned with their run.
         */
        'dead_letter_retention_days' => env('SWARM_CALLBACKS_DEAD_LETTER_RETENTION_DAYS') !== null
            ? (int) env('SWARM_CALLBACKS_DEAD_LETTER_RETENTION_DAYS')
            : null,
    ],

    'durable' => [
        'step_timeout' => (int) env('SWARM_DURABLE_STEP_TIMEOUT', 300),

        /*
         * Operator kill-switch for durable per-node streaming (#310). Per-swarm
         * opt-in is the #[DurableStreaming] attribute, pinned onto each run at
         * run-start; this global switch lets an operator stop the per-event causal-log
         * write load fleet-wide at runtime WITHOUT a redeploy — e.g. when the
         * swarm_stream_events table is hot. It gates only emission: when off, opted-in
         * runs fall back to the blocking prompt() path, but every crashed attempt is
         * still retracted and every committed node still sealed, so the causal-log
         * fold stays consistent. Defaults to true (streaming honoured for runs whose
         * pinned attribute opted in). Flipping it mid-run is safe.
         */
        'streaming_enabled' => (bool) env('SWARM_DURABLE_STREAMING_ENABLED', true),

        /*
         * Batched causal-log writes for durable per-node streaming. Off (the
         * default): every streamed event is its own INSERT into swarm_stream_events,
         * visible the moment it is emitted. On: text, reasoning and tool-input deltas are held
         * and written as one multi-row INSERT, cutting the write load that
         * streaming_enabled above otherwise sheds by turning streaming off.
         *
         * What a reader of swarm_stream_events sees with it on: a node attempt's
         * first event, and every event that is not a delta (node open/close, tool
         * call/result, text end, …), is written at once together with any deltas
         * held before it, unless together they would pass max_bytes, in which case
         * the held deltas go first. Held deltas are written when max_events are
         * held, when a delta arrives and the oldest held one is max_age_ms old, and
         * when the node's step succeeds — always before the node's seal barrier. The age limit is checked as events
         * arrive; there is no timer, so while a provider is silent mid-text the held
         * deltas wait for its next event. An attempt that fails drops what it holds,
         * as a crash would. Read once per node attempt, so changing it mid-run is
         * safe; workers pick up a change after config:cache and queue:restart.
         */
        'stream_batching' => [
            'enabled' => filter_var(env('SWARM_DURABLE_STREAM_BATCHING', false), FILTER_VALIDATE_BOOLEAN),
            /*
             * Most deltas written per INSERT (1-100). 50 turns a steady token stream
             * into about one write per batch; each row binds 9 values, so the 100
             * cap keeps a statement under SQLite's older 999-variable limit.
             */
            'max_events' => (int) env('SWARM_DURABLE_STREAM_BATCHING_MAX_EVENTS', 50),
            /*
             * Most encoded payload bytes per INSERT (256 KiB). Bounds the memory one
             * attempt holds and the statement size; keep it well under your
             * database's packet limit (MySQL max_allowed_packet). A single larger
             * event is written on its own.
             */
            'max_bytes' => (int) env('SWARM_DURABLE_STREAM_BATCHING_MAX_BYTES', 262144),
            /*
             * Longest span of emission time one batch may hold, in milliseconds.
             * 250 keeps a steadily streaming node's text arriving a few times a
             * second while still collapsing 5-25 deltas per write at typical
             * provider rates. 0 writes held deltas on every next delta.
             */
            'max_age_ms' => (int) env('SWARM_DURABLE_STREAM_BATCHING_MAX_AGE_MS', 250),
        ],

        /*
         * Eager dispatch on commit. Off (the default): a durable step or branch
         * reaches the queue only when swarm:relay drains its outbox row, so per-step
         * latency is bounded by the relay schedule. On: the advance job is pushed the
         * moment the swarm transaction that wrote its outbox row commits, and the job
         * deletes ("settles") that row as soon as it acquires its lease. Covers durable
         * steps and branches and queue() multi_worker hierarchical branches; queued
         * hierarchical resume jobs stay relay-driven.
         *
         * The row is written already reserved, so the relay leaves it alone while
         * the pushed job is in flight. If the push is lost, the relay reclaims the
         * row once its reservation is older than relay.reservation_timeout_seconds —
         * keep swarm:relay scheduled (everyMinute is enough) as the recovery sweep
         * on connections that eagerly push steps and branches. A job that waits in
         * the queue longer than that timeout is pushed a second time by the relay;
         * the duplicate is a safe no-op. With the flag on, signal() / resume()
         * include that push on the calling request's path, so give the queue
         * connection a bounded timeout.
         *
         * Nothing is pushed eagerly on the sync or deferred drivers, or on a
         * failover connection whose push can reach either before a terminal
         * member. These rows wait for the relay to push them. When a sync or
         * deferred member accepts the push, the job runs inside the relay's drain.
         * When a worker-backed member accepts it, a worker runs the job. There the
         * relay cadence governs delivery. Connection names
         * are read as Laravel reads them ('' and '0' mean queue.default). The
         * background driver is still pushed eagerly.
         */
        'eager_dispatch' => filter_var(env('SWARM_DURABLE_EAGER_DISPATCH', false), FILTER_VALIDATE_BOOLEAN),

        /*
         * Keep the input a parent gives a child swarm until the child finishes, so
         * swarm:recover can start a child whose parent's worker died before starting it.
         * Independent of capture.inputs: the inspector and every other evidence view
         * still show what the capture settings allow, never this copy. Kept only while
         * capture.active_context allows operational context, sealed when
         * persistence.encrypt_at_rest is on, and erased when the child finishes.
         *
         * Off: no copy is stored, and a child stranded that way is failed and its parent
         * told once it has been idle for recovery.grace_seconds. Read when the child is
         * dispatched; changing it does not affect children already recorded.
         */
        'child_swarms' => [
            'retain_input' => filter_var(env('SWARM_DURABLE_RETAIN_CHILD_INPUT', true), FILTER_VALIDATE_BOOLEAN),
        ],

        /*
         * AdvanceDurableSwarm / AdvanceDurableBranch queue settings.
         * Job timeout is step_timeout + timeout_margin_seconds (not a separate absolute cap).
         */
        'job' => [
            'tries' => (int) env('SWARM_DURABLE_JOB_TRIES', 3),
            'timeout_margin_seconds' => (int) env('SWARM_DURABLE_JOB_TIMEOUT_MARGIN_SECONDS', 60),
            'backoff_seconds' => array_values(array_filter(array_map(
                static fn (string $part): int => (int) trim($part),
                explode(',', (string) env('SWARM_DURABLE_JOB_BACKOFF_SECONDS', '10,30,60'))
            ), static fn (int $n): bool => $n > 0)) ?: [10, 30, 60],
        ],
        'parallel' => [
            'failure_policy' => env('SWARM_DURABLE_PARALLEL_FAILURE_POLICY', 'collect_failures'),

            /*
             * Cap on how many branches of one durable hierarchical fan-out run at once.
             * Null (the default) is unlimited: every branch is dispatched at the
             * fan-out, exactly as before this setting existed.
             *
             * Set to N, the first N branches are dispatched and the rest are held as
             * outbox rows. Each time a branch finishes (completes or fails for good)
             * a held branch is released into the free slot, so at most N branches of
             * the fan-out are admitted and unfinished at any moment. A branch waiting
             * for a retry still holds its slot. Held branches are never released by
             * the clock, and the join still waits for every branch.
             *
             * It is per fan-out, not global: it keeps one wide fan-out from taking every
             * branch-queue worker. Choose N below the workers serving the branch queue,
             * and size the swarm timeout for roughly ceil(branches / N) branch
             * durations. A limit across all runs (a provider's rate limit) comes from
             * the worker count or queue rate limiting, not from this key.
             *
             * Requirements: the bundled database run store and outbox on one database
             * connection (a cap with anything else is rejected when the run starts),
             * every worker and swarm:recover running this version before you set it,
             * and swarm:recover scheduled — it releases branches a crashed worker
             * left held. Applies to step-durable hierarchical fan-outs only, not
             * top-level parallel or queue() multi_worker coordination. A value that
             * is not a positive integer throws when a durable run starts; one that
             * turns bad mid-run stalls capped fan-outs until it is corrected.
             */
            'max_concurrent_branches' => env('SWARM_DURABLE_PARALLEL_MAX_CONCURRENT_BRANCHES'),
            'queue' => [
                'connection' => env('SWARM_DURABLE_PARALLEL_QUEUE_CONNECTION'),
                'name' => env('SWARM_DURABLE_PARALLEL_QUEUE'),
            ],
        ],
        'queue' => [
            'connection' => env('SWARM_DURABLE_QUEUE_CONNECTION'),
            'name' => env('SWARM_DURABLE_QUEUE'),
        ],
        'recovery' => [
            'grace_seconds' => (int) env('SWARM_DURABLE_RECOVERY_GRACE_SECONDS', 300),
        ],
        'relay' => [
            /*
             * The transactional outbox relay drains swarm_durable_outbox rows and
             * dispatches the corresponding queue jobs. It must be scheduled to run
             * regularly (e.g. every minute) for durable execution to advance:
             *
             *   Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));
             *
             * Without the relay, durable runs will stall permanently after the
             * first step completes.
             */

            /*
             * How long a relay worker's claim on an outbox entry is considered valid.
             * Entries whose reserved_at is older than this many seconds are treated as
             * abandoned and become eligible for re-claim by the next relay run.
             */
            'reservation_timeout_seconds' => (int) env('SWARM_DURABLE_RELAY_RESERVATION_TIMEOUT_SECONDS', 60),

            /*
             * Maximum number of outbox entries drained per relay invocation.
             * The --limit option on swarm:relay overrides this, capped at 10,000.
             */
            'limit' => (int) env('SWARM_DURABLE_RELAY_LIMIT', 100),

            /*
             * How old an unclaimed outbox row must be before swarm:health reports a warning —
             * applies to both the durable outbox (swarm:health --durable) and the audit outbox
             * (checked on bare swarm:health). Set to 0 to use 2 × reservation_timeout_seconds
             * (the default).
             */
            'stale_warning_threshold_seconds' => (int) env('SWARM_DURABLE_RELAY_STALE_WARNING_THRESHOLD_SECONDS', 0),

            /*
             * Opt-in. When true, a scheduled or one-shot swarm:relay run emits its
             * command.relay audit event only when the durable or callback lane moved
             * or failed rows, or a selected lane was held — the rule a
             * swarm:relay --daemon cycle already follows. Idle runs and runs whose
             * only work was in the audit lane then emit nothing. Turn it on when a
             * failing audit sink under failure_policy=queue would otherwise collect
             * one command.relay row per relay run in the audit outbox (each is
             * replayed, then dead-lettered). Off keeps one event per run.
             */
            'skip_idle_run_evidence' => filter_var(env('SWARM_DURABLE_RELAY_SKIP_IDLE_RUN_EVIDENCE', false), FILTER_VALIDATE_BOOLEAN),

            /*
             * Adaptive idle sleep for `swarm:relay --daemon`, the long-lived relay
             * process (see docs/maintenance.md, "Daemon relay"). After a cycle that
             * moved durable or callback rows the daemon sleeps min_sleep_ms; after
             * a cycle that did not (idle, audit-only, transient failures, or a held
             * lane) the sleep grows by backoff_multiplier up to max_sleep_ms. So
             * max_sleep_ms is the longest a new row waits for the next idle cycle
             * to start, and roughly how long a `queue:restart` takes to be noticed.
             *
             * The daemon validates these once at start and fails loud on a bad
             * value: whole milliseconds, 1 <= min_sleep_ms <= max_sleep_ms <=
             * 60000, and a multiplier from 1 to 10. Restart the daemon to apply a
             * change. Scheduled (non-daemon) runs ignore this block.
             */
            'daemon' => [
                'min_sleep_ms' => env('SWARM_DURABLE_RELAY_DAEMON_MIN_SLEEP_MS', 100),
                'max_sleep_ms' => env('SWARM_DURABLE_RELAY_DAEMON_MAX_SLEEP_MS', 3000),
                'backoff_multiplier' => env('SWARM_DURABLE_RELAY_DAEMON_BACKOFF_MULTIPLIER', 2.0),
            ],
        ],
        'webhooks' => [
            'enabled' => env('SWARM_WEBHOOKS_ENABLED', false),
            'prefix' => env('SWARM_WEBHOOKS_PREFIX', 'swarm/webhooks'),
            'idempotency_ttl' => (int) env('SWARM_WEBHOOK_IDEMPOTENCY_TTL', 3600),
            'auth' => [
                'driver' => env('SWARM_WEBHOOK_AUTH_DRIVER', 'signed'),
                'secret' => env('SWARM_WEBHOOK_SECRET'),
                'token' => env('SWARM_WEBHOOK_TOKEN'),
                'signature_header' => env('SWARM_WEBHOOK_SIGNATURE_HEADER', 'X-Swarm-Signature'),
                'timestamp_header' => env('SWARM_WEBHOOK_TIMESTAMP_HEADER', 'X-Swarm-Timestamp'),
                'tolerance_seconds' => (int) env('SWARM_WEBHOOK_TOLERANCE_SECONDS', 300),
                'callback' => env('SWARM_WEBHOOK_AUTH_CALLBACK'),
            ],
        ],
    ],

    'compaction' => [

        /*
        |--------------------------------------------------------------------------
        | Compaction Lease Duration
        |--------------------------------------------------------------------------
        |
        | How long (in seconds) a compaction lease is held for a single run.
        | Tune upward for large event windows or slow databases; the lease
        | expires naturally if the job process dies.
        |
        */
        'lease_seconds' => (int) env('SWARM_COMPACTION_LEASE_SECONDS', 300),

    ],

    'context_growth' => [

        /*
        |--------------------------------------------------------------------------
        | Context-Growth Policy
        |--------------------------------------------------------------------------
        |
        | How the framework reacts when a streaming run's hot working set exceeds
        | the budget below. This is the framework default; a swarm author may
        | override it per swarm with #[ContextGrowthPolicy(...)]. The ladder is a
        | set of cumulative bands — each rung includes the behaviour of every
        | lower one:
        |
        |   ignore          — take no growth action (the hard cap still applies)
        |   warn            — emit telemetry + a throttled warning
        |   degrade_to_cold — warn, and nudge background compaction (default)
        |   backpressure    — warn, degrade, and insert a bounded delay
        |   refuse          — warn, then abort the run loud (re-dispatchable)
        |
        | Applies to the streaming substrate only; non-streaming prompt() runs do
        | not accumulate a hot causal log and are out of scope.
        |
        */
        'policy' => env('SWARM_CONTEXT_GROWTH_POLICY', 'degrade_to_cold'),

        /*
        |--------------------------------------------------------------------------
        | Working-Set Budget (Operator-Supplied)
        |--------------------------------------------------------------------------
        |
        | The soft budget, measured in hot stream events for a run — the same rows
        | background compaction reclaims. When the working set exceeds this, the
        | declared policy above acts. Null (the default) leaves the policy inert:
        | the package ships the machinery and the author's intent, never an
        | imposed number. A non-positive value disables the budget.
        |
        | Intentionally left un-cast: a bare env() preserves null (inert). The
        | governor's configuredCount() handles the ''/null/non-positive cases.
        |
        */
        'budget_events' => env('SWARM_CONTEXT_GROWTH_BUDGET_EVENTS'),

        /*
        |--------------------------------------------------------------------------
        | Working-Set Hard Cap (Operator Veto)
        |--------------------------------------------------------------------------
        |
        | An absolute ceiling that clamps author intent: a breach refuses the run
        | regardless of the declared policy (even `ignore`). Best-effort
        | governance, not a correctness invariant — if the policy machinery itself
        | fails, the run proceeds rather than wedging. Null disables the cap.
        |
        */
        'hard_cap_events' => env('SWARM_CONTEXT_GROWTH_HARD_CAP_EVENTS'),

        /*
        |--------------------------------------------------------------------------
        | Backpressure Delay
        |--------------------------------------------------------------------------
        |
        | The bounded delay (milliseconds) inserted at a step boundary under the
        | `backpressure` rung. Clamped to a safe maximum so it can never wedge a
        | run; most meaningful for queued/durable execution rather than a
        | synchronous HTTP stream.
        |
        */
        'backpressure_delay_ms' => (int) env('SWARM_CONTEXT_GROWTH_BACKPRESSURE_DELAY_MS', 250),

    ],

    // These table names are honored by the database repositories at runtime.
    // If you change them, publish and update the package migrations as well.
    //
    // Table-name overrides are configuration-only: the SWARM_*_TABLE env vars
    // below are not seeded into .env by swarm:install. Operators who need to
    // rename a Swarm table (e.g. multi-tenant schemas) declare the env var in
    // .env themselves, or override the value directly in config/swarm.php
    // after publishing.
    'tables' => [
        'contexts' => env('SWARM_CONTEXTS_TABLE', 'swarm_contexts'),
        'artifacts' => env('SWARM_ARTIFACTS_TABLE', 'swarm_artifacts'),
        'history' => env('SWARM_RUN_HISTORIES_TABLE', 'swarm_run_histories'),
        'history_steps' => env('SWARM_RUN_HISTORY_STEPS_TABLE', 'swarm_run_steps'),
        'stream_events' => env('SWARM_STREAM_EVENTS_TABLE', 'swarm_stream_events'),
        'durable' => env('SWARM_DURABLE_RUNS_TABLE', 'swarm_durable_runs'),
        'durable_node_states' => env('SWARM_DURABLE_NODE_STATES_TABLE', 'swarm_durable_node_states'),
        'durable_run_state' => env('SWARM_DURABLE_RUN_STATE_TABLE', 'swarm_durable_run_state'),
        'durable_node_outputs' => env('SWARM_DURABLE_NODE_OUTPUTS_TABLE', 'swarm_durable_node_outputs'),
        'durable_branches' => env('SWARM_DURABLE_BRANCHES_TABLE', 'swarm_durable_branches'),
        'durable_signals' => env('SWARM_DURABLE_SIGNALS_TABLE', 'swarm_durable_signals'),
        'durable_waits' => env('SWARM_DURABLE_WAITS_TABLE', 'swarm_durable_waits'),
        'durable_labels' => env('SWARM_DURABLE_LABELS_TABLE', 'swarm_durable_labels'),
        'durable_details' => env('SWARM_DURABLE_DETAILS_TABLE', 'swarm_durable_details'),
        'durable_progress' => env('SWARM_DURABLE_PROGRESS_TABLE', 'swarm_durable_progress'),
        'durable_child_runs' => env('SWARM_DURABLE_CHILD_RUNS_TABLE', 'swarm_durable_child_runs'),
        'durable_webhook_idempotency' => env('SWARM_DURABLE_WEBHOOK_IDEMPOTENCY_TABLE', 'swarm_durable_webhook_idempotency'),
        'durable_outbox' => env('SWARM_DURABLE_OUTBOX_TABLE', 'swarm_durable_outbox'),
        'audit_outbox' => env('SWARM_AUDIT_OUTBOX_TABLE', 'swarm_audit_outbox'),
        'callback_deliveries' => env('SWARM_CALLBACK_DELIVERIES_TABLE', 'swarm_callback_deliveries'),
        'memories' => env('SWARM_MEMORIES_TABLE', 'swarm_memories'),
        'memory_snapshots' => env('SWARM_MEMORY_SNAPSHOTS_TABLE', 'swarm_memory_snapshots'),
        'stream_step_checkpoints' => env('SWARM_STREAM_STEP_CHECKPOINTS_TABLE', 'swarm_stream_step_checkpoints'),
        'cold_archives' => env('SWARM_COLD_ARCHIVES_TABLE', 'swarm_cold_archives'),
        // Operational native-input envelopes; changing this requires the matching migration/table.
        'native_inputs' => env('SWARM_NATIVE_INPUTS_TABLE', 'swarm_native_inputs'),
    ],
];
