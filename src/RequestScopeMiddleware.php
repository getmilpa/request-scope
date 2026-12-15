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

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Opt-in PSR-15 middleware that wraps each HTTP request in an isolated {@see RequestScope}
 * managed by {@see ScopeManager} and attaches the scope to the request attribute {@see self::ATTRIBUTE}.
 *
 * When constructed with `$enabled = false`, passes requests straight through with zero allocations
 * and zero reset invocations.
 */
final readonly class RequestScopeMiddleware implements MiddlewareInterface
{
    /** PSR-7 request attribute under which the active {@see RequestScope} is exposed. */
    public const ATTRIBUTE = RequestScope::class;

    /** @var (\Closure(ServerRequestInterface): ScopeIdentity)|null */
    private ?\Closure $identityResolver;

    /**
     * @param (callable(ServerRequestInterface): ScopeIdentity)|null $identityResolver optional projector from upstream auth request attributes
     */
    public function __construct(
        private ScopeManager $manager,
        ?callable $identityResolver = null,
        private bool $enabled = true,
    ) {
        $this->identityResolver = $identityResolver === null ? null : \Closure::fromCallable($identityResolver);
    }

    /**
     * Executes the downstream PSR-15 handler inside a fresh {@see RequestScope} and resets all state in `finally`.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->enabled) {
            return $handler->handle($request);
        }

        $identity = $this->identityResolver !== null
            ? ($this->identityResolver)($request)
            : ScopeIdentity::anonymous();

        return $this->manager->run(
            static fn (RequestScope $scope): ResponseInterface => $handler->handle(
                $request->withAttribute(self::ATTRIBUTE, $scope),
            ),
            identity: $identity,
        );
    }
}
