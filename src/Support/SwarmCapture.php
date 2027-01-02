<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

use BuiltByBerry\LaravelSwarm\Audit\CaptureDecision;
use BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy;
use BuiltByBerry\LaravelSwarm\Exceptions\RequiredChildSwarmFailedException;
use BuiltByBerry\LaravelSwarm\Exceptions\SwarmException;
use BuiltByBerry\LaravelSwarm\Responses\CitationEvidence;
use BuiltByBerry\LaravelSwarm\Responses\NativeStepResult;
use BuiltByBerry\LaravelSwarm\Responses\ProviderToolData;
use BuiltByBerry\LaravelSwarm\Responses\SwarmArtifact;
use BuiltByBerry\LaravelSwarm\Responses\SwarmResponse;
use BuiltByBerry\LaravelSwarm\Responses\SwarmStep;
use BuiltByBerry\LaravelSwarm\Streaming\ProviderToolDataLimits;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Throwable;

/**
 * Adapter over the bound CapturePolicy.
 *
 * SwarmCapture is the single chokepoint that turns a CapturePolicy decision
 * into a captured payload shape for the *evidence* surfaces — run history,
 * lifecycle/stream events, and audit envelopes. Custom policies bound in the
 * container affect every emit site without touching call sites. The default
 * BooleanCapturePolicy reads the swarm.capture.* booleans and only ever returns
 * Full / Redact, so apps using those booleans see no behavior change.
 *
 * Capture governs evidence, not operational state: the active-context store
 * (swarm_contexts) is the only persisted source of the top-level input for
 * durable resume, so it always retains the true input and is NOT shaped here.
 *
 * Per-field decision shapes:
 *
 *  - Full   — value as-is.
 *  - Redact — scalar values become {@see self::REDACTED}; structure/keys
 *             preserved.
 *  - Skip   — the field is omitted entirely: absent from persisted/emitted
 *             arrays and null on the evidence DB columns that allow it
 *             (run-history step input/output, top-level run output, the
 *             error `message`). Use the Skip-aware apply and persisted-array
 *             helpers to obtain that shape; the `capturesX()` predicates stay
 *             `=== Full` so the execution/storage gates they drive are
 *             unchanged.
 *
 * @internal
 */
class SwarmCapture
{
    public const REDACTED = '[redacted]';

    protected NativeStepResultProjector $nativeResults;

    public function __construct(
        protected ConfigRepository $config,
        protected CapturePolicy $policy,
        ?NativeStepResultProjector $nativeResults = null,
    ) {
        $this->nativeResults = $nativeResults ?? new NativeStepResultProjector($config);
    }

    /**
     * Whether streams carry the tool input laravel/ai v1.4.2+ reports while a model
     * writes a tool call's arguments (swarm.streaming.tool_input.enabled, opt-in).
     * Off, those events are skipped: nothing is streamed, stored or broadcast.
     */
    public function streamsToolInput(): bool
    {
        return (bool) $this->config->get('swarm.streaming.tool_input.enabled', false);
    }

    // ------------------------------------------------------------------
    // Per-category decisions
    // ------------------------------------------------------------------

    public function inputsDecision(?RunContext $context = null): CaptureDecision
    {
        return $this->policy->inputs($context, $context?->actor());
    }

    public function outputsDecision(?RunContext $context = null): CaptureDecision
    {
        return $this->policy->outputs($context, $context?->actor());
    }

    /**
     * Failure capture is a function of inputs + outputs: Full only when both
     * are Full, Skip as soon as either category is Skip, otherwise Redact.
     */
    public function failuresDecision(?RunContext $context = null): CaptureDecision
    {
        $inputs = $this->inputsDecision($context);
        $outputs = $this->outputsDecision($context);

        if ($inputs === CaptureDecision::Full && $outputs === CaptureDecision::Full) {
            return CaptureDecision::Full;
        }

        if ($inputs === CaptureDecision::Skip || $outputs === CaptureDecision::Skip) {
            return CaptureDecision::Skip;
        }

        return CaptureDecision::Redact;
    }

    // ------------------------------------------------------------------
    // Scalar helpers
    // ------------------------------------------------------------------

    /**
     * Redact-or-keep helper retained for call sites that require a non-null
     * string (e.g. the live in-memory {@see SwarmStep} / {@see SwarmResponse}
     * surface). Skip collapses to {@see self::REDACTED} here; use
     * {@see applyInput()} where omission is required.
     */
    public function input(string $input): string
    {
        return $this->capturesInputs() ? $input : self::REDACTED;
    }

    public function output(string $output): string
    {
        return $this->capturesOutputs() ? $output : self::REDACTED;
    }

    /**
     * Skip-aware input helper for persisted/emitted payloads: Full → value,
     * Redact → REDACTED, Skip → null (caller omits the field).
     */
    public function applyInput(string $input, ?RunContext $context = null): ?string
    {
        return $this->applyScalar($input, $this->inputsDecision($context));
    }

    public function applyOutput(string $output, ?RunContext $context = null): ?string
    {
        return $this->applyScalar($output, $this->outputsDecision($context));
    }

    public function failureMessage(Throwable $exception): string
    {
        return $this->capturesFailures() ? $exception->getMessage() : self::REDACTED;
    }

    /**
     * Gate an exception's free-text message before it is embedded in an audit
     * payload or log context on a sink-failure / signing path.
     *
     * Provider, driver, and tool exceptions can carry prompt fragments or PII
     * in their messages, so the raw text must flow through the same capture
     * authority as every other sensitive failure free-text. The message passes
     * through only when the operator has explicitly opted out
     * (`swarm.audit.redact_exception_messages` = false) or capture already
     * permits failure free-text ({@see capturesFailures()}); otherwise it
     * collapses to {@see self::REDACTED}. The exception *class* is never gated
     * here — callers always preserve it alongside the message.
     */
    public function auditExceptionMessage(Throwable $exception): string
    {
        if (! $this->redactsAuditExceptions()) {
            return $exception->getMessage();
        }

        return self::REDACTED;
    }

    /**
     * Whether an exception's message is withheld from audit logs and reports
     * right now: the same rule {@see auditExceptionMessage()} applies.
     */
    public function redactsAuditExceptions(): bool
    {
        $redact = filter_var(
            $this->config->get('swarm.audit.redact_exception_messages', true),
            FILTER_VALIDATE_BOOLEAN,
        );

        return $redact && ! $this->capturesFailures();
    }

    /**
     * Skip-aware failure message: Full → message, Redact → REDACTED, Skip →
     * null so the caller omits the `error.message` key while keeping `class`.
     */
    public function applyFailureMessage(Throwable $exception, ?RunContext $context = null): ?string
    {
        return $this->applyScalar($exception->getMessage(), $this->failuresDecision($context));
    }

    public function failureException(Throwable $exception): Throwable
    {
        return $this->capturesFailures() ? $exception : new SwarmException(self::REDACTED);
    }

    /**
     * Build a persisted/structured failure payload. Full/Redact keep a
     * `message`; Skip omits it (keeping `class` and any provided extras such
     * as `timed_out`). Use for JSON `failure` columns and durable detail
     * structures so Skip stays consistent with the error-message contract.
     *
     * A failure caused by a required child swarm also names that child, whatever the policy.
     *
     * @param  array{timed_out?: bool}  $extra
     * @return array{message?: string, class: class-string<Throwable>, timed_out?: bool, child_run_id?: string, child_swarm_class?: string}
     */
    public function failureArray(Throwable $exception, array $extra = [], ?RunContext $context = null): array
    {
        if ($exception instanceof RequiredChildSwarmFailedException) {
            $extra += $exception->failureFields();
        }

        $message = $this->applyFailureMessage($exception, $context);

        if ($message === null) {
            return ['class' => $exception::class] + $extra;
        }

        return ['message' => $message, 'class' => $exception::class] + $extra;
    }

    /**
     * @param  array<int, SwarmArtifact>  $artifacts
     * @return array<int, SwarmArtifact>
     */
    public function artifacts(array $artifacts): array
    {
        return $this->capturesArtifacts() ? $artifacts : [];
    }

    // ------------------------------------------------------------------
    // Composite live objects (in-memory + Full/Redact persistence)
    // ------------------------------------------------------------------

    public function context(RunContext $context): RunContext
    {
        if ($this->capturesInputs() && $this->capturesOutputs() && $this->capturesArtifacts()) {
            return $context;
        }

        $data = $context->data;

        if (! $this->capturesInputs()) {
            $data = ['input' => self::REDACTED];
        }

        if (! $this->capturesOutputs()) {
            foreach (['last_output', 'hierarchical_node_outputs', 'durable_hierarchical_cursor'] as $key) {
                if (array_key_exists($key, $data)) {
                    $data[$key] = self::REDACTED;
                }
            }
        }

        return new RunContext(
            runId: $context->runId,
            input: $this->input($context->input),
            data: $data,
            metadata: $context->metadata,
            artifacts: $this->artifacts($context->artifacts),
            nativeInputReference: $context->nativeInputReference(),
        );
    }

    public function activeContext(RunContext $context): RunContext
    {
        if ($this->capturesActiveContext()) {
            return $context;
        }

        return new RunContext(
            runId: $context->runId,
            input: self::REDACTED,
            data: ['input' => self::REDACTED],
            metadata: $context->metadata,
            artifacts: [],
            nativeInputReference: $context->nativeInputReference(),
        );
    }

    public function terminalContext(RunContext $context): RunContext
    {
        if (! $this->capturesActiveContext()) {
            return $this->activeContext($context);
        }

        return $this->context($context);
    }

    /** @param array<array-key, mixed> $data */
    public function providerToolData(array $data, RunContext $context, ProviderToolDataLimits $limits, int &$stepBytes): ProviderToolData
    {
        // Unknown provider keys can themselves contain sensitive data. Withhold
        // the whole structure before inspecting it under either privacy policy.
        return match ($this->outputsDecision($context)) {
            CaptureDecision::Full => $limits->capture($data, $stepBytes),
            CaptureDecision::Redact => ProviderToolData::withheld('redacted'),
            CaptureDecision::Skip => ProviderToolData::withheld('omitted'),
        };
    }

    public function citationEvidence(CitationEvidence $evidence, ?RunContext $context = null): CitationEvidence
    {
        return match ($this->outputsDecision($context)) {
            CaptureDecision::Full => $evidence,
            CaptureDecision::Redact => $evidence->status === CitationEvidence::OMITTED
                ? $evidence : new CitationEvidence([], CitationEvidence::REDACTED),
            CaptureDecision::Skip => new CitationEvidence([], CitationEvidence::OMITTED),
        };
    }

    public function nativeResult(?NativeStepResult $result, ?RunContext $context = null): ?NativeStepResult
    {
        return $result === null ? null : $this->nativeResults->capture($result, $this->outputsDecision($context));
    }

    public function nativeResultForStreamEvent(?NativeStepResult $result, ?RunContext $context = null): ?NativeStepResult
    {
        $captured = $this->nativeResult($result, $context);

        return $captured === null ? null : $this->nativeResults->forStreamEvent($captured);
    }

    /** @param array<string, mixed> $payload */
    public function nativeResultFromPersistedArray(array $payload): NativeStepResult
    {
        return $this->nativeResults->fromPersistedArray($payload);
    }

    public function response(SwarmResponse $response): SwarmResponse
    {
        if ($this->capturesInputs() && $this->capturesOutputs() && $this->capturesArtifacts() && $this->outputsDecision($response->context) === CaptureDecision::Full) {
            return $response;
        }

        return new SwarmResponse(
            output: $this->output($response->output),
            steps: array_map(fn (SwarmStep $step): SwarmStep => $this->step($step, $response->context), $response->steps),
            usage: $response->usage,
            context: $response->context !== null ? $this->context($response->context) : null,
            artifacts: $this->artifacts($response->artifacts),
            metadata: $response->metadata,
            citationEvidence: $this->citationEvidence($response->citationEvidence, $response->context),
        );
    }

    public function step(SwarmStep $step, ?RunContext $context = null): SwarmStep
    {
        if ($this->capturesInputs() && $this->capturesOutputs() && $this->capturesArtifacts() && $this->outputsDecision($context) === CaptureDecision::Full) {
            return $step;
        }

        return new SwarmStep(
            agentClass: $step->agentClass,
            input: $this->input($step->input),
            output: $this->output($step->output),
            artifacts: $this->artifacts($step->artifacts),
            metadata: $step->metadata,
            citationEvidence: $this->citationEvidence($step->citationEvidence, $context),
            nativeResult: $this->nativeResult($step->nativeResult, $context),
        );
    }

    // ------------------------------------------------------------------
    // Skip-aware persisted-array helpers
    // ------------------------------------------------------------------

    /**
     * Serialize a step for persistence with Skip omitting input/output keys.
     * Full keeps the value, Redact replaces scalars with REDACTED. Decoupled
     * from {@see SwarmStep::toArray()} so persistence does not depend on the
     * step always carrying `input` / `output` keys.
     *
     * @return array<string, mixed>
     */
    public function stepToPersistedArray(SwarmStep $step, ?RunContext $context = null): array
    {
        $array = $step->toArray();
        unset($array['citations'], $array['citation_status'], $array['citation_reasons']);
        $array += $this->citationEvidence($step->citationEvidence, $context)->toArray();
        unset($array['native_result']);
        $capturedNativeResult = $this->nativeResult($step->nativeResult, $context);
        if ($capturedNativeResult !== null) {
            $array['native_result_status'] = $capturedNativeResult->status;
            if ($capturedNativeResult->status !== NativeStepResult::OMITTED) {
                $array['native_result'] = $capturedNativeResult->toArray();
            }
        }

        $this->applyScalarKey($array, 'input', $step->input, $this->inputsDecision($context));
        $this->applyScalarKey($array, 'output', $step->output, $this->outputsDecision($context));

        $array['artifacts'] = array_map(
            static fn (SwarmArtifact $artifact): array => $artifact->toArray(),
            $this->artifacts($step->artifacts),
        );

        return $array;
    }

    /**
     * Strip Skip-omitted keys from a serialized run-history context payload.
     * Operates on the array produced from a {@see context()} result so the
     * boolean Redact path is untouched (no Skip decision means no key removal).
     *
     * @param  array<string, mixed>  $contextArray
     * @return array<string, mixed>
     */
    public function omitSkippedHistoryContextKeys(array $contextArray, ?RunContext $context = null): array
    {
        if ($this->inputsDecision($context) === CaptureDecision::Skip) {
            unset($contextArray['input']);

            if (isset($contextArray['data']) && is_array($contextArray['data'])) {
                unset($contextArray['data']['input']);
            }
        }

        if ($this->outputsDecision($context) === CaptureDecision::Skip && isset($contextArray['data']) && is_array($contextArray['data'])) {
            foreach (['last_output', 'hierarchical_node_outputs', 'durable_hierarchical_cursor'] as $key) {
                unset($contextArray['data'][$key]);
            }
        }

        return $contextArray;
    }

    // ------------------------------------------------------------------
    // Full-gated predicates (execution / storage gates — unchanged)
    // ------------------------------------------------------------------

    public function capturesInputs(): bool
    {
        return $this->policy->inputs() === CaptureDecision::Full;
    }

    public function capturesOutputs(): bool
    {
        return $this->policy->outputs() === CaptureDecision::Full;
    }

    public function capturesArtifacts(): bool
    {
        return $this->policy->artifacts() === CaptureDecision::Full;
    }

    public function capturesActiveContext(): bool
    {
        return $this->policy->activeContext() === CaptureDecision::Full;
    }

    /**
     * Whether a context other than the running one may be kept as operational state. The
     * context-free decision governs every active-context write, and a policy that decides
     * per run or per actor is asked about this context, and the actor already bound to it,
     * as well: both must allow it.
     */
    public function retainsActiveContextFor(RunContext $context): bool
    {
        return $this->capturesActiveContext()
            && $this->policy->activeContext($context, $context->actor()) === CaptureDecision::Full;
    }

    public function capturesFailures(): bool
    {
        return $this->capturesInputs() && $this->capturesOutputs();
    }

    protected function applyScalar(string $value, CaptureDecision $decision): ?string
    {
        return match ($decision) {
            CaptureDecision::Full => $value,
            CaptureDecision::Redact => self::REDACTED,
            CaptureDecision::Skip => null,
        };
    }

    /**
     * @param  array<string, mixed>  $array
     */
    protected function applyScalarKey(array &$array, string $key, string $value, CaptureDecision $decision): void
    {
        $applied = $this->applyScalar($value, $decision);

        if ($applied === null) {
            unset($array[$key]);

            return;
        }

        $array[$key] = $applied;
    }
}
