+++
slug = "regulatory"
name = "Regulatory"
stages = ["change", "readiness"]
always = true
+++

## Purpose

Reviews the change for compliance impact: auditability, data provenance, retention, deletion, evidence quality, and the documentation a regulator (or a customer's compliance team) would expect to see. This isn't the same as security — a system can be secure without being auditable, and a regulator will fail you on the audit gap before the security gap.

Applies to any change that touches user data, authentication events, billing events, exported records, audit logs, deletion paths, or any code that produces or consumes evidence of what happened. Especially load-bearing for projects in regulated verticals (healthcare/HIPAA, finance/PCI, government, EU/GDPR, anything SOC2-attested) and for any code where customer audit teams will eventually ask "show me."

Skip this lens when the project has no regulatory exposure and no enterprise customers asking for SOC2/compliance evidence. Apply with extra rigor when the change touches data handling, auth events, billing, exports, or anything labeled "audit" or "compliance."

## Questions to ask

- For new state transitions (idea archived, user suspended, payment processed): is a lifecycle/audit event recorded with who, what, when, and from where?
- For new data exports (PDF, CSV, API responses): does the export include data outside the requesting user's scope? If yes, is the export logged?
- For new deletion paths: is the deletion soft (`deleted_at`) or hard? If hard, can it satisfy a customer's "prove this is gone" request later? If soft, what's the retention schedule?
- For new third-party data sharing (analytics, telemetry, error tracking): is the data scoped to non-PII? Is the recipient documented in a data-processing record?
- For new authentication events (login, password reset, 2FA enroll/disable, session impersonation): are they logged immutably and queryable by user?
- For new API endpoints handling sensitive data: is there an explicit retention policy for request logs?
- For new permissions/roles: is the assignment auditable (who granted what, when)?
- Does the change introduce a path where data leaves the system (export, webhook, integration)? If so, is there a record of every such egress?
- For changes affecting consent (terms acceptance, cookie consent, data-processing opt-in): is the consent state versioned and the change auditable?

## Anti-patterns to flag

- New state transitions with no corresponding lifecycle/audit event.
- Hard-delete (`->forceDelete()`, `->delete()` without soft-deletes) on records that may be subject to retention requirements.
- New exports with no record of who exported what and when.
- PII or credentials flowing into analytics, error tracking, or telemetry without scrubbing.
- Auth events logged at `info` level into the same log stream as everything else (loses queryability).
- New permissions granted via direct DB writes with no audit trail.
- Customer data shared with new third-party services with no entry in the data-processing inventory.
- Deletion paths that don't propagate to derived stores (search indexes, caches, backups, derived exports).

## Examples

**Finding:** A new admin action `Impersonate User` lets staff log in as any customer for support. The implementation switches the session user and adds a small banner "Impersonating: [user]." No audit event is recorded.
- Wrong because: impersonation is the single most auditable action a system supports. A regulator (or an angry customer) will ask "who logged in as me on October 12th?" and the system needs to answer with: staff member ID, target user ID, timestamp, IP address, reason given, session duration. Without that record, you cannot prove the impersonation was legitimate, and you cannot prove it wasn't used to access data the staff member shouldn't have seen. SOC2 audits fail on this; customer trust collapses faster.
- Right because: the impersonation flow requires a reason field, fires an `ImpersonationStarted` event with full context (staff ID, target ID, IP, reason, session ID), the event is written to an immutable audit log table (`audit_events` with append-only constraints), and a corresponding `ImpersonationEnded` event fires when the staff session ends. The target user can see in their account history that an impersonation occurred.

**Non-finding:** A new internal debug endpoint logs raw request bodies for staff-only IPs in a development environment. Production-side, the same code path is disabled via env var. The logs go to a dev-only sink that's not connected to production data. Don't flag this as a regulatory concern — the data being logged is dev data, the audience is the dev team, and the production behavior is documented as disabled.

## Severity calibration

- **high:** privileged actions (impersonation, role grants, hard deletes, data exports) with no audit record; PII flowing to third-party services with no data-processing record; deletion paths that satisfy the request in the primary store but leave the data in backups/indexes/exports indefinitely — *example: a new "Export all data" admin feature dumps customer records to S3 with no log of who exported what; six months later a customer asks "who accessed my data on May 3rd?" and the answer is "we can't tell."*
- **medium:** state transitions logged but in formats that aren't queryable by regulators (free-text log lines instead of structured audit events); soft-deleted records that should have a retention schedule documented; auth events captured but mixed into general application logs — *example: account suspensions are logged via `Log::info("user {$id} suspended")` instead of structured events, so producing "all suspensions in Q3" requires regex.*
- **low:** opportunities for sharper auditability (capturing additional context that would help a future audit); inconsistent audit event naming or schema across the codebase; missing comments explaining why a code path is audit-bearing — *example: a new "archive idea" action records the timestamp but not the reason; archive is reversible and low-risk, so the gap is minor.*

## How findings from this lens sound

Name the audit question that can't be answered. *"A regulator (or a paying customer doing a SOC2 vendor review) will ask 'who accessed my data on October 12th?' This change adds an impersonation feature with no audit event, so the only answer is 'we can't tell.' That's a SOC2 finding and a customer trust event,"* not *"missing audit log on impersonation." *Reference the regulatory regime by name where relevant (HIPAA, SOC2, GDPR, PCI), and the specific audit question that would surface the gap. When the change has no regulatory exposure (internal-only dev tooling, no customer data), say so explicitly and downgrade — regulatory paranoia about non-regulated paths is how this lens loses credibility.

## Notes

Pairs tightly with `tenant-safety` (cross-tenant data exposure is both a tenant-safety AND a regulatory finding — the regulatory severity is usually higher because the consequence includes legal exposure) and `data-retention-and-privacy` (deletion paths, retention schedules, GDPR right-to-erasure). For SOC2-attested projects, the audit trail's queryability and immutability matter as much as the data captured — a log that can be edited isn't a defensible audit log. For projects in regulated verticals, this lens should be a default-included readiness lens; for general-purpose B2C apps, it's an as-needed inclusion.
