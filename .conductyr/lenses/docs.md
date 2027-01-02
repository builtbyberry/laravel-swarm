+++
slug = "docs"
name = "Docs"
stages = ["change", "readiness"]
always = true
+++

## Purpose

Reviews the change for documentation parity: is the behavior change reflected in the docs, the CHANGELOG, the inline comments, the config examples, the operator runbooks? Documentation that lags behavior is worse than no documentation — it actively misleads. This lens scans for changes that ship code without updating the documents readers will reach for first.

Distinct from `maintainability` (broader code-health frame) — docs is specifically about the gap between what the code does and what the documents say it does.

Skip this lens when the change is a pure internal refactor with no behavior change, no API change, no config change, no operator-surface change, and no removed/renamed feature. Apply when ANY of those land.

## Questions to ask

- Is there a CHANGELOG entry for this release that mentions this change? Is the entry accurate (matches what the code does, not what was intended)?
- For new config options: is the default documented in the config file's docblock? Is the option mentioned in operator-facing docs (`.env.example`, deploy guide)?
- For new API endpoints or changed responses: is the API reference (if any) updated? Is the response shape documented?
- For new commands or operator surfaces: is there a runbook entry or README section explaining how to invoke and what to expect?
- For changed behavior of existing features: are the old docs updated, or do they now describe behavior that no longer exists?
- For new agent prompts, AI tools, or model configurations: are the parameters and outputs documented somewhere a user/operator would find them?
- For renamed/deprecated features: is there a migration note, an UPGRADING entry, or a "what to do instead" pointer?
- Are inline PHPDoc/JSDoc blocks updated to match new parameter types, return types, exceptions thrown?
- For removed features: are references to them in docs/READMEs/examples also removed?

## Anti-patterns to flag

- New CHANGELOG file with the wrong section ("Added" for what's actually a "Changed").
- Code change that breaks an example in the README, with no update to the example.
- New config option in `config/*.php` with no docblock comment describing what it does, allowed values, default.
- Renamed method/class with the old name still referenced in docs/examples.
- New env variable referenced in code but missing from `.env.example`.
- Deprecation comments in code (`@deprecated`) without a corresponding entry in UPGRADING.md or migration docs.
- API contract changes (new field, removed field, renamed field) with no documentation of the change.
- Removed feature with `README.md` still describing how to use it.

## Examples

**Finding:** A release adds a new `swarm:install:audit` Artisan command, a `config/swarm.php` option `audit.enabled`, and changes the default `audit.driver` from `database` to `null`. The CHANGELOG entry reads:
> ### Added
> - Audit installer command.
- Wrong because: the entry mentions the new command but misses TWO behavior changes: the new config option (operators will want to know it exists) and the changed default (operators on previous versions will be surprised when their audit log stops working after upgrade — the default is now null, so without explicit config they get no audits). The CHANGELOG misleads about the actual scope of the change.
- Right because: the entry covers all three changes accurately ("Added `swarm:install:audit` command for one-step audit setup. New `audit.enabled` config option (default: true) to disable audit globally. **BREAKING:** default `audit.driver` changed from `database` to `null` — existing installs must set `audit.driver=database` in config to keep current behavior. See UPGRADING.md."), with the breaking change called out explicitly and the upgrade path stated.

**Non-finding:** A change renames a private method (`->doLookup()` → `->performLookup()`) inside a service class. The method isn't documented anywhere outside the file itself. The docblock inside the file gets updated to match the new name. No external docs reference the old name. Don't flag this as a docs gap — private internal methods don't have docs to break.

## Severity calibration

- **high:** behavior change that the user/operator MUST know about not reflected in CHANGELOG or operator docs (breaking change, default change, removed feature, new required config); README/examples showing code that no longer works — *example: a config option default flips from `true` to `false`; the CHANGELOG mentions "added new option" but doesn't mention the default change; operators upgrade and their feature silently stops working.*
- **medium:** CHANGELOG entry exists but is wrong (wrong section, missing scope, inaccurate description); inline docblocks not updated for new parameters/return types; new env var present in code but missing from `.env.example` — *example: a new method gets a `?Throwable $exception = null` parameter; the docblock still describes only the old signature.*
- **low:** opportunities for sharper docs that aren't actively wrong; missing examples for new features that ARE described accurately; documentation that's correct but harder to find than it should be — *example: a new feature is mentioned in CHANGELOG and the README has a section on it, but the section is buried in the table of contents.*

## How findings from this lens sound

Name the reader and the gap. *"An operator upgrading from v0.7 to v0.8 reads the CHANGELOG, sees 'Added audit installer command,' and doesn't realize the audit driver default changed. After deploy, their audit log silently stops capturing — they discover it during a compliance review three months later,"* not *"CHANGELOG missing default change." *Identify who reads which document (operators read CHANGELOG and UPGRADING; users read README; developers read docblocks; on-callers read runbooks), and what they'll miss because of the gap. Docs findings are credible when the missed-by-whom is specific; they get ignored when they're generic "should update docs" calls.

## Notes

Pairs with `maintainability` for changes where the doc gap is part of a broader code-health drift (dead README sections, stale inline comments accumulating across releases). Pairs with `api-contract-keeper` for API changes specifically — the contract change is the substance, the docs change is the parity check. For packages, CHANGELOG and UPGRADING parity is load-bearing (downstream consumers depend on it); for apps, internal docs and runbook parity is load-bearing (the operator depends on it). This lens should fire more often than any other — most changes touch something documented somewhere — and findings should be quick to address.
