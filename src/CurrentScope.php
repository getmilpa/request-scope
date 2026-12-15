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
 * Explicit process-local stack of active {@see RequestScope} instances managed strictly by {@see ScopeManager}.
 *
 * Supports nested scopes (e.g. a synchronous sub-task inside an HTTP request) and restores the previous
 * frame inside `finally`, guaranteeing zero leakage back to outer scopes or subsequent requests on the same PID.
 */
final class CurrentScope
{
    /** @var list<RequestScope> */
    private static array $stack = [];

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
        $count = \count(self::$stack);

        return $count > 0 ? self::$stack[$count - 1] : null;
    }

    /**
     * True when at least one {@see RequestScope} is currently active.
     */
    public static function isActive(): bool
    {
        return self::$stack !== [];
    }

    /**
     * Returns the current nesting depth (`0` outside any scope).
     */
    public static function depth(): int
    {
        return \count(self::$stack);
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
        self::$stack[] = $scope;
        try {
            return $callback($scope);
        } finally {
            array_pop(self::$stack);
        }
    }
}
