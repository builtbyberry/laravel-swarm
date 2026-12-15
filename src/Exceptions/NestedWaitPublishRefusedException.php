<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Exceptions;

use BuiltByBerry\LaravelSwarm\Runners\Durable\DurableWaitPublishGuard;

/**
 * A wait closer refused to publish its outcome because another closer of the same run
 * was publishing in the same database transaction (#667): written now, one of the two
 * outcomes would be lost. Thrown by {@see DurableWaitPublishGuard}; callers handle it as
 * the DurableWaitSetChangedException it is, and the signal handler words it.
 *
 * @internal
 */
class NestedWaitPublishRefusedException extends DurableWaitSetChangedException {}
