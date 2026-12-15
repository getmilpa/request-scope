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
 * Aggregate failure thrown when one or more resettables or reset hooks fail during scope teardown.
 *
 * Every remaining resettable and hook still executes before this exception is raised so clean
 * collaborators are never skipped, and persistent workers receive an unmistakable signal to recycle.
 */
final class ScopeResetException extends \RuntimeException
{
    /**
     * @param array<string, \Throwable> $errors map of collaborator/hook label to the failure it threw
     */
    public function __construct(
        private readonly array $errors,
        ?\Throwable $previous = null,
    ) {
        $labels = implode(', ', array_keys($errors));
        $count = \count($errors);

        parent::__construct(
            \sprintf('Request scope reset failed for %d collaborator(s): %s', $count, $labels),
            0,
            $previous,
        );
    }

    /**
     * Returns every failure collected during teardown, keyed by collaborator or hook label.
     *
     * @return array<string, \Throwable>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
