# Laravel Swarm Documentation

Laravel Swarm is a Laravel-native multi-agent orchestration package that lets you compose AI agents into typed, testable, production-grade workflows.

→ New to Laravel Swarm? Start with [Introduction](introduction.md).

---

## Getting Started

The recommended reading path for new users.

- [Getting Started](getting-started.md) — from `composer require` to a running starter swarm in five minutes, via `swarm:install`
- [Advanced Setup](advanced-setup.md) — the manual equivalent of every `swarm:install` step, for environments where the installer cannot run
- [Introduction](introduction.md) — what Swarm is, the three core concepts, and a decision tree for where to start
- [Sequential Topology](sequential.md) — the default topology; start here to build your first swarm
- [Cookbook](cookbook.md) — copy-paste recipes for the class-free entry points (`Swarm::agent()` and the inline `sequential`/`parallel`/`hierarchical` builders), plus when to author a `Swarm` class instead
- [Generators](generators.md) — Laravel AI `make:agent`, Swarm generators, and compatibility commands
- [Native Agent Onboarding](native-agent-onboarding.md) — generated native agent with tools and streaming, tested without an external provider request
- [Choosing an Execution Mode](execution-modes.md) — prompt, queue, stream, or durable: when to use each
- [Structured Input](structured-input.md)
- [Native Messages and Attachments](native-inputs.md) — default-off `UserMessage` input, explicit recipients, operational storage, deployment and rollback
- [Native Step Results](native-step-results.md) — bounded native response fields on each completed step, with capture-aware persistence
- [Native Media & Retrieval Capabilities](native-capabilities.md) — classification, images, audio/transcription, files/vector stores, embeddings and reranking inside a workflow, with a support matrix and unsupported combinations
- [Testing](testing.md)
- [Upgrading to v0.27.0 / Laravel AI 1.0](../UPGRADING.md#upgrading-to-v0270) — dependency, reader, usage and rollback boundaries
- [Native Conversation Upgrade](native-conversation-upgrade.md) — application-owned migration, rehearsal, authorization and restore procedure
- [Upgrade Assistant](upgrade-assistant.md#swarm-v029-recipe) — the explicit `0.28-to-0.29`, `0.27-to-0.28` and `0.26-to-0.27` recipes plus guarded manifest edits
- [Native-feature ecosystem proof (v0.28.0)](native-feature-ecosystem-proof.md) — combined candidate install proof, per-companion compatibility, F/R reconciliation and carried-forward limits
- [Native approval recovery proof](native-approval-recovery-proof.md) — executable upstream approval, crash-boundary, and unsupported same-turn continuation evidence
- [Laravel AI 1.0 adoption evidence](ai-1-release-evidence.md) — reviewed core/companion candidates, preservation gates and publication boundaries
- [Historical Laravel AI 0.11.2 adoption evidence](ai-0112-release-evidence.md) — v0.26 dispositions, executed proof and deletion manifest

---

## Topologies

- [Sequential](sequential.md) — chain of agents, each receives the previous output
- [Parallel](parallel.md) — all agents receive the same task and run concurrently
- [Hierarchical Routing](hierarchical-routing.md) — a coordinator agent routes to workers at runtime
- [Static Hierarchical](static-hierarchical-topology.md) — a developer-defined execution graph, no coordinator LLM call

---

## Execution Modes

- [Choosing an Execution Mode](execution-modes.md) — comparison table and decision tree
- [Streaming](streaming.md) — real-time token streaming
- [Vercel and AG-UI protocol projection](native-chat-protocols.md) — native encoder reuse, workflow and final-agent projections, identity, privacy, replay, and error limits
- [Streaming Substrate Author Guide](streaming-substrate-author-guide.md) — streaming dynamic swarms, the causal-log fold (`CausalLogView`), rollup nodes, and the context-growth policy (v0.15.0+)
- [Durable Execution](durable-execution.md) — checkpointed, recoverable, long-running workflows

---

## Data & Context

- [RunContext](run-context.md) — the envelope that carries input, identity, and carry-forward data through a run
- [Artifacts](artifacts.md) — named content attached to runs and steps
- [Structured Input](structured-input.md) — passing arrays and typed input to swarms
- [Native Messages and Attachments](native-inputs.md) — Laravel AI messages and explicitly routed file input
- [Native Step Results](native-step-results.md) — structured values, native identity, generation evidence, privacy, storage, and rollback
- [Persistence & History](persistence-and-history.md) — how run history is stored and queried

---

## Memory

- [Swarm Memory](memory.md) — scoped, snapshot-replayable memory subsystem; read/write, lifecycle events, replay semantics, and the RunContext bridge (v0.9.0+)
- [Compliance & Audit](compliance-audit.md) — memory capture policy, retention enforcement, and audit-packet export (`swarm:memory:dump`) for DSAR / regulatory handoff (v0.10.0+)
- [Memory Recipes](memory-recipes.md) — worked, copy-paste patterns for the Recall/Remember tools: per-user and tenant-scoped recall, policy-enforced custom tools, recall + redact, and sub-agent memory continuity (v0.11.0+)
- [Filesystem Agent Tools](filesystem-tools.md) — disk-scoped read/write/list/delete tools (`HasSwarmFilesystemTools`); config-gated, default-off, bound to a dedicated sandbox disk (v0.21.0+)

---

## Reliability & Safety

- [Guardrails](guardrails.md) — input, step, and output validation; child inheritance
- [Error Handling](error-handling.md) — exception taxonomy, failure behavior per mode, and recovery

---

## Durable Operations

- [Durable Execution](durable-execution.md) — checkpointing, the relay, recovery, and operator controls
- [Durable Runtime Architecture](durable-runtime-architecture.md)
- [Waits & Signals](durable-waits-and-signals.md)
- [Retries & Progress](durable-retries-and-progress.md)
- [Child Swarms](durable-child-swarms.md)
- [Webhooks](durable-webhooks.md)

---

## Observability

- [Lifecycle Events](events.md) — every event class, its properties, and firing guarantees
- [Logging & Tracing](observability-logging-tracing.md) — telemetry sink, structured logs, OTEL
- [Correlation Contract](observability-correlation-contract.md)
- [Audit Evidence](audit-evidence-contract.md)
- [Operator Runbook: Audit Outbox Triage](operator-runbook-audit-outbox.md) — 3 a.m. decision trees for dead-letter and stale-pending pages
- [Operator Runbook: Streaming Substrate](operator-runbook-streaming-substrate.md) — hot/cold tiering, the compaction worker (`swarm:compact`), retention horizon, recovery and quarantine (v0.15.0+)
- [Metadata Allowlist Governance](metadata-allowlist-governance.md) — what belongs in metadata, named anti-patterns, and the allowlist review pattern
- [Pulse](pulse.md) — Laravel Pulse cards for run counts and step latencies
- [`laravel-swarm-mcp`](https://github.com/builtbyberry/laravel-swarm-mcp) — a read-only MCP server that exposes run history, durable-run state, and audit-outbox health to an AI client (see [Companion Packages](#companion-packages))

---

## Reference

- [Configuration](configuration.md) — every config key, grouped and searchable
- [Public Surface](public-surface.md)
- [Native Ownership and Limits](native-ownership-and-limits.md) — what is native-owned versus Swarm-retained, the limits kept on purpose (with evidence and reevaluation triggers), and the deprecation and legacy-retirement schedule
- [Maintenance](maintenance.md)
- [APP_KEY Rotation](app-key-rotation.md) — runbook for rotating the application key alongside sealed swarm rows

---

## Companion Packages

Additive, MIT packages that read and extend the core through its public
contracts — install only what you need. The full ecosystem map lives on
[swarm.builtbyberry.com](https://swarm.builtbyberry.com).

- [`laravel-swarm-filament`](https://github.com/builtbyberry/laravel-swarm-filament) — a read-only Filament panel: every run as a topology-aware flow graph with click-through to per-step detail.
- [`laravel-swarm-mcp`](https://github.com/builtbyberry/laravel-swarm-mcp) — a read-only [Model Context Protocol](https://modelcontextprotocol.io) server: run history, durable-run state, and audit-outbox health as MCP resources for any MCP client.
- [`laravel-swarm-pulse`](https://github.com/builtbyberry/laravel-swarm-pulse) — [Laravel Pulse](https://laravel.com/docs/pulse) recorders and cards (see [Pulse](pulse.md)).
- [`laravel-swarm-memory-vector`](https://github.com/builtbyberry/laravel-swarm-memory-vector) — vector-backed semantic memory recall (see [Swarm Memory](memory.md)).

The Filament panel and the MCP server are two read-only renderings of the same
public [read-only inspection contracts](public-surface.md#read-only-inspection-contracts-v0190) —
a panel for your team, an MCP surface for an AI client.

---

## Examples

See [Starter Examples](examples.md) for the curated, runnable starter pack
that `swarm:install:examples` copies into a fresh app — three examples
covering sequential, parallel, and the durable human-in-the-loop pattern.

Read [examples/README.md](../examples/README.md) for the recommended order and feature coverage table for the larger reference collection.

The reference examples are copy-paste starting points for Laravel applications. They are not a demo application and are not autoloaded by the package.

- [sequential-content-pipeline](../examples/sequential-content-pipeline/README.md) — the first copy-paste workflow; a simple sequential swarm
- [parallel-research-swarm](../examples/parallel-research-swarm/README.md) — concurrent independent agents
- [hierarchical-support-triage](../examples/hierarchical-support-triage/README.md) — coordinator-routed workers
- [static-hierarchical-content-swarm](../examples/static-hierarchical-content-swarm/README.md) — developer-defined execution graph
- [guardrails-policy](../examples/guardrails-policy/README.md) — input, step, and output validation
- [queued-workflow-events](../examples/queued-workflow-events/README.md) — background execution and lifecycle events
- [streaming-broadcasts](../examples/streaming-broadcasts/README.md) — real-time token streaming over broadcast
- [streaming-progress](../examples/streaming-progress/README.md) — streaming with progress tracking
- [run-inspector](../examples/run-inspector/README.md) — composing a status endpoint around `run_id`
- [operations-dashboard](../examples/operations-dashboard/README.md) — application-owned events and dashboard projections
- [testing-swarms](../examples/testing-swarms/README.md) — application-level test examples
- [privacy-capture](../examples/privacy-capture/README.md) — redaction and capture in regulated workflows
- [human-in-the-loop-support](../examples/human-in-the-loop-support/README.md) — pausing for human review or approval
- [durable-waits-signals](../examples/durable-waits-signals/README.md) — durable waits and external signal ingress
- [durable-retries-progress-child-swarms](../examples/durable-retries-progress-child-swarms/README.md) — retry policies and parent-child lineage
- [durable-webhook-ingress](../examples/durable-webhook-ingress/README.md) — authenticated webhook start and signal ingress
- [durable-hierarchical-approval](../examples/durable-hierarchical-approval/README.md) — durable hierarchical workflow with operator approval
- [durable-compliance-review](../examples/durable-compliance-review/README.md) — checkpointed compliance review with audit evidence

---

## Contributing

- [Contributing Guide](../CONTRIBUTING.md) — local setup, required checks, test tiers, audit-pipeline contribution patterns, and the stability surface
- [Agent Context](../AGENTS.md) — canonical package conventions, release workflow, and review method

---

## For Production Teams

Laravel Swarm is designed for production-grade AI workflows with operator controls, auditability, and durable execution. A recommended reading path for architects and engineering leads:

1. [Introduction](introduction.md) — understand the topology and execution mode model
2. [Choosing an Execution Mode](execution-modes.md) — pick the right mode for each workflow
3. [Durable Execution](durable-execution.md) — understand checkpointing, recovery, and operational overhead
4. [Audit Evidence](audit-evidence-contract.md) — compliance and auditability guarantees
5. [Maintenance](maintenance.md) — retention, pruning, and long-term operational hygiene

- [Citation evidence](citations.md): final and per-step sources, privacy, replay, and persistence.
