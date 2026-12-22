<?php

namespace ADCT\ParishIntake;

use Closure;

/** A feature's WordPress hooks. Services come from the Context and are built when their hook first fires. */
abstract class Module
{
    abstract public function register(Context $context): void;

    /** Hooks $service()->$method, resolving the service only when the hook fires. */
    protected static function hook(string $hook, Closure $service, string $method, int $priority = 10, int $args = 1): void
    {
        add_action($hook, static fn (mixed ...$a): mixed => $service()->{$method}(...$a), $priority, $args);
    }
}
