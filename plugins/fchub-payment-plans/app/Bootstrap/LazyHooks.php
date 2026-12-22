<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap;

/**
 * Registers WordPress actions and filters backed by lazy container resolution so
 * hook handlers are only instantiated when their hook actually fires.
 */
final class LazyHooks
{
    /**
     * @template T of object
     *
     * @param class-string<T> $serviceClass
     */
    public static function action(
        ServiceContainer $container,
        string $hook,
        string $serviceClass,
        string $method,
        int $priority = 10,
        int $acceptedArgs = 1,
    ): void {
        add_action($hook, static function (mixed ...$args) use ($container, $serviceClass, $method): void {
            $service = $container->get($serviceClass);
            $callable = [$service, $method];
            if (is_callable($callable)) {
                $callable(...$args);
            }
        }, $priority, $acceptedArgs);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $serviceClass
     */
    public static function filter(
        ServiceContainer $container,
        string $hook,
        string $serviceClass,
        string $method,
        int $priority = 10,
        int $acceptedArgs = 1,
    ): void {
        add_filter($hook, static function (mixed ...$args) use ($container, $serviceClass, $method): mixed {
            $service = $container->get($serviceClass);
            $callable = [$service, $method];

            return is_callable($callable) ? $callable(...$args) : ($args[0] ?? null);
        }, $priority, $acceptedArgs);
    }
}
