<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Persistence\Exceptions;

use UnexpectedValueException;

/**
 * A durable outbox row that can never be delivered: an unknown dispatch_type or
 * queue_connection, or a malformed or missing payload field. Thrown only by
 * DatabaseDurableOutbox's own validation of the row, and the only exception for which
 * a drain deletes a row it did not deliver.
 *
 * @internal
 */
final class InvalidOutboxEntryException extends UnexpectedValueException {}
