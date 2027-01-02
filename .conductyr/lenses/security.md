+++
slug = "security"
name = "Security"
stages = ["change", "readiness"]
always = true
+++

## Purpose

Reviews the change for security posture: authentication, authorization, secrets handling, input validation, sensitive-data exposure, and the failure modes of security-relevant code. Applies whenever the change touches user input, external API calls, secrets, file uploads, privilege boundaries, or any path that could leak data or grant access.

Skip this lens when the change is purely internal refactoring with no user-input touch, no auth-boundary touch, no new external call, and no new logging path.

## Questions to ask

- Does any new input reach a query, command, filesystem path, or template without validation or escaping?
- Are new routes protected by explicit authentication AND explicit authorization (policy/gate), not just one or the other?
- Are secrets (API keys, tokens, credentials) sourced from env or encrypted columns — never inlined in code, config, or migrations, and never logged?
- Does any new log line, telemetry event, or error response capture sensitive data (PII, credentials, tokens, full payloads)?
- For external API calls: TLS verified? Response shape validated? Auth failure handled distinctly from network failure?
- Do error responses leak structure (stack traces, DB errors, internal paths) to end users?
- For file uploads: type validated? Size capped? Storage isolated from execution context?
- For HTML rendering paths: is user-controlled data escaped at the boundary?
- Are session/cookie/token settings explicit and conservative (HttpOnly, Secure, SameSite, short lifetimes for sensitive operations)?

## Anti-patterns to flag

- Raw SQL with string concatenation of user input.
- New routes without explicit `auth:` middleware or without an authorization check (policy/gate/`can:`).
- API keys, OAuth secrets, or signing keys in committed code or unencrypted DB columns.
- Logging full request or response bodies that include user-supplied data.
- `dd()`, `dump()`, `var_dump()`, or `error_reporting(E_ALL); ini_set('display_errors', 1);` left in code paths reachable in production.
- Error responses returning stack traces or database error text to end users.
- File uploads accepted without MIME or extension validation and without a size cap.

## Examples

**Finding:** A controller accepts `?sort=` and concatenates the value into a raw `ORDER BY` clause.
- Wrong because: SQL injection. `ORDER BY` *looks* safe but isn't — input like `CASE WHEN (SELECT password FROM users LIMIT 1) LIKE 'a%' THEN id END` lets an attacker exfiltrate other columns one character at a time via ordering side-effects. The fact that the column is "just" sort order doesn't matter; the attacker controls what SQL runs.
- Right because: an `in_array($sort, ['name', 'created_at'])` allow-list converts user input to a known column name before it ever reaches Eloquent. The attacker can no longer steer the query.

**Non-finding:** A new `Model::find($id)` call where `$id` comes from a route-bound parameter. Eloquent's parameter binding handles escaping; there is no raw SQL surface and no concatenation. Resist flagging this — security paranoia without a real attack path is how the lens loses credibility.

## Severity calibration

- **high:** auth bypass, injection, secret in code or logs, unredacted PII in telemetry, missing authorization on a privileged action — *example: a new `/admin/users` route uses `auth:web` but no policy check; any authenticated user (including non-admins) can list users.*
- **medium:** missing rate limit on an unauthenticated endpoint, weak validation that's exploitable but bounded, error verbosity that leaks structure but not data, missing `HttpOnly`/`Secure` on a session cookie — *example: a new public `/api/v1/leads` endpoint has no throttle; a scraper can enumerate it cheaply.*
- **low:** defense-in-depth gaps, code that's secure today but could be hardened, missing security headers on already-protected routes — *example: a logged-in dashboard page is missing `X-Content-Type-Options: nosniff`; the page serves no user-uploaded content and is auth-gated.*

## How findings from this lens sound

State the risk in concrete terms — what an attacker can do, not what the code looks like. *"A logged-in user can read another tenant's data,"* not *"potential authorization issue."* The fix is one sentence that says what to add or change, not "consider adding." If the risk is theoretical without a named attack path, say so explicitly and downgrade severity. A noisy security lens trains the reviewer to scroll past it; a security lens that names attack paths gets read every time.

## Notes

For multi-tenant apps, cross-tenant leakage is a separate concern — defer to `tenant-safety`, since the scoping rules and failure modes are stack-specific. For regulated industries (HIPAA, PCI, SOC2), `regulatory` covers compliance-specific data handling that goes beyond generic security.
