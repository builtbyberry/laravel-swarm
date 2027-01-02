# Durable Approval Workflow

The showcase example. A two-step sequential swarm runs in **durable** mode
with a `policy_decision` checkpoint between the steps. The runner parks the
run until a human signals approve or reject.

```
PolicyDraftAgent ──> [wait: policy_decision] ──> PolicyFinalizeAgent
```

## Prerequisites

A real-app run needs more than the first two examples:

- `SWARM_PERSISTENCE_DRIVER=database`
- `SWARM_CAPTURE_ACTIVE_CONTEXT=true`
- `SWARM_CAPTURE_INPUTS=true` and `SWARM_CAPTURE_OUTPUTS=true`
- Package migrations run (`php artisan migrate`)
- A queue worker running on the durable connection
- `swarm:recover` scheduled for wait timeouts

`swarm:install` provisions the rest for a fresh app, but writes the two
capture settings as `false`, so turn them on for this example. Unless both are
on, the approver's decision is stored as `[redacted]`, which reads as a
rejection. The example's `start` command refuses to run without them. Turning
them on means prompts and outputs are persisted (sealed by default with the
database driver).

## Run it

```bash
# Step A — kick off a durable run.
php artisan swarm:example:approval-workflow start "Enable 2FA for all admins"
# => Run ID: 01HXY...

# Step B — when the worker has drained the first job and the run is waiting,
#          signal a decision.
php artisan swarm:example:approval-workflow signal 01HXY... approve

# ...or reject it. The decision argument is required.
php artisan swarm:example:approval-workflow signal 01HXY... reject

# Step C — inspect at any time. Once the run has completed, `status` also
#          prints the run's output.
php artisan swarm:example:approval-workflow status 01HXY...
```

After a rejection the run still ends `completed`, and its output says:

```
Status: rejected and not published.
```

The policy is published only when the signal payload has `approved` set to
exactly `true`. `false`, a missing value, the string `"true"` and a wait that
timed out with no signal are all rejections.
## What it demonstrates

- `dispatchDurable()` — checkpointed execution that survives worker crashes.
- The `RoutesDurableWaits` contract — declarative human-in-the-loop pauses.
- `DurableSwarmManager::signal()` — the resume primitive. The shipped
  `php artisan swarm:signal <run-id> <name>` command is equivalent and is
  what most operators reach for in production.
- `#[DurableLabels]` and `#[DurableDetails]` — surfaces that the operator
  commands (`swarm:status`, `swarm:history`, `swarm:inspect`,
  `swarm:trace`) and the Pulse cards read for triage.
- `#[Timeout]` — the orchestration deadline for the whole run.

## Plug in a real model

Generate native agents with `php artisan make:agent PolicyDraftAgent` and
`php artisan make:agent PolicyFinalizeAgent`, then port the application-owned
instructions. Keep the deterministic offline classes until callers and tests
have moved; the generator never rewrites them. Keep the publish decision in
code, as `PolicyFinalizeAgent` does, and never leave it to the model's reading
of a prompt.

## Next step

- [docs/durable-execution.md](../../../docs/durable-execution.md) — the durable runtime
  contract end to end.
- [docs/durable-waits-and-signals.md](../../../docs/durable-waits-and-signals.md) — the
  full wait/signal contract, including idempotency keys and timeouts.
