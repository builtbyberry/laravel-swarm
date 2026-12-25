<?php

declare(strict_types=1);

namespace BuiltByBerry\LaravelSwarm\Support;

use Illuminate\Support\Defer\DeferredCallbackCollection;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Checks the relay makes before it isolates a deferred delivery with
 * IsolatedDeferredCallback, which reads and writes the protected `$callbacks`
 * array of Laravel's DeferredCallbackCollection. Kept apart from that subclass so
 * a Laravel whose collection the subclass could not extend is rejected without
 * loading it.
 *
 * @internal
 */
final class DeferredIsolationProbe
{
    /**
     * Whether the given collection class declares the storage the isolation helper
     * relies on: an extendable class declaring its own protected, non-static,
     * writable, unhooked `array $callbacks`. Called with DeferredCallbackCollection.
     *
     * @param  class-string|string  $class
     */
    public static function supports(string $class): bool
    {
        if (! class_exists($class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isFinal() || ! $reflection->hasProperty('callbacks')) {
            return false;
        }

        $property = $reflection->getProperty('callbacks');
        $type = $property->getType();

        return $property->getDeclaringClass()->getName() === $class
            && $property->isProtected()
            && ! $property->isStatic()
            && ! $property->isReadOnly()
            && $type instanceof ReflectionNamedType
            && ! $type->allowsNull()
            && $type->getName() === 'array'
            && ! $property->isPrivateSet()
            && $property->getHooks() === [];
    }

    /**
     * Whether this collection's effective `callbacks` property is the slot
     * DeferredCallbackCollection declares, initialized on this object. An inherited
     * slot passes, on a final subclass too; a subclass that redeclares it does not,
     * and its slot is never read here.
     */
    public static function slotUsable(object $collection): bool
    {
        if (! $collection instanceof DeferredCallbackCollection) {
            return false;
        }

        try {
            $property = new ReflectionProperty($collection, 'callbacks');
        } catch (ReflectionException) {
            return false;
        }

        return $property->getDeclaringClass()->getName() === DeferredCallbackCollection::class
            && $property->isInitialized($collection);
    }

    /**
     * Whether this collection stores a callback when one is added: its offsetSet()
     * is Laravel's own. A collection that overrides it (testbench's withoutDefer()
     * runs the callback on insertion and stores nothing) answers false.
     */
    public static function storesOnInsertion(DeferredCallbackCollection $collection): bool
    {
        return (new ReflectionMethod($collection, 'offsetSet'))->getDeclaringClass()->getName()
            === DeferredCallbackCollection::class;
    }
}
