<?php

/**
 * This file is part of milpa/request-scope — per-request and per-job state isolation for persistent PHP workers.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/request-scope
 */

declare(strict_types=1);

namespace Milpa\RequestScope;

/**
 * Execution-local stacks of active {@see RequestScope} instances managed strictly by {@see ScopeManager}.
 *
 * Supports nested scopes (e.g. a synchronous sub-task inside an HTTP request) and restores the previous
 * frame inside `finally`, guaranteeing zero leakage back to outer scopes or subsequent requests on the same PID.
 */
final class CurrentScope
{
    /** @var array<int|string, list<RequestScope>> */
    private static array $stacks = [];

    /** Prefer an active Swoole coroutine. Avoid autoloading optional classes on the ordinary path. */
    private static function contextKey(): int|string
    {
        if (class_exists(\Swoole\Coroutine::class, false)) {
            $cid = self::coroutineId(\Swoole\Coroutine::class);
            if ($cid !== null) {
                return 'swoole:' . $cid;
            }
        }

        $fiber = \Fiber::getCurrent();

        return $fiber === null ? 0 : 'fiber:' . spl_object_id($fiber);
    }

    /** A loaded coroutine provider may have no active scheduler or no callable ID reader. */
    private static function coroutineId(string $provider): ?int
    {
        $reader = [$provider, 'getCid'];
        $id = \is_callable($reader) ? $reader() : null;

        return \is_int($id) && $id > 0 ? $id : null;
    }

    /**
     * Returns the innermost active scope or fails closed when invoked outside {@see ScopeManager::run()}.
     *
     * @throws OutsideRequestScopeException when no request scope is active
     */
    public static function current(): RequestScope
    {
        $scope = self::find();
        if ($scope === null) {
            throw new OutsideRequestScopeException('No active RequestScope. Wrap execution in ScopeManager::run() or RequestScopeMiddleware.');
        }

        return $scope;
    }

    /**
     * Returns the active scope, or `null` when invoked outside any scope.
     */
    public static function find(): ?RequestScope
    {
        $stack = self::$stacks[self::contextKey()] ?? [];

        return $stack === [] ? null : $stack[array_key_last($stack)];
    }

    /**
     * True when at least one {@see RequestScope} is currently active.
     */
    public static function isActive(): bool
    {
        return isset(self::$stacks[self::contextKey()]);
    }

    /**
     * Returns the current nesting depth (`0` outside any scope).
     */
    public static function depth(): int
    {
        return \count(self::$stacks[self::contextKey()] ?? []);
    }

    /**
     * Returns the {@see ScopeIdentity} of the currently active scope, failing closed when none is active.
     *
     * @throws OutsideRequestScopeException when no request scope is active
     */
    public static function identity(): ScopeIdentity
    {
        return self::current()->identity();
    }

    /**
     * Executes `$callback` with `$scope` on top of the active stack and pops it unconditionally in `finally`.
     *
     * @template T
     *
     * @param callable(RequestScope): T $callback
     *
     * @return T
     */
    public static function withScope(RequestScope $scope, callable $callback): mixed
    {
        $key = self::contextKey();
        self::$stacks[$key][] = $scope;
        try {
            return $callback($scope);
        } finally {
            array_pop(self::$stacks[$key]);
            if (self::$stacks[$key] === []) {
                unset(self::$stacks[$key]);
            }
        }
    }
}
