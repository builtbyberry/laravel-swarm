<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Exceptions;

/**
 * Recovery found a child swarm its parent never started, and the input the parent gave it
 * is not available: retention was turned off when the child was dispatched, or the stored
 * copy cannot be used. The child is failed rather than started on a redacted or missing
 * input. Its class is recorded on the child's failure even when messages are redacted.
 */
class UnrecoverableChildIntentException extends SwarmException {}
