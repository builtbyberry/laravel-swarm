+++
slug = "systems-integrator"
name = "Systems integrator"
stages = ["change", "readiness"]
always = true
+++

## Purpose

Reviews the change for migration/config/deployment compatibility: will this change deploy cleanly across the realistic range of consumer environments (different Laravel versions, different queue drivers, different databases, different deploy tools)? Asks whether the assumed environment matches the actual environment, especially for packages and for app changes that depend on infrastructure being a specific shape.

Distinct from `migration-safety` (which is specifically about schema-change safety) — this lens is about the broader "does this slot into the world it ships into" question.

Skip this lens when the change is purely internal logic with no env, no config, no migration, no queue, no deploy concern. Apply when the change touches `.env`, `config/*.php`, `composer.json`, migrations, queue dispatch, scheduled commands, or any code path that varies by environment.

## Questions to ask

- For new env variables: are they documented in `.env.example`? Surfaced in the deploy provider's UI? Required vs optional made explicit?
- For new config options: do they have sensible defaults so consumers don't have to set them, or are they required-to-be-set with no default?
- For new queue dispatches: do they assume a specific queue driver (Redis-only, SQS-only) that a consumer might not have?
- For new scheduled commands: are they registered idempotently — running the scheduler twice doesn't double-fire?
- For new external service dependencies (Stripe, AWS, OpenAI): is the dependency optional (gracefully degrades if not configured) or required (the app breaks without it)? Either is fine; clarity is the issue.
- For new database features (JSONB, pgvector, full-text search): does the code path assume Postgres-specific behavior in a way that breaks on MySQL/SQLite consumers? (Mostly a package concern.)
- For new file storage usage: does the code assume local disk, or does it use the storage abstraction (works on S3, local, etc.)?
- For deploy assumptions: does the change assume zero-downtime deploy, or does it work with simple replace-the-binary deploys too?
- For changes adding background work: is the worker process documented? Does the consumer know they need `php artisan queue:work` running?

## Anti-patterns to flag

- New env variables referenced in code but absent from `.env.example` (consumers can't tell what to set).
- Config options with no defaults that the app reads on every request (consumers who don't set the value hit a runtime null).
- Queue dispatches that assume a specific driver (`Redis::pipeline(...)` inside a job's handle).
- Database queries using Postgres-only syntax (`->whereJsonContains` against a JSONB column) in package code that ships to MySQL consumers.
- File operations using `file_put_contents(storage_path(...))` instead of `Storage::put(...)` — breaks on S3 storage.
- Scheduled commands defined as `$schedule->command(...)->hourly()` with side effects but no `withoutOverlapping()` or `onOneServer()`.
- New features that silently require a new queue worker or scheduled task without documentation.

## Examples

**Finding:** A new feature dispatches a job that uses `Redis::pipeline()` inside `handle()` to batch state updates:
```php
public function handle(): void
{
    Redis::pipeline(function ($pipe) {
        foreach ($this->items as $item) {
            $pipe->hset("item:{$item->id}", 'status', 'processed');
        }
    });
}
```
- Wrong because: the code assumes the consumer is using Redis as both their queue and their cache/state store. A consumer on database queues + Redis cache works fine. A consumer on SQS + database cache breaks — there's no `Redis::pipeline()` available because Redis isn't configured. The code reads "Laravel" but is actually "Laravel + Redis," and the assumption isn't surfaced.
- Right because: either the code uses Laravel's storage abstraction (`Cache::tags()->putMany()` with appropriate fallback) OR the package's documentation makes the Redis dependency explicit AND the ServiceProvider validates Redis availability at boot time with a clear error message.

**Non-finding:** A new app-side feature uses `Cache::remember('foo', 60, fn () => ...)`. The cache driver isn't specified in the code; whatever the consumer has configured works. Don't flag this as "assumes a cache" — the storage abstraction handles the variance. Systems-integrator findings are about *broken* assumptions, not the existence of any assumption.

## Severity calibration

- **high:** changes that break entirely on environments the project supports (Postgres-only code in a multi-DB package; Redis pipeline in a code path that needs to work on SQS); new required env vars without `.env.example` updates that cause deploy failures — *example: the package adds a `SWARM_BACKEND_URL` env var, reads it in a service constructor with no default, and ships; consumers' next deploy fails with `Undefined env variable: SWARM_BACKEND_URL`.*
- **medium:** changes that work but assume the optimal environment (Redis-specific optimizations in code that should fall back gracefully); new scheduled tasks without overlap protection on multi-server deploys; storage operations bypassing the abstraction — *example: a new `BackupExports` scheduled command writes to `storage_path()` directly instead of `Storage::disk()`; works on single-server but breaks on multi-instance Laravel Cloud deploys.*
- **low:** opportunities to widen environment compatibility (a query that uses Postgres-friendly syntax could be written more portably); documentation gaps that don't actively break anything — *example: a new feature works on all supported DBs but the query plan is much better on Postgres; the README doesn't mention this.*

## How findings from this lens sound

Name the specific environment that breaks. *"A consumer on Laravel Cloud with multiple application instances has the scheduler running on all of them. The new `BackupExports` task has no `onOneServer()` guard, so every instance runs the backup simultaneously, racing to write to the same S3 path and producing partially-corrupted exports,"* not *"missing scheduler guard." *Identify the consumer environment (single-server vs multi-server, Redis vs SQS, Postgres vs MySQL, Laravel Cloud vs Forge vs Docker) and the failure mode in that environment. Systems-integrator findings are credible when the broken environment is named and plausible.

## Notes

Pairs with `migration-safety` (a specific subclass of integration safety focused on DB migrations) and `laravel-cloud-deploy` (which knows Laravel Cloud's specific environment assumptions and constraints). For packages, this lens is load-bearing — package authors can't see consumer environments, so the lens is the only thing protecting consumers from environment-specific assumptions baked into the code.
