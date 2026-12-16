<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Commands;

use BuiltByBerry\LaravelSwarm\Audit\NoOpSwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Commands\Concerns\CommandOverlapGuard;
use BuiltByBerry\LaravelSwarm\Contracts\ArtifactRepository;
use BuiltByBerry\LaravelSwarm\Contracts\CapturePolicy;
use BuiltByBerry\LaravelSwarm\Contracts\ChecksCitationStorage;
use BuiltByBerry\LaravelSwarm\Contracts\ChecksNativeStepResultStorage;
use BuiltByBerry\LaravelSwarm\Contracts\ContextStore;
use BuiltByBerry\LaravelSwarm\Contracts\DurableRunStore;
use BuiltByBerry\LaravelSwarm\Contracts\ReadableCallbackDeliveryOutbox;
use BuiltByBerry\LaravelSwarm\Contracts\RunHistoryStore;
use BuiltByBerry\LaravelSwarm\Contracts\StreamEventStore;
use BuiltByBerry\LaravelSwarm\Contracts\StreamStepCheckpointStore;
use BuiltByBerry\LaravelSwarm\Contracts\SwarmAuditSink;
use BuiltByBerry\LaravelSwarm\Enums\NativeToolFailurePolicy;
use BuiltByBerry\LaravelSwarm\Persistence\DatabaseDurableOutbox;
use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableEagerDispatcher;
use BuiltByBerry\LaravelSwarm\Streaming\Parallel\ParallelProcessStreamTransport;
use BuiltByBerry\LaravelSwarm\Streaming\Parallel\ParallelStreamLimits;
use BuiltByBerry\LaravelSwarm\Support\QueueConnectionName;
use Carbon\CarbonInterface;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\QueueManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'swarm:health')]
class SwarmHealthCommand extends Command
{
    protected $signature = 'swarm:health
                            {--durable : Also verify durable database runtime tables}
                            {--parallel-streaming : Exercise the provider-free live parallel process transport}
                            {--audit : Run only the audit outbox checks (skips persistence and durable)}
                            {--json : Output machine-readable health results}';

    protected $description = 'Verify Laravel Swarm persistence and runtime readiness';

    public function handle(
        Application $app,
        ConfigRepository $config,
        Connection $connection,
        CommandOverlapGuard $overlapGuard,
    ): int {
        $concurrency = $app->make(ConcurrencyManager::class);
        $parallelStreamTransport = $app->make(ParallelProcessStreamTransport::class);
        $parallelStreamLimits = $app->make(ParallelStreamLimits::class);
        $auditOnly = $this->option('audit') === true;

        $results = [];

        if ($auditOnly && $this->option('parallel-streaming') === true) {
            $results[] = [
                'component' => 'Command options',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => '--audit cannot be combined with --parallel-streaming; run the readiness checks separately.',
            ];
        }

        if (! $auditOnly) {
            $checks = [
                ['component' => 'Context', 'abstract' => ContextStore::class, 'config_key' => 'context'],
                ['component' => 'Artifacts', 'abstract' => ArtifactRepository::class, 'config_key' => 'artifacts'],
                ['component' => 'History', 'abstract' => RunHistoryStore::class, 'config_key' => 'history'],
                ['component' => 'Stream replay', 'abstract' => StreamEventStore::class, 'config_key' => 'streaming.replay'],
                ['component' => 'Stream checkpoints', 'abstract' => StreamStepCheckpointStore::class, 'config_key' => null],
            ];

            if ($this->option('durable') === true) {
                $checks[] = ['component' => 'Durable runtime', 'abstract' => DurableRunStore::class, 'config_key' => null];
            }

            $results = array_map(
                fn (array $check): array => $this->runCheck($app, $config, $check),
                $checks,
            );
            $results[] = $this->runNativeInputCheck($app, $config, $connection);

            if ($this->option('durable') === true) {
                $results[] = $this->runActiveContextCaptureCheck($config);
                $results[] = $this->runCommandOverlapCheck($overlapGuard, $config);
                array_push($results, ...$this->runDispatchModeChecks($app, $config));
                $results[] = $this->runOutboxStalenessCheck($config, $connection);
                $results[] = $this->runHeldBranchesCheck($config, $connection);
                $results[] = $this->runQueueRoutingCheck($config, $connection);
            }

            // Governed-by-default checks: the single-agent/inline front door promises
            // that globally-configured guardrails, the audit sink, the capture policy
            // and the native tool-failure policy are wired up. These are
            // container-only checks (no database), so they run on a bare
            // `swarm:health` alongside the persistence checks.
            $results[] = $this->runGuardrailResolutionCheck($app, $config);
            $results[] = $this->runAuditSinkCheck($app);
            $results[] = $this->runCapturePolicyCheck($app);
            $results[] = $this->runNativeToolFailurePolicyCheck($config);

            if ($this->option('parallel-streaming') === true
                || (bool) $config->get('swarm.streaming.parallel.enabled', false)) {
                $results[] = $this->runParallelStreamingCheck($config, $concurrency, $parallelStreamTransport, $parallelStreamLimits);
            }
        }

        // Audit outbox checks run by default (the audit lane is on by default in v0.5)
        // and are the only checks when --audit is set.
        foreach ($this->runAuditOutboxChecks($config, $connection) as $result) {
            $results[] = $result;
        }

        // Terminal workflow callback delivery health (off by default; a note when disabled).
        $results[] = $this->runCallbackOutboxCheck($app, $config);

        $hasFailure = collect($results)->contains(fn (array $result): bool => $result['status'] === 'failed');

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'ok' => ! $hasFailure,
                'checks' => $results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(
                ['Component', 'Driver', 'Store', 'Status', 'Details'],
                array_map(fn (array $result): array => [
                    $result['component'],
                    $result['driver'],
                    $result['store'],
                    $result['status'],
                    $result['details'],
                ], $results),
            );
        }

        return $hasFailure
            ? self::FAILURE
            : self::SUCCESS;
    }

    /**
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runParallelStreamingCheck(
        ConfigRepository $config,
        ConcurrencyManager $concurrency,
        ParallelProcessStreamTransport $transport,
        ParallelStreamLimits $limits,
    ): array {
        $enabled = (bool) $config->get('swarm.streaming.parallel.enabled', false);
        if (! $concurrency->driver() instanceof ProcessDriver) {
            return [
                'component' => 'Parallel live streaming',
                'driver' => get_debug_type($concurrency->driver()),
                'store' => 'loopback',
                'status' => 'failed',
                'details' => 'Laravel concurrency.default must resolve to the process driver before parallel live streaming is enabled.',
            ];
        }

        try {
            $resolved = $limits->resolve();
            $transport->assertReady($resolved['max_frame_bytes'], $resolved['cancel_grace_milliseconds']);

            return [
                'component' => 'Parallel live streaming',
                'driver' => 'process',
                'store' => 'loopback',
                'status' => 'ok',
                'details' => ($enabled ? 'writer enabled; ' : 'writer disabled; ')
                    .'provider-free child bootstrap and authenticated loopback handshake passed; '
                    ."max_branches={$resolved['max_branches']}, max_frame_bytes={$resolved['max_frame_bytes']}, cancel_grace_milliseconds={$resolved['cancel_grace_milliseconds']}",
            ];
        } catch (Throwable $exception) {
            return [
                'component' => 'Parallel live streaming',
                'driver' => 'process',
                'store' => 'loopback',
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ];
        }
    }

    /**
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runNativeInputCheck(Application $app, ConfigRepository $config, Connection $connection): array
    {
        $enabled = (bool) $config->get('swarm.native_inputs.enabled', false);
        $settingsEnabled = (bool) $config->get('swarm.native_agent_settings.enabled', false);
        $table = (string) $config->get('swarm.tables.native_inputs', 'swarm_native_inputs');
        $contextTable = (string) $config->get('swarm.tables.contexts', 'swarm_contexts');
        $persistenceDriver = (string) $config->get('swarm.persistence.driver', 'cache');

        if ($persistenceDriver !== 'database') {
            $invalidSettingsState = $settingsEnabled && ! $enabled;

            return [
                'component' => 'Native inputs',
                'driver' => $enabled ? $persistenceDriver : 'disabled',
                'store' => $table,
                'status' => $enabled || $invalidSettingsState ? 'failed' : 'note',
                'details' => $enabled
                    ? "writer enabled but swarm.persistence.driver must be database; database probes skipped for [{$persistenceDriver}] persistence"
                    : 'writer disabled; database probes skipped because persistence is not database'
                        .($invalidSettingsState ? '; swarm.native_agent_settings.enabled requires swarm.native_inputs.enabled' : ''),
            ];
        }

        try {
            $schema = $connection->getSchemaBuilder();

            $problems = [];
            if (! (bool) $config->get('swarm.persistence.encrypt_at_rest', false)) {
                $problems[] = 'swarm.persistence.encrypt_at_rest must be enabled';
            }
            if (! $schema->hasTable($table)
                || ! $schema->hasColumns($table, ['id', 'run_id', 'format_version', 'state', 'payload', 'payload_hash', 'expires_at'])) {
                $problems[] = "native input table [{$table}] is missing required columns";
            }
            if (! $schema->hasTable($contextTable) || ! $schema->hasColumn($contextTable, 'native_input_ref')) {
                $problems[] = "context table [{$contextTable}] is missing native_input_ref";
            }
            if ($settingsEnabled && ! $enabled) {
                $problems[] = 'swarm.native_agent_settings.enabled requires swarm.native_inputs.enabled';
            }

            $disk = $config->get('swarm.native_inputs.disk');
            if (! is_string($disk) || $disk === '') {
                $problems[] = 'swarm.native_inputs.disk is not configured';
            } else {
                try {
                    $app->make(Factory::class)->disk($disk);
                } catch (Throwable $exception) {
                    $problems[] = "native input disk [{$disk}] is unavailable: {$exception->getMessage()}";
                }
            }

            $hasStateTable = $schema->hasTable($table) && $schema->hasColumn($table, 'state');
            $hasVersionedTable = $hasStateTable && $schema->hasColumn($table, 'format_version');
            $activeV2 = $hasVersionedTable
                ? (int) $connection->table($table)->where('format_version', 2)->where('state', 'active')->count()
                : null;
            $remainingV2 = $hasVersionedTable
                ? (int) $connection->table($table)->where('format_version', 2)->count()
                : null;
            $expired = $hasStateTable && $schema->hasColumn($table, 'expires_at')
                ? (int) $connection->table($table)->where('expires_at', '<', now())->count()
                : null;
            $settingsStatus = $activeV2 === null || $remainingV2 === null
                ? 'v2 drain cannot be verified because the table is absent'
                : ($settingsEnabled
                    ? "v2 writer enabled; {$activeV2} active and {$remainingV2} total v2 envelope(s) remain"
                    : "v2 writer disabled; {$activeV2} active and {$remainingV2} total v2 envelope(s) remain; prune to zero before removing v2 readers");
            $retentionStatus = $expired === null
                ? 'expired-envelope cleanup cannot be verified because the table is absent'
                : ($expired === 0
                    ? 'no expired native input envelopes remain unpruned'
                    : "{$expired} expired native input envelope(s) remain unpruned; restore cleanup dependencies and rerun swarm:prune");

            if (! $enabled) {
                $active = $hasStateTable
                    ? (int) $connection->table($table)->where('state', 'active')->count()
                    : null;
                $drain = $active === null
                    ? 'active envelope drain cannot be verified because the table is absent'
                    : ($active === 0
                        ? 'no active native input envelopes remain'
                        : "{$active} active native input envelope(s) must drain before removing readers");
                $preflight = $problems === []
                    ? "sealed v1/v2 envelope table and private disk [{$disk}] are ready"
                    : 'pre-enable readiness: '.implode('; ', $problems);
                $configuredPreflightFailed = is_string($disk) && $disk !== '' && $problems !== [];

                return [
                    'component' => 'Native inputs',
                    'driver' => 'disabled',
                    'store' => $table,
                    'status' => $settingsEnabled || $configuredPreflightFailed
                        ? 'failed'
                        : ($expired !== null && $expired > 0 ? 'warning' : 'note'),
                    'details' => "writer disabled; {$drain}; {$settingsStatus}; {$retentionStatus}; {$preflight}",
                ];
            }

            return [
                'component' => 'Native inputs',
                'driver' => 'database',
                'store' => $table,
                'status' => $problems !== []
                    ? 'failed'
                    : ($expired !== null && $expired > 0 ? 'warning' : 'ok'),
                'details' => $problems === []
                    ? "sealed v1/v2 envelope table and private disk [{$disk}] are ready; {$settingsStatus}; {$retentionStatus}"
                    : implode('; ', $problems),
            ];
        } catch (Throwable $exception) {
            return [
                'component' => 'Native inputs',
                'driver' => $enabled ? 'database' : 'disabled',
                'store' => $table,
                'status' => 'failed',
                'details' => 'native input readiness check failed: '.$exception->getMessage(),
            ];
        }
    }

    /**
     * The durable dispatch mode and the relay guidance that is true for it, for the
     * durable queue connection (swarm.durable.queue.connection, read as a run stores
     * it; a falsy name is shown as queue.default's). Eager dispatch is reported as
     * it takes effect there: inactive where DurableEagerDispatcher::runsInProcess()
     * leaves that connection's steps and branches to the relay. In every mode the
     * relay may run on a schedule or as one long-lived --daemon process.
     *
     * @return list<array{component: string, driver: string, store: string, status: string, details: string}>
     */
    protected function runDispatchModeChecks(Application $app, ConfigRepository $config): array
    {
        $flag = (bool) $config->get('swarm.durable.eager_dispatch', false);
        $configured = $config->get('swarm.durable.queue.connection');
        // A falsy name ('' or '0') means queue.default, as QueueManager reads it.
        $queueConnection = QueueConnectionName::normalize(is_string($configured) ? $configured : null);
        $connectionName = $queueConnection ?? (string) $config->get('queue.default', 'sync');
        // Classified from the name a run stores, as the runtime classifies it.
        $eager = $app->make(DurableEagerDispatcher::class)->directFor(is_string($configured) ? $configured : null);

        $eagerDetails = match (true) {
            $eager => "on (swarm.durable.eager_dispatch) — durable steps and branches on queue connection [{$connectionName}] are pushed when the transaction that makes them runnable commits",
            $flag => "inactive — queue connection [{$connectionName}] runs steps and branches in the pushing process (sync or deferred, or a failover chain reaching one), so they wait for swarm:relay; see docs/configuration.md#durable-eager-dispatch",
            default => 'off (swarm.durable.eager_dispatch) — each durable step and branch reaches the queue when swarm:relay drains its outbox row',
        };

        $howToRun = 'run swarm:relay for the durable lane (a bare swarm:relay, or --type=step --type=branch --type=queued_resume) either scheduled every minute — derive withoutOverlapping() minutes from swarm.commands.overlap.lease_seconds — or as one long-lived swarm:relay --daemon under a process supervisor';

        $relayDetails = match (true) {
            $eager => "Eager dispatch pushes steps and branches, but the relay is still required: it reclaims lost pushes and drives queued hierarchical resume jobs — {$howToRun}",
            $flag => "Steps and branches routed through queue connection [{$connectionName}] advance only through swarm:relay, which also drives queued hierarchical resume jobs — {$howToRun}",
            default => "Durable execution advances only through swarm:relay — {$howToRun}",
        };

        return [
            [
                'component' => 'Eager dispatch',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'note',
                'details' => $eagerDetails,
            ],
            [
                'component' => 'Relay scheduling',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'note',
                'details' => $relayDetails,
            ],
        ];
    }

    /**
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runCommandOverlapCheck(CommandOverlapGuard $guard, ConfigRepository $config): array
    {
        try {
            $lease = $guard->inspect();

            return [
                'component' => 'Command overlap lease',
                'driver' => $lease['driver'],
                'store' => $lease['store'],
                'status' => 'ok',
                'details' => "Atomic command leases (one per swarm:relay lane, plus swarm:recover) are available for {$lease['lease_seconds']} seconds",
            ];
        } catch (Throwable $exception) {
            $configuredStore = $config->get('swarm.commands.overlap.store');

            return [
                'component' => 'Command overlap lease',
                'driver' => 'unknown',
                'store' => is_string($configuredStore) && $configuredStore !== ''
                    ? $configuredStore
                    : (string) $config->get('cache.default'),
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ];
        }
    }

    /**
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runActiveContextCaptureCheck(ConfigRepository $config): array
    {
        $enabled = (bool) $config->get('swarm.capture.active_context', false);

        if ($enabled) {
            return [
                'component' => 'Active context capture',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'ok',
                'details' => 'swarm.capture.active_context is enabled',
            ];
        }

        return [
            'component' => 'Active context capture',
            'driver' => 'n/a',
            'store' => 'n/a',
            'status' => 'failed',
            'details' => 'Queued and durable swarms require active runtime context persistence so workers can continue or recover the run. Enable [swarm.capture.active_context] (SWARM_CAPTURE_ACTIVE_CONTEXT=true) or use synchronous execution.',
        ];
    }

    /**
     * Every globally-configured guardrail ref (swarm.guardrails.input/step/output)
     * must resolve from the container — the same resolution path {@see SwarmGuardrailRunner}
     * takes at run time. A ref that is neither a container-resolvable class name nor an
     * object instance would throw mid-run, so surfacing it here fails loud up front.
     *
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runGuardrailResolutionCheck(Application $app, ConfigRepository $config): array
    {
        $total = 0;
        $problems = [];

        foreach (['input', 'step', 'output'] as $phase) {
            /** @var mixed $configured */
            $configured = $config->get("swarm.guardrails.{$phase}", []);

            if (! is_array($configured)) {
                continue;
            }

            /** @var mixed $ref */
            foreach ($configured as $ref) {
                $total++;
                $label = is_string($ref) ? $ref : get_debug_type($ref);

                try {
                    if (is_object($ref)) {
                        continue;
                    }

                    if (is_string($ref) && class_exists($ref)) {
                        $app->make($ref);

                        continue;
                    }

                    $problems[] = "[{$phase}] {$label}";
                } catch (Throwable $exception) {
                    $problems[] = "[{$phase}] {$label} ({$exception->getMessage()})";
                }
            }
        }

        if ($problems !== []) {
            return [
                'component' => 'Guardrails',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => 'Configured guardrail ref(s) not resolvable: '.implode('; ', $problems).'. Each swarm.guardrails.[input|step|output] entry must be a container-resolvable class name or an object instance.',
            ];
        }

        return [
            'component' => 'Guardrails',
            'driver' => 'n/a',
            'store' => 'n/a',
            'status' => 'ok',
            'details' => $total === 0
                ? 'no global guardrails configured (swarm.guardrails.input/step/output empty)'
                : "{$total} global guardrail ref(s) resolve from the container",
        ];
    }

    /**
     * Report the effective native tool-failure policy.
     *
     * The per-failure read defaults silently, because it runs inside the
     * failure path — so this is where an operator finds out which policy is in
     * effect, whether their configured value was recognised, and whether the
     * installed laravel/ai even has a recovery to defer to. Without it, "my
     * tool failed but the run succeeded" has three indistinguishable causes.
     *
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runNativeToolFailurePolicyCheck(ConfigRepository $config): array
    {
        /** @var mixed $configured */
        $configured = $config->get('swarm.native_tool_failure_policy');

        // A non-string is as unusable as a typo'd one, and more likely:
        // SWARM_NATIVE_TOOL_FAILURE_POLICY=false arrives as a real bool. The
        // listener has to coerce it silently (throwing there would mask the
        // tool's own exception); this check is not in the failure path, so it
        // says so instead.
        $unusableType = $configured === null || is_string($configured)
            ? null
            : get_debug_type($configured);

        $parsed = NativeToolFailurePolicy::parse(is_string($configured) ? $configured : null);
        $invalid = $unusableType !== null || $parsed['invalid'];
        $recoveryAvailable = class_exists('Laravel\\Ai\\Exceptions\\ToolExecutionException');

        $details = "effective policy=[{$parsed['policy']->value}]";

        $details .= $recoveryAvailable
            ? '; installed laravel/ai recovers tool failures, so the policy is what decides'
            : '; installed laravel/ai has no tool-failure recovery, so a failing tool fails the run either way';

        if ($invalid) {
            $because = $unusableType === null
                ? 'is not a recognised policy'
                : "is a [{$unusableType}], not a policy string";

            return [
                'component' => 'Native tool failures',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'warning',
                'details' => 'swarm.native_tool_failure_policy '.$because.'; '.$details.'. Set it to propagate or recover.',
            ];
        }

        return [
            'component' => 'Native tool failures',
            'driver' => 'n/a',
            'store' => 'n/a',
            'status' => 'ok',
            'details' => $details,
        ];
    }

    /**
     * The audit lane is on by default, but the SwarmAuditSink binding defaults to
     * NoOpSwarmAuditSink, which discards every evidence record. That is a valid
     * choice for non-regulated apps, so a NoOp sink is a note (not a failure) — it
     * tells the operator that no evidence is being retained and how to change that.
     *
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runAuditSinkCheck(Application $app): array
    {
        try {
            $sink = $app->make(SwarmAuditSink::class);
        } catch (Throwable $exception) {
            return [
                'component' => 'Audit sink',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => 'SwarmAuditSink could not be resolved from the container: '.$exception->getMessage(),
            ];
        }

        if ($sink instanceof NoOpSwarmAuditSink) {
            return [
                'component' => 'Audit sink',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'note',
                'details' => 'SwarmAuditSink is bound to NoOpSwarmAuditSink — audit evidence is discarded. Bind a real SwarmAuditSink (e.g. LogChannelSwarmAuditSink or your own append-only store) to retain evidence; run [php artisan swarm:install:audit] to scaffold one.',
            ];
        }

        return [
            'component' => 'Audit sink',
            'driver' => 'n/a',
            'store' => 'n/a',
            'status' => 'ok',
            'details' => 'SwarmAuditSink bound to '.get_debug_type($sink),
        ];
    }

    /**
     * The CapturePolicy governs what each run captures into audit evidence and
     * history. A broken binding would throw the first time a run tried to make a
     * capture decision, so verify it resolves up front.
     *
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runCapturePolicyCheck(Application $app): array
    {
        try {
            $policy = $app->make(CapturePolicy::class);
        } catch (Throwable $exception) {
            return [
                'component' => 'Capture policy',
                'driver' => 'n/a',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => 'CapturePolicy could not be resolved from the container: '.$exception->getMessage().'. Bind a valid CapturePolicy or restore the default BooleanCapturePolicy binding.',
            ];
        }

        return [
            'component' => 'Capture policy',
            'driver' => 'n/a',
            'store' => 'n/a',
            'status' => 'ok',
            'details' => 'CapturePolicy resolves ('.get_debug_type($policy).')',
        ];
    }

    /**
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runCallbackOutboxCheck(Application $app, ConfigRepository $config): array
    {
        $base = ['component' => 'Callback delivery', 'driver' => 'database', 'store' => 'n/a'];
        $enabled = (bool) $config->get('swarm.callbacks.enabled', false);
        $queueConnection = $config->get('swarm.callbacks.queue.connection');

        // Mirrors QueueManager::getConfig(): `null` is Laravel's built-in null driver,
        // and any other name resolves through the dotted queue.connections path.
        if (is_string($queueConnection)
            && trim($queueConnection) !== ''
            && trim($queueConnection) !== 'null'
            && $config->get('queue.connections.'.trim($queueConnection)) === null) {
            $value = trim($queueConnection);

            return $base + [
                'status' => $enabled ? 'failed' : 'note',
                'details' => "swarm.callbacks.queue.connection is [{$value}], but [{$value}] is not defined under queue.connections"
                    .($enabled ? '' : '; terminal workflow callbacks are disabled'),
            ];
        }

        try {
            $summary = $app->make(ReadableCallbackDeliveryOutbox::class)->healthSummary();
        } catch (Throwable $exception) {
            if (! $enabled) {
                return $base + [
                    'status' => 'note',
                    'details' => 'terminal workflow callbacks disabled; schema not ready for callbacks: '.$exception->getMessage(),
                ];
            }

            return $base + ['status' => 'failed', 'details' => 'callback outbox health read failed: '.$exception->getMessage()];
        }

        if (($summary['available'] ?? false) !== true) {
            if (! $enabled) {
                return $base + [
                    'driver' => (string) $config->get('swarm.persistence.driver', 'n/a'),
                    'status' => 'note',
                    'details' => $config->get('swarm.persistence.driver') !== 'database'
                        ? 'terminal workflow callbacks disabled; database persistence is required before enabling them'
                        : 'terminal workflow callbacks disabled; schema not ready for callbacks',
                ];
            }

            return $base + ['status' => 'failed', 'details' => 'callback outbox unavailable — swarm.callbacks.enabled requires the database driver and the swarm_callback_deliveries migration'];
        }

        $deadLetter = (int) ($summary['dead_letter'] ?? 0);
        $pending = (int) ($summary['pending'] ?? 0);
        $registered = (int) ($summary['registered'] ?? 0);
        $delivering = (int) ($summary['delivering'] ?? 0);
        $stalePending = (int) ($summary['stale_pending_reservations'] ?? 0);
        $staleDelivering = (int) ($summary['stale_deliveries'] ?? 0);
        $agedEligible = (int) ($summary['aged_eligible'] ?? 0);
        $counts = "{$registered} registered, {$pending} pending, {$delivering} delivering, {$deadLetter} dead-lettered";

        if (! $enabled) {
            return $base + ['status' => 'note', 'details' => "terminal workflow callbacks disabled; delivery paused by kill switch; {$counts}"];
        }

        if ($deadLetter > 0 || $stalePending > 0 || $staleDelivering > 0 || $agedEligible > 0) {
            return $base + [
                'status' => 'warning',
                'details' => "{$counts}; {$stalePending} stale pending, {$staleDelivering} stale delivering, {$agedEligible} aged eligible — ".SwarmRelayCommand::NOT_RUNNING_HINT.' Inspect callback duration and dead letters; a worker must consume the callback queue/connection',
            ];
        }

        return $base + ['status' => 'ok', 'details' => $counts];
    }

    /**
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runOutboxStalenessCheck(ConfigRepository $config, Connection $connection): array
    {
        $outboxTable = (string) $config->get('swarm.tables.durable_outbox', 'swarm_durable_outbox');
        $reservationTimeoutSeconds = (int) $config->get('swarm.durable.relay.reservation_timeout_seconds', 60);

        // 2× the reservation timeout: gives the relay at least one full reclaim cycle
        // before alerting. A single missed relay run reclaims stale reservations on the
        // next run; two missed cycles indicates the relay is not running at all.
        // UTC to match how the outbox stores created_at/reserved_at (Carbon::now('UTC'));
        // a bare now() would compare app-timezone wall-clock against UTC columns and skew
        // the boundary by the UTC offset on any non-UTC app.timezone.
        $staleThreshold = now('UTC')->subSeconds($reservationTimeoutSeconds * 2);

        // Resolve the warning threshold; 0 means "use 2× reservation_timeout_seconds".
        $warningThresholdSeconds = (int) $config->get('swarm.durable.relay.stale_warning_threshold_seconds', 0);
        if ($warningThresholdSeconds <= 0) {
            $warningThresholdSeconds = $reservationTimeoutSeconds * 2;
        }
        $warningThreshold = now('UTC')->subSeconds($warningThresholdSeconds);

        try {
            if (! $connection->getSchemaBuilder()->hasTable($outboxTable)) {
                return [
                    'component' => 'Outbox relay',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'failed',
                    'details' => "Outbox table [{$outboxTable}] does not exist. Run migrations.",
                ];
            }

            // Total pending: unclaimed or with an expired reservation. Branches held by
            // the fan-out cap (swarm.durable.parallel.max_concurrent_branches) are not
            // relay work and are reported on their own line.
            $totalPending = $connection->table($outboxTable)
                ->where(fn ($q) => $q->whereNull('reserved_at')->orWhere('reserved_at', '<', $staleThreshold))
                ->where(fn (Builder $q) => DatabaseDurableOutbox::constrainNotHeld($q))
                ->count();

            if ($totalPending === 0) {
                return [
                    'component' => 'Outbox relay',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'ok',
                    'details' => 'no pending rows',
                ];
            }

            // Aging: pending AND due for longer than the warning threshold. Aged by
            // available_at — the moment the row became dispatchable, which equals
            // created_at for every row except a branch the fan-out cap released later.
            $agingCount = $connection->table($outboxTable)
                ->where('available_at', '<', $warningThreshold)
                ->where(fn ($q) => $q->whereNull('reserved_at')->orWhere('reserved_at', '<', $staleThreshold))
                ->where(fn (Builder $q) => DatabaseDurableOutbox::constrainNotHeld($q))
                ->count();

            if ($agingCount > 0) {
                return [
                    'component' => 'Outbox relay',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'warning',
                    'details' => "{$agingCount} row(s) aging past {$warningThresholdSeconds}s — ".SwarmRelayCommand::NOT_RUNNING_HINT,
                ];
            }

            return [
                'component' => 'Outbox relay',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'ok',
                'details' => "{$totalPending} pending row(s), relay appears active",
            ];
        } catch (Throwable $exception) {
            return [
                'component' => 'Outbox relay',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ];
        }
    }

    /**
     * Branches held back by the durable fan-out cap. Informational: held branches are
     * released as running branches finish. Before rolling back to a version without
     * the cap, set the cap to null and run swarm:recover until this shows none.
     *
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runHeldBranchesCheck(ConfigRepository $config, Connection $connection): array
    {
        $outboxTable = (string) $config->get('swarm.tables.durable_outbox', 'swarm_durable_outbox');

        try {
            if (! $connection->getSchemaBuilder()->hasTable($outboxTable)) {
                return [
                    'component' => 'Held branches',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'failed',
                    'details' => "Outbox table [{$outboxTable}] does not exist. Run migrations.",
                ];
            }

            $row = DatabaseDurableOutbox::constrainHeld($connection->table($outboxTable))
                ->selectRaw('count(*) as held, count(distinct run_id) as runs, min(created_at) as oldest')
                ->first();
            $held = (int) ($row->held ?? 0);

            return [
                'component' => 'Held branches',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'ok',
                'details' => $held === 0
                    ? 'none held by the fan-out cap'
                    : "{$held} branch(es) held across ".(int) $row->runs.' run(s), oldest since '.(string) $row->oldest.' UTC'
                        .' — released as running branches finish; if this does not shrink, check that swarm:recover is scheduled and that no capped run is paused',
            ];
        } catch (Throwable $exception) {
            return [
                'component' => 'Held branches',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ];
        }
    }

    /**
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runQueueRoutingCheck(ConfigRepository $config, Connection $connection): array
    {
        $outboxTable = (string) $config->get('swarm.tables.durable_outbox', 'swarm_durable_outbox');

        try {
            if (! $connection->getSchemaBuilder()->hasTable($outboxTable)) {
                return [
                    'component' => 'Outbox queue routing',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'failed',
                    'details' => "Outbox table [{$outboxTable}] does not exist. Run migrations.",
                ];
            }

            $laravel = $this->getLaravel();
            $queues = $laravel->bound('queue') ? $laravel->make('queue') : null;
            $queues = $queues instanceof QueueManager ? $queues : null;

            // Each distinct stored name is read once as the relay reads it
            // (QueueConnectionName) and its rows are counted together.
            $unknownCount = 0;

            foreach ($this->storedConnectionCounts($connection, $outboxTable) as $name => $rows) {
                if (QueueConnectionName::unresolvable((string) $name, $config, $queues)) {
                    $unknownCount += $rows;
                }
            }

            if ($unknownCount > 0) {
                return [
                    'component' => 'Outbox queue routing',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'warning',
                    'details' => "{$unknownCount} row(s) reference an unknown queue_connection in this process. A relay that has neither configured nor already connected that name deletes the row without pushing it. Verify queue.connections matches what was stored when runs were dispatched.",
                ];
            }

            return [
                'component' => 'Outbox queue routing',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'ok',
                'details' => 'all connections known',
            ];
        } catch (Throwable $exception) {
            return [
                'component' => 'Outbox queue routing',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ];
        }
    }

    /**
     * The outbox's stored queue connection names with their row counts, compared
     * byte for byte so a case-insensitive collation cannot merge two names
     * ('Worker' and 'worker' are different connections to Laravel). Grouped in the
     * database under a binary comparison on MySQL, MariaDB, PostgreSQL and SQLite;
     * on any other driver the names are streamed and counted here.
     *
     * @return array<string, int>
     */
    protected function storedConnectionCounts(Connection $connection, string $outboxTable): array
    {
        $expression = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => 'CAST(`queue_connection` AS BINARY)',
            'pgsql' => '"queue_connection" COLLATE "C"',
            'sqlite' => '"queue_connection" COLLATE BINARY',
            default => null,
        };

        /** @var array<string, int> $counts */
        $counts = [];

        if ($expression === null) {
            foreach ($connection->table($outboxTable)->select('queue_connection')->whereNotNull('queue_connection')->cursor() as $row) {
                $name = (string) $row->queue_connection;
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }

            return $counts;
        }

        $rows = $connection->table($outboxTable)
            ->selectRaw($expression.' AS stored_name, COUNT(*) AS stored_rows')
            ->whereNotNull('queue_connection')
            ->groupByRaw($expression)
            ->get();

        foreach ($rows as $row) {
            $name = (string) $row->stored_name;
            $counts[$name] = ($counts[$name] ?? 0) + (int) $row->stored_rows;
        }

        return $counts;
    }

    /**
     * Audit outbox health checks. Scoped to the configured failure policy: only
     * `queue` and `dead_letter` write to the audit outbox, so the table/staleness/
     * dead-letter checks are skipped for `swallow`, `log`, and `halt` (which never
     * touch the outbox). Skip silently on the cache driver — the outbox isn't
     * available there and the dispatcher degrades to log-and-swallow.
     *
     * @return array<int, array{component: string, driver: string, store: string, status: string, details: string}>
     */
    protected function runAuditOutboxChecks(ConfigRepository $config, Connection $connection): array
    {
        if ($config->get('swarm.persistence.driver') !== 'database') {
            return [];
        }

        $policy = (string) $config->get('swarm.audit.failure_policy', 'queue');

        if (! in_array($policy, ['queue', 'dead_letter'], true)) {
            return [[
                'component' => 'Audit outbox',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'note',
                'details' => "audit failure_policy=[{$policy}] does not use the outbox; checks skipped",
            ]];
        }

        $outboxTable = (string) $config->get('swarm.tables.audit_outbox', 'swarm_audit_outbox');
        $reservationTimeoutSeconds = (int) $config->get('swarm.durable.relay.reservation_timeout_seconds', 60);
        // UTC to match how the outbox stores created_at/reserved_at (Carbon::now('UTC'));
        // a bare now() would compare app-timezone wall-clock against UTC columns and skew
        // the boundary by the UTC offset on any non-UTC app.timezone.
        $staleThreshold = now('UTC')->subSeconds($reservationTimeoutSeconds * 2);

        // Resolve the warning threshold for *unclaimed* pending rows; 0 means
        // "use 2× reservation_timeout_seconds". The audit outbox shares the durable
        // relay timeout (see DatabaseAuditOutbox), so it reuses the same warning key.
        $warningThresholdSeconds = (int) $config->get('swarm.durable.relay.stale_warning_threshold_seconds', 0);
        if ($warningThresholdSeconds <= 0) {
            $warningThresholdSeconds = $reservationTimeoutSeconds * 2;
        }
        $warningThreshold = now('UTC')->subSeconds($warningThresholdSeconds);

        try {
            if (! $connection->getSchemaBuilder()->hasTable($outboxTable)) {
                return [[
                    'component' => 'Audit outbox',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'failed',
                    'details' => "Audit outbox table [{$outboxTable}] does not exist. Run migrations.",
                ]];
            }
        } catch (Throwable $exception) {
            return [[
                'component' => 'Audit outbox',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ]];
        }

        return [
            $this->runAuditOutboxStalenessCheck($connection, $outboxTable, $staleThreshold, $warningThreshold, $warningThresholdSeconds),
            $this->runAuditOutboxDeadLetterCheck($connection, $outboxTable),
        ];
    }

    /**
     * Two distinct backlog signals, reported separately:
     *
     *   - stale-reserved: the relay claimed a row but died mid-flight, so its
     *     reservation expired. Reclaimable next run; a standing count means the
     *     relay isn't completing cycles.
     *   - aged-unclaimed: pending rows the relay has *never* claimed, older than
     *     the warning threshold. These never trip the stale-reservation check
     *     (reserved_at is null), so without aging them by created_at an
     *     unscheduled, misrouted, or starved relay would report "active" while
     *     audit evidence silently backs up — a false clean signal in a regulated
     *     deployment. (F1)
     *
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runAuditOutboxStalenessCheck(Connection $connection, string $outboxTable, CarbonInterface $staleThreshold, CarbonInterface $warningThreshold, int $warningThresholdSeconds): array
    {
        try {
            $staleReserved = $connection->table($outboxTable)
                ->where('status', 'pending')
                ->whereNotNull('reserved_at')
                ->where('reserved_at', '<', $staleThreshold)
                ->count();

            $agedUnclaimed = $connection->table($outboxTable)
                ->where('status', 'pending')
                ->whereNull('reserved_at')
                ->where('created_at', '<', $warningThreshold)
                ->count();

            if ($staleReserved > 0 || $agedUnclaimed > 0) {
                $signals = [];
                if ($staleReserved > 0) {
                    $signals[] = "{$staleReserved} pending row(s) with stale reservations";
                }
                if ($agedUnclaimed > 0) {
                    $signals[] = "{$agedUnclaimed} unclaimed pending row(s) aging past {$warningThresholdSeconds}s";
                }

                return [
                    'component' => 'Audit outbox staleness',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'warning',
                    'details' => implode('; ', $signals).' — '.SwarmRelayCommand::NOT_RUNNING_HINT,
                ];
            }

            $totalPending = $connection->table($outboxTable)->where('status', 'pending')->count();

            return [
                'component' => 'Audit outbox staleness',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'ok',
                'details' => $totalPending === 0
                    ? 'no pending rows'
                    : "{$totalPending} pending row(s), relay appears active",
            ];
        } catch (Throwable $exception) {
            return [
                'component' => 'Audit outbox staleness',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ];
        }
    }

    /**
     * Dead-letter rows are a compliance signal for Part 11 / regulated callers:
     * each one represents an audit event that was supposed to land in the sink
     * but never will without operator intervention. Any non-zero count warrants
     * a warning so the operator sees it in routine health checks.
     *
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runAuditOutboxDeadLetterCheck(Connection $connection, string $outboxTable): array
    {
        try {
            $deadLetterCount = $connection->table($outboxTable)
                ->where('status', 'dead_letter')
                ->count();

            if ($deadLetterCount > 0) {
                return [
                    'component' => 'Audit outbox dead-letter',
                    'driver' => 'database',
                    'store' => 'n/a',
                    'status' => 'warning',
                    'details' => "{$deadLetterCount} dead-letter row(s) — undelivered audit evidence requires operator reconciliation",
                ];
            }

            return [
                'component' => 'Audit outbox dead-letter',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'ok',
                'details' => 'no dead-letter rows',
            ];
        } catch (Throwable $exception) {
            return [
                'component' => 'Audit outbox dead-letter',
                'driver' => 'database',
                'store' => 'n/a',
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ];
        }
    }

    /**
     * @param  array{component: string, abstract: class-string, config_key: string|null}  $check
     * @return array{component: string, driver: string, store: string, status: string, details: string}
     */
    protected function runCheck(Application $app, ConfigRepository $config, array $check): array
    {
        $driver = 'unknown';
        $storeName = $this->storeName($config, $check['config_key']);

        try {
            $store = $app->make($check['abstract']);

            if (! is_object($store)) {
                throw new \RuntimeException('The resolved store is not an object.');
            }

            $driver = $this->driverFor($store);
            $storeName = $driver === 'cache' ? $storeName : 'n/a';

            if (method_exists($store, 'assertReady')) {
                $store->assertReady();
            } elseif (! $store instanceof StreamStepCheckpointStore) {
                throw new \RuntimeException('Readiness check is not available for the resolved store.');
            }

            $notes = [];
            if ($store instanceof ChecksCitationStorage) {
                $store->assertCitationStorageReady();
            } elseif ($store instanceof StreamStepCheckpointStore) {
                $notes[] = 'custom checkpoint store does not expose citation readiness checks';
            }

            if ($store instanceof ChecksNativeStepResultStorage) {
                $store->assertNativeStepResultStorageReady();
            } elseif ($store instanceof StreamStepCheckpointStore) {
                $notes[] = 'custom checkpoint store does not expose native-result readiness checks';
            }

            return [
                'component' => $check['component'],
                'driver' => $driver,
                'store' => $storeName,
                'status' => $notes === [] ? 'ok' : 'note',
                'details' => $notes === [] ? 'ready' : implode('; ', $notes),
            ];
        } catch (Throwable $exception) {
            return [
                'component' => $check['component'],
                'driver' => $driver,
                'store' => $storeName,
                'status' => 'failed',
                'details' => $exception->getMessage(),
            ];
        }
    }

    protected function driverFor(object $store): string
    {
        $class = $store::class;

        if (str_contains($class, '\\Cache')) {
            return 'cache';
        }

        if (str_contains($class, '\\Database')) {
            return 'database';
        }

        return 'custom';
    }

    protected function storeName(ConfigRepository $config, ?string $configKey): string
    {
        if ($configKey === null) {
            return 'n/a';
        }

        $store = $config->get("swarm.{$configKey}.store");

        return $store !== null && $store !== '' ? (string) $store : 'default';
    }
}
