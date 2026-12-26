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
use Milpa\RequestScope\ScopeIdentity;
use Milpa\RequestScope\ScopeManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Interleave callers in an order that cannot be unwound by one process-wide stack. */
final class ConcurrentScopeTest extends TestCase
{
    public function testEachFiberResumesWithItsOwnTenantAndService(): void
    {
        $manager = (new ScopeManager())->registerFactory('unit', static fn (): object => new \stdClass());
        $a = $this->tenant($manager, 'a');
        $b = $this->tenant($manager, 'b');

        $first = $a->start();
        self::assertFalse(CurrentScope::isActive());
        $second = $b->start();
        self::assertNotSame($first, $second);
        self::assertNull(CurrentScope::find());
        self::assertSame(0, CurrentScope::depth());

        self::assertSame($first, $a->resume());
        self::assertSame($second, $b->resume());
        $a->resume();
        self::assertSame('a', $a->getReturn());
        self::assertSame(1, $manager->completedRuns());
        $b->resume();
        self::assertSame('b', $b->getReturn());
        self::assertSame(2, $manager->completedRuns());
        self::assertIdle();
    }

    public function testFailureInOneFiberLeavesTheOtherSuspendedScopeIntact(): void
    {
        $manager = (new ScopeManager())->registerFactory('unit', static fn (): object => new \stdClass());
        $a = $this->tenant($manager, 'a');
        $b = $this->tenant($manager, 'b');
        $a->start();
        $service = $b->start();
        $failure = new \DomainException('Tenant A stopped.');
        try {
            $a->throw($failure);
            self::fail('The exception must propagate out of the failing fiber.');
        } catch (\DomainException $error) {
            self::assertSame($failure, $error);
        }

        self::assertTrue($a->isTerminated());
        self::assertTrue($b->isSuspended());
        self::assertSame(1, $manager->completedRuns());
        self::assertFalse(CurrentScope::isActive());
        self::assertSame(0, CurrentScope::depth());
        self::assertCount(1, self::stacks());

        self::assertSame($service, $b->resume());
        $b->resume();
        self::assertSame('b', $b->getReturn());
        self::assertSame(2, $manager->completedRuns());
        self::assertIdle();
    }

    public function testNestedMainScopesStaySeparateFromAnAbandonedFiber(): void
    {
        $manager = new ScopeManager();
        $manager->run(static function (RequestScope $outer) use ($manager): void {
            self::assertSame(1, CurrentScope::depth());
            $fiber = new \Fiber(static function () use ($manager): void {
                self::assertNull(CurrentScope::find());
                $manager->run(static function (RequestScope $scope): void {
                    self::assertSame(1, CurrentScope::depth());
                    \Fiber::suspend($scope);
                });
            });
            $suspended = $fiber->start();
            self::assertInstanceOf(RequestScope::class, $suspended);
            $manager->run(static function (RequestScope $inner): void {
                self::assertSame(2, CurrentScope::depth());
                self::assertSame($inner, CurrentScope::current());
            });
            self::assertSame(1, CurrentScope::depth());
            self::assertSame($outer, CurrentScope::current());
            unset($fiber);
            self::assertTrue($suspended->isClosed());
            self::assertSame($outer, CurrentScope::current());
            self::assertSame([0], array_keys(self::stacks()));
        });
        self::assertSame(3, $manager->completedRuns());
        self::assertIdle();
    }

    /** Keep the real scheduler or the optional provider double isolated from other tests. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPositiveCoroutineIdsTakePrecedenceOverFiberIds(): void
    {
        if (class_exists('Swoole\Coroutine', false)) {
            $manager = new ScopeManager();
            \Swoole\Coroutine\run(static function () use ($manager): void {
                $manager->run(static function (RequestScope $scope): void {
                    $fiber = new \Fiber(CurrentScope::current(...));
                    $fiber->start();
                    self::assertSame($scope, $fiber->getReturn());
                });
            });
            self::assertSame(1, $manager->completedRuns());
            self::assertIdle();

            return;
        }
        class_alias(CoroutineId::class, 'Swoole\Coroutine');
        $manager = new ScopeManager();
        CoroutineId::$id = 4;
        $manager->run(static function (RequestScope $outer) use ($manager): void {
            $fiber = new \Fiber(static function () use ($outer, $manager): void {
                self::assertSame($outer, CurrentScope::current());
                CoroutineId::$id = 7;
                self::assertNull(CurrentScope::find());
                $manager->run(static function (RequestScope $inner): void {
                    self::assertSame(1, CurrentScope::depth());
                    self::assertSame($inner, CurrentScope::current());
                });
                foreach ([0, -1] as $id) {
                    CoroutineId::$id = $id;
                    self::assertFalse(CurrentScope::isActive());
                    $manager->run(static function () use ($id): void {
                        self::assertSame(1, CurrentScope::depth());
                        \Fiber::suspend($id);
                    });
                }
            });
            self::assertSame(0, $fiber->start());
            self::assertFalse(CurrentScope::isActive());
            self::assertSame(-1, $fiber->resume());
            self::assertFalse(CurrentScope::isActive());
            $fiber->resume();
            CoroutineId::$id = 4;
            self::assertSame($outer, CurrentScope::current());
        });
        self::assertIdle();
    }

    /** @return \Fiber<null, mixed, mixed, ?string> */
    private function tenant(ScopeManager $manager, string $tenant): \Fiber
    {
        $identity = new ScopeIdentity(tenantId: $tenant);

        return new \Fiber(static fn (): ?string => $manager->run(static function (RequestScope $scope) use ($identity): ?string {
            $service = $scope->get('unit');
            $scope->setAttribute('owner', $identity->tenantId);
            for ($turn = 0; $turn < 3; ++$turn) {
                self::assertTrue(CurrentScope::isActive());
                self::assertSame(1, CurrentScope::depth());
                self::assertSame($scope, CurrentScope::current());
                self::assertSame($identity, CurrentScope::identity());
                self::assertSame($identity->tenantId, CurrentScope::current()->attribute('owner'));
                self::assertSame($service, CurrentScope::current()->get('unit'));
                if ($turn < 2) {
                    \Fiber::suspend($service);
                }
            }

            return CurrentScope::identity()->tenantId;
        }, $identity));
    }

    /** @return array<int|string, list<RequestScope>> */
    private static function stacks(): array
    {
        return (new \ReflectionProperty(CurrentScope::class, 'stacks'))->getValue();
    }

    private static function assertIdle(): void
    {
        self::assertFalse(CurrentScope::isActive());
        self::assertNull(CurrentScope::find());
        self::assertSame(0, CurrentScope::depth());
        self::assertSame([], self::stacks());
    }
}

/** Test-only stand-in installed in one isolated process. */
final class CoroutineId
{
    public static int $id = -1;

    public static function getCid(): int
    {
        return self::$id;
    }
}
