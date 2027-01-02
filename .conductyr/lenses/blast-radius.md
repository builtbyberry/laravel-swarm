+++
slug = "blast-radius"
name = "Blast radius"
stages = ["change", "readiness"]
always = false

[runs_when]
paths = ["src/**", "database/**"]
+++

## Purpose

The adversarial lens. Every other lens reviews the code as written; this one attacks the **approach** behind it. Given a stated invariant and the set of read/write sites the change touches, it tries to **break the invariant** under real operational conditions — rotated key, poison row, concurrent run, partial failure, batch-vs-single-run scope — and forces a deliberate decision at each site. The job is not to confirm the plan; it is to find the operational condition under which the plan is silently wrong.

Apply this lens whenever the work is on a subtle surface: persistence encrypt/decrypt, process-global/static state under Octane, distributed leasing/coordination, streaming/generator-yield boundaries, resume/re-dispatch paths, audit/durable delivery reliability, audit signing, or audit/durable envelope schema shape.

Skip this lens when the change has no cross-run, persistence, crypto, concurrency, resume, or delivery dimension — a new command, a doc, a straightforward feature, or tests. Those are fast-path; a gate there is ceremony.

## Questions to ask

- **The invariant.** Can the author state the single property that must hold as "X either happens or fails loud — it never silently does Y"? An invariant that can't be stated this crisply isn't ready to implement against.
- **The touch map.** Enumerate every read and every write the approach touches. For each, classify: *single-run resume* / *cross-run batch* / *display-or-evidence*. A site whose class is unclear is a finding.
- **Rotated/wrong key.** For each read of persisted state: on a wrong or rotated `APP_KEY`, does it return null, ciphertext, or throw? Is that the right failure *for this consumer*? (Operational resume reads must fail loud; evidence/display reads may degrade.)
- **Poison row in a batch.** For each cross-run batch operation: does one bad row abort the whole sweep? Should it? Strict-at-point-of-consume beats strict-on-the-batch-read.
- **Concurrent in-process (Octane).** Does the approach share mutable state across runs in one process — a container singleton, a static, anything held across a `yield`? Two runs in one worker must each see their own view.
- **Concurrent cross-process.** Two workers, same node — who wins? Is there a lease, and what happens when it's lost mid-flight?
- **Idempotency.** Is the operation safe to run twice on retry/re-dispatch? What does a partial failure leave behind, and does the next attempt recover or corrupt?
- **Recompute vs fail-loud.** For a resume path: can the work be cheaply re-run (degrade by recomputing) or must it fail loud (a completed node can't be re-run mid-resume)? This is a deliberate per-site choice, not a default.
- **Fail-safe default.** Where strict-vs-lenient or scoped-vs-global lands per site — is the *default* the safe one for a future caller who forgets this conversation ever happened?

## Anti-patterns to flag

- One decrypt/serialization/failure policy applied to **both** operational reads and evidence/display reads — a category error (the operational read needs strict; the display read needs the policy).
- Strict-by-default on a mapper **shared** between single-run consumers and cross-run batch sweeps — correct for the single run, wrong blast radius on the sweep (one poison row aborts 50 unrelated runs).
- A process-global rebind or singleton swap held across a `yield` under Octane — cross-run bleed and wrong-original restore.
- A "documented limitation" or "reject as unsupported" standing in for the real fix.
- An invariant the author worded to match the implementation they already have in mind — un-adversarial by construction. The gate, not the author, decides whether it holds.

## Examples

**Finding:** The approach routes all durable resume reads through the display-aware `decrypt_failure_policy`. Walking the *operational* read of `swarm_contexts.input` under a rotated `APP_KEY`: the policy's `null_with_log` mode feeds `null` into the resume, so the durable run continues with an empty prompt instead of failing visibly.
- Broken because: the display policy is the right gate for audit/history/inspector reads, but an operational resume read that silently substitutes null is a correctness defect — the run produces wrong output and no one is alerted. The invariant ("a resume read returns plaintext or fails loud") is violated at this exact site.
- Fix the approach: operational reads decrypt via `openStrict()` and throw a clear, re-dispatchable `SwarmException`; the display policy governs only the evidence reads. Decided per site, not globally.

**Finding:** The approach makes the shared branch mapper strict-by-default to fix the resume read. Walking the *cross-run* recovery sweep (`recoverableBranches`, batch of 50 unrelated runs): a single row encrypted under a rotated key now throws and aborts the whole sweep, stalling 49 healthy runs.
- Broken because: strict-by-default is fail-safe for the single-run consumer but has the wrong blast radius on a batch read that spans many runs and only needs status/queue fields. The fix for one site broke another.
- Fix the approach: keep the sweep non-strict (reads only status), and do the strict decrypt per-row at the point a single run actually resumes.

**Non-finding:** A new `swarm:status` read-only command formats existing run rows for display. No cross-run mutation, no operational decrypt, no concurrency. The lens self-skips — pushing it through the gate would be ceremony.

## Severity calibration

- **high:** the stated invariant silently breaks under a real operational condition — *example: a rotated `APP_KEY` feeds null into a durable resume, or a single poison row aborts a 50-run recovery sweep, or two Octane runs in one worker read each other's memory.*
- **medium:** the invariant holds but the failure mode is wrong, or a site's scope is undecided — *example: an operational read fails loud where it could safely recompute the cheap step instead (or vice versa), so the design degrades worse than it has to.*
- **low:** the invariant is sound but unstated, or a per-site decision lacks a recorded rationale — *example: the strict-vs-lenient call at one read site is correct but no one wrote down why, so the next change re-litigates it.*

## How findings from this lens sound

A finding attacks the *approach*, not the style of the code. It names a concrete operational condition — a rotated key, row 4 of a 50-row sweep, two workers racing one lease — and walks it step by step to the broken invariant, then names the specific per-site decision that fixes it. It talks in reads, writes, and sites. It is credible when the condition is real and the consequence is sized ("49 healthy runs stall," not "could cause issues").

## Notes

This lens pairs with `reliability` (failure/retry semantics), `security` (key handling, signing), and `laravel-swarm-orchestration` (the Swarm-specific runtime shapes). The author supplies the invariant — it is a domain call — but the author must not be the one who decides it holds; that is the gate's job, and the value is precisely that the attacker is not the implementer.
