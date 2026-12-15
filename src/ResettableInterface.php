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
 * Contract for stateful collaborators that live across requests in a persistent PHP worker
 * and MUST clear all request- or job-scoped state before the next execution on the same PID.
 */
interface ResettableInterface
{
    /**
     * Resets all request- or job-scoped mutable state back to a clean baseline.
     */
    public function reset(): void;
}
