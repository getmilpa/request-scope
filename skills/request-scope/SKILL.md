---
name: request-scope
description: Isolate per-request and per-job state, tenant identity, scoped services, and guaranteed finally teardown in persistent PHP workers using milpa/request-scope.
---

# Using `milpa/request-scope`

`milpa/request-scope` is an opt-in Composer capability (`Milpa\RequestScope\*`) that keeps persistent PHP workers (FrankenPHP worker mode, RoadRunner, and background job loops) free of cross-tenant and cross-request state leaks.

## Core Pattern

1. Create one worker-lived `Milpa\RequestScope\ScopeManager` during bootstrap.
2. Register long-lived mutable collaborators implementing `Milpa\RequestScope\ResettableInterface` via `registerResettable()`.
3. Register per-request factories via `registerFactory($id, fn (RequestScope $scope): object => ...)` and third-party cleanup callbacks via `registerResetHook($name, $fn)`.
4. Wrap HTTP handling with `Milpa\RequestScope\RequestScopeMiddleware` (PSR-15) or wrap each job with `$manager->run(fn (RequestScope $scope) => ..., $identity)`.
5. Access the active scope from `$request->getAttribute(RequestScope::class)` or `CurrentScope::current()`.

## Invariants

- Never keep raw credentials or bearer tokens in `ScopeIdentity`; store only tenant id, actor id, scopes, and non-sensitive scalar claims.
- Never cache a `RequestScope` reference across executions; post-teardown access throws `ScopeClosedException`.
- Catch `ScopeResetException` in a persistent worker loop and recycle the worker process rather than serving another tenant on dirty state.
- Passing `enabled: false` to `RequestScopeMiddleware` bypasses scope creation completely for zero-cost execution.
