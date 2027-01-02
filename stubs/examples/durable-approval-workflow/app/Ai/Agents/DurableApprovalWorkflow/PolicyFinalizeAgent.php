<?php

declare(strict_types=1);

namespace {{ rootNamespace }}\Ai\Agents\DurableApprovalWorkflow;

use BuiltByBerry\LaravelSwarm\Support\ActiveRunContext;
use BuiltByBerry\LaravelSwarm\Testing\ScriptedAgent;

/**
 * Step 2 of the durable-approval-workflow starter example.
 *
 * Runs after the approver signals `policy_decision`. Receives the draft from
 * the previous step as its prompt, and reads the approver's decision from the
 * signal payload. The policy is published only when the payload holds
 * `approved` set to exactly `true`. `false`, a missing value, the string
 * "true", a timed-out wait or no payload at all is a rejection, so a mistake
 * fails closed.
 *
 * In a real workflow this is where you would publish the policy, write an
 * audit row, send notifications, etc. Keep the publish decision in code, as
 * here, and never leave it to a model's reading of the prompt.
 */
class PolicyFinalizeAgent extends ScriptedAgent
{
    public function instructions(): string
    {
        return 'Finalize the policy only if the approver approved it; a rejected policy is not published. Summarize the outcome for the run record.';
    }

    protected function reply(string $prompt): string
    {
        // For model behavior, generate PolicyFinalizeAgent with make:agent and port these instructions.
        if (! $this->approved()) {
            return <<<REJECTED
                Policy draft (scripted finalize output):

                {$prompt}

                Status: rejected and not published.
                Audit note: signal-driven rejection recorded on the durable run.
                REJECTED;
        }

        return <<<FINAL
            Final policy (scripted finalize output):

            {$prompt}

            Status: approved and published.
            Audit note: signal-driven approval recorded on the durable run.
            FINAL;
    }

    /**
     * True only when the `policy_decision` signal carried `approved` === true.
     *
     * ActiveRunContext is package-internal: it is the only handle an agent has
     * on the run it is executing, so this read may need revisiting on upgrade.
     * The approver's payload is stored as [redacted] unless both
     * swarm.capture.inputs and swarm.capture.outputs are on, which reads as a
     * rejection; the example command refuses to start without them.
     */
    private function approved(): bool
    {
        $decision = ActiveRunContext::current()?->context->signalPayload('policy_decision');

        return is_array($decision) && ($decision['approved'] ?? null) === true;
    }
}
