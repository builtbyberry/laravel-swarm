+++
slug = "tests"
name = "QA"
stages = ["change", "readiness"]
always = true
+++

## Purpose

Reviews the change for testability and regression coverage: are new behaviors covered by tests that would fail if the behavior regressed? Are edge cases enumerated? Are assertions specific enough to catch the bugs that would actually happen, or are they so loose that the test passes even when the code is broken? Asks whether the test suite is now a stronger safety net or a weaker one.

Distinct from `pest-coverage` (tech lens, which knows the Pest 4 idioms) — QA is the situational lens that asks "is enough of the right thing being tested," language-agnostic.

Skip this lens when the change is documentation, config without behavior, or a pure dependency bump. Apply when any production code changes (added, modified, or removed), even small changes — small untested changes are how bugs ship.

## Questions to ask

- For new behavior: is there a test that exercises it and would fail if the behavior regressed?
- For changed behavior: is the existing test updated to verify the new behavior, or just deleted because it broke?
- For removed behavior: are tests of the removed behavior deleted (correct) or just commented out (wrong)?
- Are the non-happy paths tested — auth failure, validation failure, external API failure, empty state, race condition?
- Are assertions specific to the actual values that should be returned, or generic (`assertNotNull`, `assertCount(>0)`)?
- For changes touching shared state (DB, cache, queue): are there tests that verify behavior under concurrent or sequential calls?
- Are tests deterministic, or do they rely on timing, ordering, or external services that could flake?
- For new feature flags: are there tests with the flag ON and tests with the flag OFF?
- For changes touching user input: are validation tests covering the boundary cases (empty, too long, wrong type, malicious)?
- Is the test setup honest, or does it stub so much that the test no longer reflects production behavior?

## Anti-patterns to flag

- New methods with no test (especially public methods on services/controllers/actions).
- Tests that assert `not null` or `not empty` instead of the actual expected value.
- Tests that mock the system under test (mocking the class you're testing makes the test test nothing).
- Tests deleted when the underlying code changed, with no replacement test for the new behavior.
- Tests that pass `if (true)` style — assertions that can never fail given the test setup.
- Tests with sleep, timing-dependent ordering, or "if this fails, run it again" comments.
- Test names that describe the test mechanics ("test_it_returns_a_value") instead of the behavior ("test_it_returns_the_user_when_id_matches").
- New feature flag with tests for only one state of the flag.

## Examples

**Finding:** A new `SubmitIdea` action validates that the title is between 5 and 200 characters. The test:
```php
test('submit idea works', function () {
    $response = (new SubmitIdea())->execute(['title' => 'A test idea', 'body' => '...']);
    expect($response)->not->toBeNull();
});
```
- Wrong because: the only assertion is `not null`, which would pass even if the action returned a 500 error object. The validation boundaries (4 chars too short, 201 chars too long, empty, missing field) are entirely untested. If a future refactor lets a 1-character title through, the test still passes. If a future refactor breaks the success case and returns an error response, the test still passes. The test gives the illusion of coverage with none of the safety.
- Right because: the test asserts the actual returned shape (`expect($response->idea->title)->toBe('A test idea')`), AND there are companion tests for the boundary cases (`it('rejects titles under 5 chars')`, `it('rejects titles over 200 chars')`, `it('rejects empty title')`) that assert specific validation messages. The validation rule is locked in by tests; future refactors that break it fail loudly.

**Non-finding:** A new `Throughput::recordHit()` helper that increments a counter has a test that calls it 5 times and asserts the counter is 5. The test looks "trivial" but is exactly right — it tests the single behavior of the helper at the boundary that matters. Don't flag this as "test that's too simple" — simple behavior gets a simple test; the test is appropriately scoped.

## Severity calibration

- **high:** new behavior with no test at all in a load-bearing path (controller, public service method, billing/auth/data integrity code); tests that pass even when the behavior is broken (assertion-free, mock-the-system-under-test, untriggerable failure paths); deleted tests not replaced after a behavior change — *example: a new `ProcessRefund` action has no tests at all; the next refactor breaks refunds silently because nothing catches it.*
- **medium:** happy path tested but non-happy paths missing in a path where they matter; assertions weaker than they should be (asserting "exists" when the test should assert "exists AND equals X"); flag-gated code with only one flag state tested — *example: the happy path for "send digest email" is tested but there's no test for "external SMTP fails" even though the code has a fallback path.*
- **low:** assertions could be sharper but aren't wrong; test names could be more behavioral; minor missing boundary cases on validation rules that are well-covered elsewhere — *example: a new validation rule for "phone number format" has tests for valid/invalid US numbers but not international.*

## How findings from this lens sound

Name what the missing or weak test allows to slip through. *"The test for SubmitIdea asserts only `not null`, which would pass even if the action returns a 500 error object. A future refactor that breaks the success case but still returns *something* will be merged green and discovered by users,"* not *"weak assertions." *Specify the regression that the strong version would catch. When a test is genuinely fine for what it tests, say so and downgrade — calling for more tests on a simple helper is how this lens annoys reviewers. QA findings are credible when the regression scenario is named and the fix is concrete.

## Notes

Defers to `pest-coverage` for stack-specific Pest 4 idioms (datasets, browser tests, RefreshDatabase, mocking patterns). Pairs with `reliability` — reliability findings often have a "and there's no test for this failure mode" attached. Pairs with `maintainability` — tests are part of the codebase's health; weak tests are a maintainability cost paid later. For changes that touch authentication, billing, or data integrity, this lens should weight findings higher than average — those are paths where regressions have outsized consequences.
