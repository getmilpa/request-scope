<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa Request Scope

> Opt-in **per-request and per-job state isolation**, **PSR-11 scoped services**, immutable **`ScopeIdentity`**, **PSR-15 middleware**, and guaranteed **`finally` teardown** for persistent PHP workers — zero overhead when off, zero cross-tenant leakage, PHPStan Level 8 clean.

[![CI](https://github.com/getmilpa/request-scope/actions/workflows/ci.yml/badge.svg)](https://github.com/getmilpa/request-scope/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/milpa/request-scope.svg)](https://packagist.org/packages/milpa/request-scope)
[![PHP](https://img.shields.io/badge/php-%E2%89%A5%208.3-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)
[![Docs](https://img.shields.io/badge/docs-API%20reference-blue.svg)](https://getmilpa.github.io/request-scope/)

## Install

```bash
composer require milpa/request-scope
```

Or via Milpa's governed capability path:

```bash
php bin/coa capabilities:enable request-scope --sign
```

## Quick Start

### 1. Persistent HTTP Worker (PSR-15)

```php
use Milpa\RequestScope\RequestScope;
use Milpa\RequestScope\RequestScopeMiddleware;
use Milpa\RequestScope\ScopeIdentity;
use Milpa\RequestScope\ScopeManager;
use Psr\Http\Message\ServerRequestInterface;

$scopes = (new ScopeManager())
    ->registerResettable($mutableCollaborator)
    ->registerFactory(UnitOfWork::class, static fn (RequestScope $scope): object => new UnitOfWork())
    ->registerResetHook('external-buffer', static function () use ($buffer): void {
        $buffer->clear();
    });

$middleware = new RequestScopeMiddleware(
    manager: $scopes,
    identityResolver: static fn (ServerRequestInterface $request): ScopeIdentity => new ScopeIdentity(
        tenantId: is_string($request->getAttribute('tenant_id')) ? $request->getAttribute('tenant_id') : null,
        actorId: is_string($request->getAttribute('actor_id')) ? $request->getAttribute('actor_id') : null,
    ),
);
```

Inside any downstream handler:

```php
$scope = $request->getAttribute(RequestScope::class);
$identity = $scope->identity();
$uow = $scope->get(UnitOfWork::class);
```

### 2. Long-Running Job or Worker Loop

```php
$result = $scopes->run(
    callback: static function (RequestScope $scope): array {
        return ['tenant' => $scope->identity()->tenantId];
    },
    identity: new ScopeIdentity(tenantId: 'tenant-1', actorId: 'worker-1'),
);
```

### Concurrent requests

Start a separate `ScopeManager::run()` for each concurrent request. A positive
Swoole coroutine ID selects its stack. Outside an active coroutine, each
PHP Fiber has its own stack and synchronous code uses the main stack.
Nested calls restore the previous scope even after exceptions.

Register per-request state through `registerFactory()`. A worker-wide mutable
singleton remains shared, even when its reset hook runs after each request.

## Public API

| Class or Interface | Role |
| --- | --- |
| `Milpa\RequestScope\ResettableInterface` | Contract for worker-lived mutable collaborators cleared after every run |
| `Milpa\RequestScope\ScopeIdentity` | Immutable tenant, actor, scopes, and scalar claims projection |
| `Milpa\RequestScope\RequestScope` | Isolated PSR-11 container, identity holder, and attributes bag per execution |
| `Milpa\RequestScope\ScopeManager` | Worker-lived lifecycle coordinator with error-isolated `finally` teardown |
| `Milpa\RequestScope\CurrentScope` | Stack for the current coroutine, Fiber or main execution (`current()`, `find()`, `identity()`, `depth()`) |
| `Milpa\RequestScope\RequestScopeMiddleware` | Opt-in PSR-15 middleware exposing `RequestScope` on the request |
| `Milpa\RequestScope\ScopeResetException` | Aggregate error carrying every collaborator failure during teardown |
| `Milpa\RequestScope\ScopeClosedException` | Fail-closed error on post-teardown access to a closed `RequestScope` |
| `Milpa\RequestScope\OutsideRequestScopeException` | Fail-closed error when reading `CurrentScope` outside `ScopeManager::run()` |
| `Milpa\RequestScope\ScopeServiceNotFoundException` | PSR-11 `NotFoundExceptionInterface` for unknown scoped services |

## License

Apache-2.0 — see [LICENSE](LICENSE).

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=request-scope)**.
