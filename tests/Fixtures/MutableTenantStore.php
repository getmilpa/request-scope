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

namespace Milpa\RequestScope\Tests\Fixtures;

use Milpa\RequestScope\ResettableInterface;

/**
 * Stateful worker-lived collaborator fixture used to falsify cross-tenant state leaks.
 */
final class MutableTenantStore implements ResettableInterface
{
    private ?string $tenant = null;

    private ?string $actor = null;

    /** @var list<string> */
    private array $audit = [];

    public function setCurrent(string $tenant, string $actor): void
    {
        $this->tenant = $tenant;
        $this->actor = $actor;
    }

    public function appendAudit(string $entry): void
    {
        $this->audit[] = $entry;
    }

    /**
     * @return array{tenant: ?string, actor: ?string, audit: list<string>}
     */
    public function snapshot(): array
    {
        return [
            'tenant' => $this->tenant,
            'actor' => $this->actor,
            'audit' => $this->audit,
        ];
    }

    public function reset(): void
    {
        $this->tenant = null;
        $this->actor = null;
        $this->audit = [];
    }
}
