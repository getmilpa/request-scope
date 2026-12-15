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
use Milpa\RequestScope\RequestScope;
use Milpa\RequestScope\RequestScopeMiddleware;
use Milpa\RequestScope\ResettableInterface;
use Milpa\RequestScope\ScopeClosedException;
use Milpa\RequestScope\ScopeIdentity;
use Milpa\RequestScope\ScopeManager;
use Milpa\RequestScope\ScopeServiceNotFoundException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Unit and contract tests for {@see ScopeIdentity}, {@see RequestScope}, {@see CurrentScope},
 * {@see ScopeManager}, and {@see RequestScopeMiddleware}.
 */
final class ScopeAndMiddlewareTest extends TestCase
{
    public function testScopeIdentityIsImmutableNormalizesScopesAndSerializes(): void
    {
        $anon = ScopeIdentity::anonymous();
        self::assertTrue($anon->isAnonymous());
        self::assertFalse($anon->hasScope('orders:read'));

        $rich = $anon
            ->withTenant('acme')
            ->withActor('user-42')
            ->withScopes([' orders:read ', '', 'orders:write', 'orders:read'])
            ->withClaim('plan', 'pro')
            ->withClaim('tier', 2);

        self::assertTrue($anon->isAnonymous(), 'original identity remains immutable');
        self::assertFalse($rich->isAnonymous());
        self::assertSame('acme', $rich->tenantId);
        self::assertSame('user-42', $rich->actorId);
        self::assertSame(['orders:read', 'orders:write'], $rich->scopes);
        self::assertTrue($rich->hasScope('orders:read'));
        self::assertFalse($rich->hasScope('admin'));
        self::assertSame([
            'tenant_id' => 'acme',
            'actor_id' => 'user-42',
            'scopes' => ['orders:read', 'orders:write'],
            'claims' => ['plan' => 'pro', 'tier' => 2],
        ], $rich->toArray());
    }

    public function testRequestScopeSupportsPsr11AttributesIdentityUpdateAndFailClosedTeardown(): void
    {
        $scope = new RequestScope('req-1', new ScopeIdentity('t1', 'u1'), [
            'lazy' => static fn (RequestScope $s): object => (object) ['scope_id' => $s->id()],
        ]);

        self::assertSame('req-1', $scope->id());
        self::assertTrue($scope->has('lazy'));
        self::assertFalse($scope->has('missing'));

        $first = $scope->get('lazy');
        $second = $scope->get('lazy');
        self::assertSame($first, $second);
        self::assertSame('req-1', $first->scope_id);

        $bound = new \stdClass();
        $scope->set('bound', $bound);
        self::assertTrue($scope->has('bound'));
        self::assertSame($bound, $scope->get('bound'));

        $scope->setIdentity(new ScopeIdentity('t1', 'u2', ['read']));
        self::assertSame('u2', $scope->identity()->actorId);

        $scope->setAttribute('null_val', null);
        $scope->setAttribute('locale', 'es-MX');
        self::assertTrue($scope->hasAttribute('null_val'));
        self::assertNull($scope->attribute('null_val', 'fallback'));
        self::assertSame('fallback', $scope->attribute('absent', 'fallback'));
        self::assertSame(['null_val' => null, 'locale' => 'es-MX'], $scope->attributes());

        try {
            $scope->get('missing');
            self::fail('Expected ScopeServiceNotFoundException.');
        } catch (ScopeServiceNotFoundException $error) {
            self::assertStringContainsString('missing', $error->getMessage());
        }

        self::assertSame([], $scope->close());
        // Idempotent second close returns empty array.
        self::assertCount(0, $scope->close());
        self::assertTrue($scope->isClosed());

        $this->expectException(ScopeClosedException::class);
        $scope->attribute('locale');
    }

    public function testNestedScopesRestoreOuterScopeOnExit(): void
    {
        $outerManager = new ScopeManager();
        $innerManager = new ScopeManager();

        $observed = $outerManager->run(static function (RequestScope $outer) use ($innerManager): array {
            self::assertSame(1, CurrentScope::depth());
            self::assertSame('outer-id', $outer->id());

            $innerTenant = $innerManager->run(static function (RequestScope $inner): ?string {
                self::assertSame(2, CurrentScope::depth());
                self::assertSame($inner, CurrentScope::current());

                return CurrentScope::identity()->tenantId;
            }, new ScopeIdentity('inner-tenant'), 'inner-id');

            self::assertSame(1, CurrentScope::depth());
            self::assertSame($outer, CurrentScope::current());

            return [
                'outer' => CurrentScope::identity()->tenantId,
                'inner' => $innerTenant,
            ];
        }, new ScopeIdentity('outer-tenant'), 'outer-id');

        self::assertSame(['outer' => 'outer-tenant', 'inner' => 'inner-tenant'], $observed);
        self::assertSame(0, CurrentScope::depth());
        self::assertFalse(CurrentScope::isActive());
    }

    public function testDisabledMiddlewareAddsZeroScopeAllocationsOrResetCalls(): void
    {
        $resetCalls = 0;
        $resettable = new class ($resetCalls) implements ResettableInterface {
            public function __construct(private int &$calls)
            {
            }

            public function reset(): void
            {
                ++$this->calls;
            }
        };

        $manager = (new ScopeManager())->registerResettable($resettable);
        self::assertSame(1, $manager->resettableCount());

        $middleware = new RequestScopeMiddleware($manager, enabled: false);
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], json_encode([
                    'attr' => $request->getAttribute(RequestScopeMiddleware::ATTRIBUTE),
                    'active' => CurrentScope::isActive(),
                ], \JSON_THROW_ON_ERROR));
            }
        };

        $response = $middleware->process(new ServerRequest('GET', '/ping'), $handler);
        self::assertSame('{"attr":null,"active":false}', (string) $response->getBody());
        self::assertSame(0, $resetCalls);
        self::assertSame(0, $manager->completedRuns());
    }

    public function testMiddlewareWithDefaultAnonymousIdentityResolverWorksOutOfTheBox(): void
    {
        $manager = new ScopeManager();
        $middleware = new RequestScopeMiddleware($manager);
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $scope = $request->getAttribute(RequestScopeMiddleware::ATTRIBUTE);
                \assert($scope instanceof RequestScope);

                return new Response(200, [], $scope->identity()->isAnonymous() ? 'anon' : 'named');
            }
        };

        $response = $middleware->process(new ServerRequest('GET', '/health'), $handler);
        self::assertSame('anon', (string) $response->getBody());
        self::assertSame(1, $manager->completedRuns());
    }

    public function testScopeManagerRejectsEmptyFactoryIdAndEmptyResetHookName(): void
    {
        $manager = new ScopeManager();

        try {
            $manager->registerFactory('   ', static fn (RequestScope $s): object => new \stdClass());
            self::fail('Expected InvalidArgumentException for empty factory id.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('empty', $error->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $manager->registerResetHook('  ', static function (): void {
        });
    }
}
