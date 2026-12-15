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

namespace Milpa\RequestScope\Tests;

use Milpa\RequestScope\CurrentScope;
use Milpa\RequestScope\OutsideRequestScopeException;
use Milpa\RequestScope\RequestScope;
use Milpa\RequestScope\RequestScopeMiddleware;
use Milpa\RequestScope\ResettableInterface;
use Milpa\RequestScope\ScopeClosedException;
use Milpa\RequestScope\ScopeIdentity;
use Milpa\RequestScope\ScopeManager;
use Milpa\RequestScope\ScopeResetException;
use Milpa\RequestScope\Tests\Fixtures\MutableTenantStore;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * F4.3 negative and positive falsifier for persistent worker state isolation (`decisions/0649`, row `9b`).
 *
 * Proves that on the SAME PHP process (same PID and shared worker objects):
 * 1. Without `milpa/request-scope`, a mid-request exception in Tenant A leaks mutable state into Tenant B.
 * 2. With `ScopeManager` and `RequestScopeMiddleware`, Tenant A's uncaught mid-request exception still
 *    runs guaranteed `finally` teardown, leaving ZERO identity, scope, attribute, or collaborator leakage
 *    into Tenant B, while failing closed on any retained reference to Tenant A's scope.
 */
final class RequestScopeFalsifierTest extends TestCase
{
    public function testNegativeControlWithoutScopeManagerLeaksTenantAStateIntoTenantBAfterCrash(): void
    {
        $mutableStore = $this->createMutableStore();

        $runUnscoped = static function (string $tenant, string $actor, bool $crash) use ($mutableStore): array {
            $mutableStore->setCurrent($tenant, $actor);
            $mutableStore->appendAudit($tenant . ':' . $actor);
            if ($crash) {
                throw new \RuntimeException('simulated mid-request crash for ' . $tenant);
            }

            return $mutableStore->snapshot();
        };

        try {
            $runUnscoped('tenant-alpha', 'alice', true);
            self::fail('Expected Tenant A to throw mid-request.');
        } catch (\RuntimeException) {
            // Unscoped worker catches exception and keeps serving Tenant B on the same PID.
        }

        $tenantBSnapshot = $runUnscoped('tenant-beta', 'bob', false);
        // Negative falsifier: Tenant A's audit trail leaked into Tenant B!
        self::assertContains('tenant-alpha:alice', $tenantBSnapshot['audit']);
    }

    public function testTwoTenantsOnSamePidWithMidRequestExceptionLeakZeroIdentityOrState(): void
    {
        $mutableStore = $this->createMutableStore();
        $scopedInstances = [];
        $hookResets = 0;

        $manager = (new ScopeManager())
            ->registerResettable($mutableStore, 'tenant-store')
            ->registerFactory('unit-of-work', static function (RequestScope $scope) use (&$scopedInstances): object {
                $uow = new class ($scope->identity()->tenantId) implements ResettableInterface {
                    public bool $resetCalled = false;

                    /** @var list<string> */
                    public array $pendingWrites = [];

                    public function __construct(public readonly ?string $ownerTenant)
                    {
                    }

                    public function reset(): void
                    {
                        $this->pendingWrites = [];
                        $this->resetCalled = true;
                    }
                };
                $scopedInstances[] = $uow;

                return $uow;
            })
            ->registerResetHook('external-context', static function () use (&$hookResets): void {
                ++$hookResets;
            });

        $middleware = new RequestScopeMiddleware(
            manager: $manager,
            identityResolver: static fn (ServerRequestInterface $request): ScopeIdentity => new ScopeIdentity(
                tenantId: \is_string($request->getAttribute('tenant_id')) ? $request->getAttribute('tenant_id') : null,
                actorId: \is_string($request->getAttribute('actor_id')) ? $request->getAttribute('actor_id') : null,
                scopes: \is_array($request->getAttribute('scopes')) ? array_values(array_filter($request->getAttribute('scopes'), '\is_string')) : [],
                claims: ['pid' => getmypid() ?: 0],
            ),
        );

        $leakedScopeRef = null;
        $handler = new class ($mutableStore, $leakedScopeRef) implements RequestHandlerInterface {
            public ?RequestScope $capturedRef = null;

            public function __construct(
                private readonly MutableTenantStore $store,
                ?RequestScope &$ref,
            ) {
                $this->capturedRef = $ref;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $scope = $request->getAttribute(RequestScopeMiddleware::ATTRIBUTE);
                \assert($scope instanceof RequestScope);
                $identity = CurrentScope::identity();
                $scope->setAttribute('request_path', $request->getUri()->getPath());

                $uow = $scope->get('unit-of-work');
                \assert(\is_object($uow) && property_exists($uow, 'pendingWrites'));
                $uow->pendingWrites[] = (string) $identity->tenantId . ':write';

                $this->store->setCurrent((string) $identity->tenantId, (string) $identity->actorId);
                $this->store->appendAudit((string) $identity->tenantId . ':' . (string) $identity->actorId);

                if ($request->getAttribute('crash') === true) {
                    $this->capturedRef = $scope;

                    throw new \RuntimeException('uncaught mid-request failure in tenant-alpha');
                }

                $payload = [
                    'tenant' => $identity->tenantId,
                    'actor' => $identity->actorId,
                    'scopes' => $identity->scopes,
                    'attribute_path' => $scope->attribute('request_path'),
                    'store' => $this->store->snapshot(),
                    'uow_writes' => $uow->pendingWrites,
                    'uow_owner' => property_exists($uow, 'ownerTenant') ? $uow->ownerTenant : null,
                    'same_scope_cached' => $scope->get('unit-of-work') === $uow,
                ];

                return new Response(200, ['Content-Type' => 'application/json'], json_encode($payload, \JSON_THROW_ON_ERROR));
            }
        };

        $tenantARequest = (new ServerRequest('POST', '/billing/charge'))
            ->withAttribute('tenant_id', 'tenant-alpha')
            ->withAttribute('actor_id', 'alice')
            ->withAttribute('scopes', ['billing:write', 'secrets:admin'])
            ->withAttribute('crash', true);

        try {
            $middleware->process($tenantARequest, $handler);
            self::fail('Expected Tenant A request to throw mid-request.');
        } catch (\RuntimeException $error) {
            self::assertSame('uncaught mid-request failure in tenant-alpha', $error->getMessage());
        }

        // Between requests: zero active scope, zero state in mutable store, Tenant A's scope closed fail-closed.
        self::assertFalse(CurrentScope::isActive());
        self::assertNull(CurrentScope::find());
        self::assertSame(0, CurrentScope::depth());
        self::assertSame(1, $manager->completedRuns());
        self::assertSame(1, $hookResets);
        self::assertSame(['tenant' => null, 'actor' => null, 'audit' => []], $mutableStore->snapshot());
        self::assertCount(1, $scopedInstances);
        self::assertTrue($scopedInstances[0]->resetCalled);
        self::assertSame([], $scopedInstances[0]->pendingWrites);

        self::assertInstanceOf(RequestScope::class, $handler->capturedRef);
        self::assertTrue($handler->capturedRef->isClosed());
        try {
            $handler->capturedRef->identity();
            self::fail('Closed Tenant A scope must fail closed.');
        } catch (ScopeClosedException) {
            // Expected fail-closed behavior.
        }

        try {
            CurrentScope::current();
            self::fail('CurrentScope::current() outside a scope must fail closed.');
        } catch (OutsideRequestScopeException) {
            // Expected fail-closed behavior.
        }

        // Tenant B runs on the exact same PID, ScopeManager, Middleware, and mutable store.
        $tenantBRequest = (new ServerRequest('GET', '/catalog/items'))
            ->withAttribute('tenant_id', 'tenant-beta')
            ->withAttribute('actor_id', 'bob')
            ->withAttribute('scopes', ['catalog:read']);

        $response = $middleware->process($tenantBRequest, $handler);
        self::assertSame(200, $response->getStatusCode());

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('tenant-beta', $body['tenant']);
        self::assertSame('bob', $body['actor']);
        self::assertSame(['catalog:read'], $body['scopes']);
        self::assertSame('/catalog/items', $body['attribute_path']);
        self::assertSame([
            'tenant' => 'tenant-beta',
            'actor' => 'bob',
            'audit' => ['tenant-beta:bob'],
        ], $body['store']);
        self::assertSame(['tenant-beta:write'], $body['uow_writes']);
        self::assertSame('tenant-beta', $body['uow_owner']);
        self::assertTrue($body['same_scope_cached']);

        // After Tenant B completes: fresh cleanup again, two distinct scoped instances created.
        self::assertCount(2, $scopedInstances);
        self::assertNotSame($scopedInstances[0], $scopedInstances[1]);
        self::assertTrue($scopedInstances[1]->resetCalled);
        self::assertSame(2, $manager->completedRuns());
        self::assertSame(2, $hookResets);
        self::assertSame(['tenant' => null, 'actor' => null, 'audit' => []], $mutableStore->snapshot());
    }

    public function testFailingResettableDoesNotSkipRemainingCollaboratorsAndSignalsWorkerRecycle(): void
    {
        $cleanBefore = $this->createMutableStore();
        $cleanAfter = $this->createMutableStore();
        $hookRan = false;

        $failingResettable = new class () implements ResettableInterface {
            public function reset(): void
            {
                throw new \RuntimeException('resettable boom');
            }
        };

        $failingScopeLocal = new class () implements ResettableInterface {
            public function reset(): void
            {
                throw new \RuntimeException('scope-local boom');
            }
        };

        $manager = (new ScopeManager())
            ->registerResettable($cleanBefore, 'clean-before')
            ->registerResettable($failingResettable, 'broken')
            ->registerResettable($cleanAfter, 'clean-after')
            ->registerResetHook('broken-hook', static function (): void {
                throw new \RuntimeException('hook boom');
            })
            ->registerResetHook('clean-hook', static function () use (&$hookRan): void {
                $hookRan = true;
            });

        $cleanBefore->setCurrent('t1', 'a1');
        $cleanAfter->setCurrent('t1', 'a1');

        $caught = null;
        try {
            $manager->run(static function (RequestScope $scope) use ($failingScopeLocal): void {
                $scope->set('local-broken', $failingScopeLocal);

                throw new \DomainException('domain failure');
            });
        } catch (ScopeResetException $error) {
            $caught = $error;
        }
        self::assertInstanceOf(ScopeResetException::class, $caught);
        self::assertInstanceOf(\DomainException::class, $caught->getPrevious());
        self::assertSame('domain failure', $caught->getPrevious()->getMessage());
        $errors = $caught->errors();
        self::assertArrayHasKey('scope:local-broken', $errors);
        self::assertArrayHasKey('resettable:broken', $errors);
        self::assertArrayHasKey('hook:broken-hook', $errors);
        self::assertCount(3, $errors);

        // Even though three teardowns failed, both healthy collaborators and the healthy hook STILL ran!
        self::assertSame(['tenant' => null, 'actor' => null, 'audit' => []], $cleanBefore->snapshot());
        self::assertSame(['tenant' => null, 'actor' => null, 'audit' => []], $cleanAfter->snapshot());
        self::assertTrue($hookRan);
        self::assertFalse(CurrentScope::isActive());
    }

    private function createMutableStore(): MutableTenantStore
    {
        return new MutableTenantStore();
    }
}
