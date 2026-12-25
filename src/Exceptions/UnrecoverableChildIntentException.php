<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Exceptions;

/**
 * Recovery found a child swarm it must not start, and failed it: the input its parent gave
 * it is not available (retention was turned off when the child was dispatched, or the
 * stored copy cannot be used), or a worker claimed the child and left no run. Its class is recorded on the child's failure even when messages are redacted.
 */
class UnrecoverableChildIntentException extends SwarmException {}
