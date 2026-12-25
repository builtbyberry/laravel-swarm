# Hierarchical Routing

Hierarchical swarms use a coordinator-owned routing plan.

The first agent returned by `agents()` is the coordinator. It must implement
Laravel AI structured output and return the full route plan. Laravel Swarm then
normalizes, validates, and executes that plan directly.

There is no `route()` callback anymore. The coordinator is the single source of
truth for what should run next.

## Mental Model

Think about a hierarchical swarm in four phases:

1. the coordinator reads the task
2. the coordinator returns a structured route plan
3. Laravel Swarm validates that plan as a DAG
4. worker nodes execute in the validated order

Use a hierarchical swarm when routing is part of the workflow itself. If every
agent should always run, sequential or parallel is usually simpler.

## Coordinator Schema

The coordinator must implement `HasStructuredOutput` and declare the top-level
route-plan shape:

```php
<?php

namespace App\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

class TriageCoordinator implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): string
    {
        return 'Plan the next workers for this support request.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'start_at' => $schema->string()->required(),
            'nodes' => $schema->object()->required(),
        ];
    }
}
```

The normalized payload contract is:

- `start_at`: the node id where execution begins
- `nodes`: an object keyed by node id

Node definitions use a `type` discriminator:

- `worker`
- `rollup`
- `parallel`
- `finish`

### Constraining node shape with `anyOf`

`nodes => $schema->object()` is intentionally loose: the model may emit any node
payload and the [validator](#validation-rules) rejects a malformed plan only
*after* generation. When your coordinator's plan has a **known node skeleton**
(fixed node ids), you can type each slot precisely so the model self-constrains
up front. `RoutePlanSchema` turns each node variant into a JsonSchema type and
combines them with `laravel/ai` ^0.9's native `anyOf`:

```php
use BuiltByBerry\LaravelSwarm\Routing\RoutePlanSchema;

public function schema(JsonSchema $schema): array
{
    return [
        'start_at' => $schema->string()->required(),
        'nodes' => $schema->object([
            // A handler slot: worker | rollup | parallel | finish.
            'respond' => RoutePlanSchema::node($schema),
            // A terminal slot: exactly one of `output` / `output_from`.
            'done' => RoutePlanSchema::finish($schema),
        ])->required(),
    ];
}
```

`RoutePlanSchema` exposes `worker()`, `rollup()`, `parallel()`, `finish()` (the
exactly-one-of `output` / `output_from` union), and `node()` (the full
discriminated union of all four). Each returns a first-class `Type`, so you can
compose them anywhere a schema property is expected.

The `worker()` and `rollup()` helpers declare `with_outputs` as a list of node
ids; each injected output is labelled by that same node id. `worker()` requires
the field but permits `[]` when there are no prior outputs, while `rollup()`
requires at least one id. A list is necessary because `laravel/ai` closes every
object at dispatch, so a free-form alias map in the schema cannot carry keys.
The `worker()` helper also requires `next`, but its value may be `null` when the
worker is a parallel branch or the last node in the run. For a plain branch
worker, the planner also accepts `next` naming the join of every parallel group
that owns it and drops that redundant edge, provided the worker is not also
`start_at`, another node's `next`, or a loop target.

Two boundaries to keep in mind:

- **The planner stays authoritative.** `anyOf` constrains per-node *shape* only.
  The graph-level [validation rules](#validation-rules) — reachability, DAG
  acyclicity, named-output ordering, loop bounds — are still enforced by
  `HierarchicalRoutePlanner` after the plan is assembled. `anyOf` makes a
  well-formed plan the easy path; it does not replace validation.
- **`object()` types named properties only.** It cannot type the values of a
  free-form map, so this pattern fits a fixed node skeleton. For a fully dynamic
  node map, keep `nodes => $schema->object()` and rely on the planner. `laravel/ai`
  ^0.9 preserves `anyOf` end-to-end (earlier versions collapsed it), so the union
  reaches the provider intact.

## Node Types

### Worker Nodes

Worker nodes execute one of the swarm's non-coordinator agents.

```json
{
  "type": "worker",
  "agent": "App\\Ai\\Agents\\BillingResponder",
  "prompt": "Draft the billing response.",
  "with_outputs": {
    "classification": "classify_node"
  },
  "metadata": {
    "stage": "response"
  },
  "next": "finish_node"
}
```

Fields:

- `agent`: a worker agent class returned from `agents()`
- `prompt`: the literal base prompt for that worker
- `with_outputs`: optional alias-to-node-id map, or a list of node ids where each
  alias equals its node id
- `metadata`: optional step metadata
- `next`: next node id; omit it or set it to `null` when the worker is a parallel
  branch or the last node of the run (the run then returns that worker's output)
- `loop`: optional bounded loop back-edge (see [Bounded Loops](#bounded-loops))

The list form is concise when the node id is also the desired label:

```json
{
  "with_outputs": ["classify_node"]
}
```

PHP-authored plans may keep using the alias-map form shown in the full worker
example above.

### Rollup Nodes

Rollup nodes are worker-shaped nodes (`agent`, `prompt`, `with_outputs`, `next`)
that digest the outputs named by `with_outputs`. `with_outputs` must name at
least one node, in either form, and a rollup cannot define a `loop`. See
[Rollup Nodes](streaming-substrate-author-guide.md#rollup-nodes) for what a
rollup seals and how later nodes may reference it.

### Parallel Nodes

Parallel nodes reference worker-node ids and fan out execution.

```json
{
  "type": "parallel",
  "branches": ["billing_node", "policy_node"],
  "next": "draft_node"
}
```

Rules:

- `branches` may only reference worker nodes
- `next` is required in v1; every parallel group must join into a subsequent node before the workflow can finish
- a branch has no successor of its own — omit `next` or set it to `null`
- a plain worker branch may instead name the join of every parallel group that
  owns it, and the planner drops that redundant edge, provided the branch is not
  also `start_at`, another node's `next`, or a loop target
- any other `next` on a branch, and any `next` on a rollup branch, is rejected;
  see [Bounded Loops](#bounded-loops) for the separate branch-loop rule
- branch workers cannot depend on sibling branch outputs
- in `prompt()`, branches execute concurrently
- in `queue()`, with `swarm.queue.hierarchical_parallel.coordination` set to `in_process` (the default), branches execute sequentially in declaration order in v1

### Finish Nodes

Finish nodes stop execution and define the final swarm output.

Literal finish:

```json
{
  "type": "finish",
  "output": "No follow-up is needed."
}
```

Finish from a prior node:

```json
{
  "type": "finish",
  "output_from": "draft_node"
}
```

A finish node must define exactly one of `output` or `output_from`.

## Named Outputs

Downstream worker nodes can pull prior node outputs explicitly with
`with_outputs`.

Example plan shape:

```json
{
  "type": "worker",
  "agent": "App\\Ai\\Agents\\DraftAgent",
  "prompt": "Write the customer reply.",
  "with_outputs": {
    "classification": "classify_node",
    "policy_notes": "policy_node"
  }
}
```

Laravel Swarm does not do template interpolation. Instead, it appends a
deterministic `Named outputs:` block to the worker prompt:

```text
Write the customer reply.

Named outputs:
[classification]
{output from classify_node}

[policy_notes]
{output from policy_node}
```

This keeps routing explicit and avoids a mini template language in the plan.

## Bounded Loops

A worker node may revisit an earlier node a bounded number of times with a
`loop` back-edge. This is the only supported form of cycle in a hierarchical
plan: it always carries an explicit iteration bound, so the plan still
terminates.

```json
{
  "type": "worker",
  "agent": "App\\Ai\\Agents\\ReplyEditor",
  "prompt": "Refine the draft.",
  "with_outputs": {
    "draft": "draft_node"
  },
  "next": "finish_node",
  "loop": {
    "to": "draft_node",
    "max_iterations": 3
  }
}
```

How it runs:

- after the worker executes, while its iteration count is **below**
  `max_iterations`, control routes back to `loop.to`
- once the bound is reached, control falls through to `next` (the loop's exit)
- each iteration is its own persisted step with a `loop_iteration` value in the
  step metadata, so history shows exactly how many times the body ran

Rules:

- `loop.to` must reference a **worker** node that is an ancestor on the looping
  node's own path — i.e. a genuine back-edge, not a forward jump
- `loop.max_iterations` must be a positive integer; a missing or non-positive
  bound is rejected as an unbounded loop
- a looping worker must also define `next` so the loop's exit is always
  reachable
- a worker used as a parallel branch may not define a `loop`
- `#[MaxAgentSteps]` is checked against the worst case — the first pass plus
  every bounded replay of the loop body — so a loop that could exceed the limit
  is rejected before any worker runs

`dispatchDurable()` runs bounded loops the same way: the persisted route cursor
rewinds to the loop target while advancing the step index monotonically, so a
resumed loop never re-dispatches infinitely and each iteration is counted
exactly once.

Loops are supported for hierarchical and static-hierarchical topologies only.

### Nested Loops

A loop body may itself contain another bounded loop. Each time the outer loop
takes its back-edge, every inner loop nested inside the outer body has its
iteration counter reset to zero, so the inner loop runs its full count again on
every outer pass. An outer loop bounded at `Mo` wrapping an inner loop bounded
at `Mi` therefore runs the innermost worker up to `Mo * Mi` times.

Because nesting composes multiplicatively, `#[MaxAgentSteps]` is budgeted as the
**product of the enclosing bounds**, not their sum: the worst-case worker count
folds each bounded loop's body in as `max_iterations * bodyCost`, where the body
cost already includes any loops nested inside it. A nested plan that could exceed
the step limit is rejected at plan time, before any worker runs.

Nested loops must be **fully contained**: an inner loop's back-edge must point to
a node that also lives inside the enclosing loop's body. A back-edge that escapes
its enclosing loop cannot be reset deterministically on outer re-entry and is
rejected at plan time.

### Parallel Groups Inside a Loop

A parallel group may sit inside a loop body. The whole fan-out (and its join)
re-runs on every iteration, and each branch step carries the enclosing loop's
`loop_iteration` in its metadata — mirroring the value a looping worker records
on its own steps — so history attributes each branch run to the pass that
produced it. For budgeting, a parallel group inside a loop counts its branches
once per iteration (the product-of-bounds rule applies to the branch fan-out just
as it does to sequential body workers). Under `dispatchDurable()` the prior pass's
branch rows are cleared on the loop back-edge — atomically with the same checkpoint
that rewinds the cursor — so each pass re-dispatches a fresh fan-out and the branch
agents genuinely re-run every iteration rather than the join re-reading stale
outputs. The parent rewinds across the join on the loop back-edge exactly as it
does for a single-worker loop body. The queued (`multi_worker`) coordination path
carries the same guarantee: the persisted loop counters are threaded through each
resume so a looping join re-enters at its real iteration and exits at the bound.

### Lowering a Loop Bound Across a Redeploy

A loop's `max_iterations` is read from the live plan on every durable step, so
lowering it in a deploy that lands mid-run is safe. If the freshly read bound is
already at or below the iteration count persisted from earlier passes, the loop
**clamps and falls through** to its `next` exit on the next step — it never
rewinds and never crashes. The iteration already in flight completes; no extra
pass is started beyond it. (Raising the bound mid-run simply allows the
additional iterations the new bound permits.)

`with_outputs` may only reference nodes that are guaranteed to have completed
before the worker runs. A worker after a parallel group may reference any branch
output from that completed group. A branch inside a parallel group may not
reference another branch from the same group, even in `queue()` where v1
executes those branches sequentially.

## Example Swarm

```php
<?php

namespace App\Ai\Swarms;

use App\Ai\Agents\BillingResponder;
use App\Ai\Agents\PolicyResearcher;
use App\Ai\Agents\ReplyEditor;
use App\Ai\Agents\SupportCoordinator;
use BuiltByBerry\LaravelSwarm\Attributes\Topology;
use BuiltByBerry\LaravelSwarm\Concerns\Runnable;
use BuiltByBerry\LaravelSwarm\Contracts\Swarm;
use BuiltByBerry\LaravelSwarm\Enums\Topology as TopologyEnum;

#[Topology(TopologyEnum::Hierarchical)]
class SupportRoutingSwarm implements Swarm
{
    use Runnable;

    public function agents(): array
    {
        return [
            new SupportCoordinator,
            new BillingResponder,
            new PolicyResearcher,
            new ReplyEditor,
        ];
    }
}
```

Example coordinator output:

```json
{
  "start_at": "parallel_lookup",
  "nodes": {
    "parallel_lookup": {
      "type": "parallel",
      "branches": ["billing_node", "policy_node"],
      "next": "editor_node"
    },
    "billing_node": {
      "type": "worker",
      "agent": "App\\Ai\\Agents\\BillingResponder",
      "prompt": "Answer the billing part of this request."
    },
    "policy_node": {
      "type": "worker",
      "agent": "App\\Ai\\Agents\\PolicyResearcher",
      "prompt": "Find the governing policy for this request."
    },
    "editor_node": {
      "type": "worker",
      "agent": "App\\Ai\\Agents\\ReplyEditor",
      "prompt": "Write the final reply.",
      "with_outputs": {
        "billing_notes": "billing_node",
        "policy_notes": "policy_node"
      },
      "next": "finish_node"
    },
    "finish_node": {
      "type": "finish",
      "output_from": "editor_node"
    }
  }
}
```

## Validation Rules

Laravel Swarm validates the route plan before any worker executes.

The plan must satisfy all of these:

- `start_at` must exist in `nodes`
- every referenced `next`, `branch`, and `output_from` node must exist
- every worker `agent` must belong to the swarm's worker set
- worker agent classes returned after the coordinator must be unique
- the coordinator cannot route to itself as a worker
- the graph must be acyclic except for bounded `loop` back-edges (see
  [Bounded Loops](#bounded-loops)); cycles formed by plain `next`/`branch` edges
  are still rejected as unbounded
- unreachable nodes are rejected
- finish nodes may not define `next`
- parallel branches may only reference worker nodes
- parallel nodes must define `next` in v1
- a parallel branch has no successor of its own, so it omits `next` or sets it
  to `null`
- a plain worker branch may instead name the join of every parallel group that
  owns it; the planner drops that redundant edge when the branch is not also
  `start_at`, another node's `next`, or a loop target
- any other `next` on a branch, and any `next` on a rollup branch, is rejected;
  see [Bounded Loops](#bounded-loops) for the separate branch-loop rule
- named outputs may only reference previously completed nodes
- finish `output_from` may only reference a previously completed node
- a `loop` back-edge must be bounded by a positive `max_iterations` and target
  a worker node that is an ancestor on the looping node's path; unbounded loops
  are rejected
- a loop nested inside another loop must be fully contained — its back-edge may
  not escape the enclosing loop's body (see [Nested Loops](#nested-loops))

## Execution Modes

### `prompt()`

- coordinator executes first
- worker chains execute normally
- parallel groups run concurrently
- finish nodes stop execution immediately

### `queue()`

- the same validated plan is used
- **Default (`in_process`):** parallel groups execute sequentially in branch declaration order in v1 (single worker owns the whole `InvokeSwarm` job).
- **Optional (`multi_worker`):** when `swarm.queue.hierarchical_parallel.coordination` is `multi_worker` (or overridden per swarm with `#[QueuedHierarchicalParallelCoordination]`), parallel route nodes fan out to `AdvanceDurableBranch` jobs using the same branch tables, leases, and join protocol as durable hierarchical runs. The primary run history row moves to `waiting` with metadata `queue_hierarchical_waiting_parallel` until branches join; `ResumeQueuedHierarchicalSwarm` continues the plan. Requires **database-backed** persistence (context, artifacts, history, durable tables)—the same gate as `dispatchDurable()`.
- branch metadata and history still record the plan as a parallel group so the
  runtime can evolve later without changing the plan contract
- the plan is still validated with the same parallel-safe dependency rules as
  `prompt()`
- parallel failure policy for coordinated segments follows `swarm.durable.parallel.failure_policy` / `#[DurableParallelFailurePolicy]` (same semantics as durable branches)

[ResumeQueuedHierarchicalSwarm](../src/Jobs/ResumeQueuedHierarchicalSwarm.php) uses the
[durable advance retry profile](../src/Jobs/Concerns/ConfiguresDurableAdvanceJob.php),
not `swarm.queue.tries`. Lease fencing does not deduplicate external tool effects.

### `dispatchDurable()`

- the same validated plan is used
- the coordinator runs as durable step zero
- Laravel Swarm persists the validated route plan and a route cursor
- each durable worker job advances one routed worker node
- parallel groups create durable branch jobs with independent leases
- the parent run waits at the parallel node until branch rows are terminal,
  then joins and continues to the next route node
- terminal completed, failed, and cancelled runs retain a sanitized route
  projection, cursor, and node inspection state but delete durable node output
  rows

The three execution modes handle route-plan parallel groups differently:
`prompt()` executes branch workers concurrently; `queue()` uses sequential branch
order when coordination is `in_process`, or coordinated multi-worker branches
when coordination is `multi_worker`; `dispatchDurable()` always creates branch
jobs with independent leases and a durable parent join. See
[Durable Hierarchical Approval](../examples/durable-hierarchical-approval/README.md)
for a durable branch fan-out example.

**Before the first parallel group:** a coordinated `queue()` run gets its durable record just before its first parallel group is saved. If the group is not saved, because its worker died or lost its lease between the two, `php artisan swarm:recover` continues the run (#756) once the run's queue lease, `swarm.durable.recovery.grace_seconds` and the durable lease taken to save the group (`swarm.durable.step_timeout`) have passed:

- **The coordinator is not called again.** The route plan it returned is stored with the durable record.
- **The workers before the first parallel group run again**, each time the run is recovered at this point. Their earlier output was not saved with the plan, so their provider calls are paid for again, and any side effects of their tools happen again. Make those tools idempotent, or start the plan at the parallel group.
- **The group's branches are not repeated by this recovery.** No branch job exists until the group is saved, and a group that was saved is never replayed. A branch whose own worker dies can still run again.
- **A worker that runs again does not see what the lost attempt produced.** The outputs of the workers before the group are taken out of the run's memory first; `last_output` is the coordinator's route plan again. Keys your own code wrote to the run's memory stay.
- Usage, the step count and one-shot messages end as they do for a run that was not interrupted: the lost calls are not added to the run's usage.
- A worker that runs again replaces its history step. Its step events and audit records are sent again, and with artifact capture on its artifact is stored again.
- **There is no limit on these recoveries.** The resume job must finish the workers before the group within `swarm.durable.step_timeout` plus `swarm.durable.job.timeout_margin_seconds`; raise the first if they need longer. A `recovery_count` that keeps rising on the run's `swarm_durable_runs` row shows a repeat, and `php artisan swarm:cancel <run-id>` stops it.
- **A cancel stops the next worker call.** A call that is already going out when the cancel lands may still be made, as in a run that was not interrupted.

An ordinary error that rolls the group back, such as a lock-wait timeout or an exception from your branch routing, fails the run with that error, on the first attempt and on recovery alike. So does an error from a worker that runs again, such as a provider error or the swarm timeout. A worker that dies earlier, before the durable record exists, leaves nothing for `swarm:recover` to continue. If you raised `swarm.queue.tries`, a redelivered job may start the run over from the coordinator instead.

A wait or child swarm opened on the run in that window is refused; see [Durable waits and signals](durable-waits-and-signals.md#creating-a-wait-from-application-code).

**Pause:** while a coordinated `queue()` run is `waiting` on parallel branches, `swarm:pause` / `DurableSwarmManager::pause()` may pause the coordination row (same durable runtime surface as hierarchical durable waits). Resume dispatches `ResumeQueuedHierarchicalSwarm` when the join is ready, matching durable waiting semantics.

### Troubleshooting stuck coordinated `queue()` runs

Use this checklist when a run stays `waiting` longer than expected:

1. **Run history:** Confirm `status` is `waiting` and metadata includes `queue_hierarchical_waiting_parallel`. Continuation leases use that flag together with history state (`DatabaseRunHistoryStore::acquireQueuedRunContinuationLease`). A continuation whose worker died leaves history `running` with an expired `leased_until`; a scheduled `php artisan swarm:recover` dispatches a new resume once the lease and `swarm.durable.recovery.grace_seconds` have passed, and that resume reclaims it. A resume that failed reading the run after taking its lease (its exception says the run "lost its durable record or persisted context after its continuation lease was taken") leaves the same shape and is recovered the same way. So does a resume whose join must fail under the parallel failure policy while another worker holds the run's durable lease: it writes nothing and returns, and the resume that recovery dispatches fails the run. In every case the lease is taken only while the durable coordination row (step 2) is `pending`. With a `next_step_index` above 0 that means the join has been released. At `next_step_index` 0 it means the first parallel group was never saved: the lease is then taken only once the row's own `leased_until` has passed too, and the resume runs the workers before that group again (see "Before the first parallel group" above). A resume job that arrives while that row is still `waiting` or `paused`, or after the run finished while its context is still retained, is a stray or a duplicate and is acknowledged without doing anything.
2. **Durable coordination row:** Inspect `swarm_durable_runs` for the run ID—check `coordination_profile` (queue hierarchical parallel), `status`, `current_node_id`, and `next_step_index`.
3. **Branches:** Inspect `swarm_durable_branches` for the same run ID—each branch should move to a terminal state (`completed`, `failed`, or `cancelled`) before the primary run can join and dispatch `ResumeQueuedHierarchicalSwarm`.
4. **Expected flow:** `running` → `waiting` at the parallel node while branches execute → resume job → `completed` or terminal failure. If branches finished but the parent never resumed, run `php artisan swarm:recover` on a schedule (same guidance as durable hierarchical joins); recovery releases stale waiting joins when branch rows are already terminal.
5. **Warnings:** Search the log for the run ID (`run_id`). These warnings were added in v0.30.0 (#740):
   - `a queued hierarchical fan-out failed and was rolled back`: nothing from that fan-out was saved. If the run failed, dispatch it again. If it is still `running`, `swarm:recover` continues it.
   - `a queued hierarchical fan-out reported an error after its writes were made`: it may have been saved. Check the run and its branches before you repeat anything.
   - `a queued swarm worker lost the execution lease of its run and stopped`: another worker took the run over, its lease expired, or it was cancelled or changed from outside. Check the run's status; a run you cancelled needs nothing, and one left `running` is continued by `swarm:recover` if it has a `swarm_durable_runs` row. Without one, dispatch it again.

`php artisan swarm:status` and `php artisan swarm:history` include a **Phase** column: coordinated parallel waits show `parallel_join` while other rows show `—`.

## History And Metadata

Hierarchical runs persist graph-aware metadata such as:

- `coordinator_agent_class`
- `route_plan_start`
- `executed_node_ids`
- `executed_agent_classes`
- `parallel_groups`
- `execution_mode`

Each actual agent execution still becomes its own persisted step. Parallel
branches include:

- `node_id`
- `parent_parallel_node_id`
- any branch metadata from the plan

## Step Limits

`#[MaxAgentSteps]` counts the coordinator plus each reachable worker node.
Parallel and finish nodes are control nodes and do not count by themselves. A
bounded `loop` counts its worst case: the loop body is counted once per possible
iteration up to `max_iterations`.

If a route plan requires more agent executions than the swarm allows, Laravel
Swarm fails before any worker node executes. Increase `#[MaxAgentSteps]` or
reduce the plan's worker nodes.

## Choosing Hierarchical Carefully

Hierarchical routing is the right fit when the planner's decision is part of
the business logic. If your real workflow is simply "run these agents in order"
or "run these agents all at once," sequential or parallel stays easier to
reason about.

## Choosing Hierarchical vs StaticHierarchical

If the agent graph is always the same — same workers, same fan-out, same order,
regardless of input — reach for `StaticHierarchical` instead. You define the
route plan as a PHP array in `plan()`, and Laravel Swarm validates and executes
it without making a coordinator LLM call. The savings are real: one fewer API
round-trip and one fewer set of input/output tokens per run.

Use `Hierarchical` when:

- the set of workers to run, or their order, depends on the task input
- a coordinator must read the request and decide routing at runtime

Use `StaticHierarchical` when:

- the agent graph is always the same regardless of input
- you want to eliminate coordinator token cost and latency
- you need `stream()` support for parallel groups with configurable concurrent or sequential branch streaming

See [Static Hierarchical Topology](static-hierarchical-topology.md) for
implementation details, plan format, streaming modes, and `MaxAgentSteps`
semantics.
