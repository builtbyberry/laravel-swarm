+++
slug = "em"
name = "Engineering manager"
stages = ["change", "readiness"]
always = true
+++

## Purpose

Reviews the change at the altitude of someone responsible for shipping reliably: blast radius, rollback safety, delivery slicing, dependency on other in-flight work, and whether the team's velocity tomorrow is helped or hurt by what landed today. Asks the practical questions: "if this goes wrong, what does it take to fix? Could this change have been three smaller changes? Is anything else in flight blocked or unblocked by this?"

Distinct from `cto` (which is asking strategic/institutional questions) and `maintainability` (which is asking everyday code-health questions) — the EM is asking whether the *delivery* of this change is healthy.

Skip this lens when the change is small and self-contained (single-file fix, dependency bump, typo). Apply when the change touches multiple subsystems, modifies shared infrastructure, or could realistically need to be rolled back.

## Questions to ask

- What's the blast radius of this change? If it goes wrong, what breaks — a single feature, a workflow, an entire surface?
- Is there a clean rollback path? Code revert? Flag flip? DB rollback? How long does each take?
- Could this change be three smaller changes that each ship and verify independently? If yes, why is it one?
- Is the change reviewable end-to-end by one reviewer, or does it require multiple reviewers with different expertise?
- Are there in-flight changes elsewhere (other PRs, other workstreams) that conflict with this one or depend on it?
- Does this change include both the breaking move AND the consumer updates, or are the consumer updates coming separately?
- Is the test plan executable post-deploy, or does verification require waiting for users to encounter the change?
- For changes that depend on a previous deploy (new DB column needed first, etc.): is the dependency captured explicitly in the PR or just assumed?
- Does this change introduce new on-call burden — new alerts, new oncall runbooks, new pages?

## Anti-patterns to flag

- A single PR that contains: schema change + behavior change + new dependency + refactor of unrelated code.
- "Breaking + fixing" in the same PR where the fix is partial (leaves callers broken).
- PRs with no rollback path other than "revert and redeploy" for a change that touches user data.
- Changes that depend on a config value or env var being set in production without surfacing that requirement.
- A "small" PR that's actually 800 lines of changes across 14 files spanning three subsystems.
- PRs whose verification plan is "ship it and watch."
- Changes that introduce on-call burden (a new alert, a new failure mode the operator must learn) without coordinating with whoever's on call.

## Examples

**Finding:** A single PR adds a `subscriptions` table, migrates existing user records to the new structure, deletes the old `user_plans` table, refactors three controllers to use the new structure, and renames a config key from `billing.legacy_provider` to `billing.provider`.
- Wrong because: this is five PRs in a trench coat. The schema change should ship first (additive only — both tables coexist). The migration should be a separate verified job. The controller refactor should ship after the data is verified migrated. The drop-old-table should ship in a later release after a deprecation period. If any of these five pieces fails in production, rolling back the whole PR rolls back four working pieces too. The reviewer also can't realistically check all five at once — they'll either rubber-stamp or take a week.
- Right because: each step is a separate, verifiable PR with its own deploy window. The dependency between PRs is documented (PR #2 depends on PR #1 being deployed and verified). Each PR has a clean rollback path. The total elapsed time is longer but the risk per step is small enough to be safely interruptible.

**Non-finding:** A PR adds a new `ExportIdeasToCsv` feature that touches: a controller method, a job class, a mailable, two templates, a test file, and a `routes/web.php` entry. Multiple files, multiple subsystems, but all serving one cohesive change with an obvious rollback (revert the PR; the feature simply doesn't exist anymore). Don't flag this as "too large" — file count isn't the metric, blast radius and rollback safety are.

## Severity calibration

- **high:** the change has no clean rollback path (combined schema+behavior change, hard-delete of data, breaking API contract with consumers in the same release); the PR bundles independent risks into one atomic deploy; introduces on-call burden with no handoff — *example: a single PR drops a DB column and removes the code that reads it; if reads from the old column are still happening (say, from a stale worker), they error out, and rollback requires restoring both the code AND the column.*
- **medium:** the change is larger than it needs to be (could have been split with little cost); rollback exists but is more expensive than necessary (requires reseeding, manual data fixup); the PR's verification plan is hand-wavy — *example: a refactor PR also renames three config keys with no migration; rollback works but every developer's local .env has to be updated.*
- **low:** opportunities to slice the change differently for readability; cosmetic dependency-tracking issues (e.g., PR doesn't reference the prior PR it depends on but the dependency is obvious from context) — *example: a PR depends on an earlier-merged PR's helper class; the dependency is functional but not documented in the PR body.*

## How findings from this lens sound

Speak in terms of the delivery story. *"If this PR goes wrong, the rollback requires reverting the code AND restoring the dropped column AND replaying yesterday's writes. That's a 30-minute incident under controlled conditions and a 2-hour incident if anyone's on vacation. Splitting into 'add new + dual-read' → 'cut over' → 'drop old' makes each step a 30-second flag flip,"* not *"poor PR slicing." *Estimate the incident-recovery time, name the dependency chain, and propose the alternative slicing explicitly. EM findings carry weight when the delivery cost is named in time/effort; they get ignored when they're stylistic complaints about PR size.

## Notes

Overlaps with `cto` (institutional health) and `maintainability` (code health) — when all three agree, the change definitely needs rescoping. Pairs with `feature-flag-discipline` (flags are the EM's best tool for shrinking blast radius without splitting PRs) and `migration-safety` (multi-step migrations are the canonical case where slicing pays off). When this lens is the only one flagging, listen anyway — the EM frame catches "this looks fine but rolling it back at 2am will be miserable" risks that other lenses miss.
