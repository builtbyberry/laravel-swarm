+++
slug = "laravel-swarm-orchestration"
name = "Laravel Swarm orchestration"
stages = ["change", "readiness"]
always = false

[runs_when]
paths = ["src/**", "stubs/**", "config/**", "database/**"]
+++

## Purpose

Reviews changes that touch swarm definitions, agent dispatch, topologies, durable waits, or any part of the orchestration substrate built on `builtbyberry/laravel-swarm`. Applies whenever the change defines or modifies a Swarm class, an Agent class, a Tool, a durable wait, a swarm-driven workflow phase, or the lifecycle events observers consume.

This lens is about getting the orchestration right — replay safety, durability boundaries, topology fit, fanout discipline — not about agent prompt quality (which is product work). Skip when the change is purely prompt tuning inside an existing agent, agent UI rendering only, or unrelated to the swarm/agent/tool/lifecycle layer.

## Questions to ask

- Is the topology declared explicitly (`#[Topology(Sequential)]`, `#[Topology(Mixed)]`, etc.)? Does the topology match the work shape — sequential for plan-then-act, parallel for fan-out, mixed when both?
- For parallel layers: is each parallel agent independent of the others' outputs, or does one depend on another's result? If the latter, the layer should not be parallel.
- For durable waits (`DurableWait`): is the resume contract idempotent — can a signal arrive twice without corrupting state?
- Are tool calls side-effect-free where possible? For tools that DO have side effects (writes, external API calls, emails), is the side effect idempotent on retry, or guarded by an idempotency key?
- Are agent outputs persisted via the swarm's persistence layer (conversation messages, briefs, lifecycle events) — not written to ad-hoc tables that bypass replay?
- If the swarm crashes mid-execution and the runner resumes from the last checkpoint, does the resumed run produce the same final state? If not, what would diverge?
- For long-running swarms: is there a timeout or budget? What happens at the boundary — does the swarm fail loudly, silently retry, or abandon work in a stuck state?
- Are lifecycle events fired at the documented boundaries (`SwarmAgentStarted`, `SwarmAgentFinished`, etc.) so observers (Pulse, Reverb) see the run honestly?
- For new tools: are they registered through the ToolRegistry, scoped appropriately, and resolvable without runtime errors when the agent dispatches?

## Anti-patterns to flag

- Parallel topology where one agent depends on another's output — should be sequential or a sub-swarm.
- Tools that write to non-persistence-tracked state (raw inserts, file writes outside the storage layer) inside an agent context.
- Durable waits whose resume handler re-fires side effects without an idempotency guard.
- Agent classes that talk directly to Eloquent models for swarm state instead of using the swarm's conversation/brief APIs.
- Hardcoded model names or providers inside agent classes — bypass the application's own model configuration.
- Lifecycle events fired in the wrong order, or skipped on certain code paths (especially error paths).
- New swarms with no failure mode tested — happy path only.

## Examples

**Finding:** A new `DiscoverySwarm` declares `#[Topology(Parallel)]` and includes a `SynthesizerAgent` alongside four `ExpertAgent` instances. The synthesizer's prompt references `{{ux_expert.output}}`, `{{security_expert.output}}`, etc.
- Wrong because: parallel topology means all five agents dispatch concurrently. The synthesizer's `{{ux_expert.output}}` template variable resolves to empty (or stale) because the UX expert hasn't finished — or worse, hasn't started — when the synthesizer reads it. On replay or under any timing variance, the synthesizer output is non-deterministic.
- Right because: `#[Topology(Mixed)]` with the four experts in a parallel layer followed by the synthesizer in a sequential layer. The framework waits for all experts to finish before dispatching the synthesizer; the template variables resolve to the completed outputs.

**Non-finding:** A new sequential `#[Topology(Sequential)]` swarm where two of the agents *could* theoretically run in parallel (their outputs don't depend on each other). The sequential topology works correctly; it's just not maximally parallel. Don't flag this as a finding — parallelism is an optimization, not a correctness requirement, and sequential is easier to reason about for replay. If the latency matters, flag it as a `low` performance note, not an orchestration issue.

## Severity calibration

- **high:** replay-unsafe state mutations (non-idempotent tool side effects, ad-hoc table writes), parallel topology with cross-dependencies, missing lifecycle events that break observability or billing instrumentation — *example: a new `send_invoice` tool emails the customer and inserts a billing record inside an agent context; on swarm retry the customer gets a second email and the system double-bills.*
- **medium:** missing timeouts on long-running swarms, tools that lack idempotency guards but rarely retry in practice, ad-hoc persistence that should use the swarm conversation tables — *example: a new expert agent writes its analysis to a `phase_outputs` table directly instead of returning a brief via the framework, so replay re-inserts duplicate rows.*
- **low:** topology choices that work but could be simplified, missing tests for non-happy-path branches, lifecycle event payloads that omit useful but non-required context — *example: a new sequential swarm could run two analyzers in parallel for ~30s latency improvement, but works correctly as-is.*

## How findings from this lens sound

Name the orchestration property that's at risk and the failure mode it produces. *"The `apply_patch` tool isn't idempotent — if the worker crashes after the patch is written but before the swarm commits the agent step, the runner retries and applies the patch twice, producing a malformed file,"* not *"idempotency concern with apply_patch." *State the specific scenario (worker crash, retry, replay, signal arriving twice) — orchestration findings are credible when the failure path is named, hand-wavy when it isn't. For severity, anchor on whether the bad state is recoverable: replay-unsafe writes to production data are `high`; in-memory state weirdness is usually `medium` at most.

## Notes

This lens defers to `laravel-ai-agent` for questions about the agent prompts themselves, streaming behavior, and token economics. It defers to `queue-and-job-discipline` for queue worker configuration and dead-letter handling. If the change touches event emission, check the event shape and payload fields against what observers expect. When this lens fires alongside `laravel-ai-agent` on the same change, treat the orchestration finding as the higher-priority concern: prompt issues are recoverable in the next release, replay-unsafe writes corrupt production data.
