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

use Psr\Container\NotFoundExceptionInterface;

/**
 * PSR-11 not-found exception thrown when a service identifier is neither bound nor registered as a factory in {@see RequestScope}.
 */
final class ScopeServiceNotFoundException extends \RuntimeException implements NotFoundExceptionInterface
{
}
