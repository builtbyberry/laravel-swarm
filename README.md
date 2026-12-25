![](https://banners.beyondco.de/Laravel%20Swarm.png?theme=light&packageManager=composer+require&packageName=builtbyberry%2Flaravel-swarm&pattern=aztec&style=style_1&description=Lightweight+orchestration+package+for+coordinating+AI+agents%2C+workflows%2C+and+distributed+task+execution+within+Laravel+applications+built+on+Laravel+AI&md=1&showWatermark=1&fontSize=100px&images=cog) 

Native provider activity is preserved on supported streaming paths; see
[provider-tool events](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/provider-tool-events.md) for capture, replay and durable-attempt semantics.

# Laravel Swarm

[![Latest Version on Packagist](https://img.shields.io/packagist/v/builtbyberry/laravel-swarm.svg)](https://packagist.org/packages/builtbyberry/laravel-swarm)
[![Total Downloads](https://img.shields.io/packagist/dt/builtbyberry/laravel-swarm.svg)](https://packagist.org/packages/builtbyberry/laravel-swarm)
[![Tests](https://github.com/builtbyberry/laravel-swarm/actions/workflows/tests.yml/badge.svg)](https://github.com/builtbyberry/laravel-swarm/actions/workflows/tests.yml)
[![Nightly (Laravel 13.x-dev / AI stable)](https://github.com/builtbyberry/laravel-swarm/actions/workflows/nightly.yml/badge.svg)](https://github.com/builtbyberry/laravel-swarm/actions/workflows/nightly.yml)
[![License](https://img.shields.io/packagist/l/builtbyberry/laravel-swarm.svg)](https://packagist.org/packages/builtbyberry/laravel-swarm)
[![PHP Version Require](https://img.shields.io/packagist/dependency-v/builtbyberry/laravel-swarm/php.svg)](https://packagist.org/packages/builtbyberry/laravel-swarm)
[![Documentation](https://img.shields.io/badge/docs-swarm.builtbyberry.com-2563eb.svg)](https://swarm.builtbyberry.com)

> **📚 Full documentation: [swarm.builtbyberry.com](https://swarm.builtbyberry.com)**

Laravel Swarm brings reusable multi-agent orchestration to [Laravel](https://laravel.com) on top of the official [Laravel AI](https://github.com/laravel/ai) package.

Define a swarm once, return the Laravel AI agents that participate in it, and run the workflow synchronously, on a queue, as a stream, or as a checkpointed durable run.

- **Documentation:** [swarm.builtbyberry.com](https://swarm.builtbyberry.com)
- **Packagist:** `builtbyberry/laravel-swarm`
- **Namespace:** `BuiltByBerry\LaravelSwarm`
- **Repository:** https://github.com/builtbyberry/laravel-swarm
- **In-repo docs:** [docs/README.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/README.md)
- **Examples:** [examples/README.md](https://github.com/builtbyberry/laravel-swarm/blob/main/examples/README.md)
- **Upgrading:** [UPGRADING.md](UPGRADING.md)
- **Contributing:** [CONTRIBUTING.md](CONTRIBUTING.md)

## Contents

- **Getting started** — [Quick Start](#quick-start) · [Requirements](#requirements) · [Installation](#installation) · [Your First Swarm](#your-first-swarm) · [Running a Swarm](#running-a-swarm)
- **Execution modes** — [Choosing an Execution Mode](#choosing-an-execution-mode) · [Queueing](#queueing-a-swarm) · [Streaming](#streaming-a-swarm) · [Durable Execution](#durable-execution)
- **Capabilities** — [Memory](#memory-v090) · [Topologies](#topologies)
- **Production & reference** — [Testing](#testing) · [Configuration](#configuration) · [Production Checklist](#production-checklist) · [Documentation](#documentation) · [Companion Packages](#companion-packages) · [Local Development](#local-development)

## Quick Start

```bash
composer require builtbyberry/laravel-swarm
php artisan swarm:install
php artisan make:swarm:swarm ContentPipeline
```

```php
use App\Ai\Swarms\ContentPipeline;

$response = ContentPipeline::make()->prompt('Draft a launch post about Laravel queues.');

echo $response->output;
```

For background execution, streaming, and durable workflows, see [Choosing an Execution Mode](#choosing-an-execution-mode).

Laravel AI `UserMessage` or message-bearing `AgentInput` input and explicitly
routed image/document/audio/video attachments are available behind the default-off
v0.28 rollout controls. A layered v2 flag enables reconstructible per-run native
tools, one-shot message history and conversations across worker reconstruction;
provider, model and timeout remain part of the base recipient envelope. Approval
decisions remain outside this input surface. See
[Native messages and attachments](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-inputs.md).

## Requirements

- PHP **^8.4**
- Laravel **^13.46.0** (requires `illuminate/concurrency` **^13.46.0**; [why 13.46.0](UPGRADING.md#laravel-13460-is-now-the-minimum))
- `laravel/ai` **^1.3.0** ([why 1.3.0](UPGRADING.md#laravelai-130-is-now-the-minimum))
- With database persistence: **MySQL**, **MariaDB**, **PostgreSQL** or **SQLite**. Microsoft SQL Server is not supported. CI runs SQLite, MySQL 8 and PostgreSQL 16, not MariaDB.

PHP **^8.4** is supported alongside PHP 8.5. As of **v0.30.0**, the official `laravel/ai` requirement is **^1.3.0**. Upgrade the dependency and Swarm together; see [UPGRADING.md](UPGRADING.md#laravelai-130-is-now-the-minimum).

Before upgrading to v0.28, follow the required migration, worker-restart,
`APP_KEY`, and config-cache steps in
[UPGRADING.md](UPGRADING.md#upgrading-to-v0280), and preview the explicit
`0.27-to-0.28` [upgrade recipe](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md#swarm-v028-recipe).

Before upgrading to v0.29, update Laravel to 13.46.0 or later and follow the
durable-wait migration rollout in [UPGRADING.md](UPGRADING.md#upgrading-to-v0290),
and preview the explicit `0.28-to-0.29`
[upgrade recipe](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md#swarm-v029-recipe).

Before upgrading to v0.30, update `laravel/ai` to 1.3.0 or later and follow the
[order of the upgrade](UPGRADING.md#order-of-the-upgrade): it has a migration, and old and
new workers must not run together. There is no upgrade recipe for v0.30.

**No special stability configuration is required.** Laravel AI 1.0 is a stable release, so this package declares `"minimum-stability": "stable"` and installs cleanly into an application that does the same.

Earlier versions of this document asked you to set `"minimum-stability": "dev"` in your application's `composer.json`. That is no longer necessary, and as of **v0.23.0** it is no longer recommended — it loosens the resolution floor for your *entire* dependency tree, not just for Swarm. If you added those keys solely to install this package, you can remove them.

Laravel Swarm orchestrates the same Laravel AI agents, providers, and streams as your application. Treat Composer updates to Laravel or `laravel/ai` as integration-test events: run your test suite and any queued, streamed, or durable swarm smoke paths after dependency changes. This package's [changelog](CHANGELOG.md) covers Swarm-owned changes; it does not replace verification against upstream Laravel or Laravel AI releases.

The declared `laravel/ai ^1.3.0` range permits compatible 1.x releases. Treat minor
and patch updates as integration-test events; a successful Composer resolution
alone does not verify an application's workflow behavior. See the
[Laravel AI 1.0 upgrade guidance](UPGRADING.md#upgrading-to-v0270).

For the Laravel AI 1.0 transition, follow the [native conversation upgrade](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-conversation-upgrade.md)
and explicitly select the [new upgrade recipe](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/upgrade-assistant.md#laravel-ai-10-recipe).

See [Native Ownership and Limits](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-ownership-and-limits.md) for what Swarm
delegates to native Laravel AI, the limits it keeps on purpose (with evidence and
reevaluation triggers), and the deprecation and legacy-retirement schedule.

## Installation

Require the package with Composer, then run the interactive installer:

```bash
composer require builtbyberry/laravel-swarm
php artisan swarm:install
```

Tagged releases are available on [Packagist](https://packagist.org/packages/builtbyberry/laravel-swarm). Pin a tagged release for production applications.

`swarm:install` walks you through the full setup in one shot — it publishes `config/swarm.php`, seeds the canonical Swarm `.env` keys with safe defaults, runs the package migrations (or scaffolds `LaravelSwarm::ignoreMigrations()` for a cache-only deployment), warns when `QUEUE_CONNECTION=sync`, and offers to dispatch the targeted sub-installers in the same pass:

- [`swarm:install:durable`](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md) — scheduler entries (`swarm:relay`, `swarm:recover`, `swarm:prune`), persistence/queue checks, copy-paste worker snippets.
- [`swarm:install:audit`](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md) — bind a `SwarmAuditSink` (and optional `SwarmAuditSigner` / `ActorResolver` / `CapturePolicy`) inside `AppServiceProvider`.
- [`swarm:install:memory`](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md) — verify the memory tables (offering to run migrations if they are missing), then print the effective persistence driver and replay mode for the Swarm Memory subsystem.
- [`swarm:install:examples`](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/examples.md) — copy the runnable starter example pack into `app/Ai/`.

Pulse observability (recorders + dashboard cards) lives in a separate companion package as of v0.17.1 — see [Pulse](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/pulse.md) for the [`builtbyberry/laravel-swarm-pulse`](https://github.com/builtbyberry/laravel-swarm-pulse) install steps.

For CI and scripted setups, every prompt has a flag override:

```bash
php artisan swarm:install \
    --no-interaction \
    --persistence=database \
    --with-durable --with-audit --with-memory --with-examples
```

Pass `--without-<name>` to skip a sub-installer in non-interactive mode, `--persistence=cache` for cache-only deployments, `--skip-migrate` to defer migrations, or `--force` to overwrite an existing `config/swarm.php`.

After the install, confirm everything wired up cleanly:

```bash
php artisan swarm:health
php artisan swarm:health --durable
```

`--durable` also verifies the database tables required by `dispatchDurable()` and coordinated multi-worker hierarchical queueing.

Read [Getting Started](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/getting-started.md) for the full new-user walkthrough — installer flow, post-install verification, and running your first starter swarm in under five minutes.

### Advanced setup (manual)

Prefer to wire things by hand? Every step `swarm:install` performs has a stable manual equivalent. See [Advanced Setup](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/advanced-setup.md) for the full manual flow — config publish, migrations vs. `ignoreMigrations()`, scheduler entries, audit sink binding, and copying the starter examples by hand.

## Your First Swarm

Generate native Laravel AI agents, then generate the swarm that composes them:

```bash
php artisan make:agent ArticlePlanner
php artisan make:agent ArticleWriter
php artisan make:agent ArticleEditor
php artisan make:swarm:swarm ContentPipeline
```

Or scaffold a **complete, runnable** swarm from a curated blueprint — the swarm, its agents, and a console command, renamed as your own:

```bash
php artisan make:swarm:blueprint SupportTriage --template=triage
```

See [Native Agent Onboarding](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-agent-onboarding.md) for a no-paid-provider tools-and-streaming tutorial and [Generators](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/generators.md) for the full generator surface. `make:swarm:agent` remains available as the deterministic offline compatibility scaffold.

Swarms live in `App\Ai\Swarms`, implement `BuiltByBerry\LaravelSwarm\Contracts\Swarm`, use the `Runnable` trait, and return their participating Laravel AI agents from `agents()`:

```php
<?php

namespace App\Ai\Swarms;

use App\Ai\Agents\ArticleEditor;
use App\Ai\Agents\ArticlePlanner;
use App\Ai\Agents\ArticleWriter;
use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;

#[Topology(TopologyEnum::Sequential)]
class ContentPipeline implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [
            new ArticlePlanner,
            new ArticleWriter,
            new ArticleEditor,
        ];
    }
}
```

In a sequential swarm, the first agent receives the original task. Each later agent receives the previous agent's output.

## Running a Swarm

> **No class required.** For one agent — or a quick multi-agent composition — you don't need to author a `Swarm` class at all. `Swarm::agent($agent)->prompt($task)` runs a single agent through the **same** governed pipeline (audit, guardrails, capture, telemetry, encrypt-at-rest), and `Swarm::sequential()` / `Swarm::parallel()` / `Swarm::hierarchical()` do the same for inline multi-agent swarms — across the in-process modes (for queued or durable execution, author a `Swarm` class). See the [Cookbook](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/cookbook.md) and [Execution Modes: Single Agent](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/execution-modes.md#single-agent-swarmagent). Reach for a `Swarm` class when the topology is reused, named, or carries class-level attributes.

Use `prompt()` when the caller can wait for the full workflow result:

```php
use App\Ai\Swarms\ContentPipeline;

$response = ContentPipeline::make()->prompt('Draft a launch post about Laravel queues.');

$response->output;
$response->steps;
$response->usage;
$response->artifacts;
$response->metadata;
```

Structured task input is supported:

```php
$response = ContentPipeline::make()->prompt([
    'topic' => 'Laravel queues',
    'audience' => 'intermediate developers',
    'goal' => 'launch post',
]);
```

`run()` remains available as a compatibility alias for `prompt()`.

`SwarmResponse` casts to a string for simple use cases and implements `toArray()` / `JsonSerializable` for JSON responses:

```php
return response()->json($response);
```

`toArray()` intentionally omits the live `RunContext` so an API response does not accidentally re-emit prompt or input data. Read `$response->context` directly when your application needs the in-process context.

## Choosing an Execution Mode

| Method | Returns | Use when |
| --- | --- | --- |
| `prompt()` | `SwarmResponse` | The request can wait for the full result. |
| `run()` | `SwarmResponse` | Existing code still calls the compatibility alias. |
| `queue()` | `QueuedSwarmResponse` | Background execution; optional generated-hierarchy branch/join coordination. |
| `stream()` | `StreamableSwarmResponse` | A supported streaming topology should emit live progress or token events. |
| `broadcast()` / `broadcastNow()` | `StreamableSwarmResponse` | A supported streaming topology should stream and broadcast typed events. |
| `broadcastOnQueue()` | `QueuedSwarmResponse` | A worker should stream and broadcast typed events. |
| `dispatchDurable()` | `DurableSwarmResponse` | The workflow needs checkpointing, recovery, operator controls, or branch jobs. |

**Guardrails** (input, per-step, final output policy checks) run across these modes at fixed orchestration boundaries; see [docs/guardrails.md](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/guardrails.md).

`queue()` and `dispatchDurable()` return dispatch handles with a `runId`. Listen for lifecycle events or inspect persisted history for eventual results.

Every completed step also exposes a bounded native Laravel AI projection:

```php
$native = ContentPipeline::make()->prompt('Draft it.')->steps[0]->nativeResult;
$typed = $native?->structured;
```

It preserves structured data and native identities without serializing raw
provider responses, and persistence still follows capture controls. See
[Native Step Results](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-step-results.md).

`stream()` and the broadcast helpers support sequential, generated hierarchical,
and static hierarchical swarms. Top-level parallel live multiplexing is also
available behind the default-off `SWARM_PARALLEL_STREAMING_ENABLED` flag when
Laravel's `process` concurrency driver is active. Parallel events carry explicit
branch/attempt/sequence identity; their arrival order is deliberately not a
global workflow order. See [streaming topology](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#topology-sequential-parallel-static-hierarchical-and-hierarchical).
For workflow operations feeds across all modes, use lifecycle events and
application-owned broadcasts.

## Queueing a Swarm

Use `queue()` when the workflow should run in the background:

```php
use App\Ai\Swarms\ContentPipeline;

$response = ContentPipeline::make()
    ->queue([
        'topic' => 'Laravel queues',
        'audience' => 'intermediate developers',
    ])
    ->onConnection('redis')
    ->onQueue('ai');

$response->runId;
```

`queue()` and `broadcastOnQueue()` encrypt the queued command with `APP_KEY`.
A valid key is required even with the sync queue in local or test environments.
See [Encrypted queued swarm payloads](UPGRADING.md#encrypted-queued-swarm-payloads).

Queued swarms are re-resolved from Laravel's container on the worker. Keep swarm definitions stateless across the queue boundary, and pass per-run data in the task payload:

```php
// Do this.
ContentPipeline::make()->queue(['draft_id' => $draft->id]);

// Do not rely on runtime constructor state crossing the queue boundary.
(new ContentPipeline($draft->id))->queue('Review the draft');
```

Queued and durable task payloads should use plain data: strings, integers, floats, booleans, null, and arrays containing only those values. Do not pass models, closures, resources, or runtime service objects.

With the shipped conservative defaults, queued and durable swarms require active context capture:

```env
SWARM_CAPTURE_ACTIVE_CONTEXT=true
```

You may still leave input, output, and artifact capture disabled for redacted history.

`queue()` defaults to a single workflow job. Generated hierarchical swarms may opt into database-backed [multi-worker coordination](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/hierarchical-routing.md#queue); static hierarchy retains its in-process queued path. Queued whole-workflow `then()` / `catch()` are [opt-in, experimental terminal callbacks](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/error-handling.md#terminal-workflow-callbacks), default off and enabled with `swarm.callbacks.enabled` when using the database persistence driver. `SwarmCompleted` / `SwarmFailed` lifecycle listeners remain the always-on, guaranteed path. Stream `each()` / `then()` callbacks remain supported.

## Streaming a Swarm

Use `stream()` when a browser, CLI, or custom consumer needs live typed events from a supported streaming topology:

```php
foreach (ContentPipeline::make()->stream(['topic' => 'Laravel queues']) as $event) {
    if ($event->type() === 'swarm_text_delta') {
        // $event->delta
    }
}
```

Return the response directly from a route for Laravel AI-style SSE output:

```php
return ContentPipeline::make()->stream([
    'topic' => 'Laravel queues',
]);
```

Broadcast the same typed stream events through Laravel broadcasting:

```php
use BuiltByBerry\LaravelSwarm\Support\RunContext;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Str;

$runId = (string) Str::uuid();
$channel = new PrivateChannel("tenants.{$tenantId}.swarm.{$runId}");
$context = RunContext::from([
    'input' => 'Draft an article about Laravel queues.',
    'data' => ['topic' => 'Laravel queues'],
], runId: $runId);

// Choose exactly one delivery verb for this run.
ContentPipeline::make()->broadcast($context, $channel);
// ContentPipeline::make()->broadcastNow($context, $channel);
// ContentPipeline::make()->broadcastOnQueue($context, $channel)
//     ->onQueue('ai-streams');
```

Authorize the private channel only when the subscriber belongs to the named
tenant and may inspect that exact run ID. Define the corresponding application
policy in `routes/channels.php`; never reuse one shared channel across tenants
or unrelated runs.

Persisted stream replay is opt in:

```php
$stream = ContentPipeline::make()
    ->stream(['topic' => 'Laravel queues'])
    ->storeForReplay();
```

Replay later with `SwarmHistory::replay($runId)`. See [Streaming](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md) for event schemas, replay behavior, capture, limits, and failure handling.

Vercel AI SDK and AG-UI clients can reuse Laravel AI's native encoders through
the default-off Swarm adapter. The workflow projection supports every live
topology, including enabled process-parallel multiplexing, without inventing a
global branch order. The final-agent projection is sequential-only and buffers
until workflow success; opt in with `swarm.streaming.native_protocols.final_agent_live`
to stream the final step's text (and, with `swarm.streaming.tool_input.enabled`
also on, its tool input) live when no step or output guardrail can still reject
them. See [Vercel and AG-UI protocol projection](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/native-chat-protocols.md)
for examples, identity rules, capture behavior, replay authorization, and exact
approval/error limits.

### Crash-replay resume (v0.12.0)

A streamed run that is abandoned mid-stream — a worker crash, a dropped connection, an early `break` — can be resumed by re-running the same swarm with the **same run id**:

```php
$runId = (string) Str::uuid();

ArticlePipeline::make()->stream(RunContext::from($task, $runId)); // abandoned mid-stream

// Resume on a fresh worker: reuse available snapshots/checkpoints; unfinished work may repeat.
return ArticlePipeline::make()->stream(RunContext::from($task, $runId));
```

On sequential resume, a completed non-final step is skipped **only when its checkpoint was successfully persisted and remains readable**. Checkpoint writes are best-effort; missing/unreadable checkpoints, unfinished steps and the final streamed step permit provider/tool re-execution. FrozenView stabilizes selected memory reads, not provider output bytes or arbitrary external effects. Governed by the memory replay mode (`frozen_view` default; `fresh_execution` opts out) and database persistence. See [Streaming — Crash-Replay Durability](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#crash-replay-durability).

### Tool calls (including MCP tools) (v0.13.0)

Swarm carries `laravel/ai` `ToolCall` / `ToolResult` objects through the stream and the durable snapshot as **opaque passthrough**, so the **MCP client/server tools** added in `laravel/ai` 0.8 flow through with no MCP-specific configuration — including structured (non-scalar) MCP results, preserved intact. A tool value JSON cannot represent degrades to a typed placeholder at the tool boundary rather than crashing the run. See [Streaming — Tool calls (including MCP tools)](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#tool-calls-including-mcp-tools).

### Streaming dynamic swarms & the causal-log substrate (v0.15.0)

`stream()` now streams **dynamic `Hierarchical` swarms** — the coordinator runs synchronously, then its workers stream as the plan is walked. Underneath, the streamed event log is an **append-only causal log**: nothing is mutated or deleted in place, course-corrections are typed *void-edges*, and any shape a reader wants (clean vs. forensic, causal vs. presentation order) is a read-time **fold** via `CausalLogView`. A background compactor graduates sealed history to a cold tier so the hot log stays bounded, and authors can bound their own context with `'type' => 'rollup'` plan nodes and a declarative `#[ContextGrowthPolicy]`.

- **Authors:** [Streaming Substrate Author Guide](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming-substrate-author-guide.md) — dynamic streaming, the causal-log fold, rollup nodes, the context-growth policy.
- **Operators:** [Streaming Substrate Operator Runbook](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/operator-runbook-streaming-substrate.md) — hot/cold tiering, scheduling `swarm:compact`, retention, recovery and quarantine.
- **Driver authors (v0.17.1):** `CausalLogStore` and `ColdArchiveDriver` are now public contracts for a custom persistence backend's read/query seam. See the [Streaming Substrate Driver Guide](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming-substrate-driver-guide.md) for exactly what's pluggable today (hot/cold read stitching, causal-log resolution) and what isn't yet (compaction, `#[DurableStreaming]` per-node streaming).

## Durable Execution

Use `dispatchDurable()` when the workflow is too important or too long-lived for one queue job:

```php
$response = ContentPipeline::make()
    ->dispatchDurable([
        'topic' => 'Laravel queues',
        'audience' => 'intermediate developers',
    ])
    ->onQueue('swarm-durable');

$response->runId;
```

Durable execution requires database-backed swarm persistence and advances the workflow through checkpointed jobs. Sequential durable swarms run one agent per job. Parallel durable swarms and hierarchical parallel groups use independent branch jobs and join before continuing.

Durable responses also expose operator helpers:

```php
$response->inspect();
$response->pause();
$response->resume();
$response->cancel();
$response->signal('approval_received', ['approved' => true], idempotencyKey: 'approval-123');
```

Schedule the relay, recovery, and pruning for durable execution:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('swarm:relay')->everyMinute()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60)));        // required: drains the outbox
Schedule::command('swarm:recover')->everyFiveMinutes()->withoutOverlapping(max(1, (int) ceil(config('swarm.commands.overlap.lease_seconds', 3600) / 60))); // safety net: redispatches stranded runs
Schedule::command('swarm:prune')->daily();         // retention: removes expired persistence rows
```

Both operational commands also own finite atomic leases, so manual and
supervisor invocations are protected too: `swarm:recover` holds one for its
sweep, and `swarm:relay` holds one per outbox lane only while that lane drains a
batch. The default one-hour lease must exceed the worst-case recovery sweep and
relay drain batch. File-cache locks cover one host only; multi-host
deployments require a shared atomic default cache store, or must set
`SWARM_COMMAND_OVERLAP_STORE` when the default is unsuitable. Override the
duration with `SWARM_COMMAND_OVERLAP_LEASE_SECONDS`. See
[Command overlap leases](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#command-overlap-leases).

Instead of the `swarm:relay` schedule entry, you can run the relay as one
long-lived process under a supervisor, in the style of `queue:work`:
`php artisan swarm:relay --daemon`. It polls continuously with an adaptive sleep,
pauses in maintenance mode unless `--force`, and must be restarted on every
deploy. Do not also schedule `swarm:relay` for the same lanes. See
[Daemon relay](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md#daemon-relay).

Start with [Durable Execution](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md), then use the topic guides for [waits and signals](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-waits-and-signals.md), [retries and progress](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-retries-and-progress.md), [child swarms](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-child-swarms.md), and [webhooks](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-webhooks.md).

### Durable per-node streaming (v0.15.0)

A durable run can stream **each node's events into the causal log** as it executes, instead of producing one blocking `prompt()` response per node — so operators get a live, replay-safe signal from a durable run. Opt a swarm in with the `#[DurableStreaming]` attribute (off by default); the decision is pinned onto the run row at start, so a redeploy never changes an in-flight run.

```php
use BuiltByBerry\LaravelSwarm\Attributes\DurableStreaming;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;

#[DurableStreaming]
final class ClaimsReview implements Swarm
{
    use Runnable;

    // agents() …
}
```

It streams on **every durable topology** — sequential, hierarchical, static_hierarchical, and parallel (including fan-out branches) — with each node's attempt voided-and-retried cleanly on crash-resume (the same append-only causal-log fold the live substrate uses). The hierarchical coordinator streams structural events; token-streaming the coordinator is a follow-up. Declaring the attribute on a topology not yet wired for streaming fails loud at dispatch. If the stream table runs hot, turn on [batched writes](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md#batched-causal-log-writes) (`SWARM_DURABLE_STREAM_BATCHING=true`) first. An operator kill-switch (`SWARM_DURABLE_STREAMING_ENABLED=false`) pauses emission fleet-wide without a redeploy, safely mid-run. See [Durable Execution — per-node streaming](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md#durable-per-node-streaming).

### Operator control contract (v0.16.0)

Pause, resume, cancel, signal, and recover durable runs through the stable public **`SwarmOperator`** contract — resolve it from the container to drive runs from an operator console, HTTP controller, or approval workflow, without reaching into package internals:

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmOperator;

$operator = app(SwarmOperator::class);

$result = $operator->pause($runId);
$result->status;         // DurableLifecycleStatus::Paused | ::PauseScheduled
$result->isImmediate();  // false when a mid-step run pauses at its next checkpoint
```

The control verbs return rich result objects (`DurablePauseResult` / `DurableResumeResult` / `DurableCancelResult`, backed by the `DurableLifecycleStatus` enum) that report the **effective** transition — whether the run paused/cancelled immediately or is scheduled to at its next step boundary. The contract is **control-only** (operational reads stay on `SwarmHistory` / `RunHistoryStore`), **authorization-agnostic** (gate the call in your own app), and **fails loud** on an unknown run. The `$response->pause()` / `resume()` / `cancel()` handle methods shown above delegate to it. See [Durable Execution — operator control contract](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md#operator-control-contract).

### Read-only inspection contracts (v0.19.0)

The read-only counterpart to `SwarmOperator`, for companion packages and external readers (a Filament panel, an MCP server, a dashboard) that need to **display** run data. Resolve the contract instead of reaching into the `@internal` cipher or manager:

```php
use BuiltByBerry\LaravelSwarm\Contracts\InspectsDurableRuns;

app(InspectsDurableRuns::class)->inspect($runId); // display-decrypted DurableRunDetail
```

Three seams ship: **`InspectsDurableRuns`** (durable run, branches, child runs, hierarchical node outputs), **`ReadableRunHistoryStore`** (run + step detail and the runs list), and **`ReadableAuditOutbox`** (non-mutating outbox-health reads). Every sealed field is **display-decrypted per row** — it honors `swarm.persistence.decrypt_failure_policy` and degrades an undecryptable field to `null` with an `*_available: false` flag rather than throwing or leaking ciphertext, so one bad row never 500s a page. The operational reads (`RunHistoryStore::find`, `AuditOutbox::drain`, durable resume) are untouched and still fail loud. See [Public Surface — read-only inspection contracts](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/public-surface.md#read-only-inspection-contracts-v0190).

## Memory (v0.9.0+)

Swarm Memory is a first-class, scoped, snapshot-replayable memory subsystem. It gives agents and application code a place to read and write structured values that persist across steps, survive queue boundaries, and can be replayed deterministically from a frozen snapshot on a crash-resume.

```php
use BuiltByBerry\LaravelSwarm\Contracts\SwarmMemory;
use BuiltByBerry\LaravelSwarm\Enums\MemoryScope;

$memory = app(SwarmMemory::class);
$memory->put(MemoryScope::Run, $runId, 'draft_approved', true);
$approved = $memory->get(MemoryScope::Run, $runId, 'draft_approved');
```

`RunContext` writes through to `MemoryScope::Run` automatically via its `ArrayAccess` interface — `$context['key'] = $value` mirrors to memory without any code change.

**Propagation, redaction, and an operator surface (v0.10.0+).** Memory now ships the controls a regulated workload needs:

- **`MemoryPropagationPolicy`** decides which memory entries a worker agent sees at invocation (default: the Run-scoped view, byte-identical to v0.9).
- **`MemoryCapturePolicy`** redacts or drops entries at the write boundary, so PII never reaches a snapshot (default: a no-op).
- **Operator CLI** — `swarm:memory:inspect` (view a run's frozen snapshots), `swarm:memory:dump` (export the full memory + snapshot trail for an audit packet / DSAR), and `swarm:memory:purge` (enforce per-scope retention windows).

See [Swarm Memory](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md) for the full reference: scope hierarchy, store drivers, lifecycle events, propagation and capture policies, snapshot inspection, replay semantics (`frozen_view` vs `fresh_execution`), and the `#[MemoryReplay]` / `#[PropagationPolicy]` attributes; and [Compliance & Audit](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/compliance-audit.md) for the regulated-workload runbook (redaction, retention, audit-packet export). Vector-backed recall ships as the [laravel-swarm-memory-vector](https://github.com/builtbyberry/laravel-swarm-memory-vector) companion package.

**Agent memory tools (v0.11.0+).** Agents can now read and write memory *mid-prompt* as ordinary `laravel/ai` tools — drop the shipped `Recall` and `Remember` tools into any agent's `tools()` array (or expose them via the `HasSwarmMemoryTools` trait). Scope ids resolve from the active run, never the model; reads honour the propagation policy and writes honour the capture policy, so the tools can never surface or persist anything the policies forbid. They are **disabled by default** (`swarm.memory.tools.enabled`) — granting an LLM access to shared memory is an explicit decision. Scaffold custom variants with `php artisan make:memory-tool`. See the [memory recipes](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory-recipes.md) for worked patterns: per-user and tenant-scoped recall, policy-enforced custom tools, recall + redact, and sub-agent memory continuity.

## Topologies

Laravel Swarm supports four topologies.

### Sequential

Agents run in order. Each agent receives the previous agent's output.

```php
#[Topology(TopologyEnum::Sequential)]
class ContentPipeline implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [new Planner, new Writer, new Editor];
    }
}
```

### Parallel

Agents run concurrently and each receives the original task.

Parallel agent classes must be container-resolvable; this was already required
in v0.27, so agents cannot depend on unbound runtime constructor arguments. v0.28
also requires an authored parallel swarm class to be container-resolvable and
each selected slot to be present as a Laravel AI agent in a freshly resolved
swarm's `agents()` result. The same reconstruction rule applies to authored
hierarchical parallel groups. Keep per-run state in `RunContext`, not mutable
swarm or agent instances.

```php
#[Topology(TopologyEnum::Parallel)]
class ResearchSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [new MarketResearcher, new CompetitorResearcher, new SeoResearcher];
    }
}
```

### Hierarchical

The first agent is the coordinator. It returns a Laravel AI structured output route plan. Laravel Swarm validates the plan as a DAG and executes selected worker, parallel, and finish nodes.

```php
#[Topology(TopologyEnum::Hierarchical)]
class SupportRoutingSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [
            new SupportCoordinator,
            new PolicyAgent,
            new DraftAgent,
        ];
    }
}
```

Read [Hierarchical Routing](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/hierarchical-routing.md) for the route plan schema, validation rules, queue behavior, and durable branch coordination.

### Static Hierarchical

The route plan is defined in PHP — no coordinator LLM call runs at runtime. Use it when the graph of agents is always the same and only the content changes.

```php
#[Topology(TopologyEnum::StaticHierarchical)]
class ContentSwarm implements HasRoutePlan, Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [new Researcher, new Writer, new Editor];
    }

    public function plan(): array
    {
        return [
            'start_at' => 'finish',
            'nodes' => [
                'finish' => ['type' => 'finish', 'output' => ''],
            ],
        ];
    }
}
```

Read [Static Hierarchical Topology](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/static-hierarchical-topology.md) for the plan schema, streaming modes, step budgets, and execution mode support.

## Testing

Use `fake()` to intercept swarm execution in application tests:

```php
use App\Ai\Swarms\ContentPipeline;

ContentPipeline::fake(['first response']);

expect((string) ContentPipeline::make()->prompt('Draft an intro'))->toBe('first response');

ContentPipeline::assertPrompted('Draft an intro');
ContentPipeline::assertNeverQueued();
```

Fakes cover prompt, queue, stream, broadcast, and durable dispatch intent:

```php
ContentPipeline::assertQueued(['draft_id' => 42]);
ContentPipeline::assertStreamed('Draft an intro');
ContentPipeline::assertDispatchedDurably(['document_id' => 100]);
```

Use database-backed feature tests when you need to prove durable leases, checkpoints, retries, branch joins, wait release, recovery, or webhook idempotency. `SwarmFake` records intent; it does not execute the durable runtime.

To assert that swarm lifecycle events (started, step, completed, failed, …) fired during a real run, add the `InteractsWithSwarmEvents` trait to your test case and call `assertEventFired()` (v0.15.1+):

```php
use BuiltByBerry\LaravelSwarm\Testing\InteractsWithSwarmEvents;

class ContentPipelineTest extends TestCase
{
    use InteractsWithSwarmEvents;
}

ContentPipeline::make()->run('Draft an intro');
ContentPipeline::assertEventFired(SwarmCompleted::class);
```

See [Testing](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/testing.md) and [Testing Swarms](https://github.com/builtbyberry/laravel-swarm/blob/main/examples/testing-swarms/README.md).

## Configuration

Laravel Swarm stores defaults in `config/swarm.php`.

Settings are grouped by concern:

- **Core** — `swarm.topology`, `swarm.timeout`, `swarm.max_agent_steps`
- **Persistence & history** — `swarm.persistence.*`, `swarm.capture.*`, `swarm.retention.*`, `swarm.history.*`
- **Execution modes** — `swarm.queue.*`, `swarm.durable.*`, `swarm.streaming.*`
- **Memory & context** — `swarm.memory.*`, `swarm.context.*`, `swarm.context_growth.*`, `swarm.compaction.*`
- **Topology plans** — `swarm.hierarchical.*`, `swarm.static_hierarchical.*`
- **Governance & observability** — `swarm.guardrails.*`, `swarm.audit.*`, `swarm.observability.*`, `swarm.artifacts.*`, `swarm.limits.*`

Capture defaults are conservative. Prompts, outputs, automatic step artifacts, and rich active-context snapshots are not persisted unless you opt in. When the global persistence driver or a per-store override uses `database`, `swarm.persistence.encrypt_at_rest` defaults to true and seals designated sensitive string columns with Laravel's encrypter.

Use [Persistence And History](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/persistence-and-history.md), [Maintenance](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md), [Observability: Logging And Tracing](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/observability-logging-tracing.md), and [Audit Evidence Contract](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md) before enabling production capture, audit, or retention policies.

## Production Checklist

- Choose `prompt()`, `queue()`, `stream()`, or `dispatchDurable()` intentionally.
- Use database persistence for durable execution, long-lived history, active-run pruning protection, or operational dashboards.
- Set `SWARM_CAPTURE_ACTIVE_CONTEXT=true` for queued and durable swarms.
- Size queue worker timeouts and queue `retry_after` above the longest expected provider call.
- Schedule `swarm:relay` every minute for durable execution, the audit outbox,
  and terminal workflow callbacks. One schedule covers all three lanes; for
  faster durable steps turn on eager dispatch rather than running it more often.
  Without the relay, durable runs stall after the first step (with eager
  dispatch on, only lost pushes and relay-driven work stall, except on `sync`
  and `deferred`, where every later step and branch does), queued audit failures
  accumulate without retry, and enabled terminal callbacks remain pending.
  Eager dispatch shortens step and branch latency on connections that eagerly
  push them. With `sync`, `deferred`, or a failover path that can reach either
  before a terminal member, relay cadence governs delivery. Queued hierarchical
  join resumes also wait for the relay. Use
  `swarm:relay --type=audit` or `swarm:relay --type=callback` to drain one lane
  during focused recovery. To poll without a framework boot per tick, run
  `swarm:relay --daemon` under a supervisor instead of the schedule entry. See [Durable Execution](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md),
  [Audit Evidence Contract](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md), and
  [Terminal workflow callbacks](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/error-handling.md#terminal-workflow-callbacks).
- Run `php artisan migrate` on database persistence to create `swarm_audit_outbox` — required for the v0.5 default `SWARM_AUDIT_FAILURE_POLICY=queue` (sink failures persist for retry instead of being silently dropped). Cache persistence detects the missing outbox and falls back to log-and-swallow automatically.
- Schedule `swarm:recover` every five minutes for durable execution and coordinated multi-worker hierarchical queueing. Recovery redispatches runs whose workers died between checkpoint and dispatch. See [Maintenance](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/maintenance.md).
- Schedule `swarm:prune` daily for database retention cleanup, or set `SWARM_PREVENT_PRUNE=true` when retention is managed outside the package.
- **Streaming crash-replay (v0.12.0):** `php artisan migrate` creates `swarm_stream_step_checkpoints`, which stores completed non-final sequential step output + usage on a best-effort basis. A successfully persisted, readable checkpoint skips that step's invocation on resume; missing checkpoints and final/unfinished work may repeat effects. It is operational resume state, encrypted at rest by default under the database driver (`swarm.persistence.encrypt_at_rest`), and pruned with the run — early-pruned alongside snapshots by `swarm:memory:purge` (`--keep-snapshots` retains both) and cascade-deleted via the `swarm_run_histories` foreign key as the `swarm:prune` backstop. See [Streaming — Crash-Replay Durability](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/streaming.md#crash-replay-durability).
- **Rotate `APP_KEY` carefully (v0.12.1):** when `encrypt_at_rest` is on, durable operational resume state is sealed with the active `APP_KEY`. Rotating the key without re-keying the stored rows now makes durable resume **fail loud** with a clear `SwarmException` ("…verify APP_KEY…") instead of silently resuming from a wrong/empty prompt — re-point `APP_KEY` to the key that sealed the rows and re-dispatch the affected runs. See [Upgrading to v0.12.1](UPGRADING.md#upgrading-to-v0121).
- Treat operational swarm tables as TTL-based runtime storage, not immutable compliance archives.
- Bind `SwarmAuditSink` for regulated evidence export.
- Bind `SwarmTelemetrySink` for logs, metrics, or tracing correlation.
- Avoid secrets in metadata. Capture redaction does not sanitize arbitrary developer-supplied metadata. Set `SWARM_MAX_METADATA_BYTES` to enforce a hard size cap.
- Build run inspection around `run_id`, lifecycle events, `SwarmHistory`, and durable runtime state.
- Bookmark the [Operator Runbook: Audit Outbox Triage](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/operator-runbook-audit-outbox.md) before going live. It is the 3 a.m. decision tree for dead-letter rows, stale pending rows, and sink outages — and it assumes the reader has not just re-read the reference docs.
- Use `php artisan swarm:trace <run_id>` (v0.7+) to reconstruct a single run's audit chain across run history, the audit outbox, and the bound sink. Read-only, on-demand, with `--json` for monitoring and `--include-payloads` for full envelopes. See [Audit Evidence Contract](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md#reading-the-audit-chain), including the **Security and retention** subsection covering how the command unseals encrypted-at-rest data on output.

### Audit Extension Points

Regulated deployments can replace four audit contracts in the container:

- `ActorResolver` — resolves the human or system actor recorded on each evidence envelope.
- `CapturePolicy` — decides which run fields are captured, redacted, or omitted before evidence is emitted.
- `SinkFailureHandler` — handles `SwarmAuditSink` write failures (log, retry, halt, or escalate).
- `SwarmAuditSigner` — produces the cryptographic signature attached to each envelope for tamper-evident export.

One optional extension contract (v0.7+):

- `ReadableSwarmAuditSink` — extends `SwarmAuditSink` with `forRun(string $runId): iterable<array>` so the sink can participate in `swarm:trace`. Opt-in; the shipped `NoOpSwarmAuditSink` does not implement it and existing custom sinks remain valid.

Two environment knobs control strict-mode behavior:

- `SWARM_AUDIT_ACTOR_REQUIRED=true` — fail closed when no actor can be resolved for a run.
- `SWARM_AUDIT_FAILURE_POLICY=halt` — halt run progression when the audit sink rejects an envelope.

The full `SWARM_AUDIT_FAILURE_POLICY` matrix (since v0.5): `swallow` (drop silently — v0.4 default), `log` (log and continue), `queue` (persist to `swarm_audit_outbox` for retry — v0.5 default), `dead_letter` (persist directly to dead-letter status, no retry), `halt` (fail the run). The audit outbox is monitored by default via `swarm:health` (or `swarm:health --audit` for focused investigation).

Audit-path exception **messages** are redacted to `[redacted]` by default since v0.14.0 (`SWARM_AUDIT_REDACT_EXCEPTION_MESSAGES=true`) unless capture already permits failure free-text; the exception **class/type is always logged**, so failures stay diagnosable.

See [Audit Evidence Contract](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md) for the full reference. When responding to an audit-outbox page, see the [Operator Runbook: Audit Outbox Triage](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/operator-runbook-audit-outbox.md).

## Documentation

For the v0.27.0 adoption, start with the [release evidence and wrap handoff](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-release-evidence.md), then see the [54-row preservation ledger](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-preservation-evidence.md), [persisted-state upgrade evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-upgrade-evidence.md), and [upgrade instructions](UPGRADING.md#upgrading-to-v0270). The [four reviewed companion candidates](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-companion-evidence.md) are merged to their release branches; the [fresh application procedure](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-1-ecosystem-evidence.md) verifies the combined candidate set, while published-install proof remains a separate phase. The [v0.26.0 evidence index](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/ai-0112-release-evidence.md) remains a historical record.

The full documentation site is at **[swarm.builtbyberry.com](https://swarm.builtbyberry.com)** — searchable, versioned, and the recommended starting point.

The same content is mirrored in this repository; the [in-repo documentation index](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/README.md) is the complete, categorized map when working offline. A few common entry points:

- [Choosing an Execution Mode](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/execution-modes.md) — prompt, queue, stream, or durable
- [Durable Execution](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/durable-execution.md) — checkpointing, recovery, and operator controls
- [Swarm Memory](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md) — scoped, snapshot-replayable memory
- [Configuration](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/configuration.md) — every config key
- [Public Surface](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/public-surface.md) — the supported API, events, and read seams
- [Audit Evidence Contract](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/audit-evidence-contract.md) — compliance and auditability

For the full set — topologies, guardrails, the durable subsystems, observability, operator runbooks, and examples — see the [documentation index](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/README.md).

## AI Coding Assistants (Laravel Boost)

Laravel Swarm ships first-party [Laravel Boost](https://laravel.com/docs/boost) AI guidelines **and** an agent skill, so coding agents (Claude Code, Cursor, …) generate correct, governed swarm code in apps that use the package. When a consuming app runs `php artisan boost:install` (or `boost:update --discover`), Boost automatically picks them up:

- **Guidelines** (loaded upfront) instruct the agent on the paved path — `Swarm::agent()`, the inline `Swarm::sequential()/parallel()/hierarchical()` builders, and class-based swarms — and to prefer them over a bare `laravel/ai` agent, which bypasses swarm's governance.
- The **`swarm-development` skill** (loaded on demand) carries the deeper end-to-end authoring patterns: topology and execution-mode choice, governed-by-default guardrails, and testing the audit trail.

## Companion Packages

Laravel Swarm is a small core with a growing family of companion packages —
additive, MIT, and installed only when you need them. Each reads and extends the
core through its public [contracts and events](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/public-surface.md), never by
patching internals. The full ecosystem map, with setup for each, lives on
[swarm.builtbyberry.com](https://swarm.builtbyberry.com).

- **[`laravel-swarm-filament`](https://github.com/builtbyberry/laravel-swarm-filament)** — a read-only Filament panel that turns every run into a topology-aware flow graph, with click-through to per-step inputs, outputs, tokens, timing, and memory.
- **[`laravel-swarm-mcp`](https://github.com/builtbyberry/laravel-swarm-mcp)** — a read-only [Model Context Protocol](https://modelcontextprotocol.io) server that exposes run history, durable-run state, and audit-outbox health as MCP resources, so any MCP client (Claude, Cursor, …) can observe your swarms.
- **[`laravel-swarm-pulse`](https://github.com/builtbyberry/laravel-swarm-pulse)** — [Laravel Pulse](https://laravel.com/docs/pulse) recorders and dashboard cards for swarm runs, steps, memory, and audit-outbox health (see [Pulse](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/pulse.md)).
- **[`laravel-swarm-memory-vector`](https://github.com/builtbyberry/laravel-swarm-memory-vector)** — vector-backed semantic memory recall on top of core [Swarm Memory](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/memory.md).

The Filament panel and the MCP server are two read-only *renderings* of the same
public display seams — a panel for your team, an MCP surface for an AI client —
neither able to mutate a run.

## Local Development

From the package root:

```bash
composer install
composer lint
composer analyse
composer test
```

If you run PHPStan directly, use:

```bash
vendor/bin/phpstan analyse --memory-limit=2G --no-progress
```

`composer format` rewrites files with Pint. Use `composer lint` when you need a non-mutating formatting check.

## License

MIT

### Citation evidence

Completed responses and individual steps preserve provider-supplied citations separately. Sources follow output capture in history, replay, and broadcast; legacy, withheld, and unavailable evidence remain distinguishable. See [citation evidence](https://github.com/builtbyberry/laravel-swarm/blob/main/docs/citations.md) for provenance, ranges, limits, and migration guidance.
