+++
slug = "laravel-package-maintainer"
name = "Laravel package maintainer"
stages = ["change", "readiness"]
always = true
+++

## Purpose

Reviews the change for fit with Laravel-package conventions specifically: ServiceProvider registration, config publishing, migration publishing, command registration, package boot-time discipline, and upgrade safety for consumer apps. A change that looks correct in isolation can break every consumer's `php artisan migrate` or `composer update` if the package's contract isn't honored.

Distinct from `laravel-conventions` (which is about Laravel-app idioms inside the package code) — this lens is about the *contract a package presents to its consumers*.

Skip this lens when the project isn't a distributable Laravel package, or when the change is purely internal (no public class, no published asset, no service-provider touch, no migration, no command, no facade).

## Questions to ask

- For new published assets (config, views, migrations): is the publish tag added to ServiceProvider's `boot()`? Is the existing tag still functional?
- For changes to `config/<package>.php`: is the change additive (new key with default) or breaking (renamed/removed key)? Breaking changes need an upgrade note.
- For new migrations: are they idempotent if a consumer publishes and runs them after a previous version's migrations already ran?
- For new commands: are they registered via the `commands()` method on the ServiceProvider? Do they have a consistent prefix matching the package's existing commands?
- For changes to public classes/interfaces: would a consumer who extends or implements your class need to change their code? If yes, this is breaking — even if the IDE doesn't catch it.
- For removed public methods, classes, or facades: is there a deprecation cycle (mark deprecated, ship, remove next release)?
- For service container bindings: are new bindings registered in `register()` (deferred-safe) and side-effects in `boot()`? Is the deferred-provider flag honored?
- For PHPDoc-typed contracts: does the change update inline contracts that consumers' IDEs and static analysers rely on?
- For composer.json changes: are version constraints widened thoughtfully (allowing consumer compatibility) without being so wide they let in incompatible versions?

## Anti-patterns to flag

- New side effects in `register()` instead of `boot()` (breaks deferred provider loading).
- Migrations that assume a clean schema and fail when the consumer's DB has prior versions of the package's tables.
- Removed or renamed config keys with no deprecation path.
- New required constructor arguments on public classes (any consumer instantiating directly is now broken).
- Facade changes that alter return types or method signatures (silent breakages for consumers).
- New env variables referenced in the package's config with no documentation in the package README.
- Composer constraint changes that are silently incompatible with the previously-supported Laravel range.
- Commands added without the package's consistent prefix (e.g., `swarm:install:audit` is consistent; `audit-install` would be inconsistent).

## Examples

**Finding:** A new version of the package adds a constructor argument to its public `SwarmRunner` class:
```php
public function __construct(
    public readonly AgentRegistry $agents,
    public readonly DurableStateStore $state,
    public readonly TelemetryEmitter $telemetry,  // new!
) {}
```
- Wrong because: any consumer that previously did `new SwarmRunner($agents, $state)` is now broken — the third argument is required, with no default. If `TelemetryEmitter` is auto-resolvable from the container, container-injected consumers might keep working, but `new` instantiation breaks. The change is a breaking API change that doesn't look like one (just adding a parameter "feels" additive).
- Right because: the new argument has a default (`TelemetryEmitter $telemetry = null` and a null-coalescing fallback inside, OR a sensible default-constructed instance), AND the change is documented as a new optional argument in CHANGELOG. For the next major release, the default can be removed and the argument made required, with an UPGRADING entry explaining the swap.

**Non-finding:** A change adds a new public method `SwarmRunner::pauseAll(): void`. Consumers that don't call `pauseAll()` are unaffected; consumers that DO call it gain new functionality. This is purely additive and doesn't break any existing usage. Don't flag this as a public API change worth gating — additive method additions are exactly what minor versions are for.

## Severity calibration

- **high:** any change that breaks consumers without a deprecation cycle (renamed config key, removed public method, new required constructor argument, changed return type on a public method); migrations that fail or corrupt state on consumer DBs that have prior versions installed; package boot-time changes that move work into `register()` and break deferred providers — *example: the `audit.driver` config key is renamed to `audit.engine` in a minor release; every consumer's audit feature silently stops working on upgrade.*
- **medium:** publish tags renamed without backward compatibility (existing consumers' `php artisan vendor:publish --tag=old-tag` no longer works); new env vars referenced in package code with no README mention; composer constraint changes that drop Laravel versions without an UPGRADING entry — *example: the package bumps its Laravel requirement from `^11.0|^12.0` to `^13.0` in a minor release, dropping support for v11 consumers without notice.*
- **low:** opportunities to widen container bindings for testability; missing deferred-provider flag on a provider that could be deferred; package-internal naming inconsistencies that don't affect consumers — *example: a new command follows the package's prefix but has a slightly different verb-noun shape than siblings.*

## How findings from this lens sound

Speak from the consumer's upgrade experience. *"A consumer that upgrades from v0.7 to v0.8 runs `composer update` and `php artisan migrate`. The migration assumes `swarm_audit_outbox` doesn't exist yet; the consumer's previous v0.7 install created that table; the migration fails with 'table already exists' and the deploy aborts,"* not *"migration may not be idempotent." *Walk through the consumer's actual commands and what breaks. Reference the SemVer expectation explicitly when the change is breaking (`this is a breaking change per SemVer; needs to be in a major or behind a deprecation cycle`). Package-maintainer findings carry weight because the consequence is "every consumer's deploy breaks at once."

## Notes

Pairs tightly with `semver-guardian` (which determines whether the version bump is appropriate for the changes) and `api-contract-keeper` (which knows the package's public contract). For Laravel-specific contracts (ServiceProvider lifecycle, facade behavior, container bindings, migration publishing), this lens carries the framework-specific knowledge. Defers to `laravel-conventions` for general Laravel-app idioms inside the package's own code (e.g., the package's controllers, jobs, services if any). For changes that touch BOTH the package's public contract AND its internal code, both lenses fire.
