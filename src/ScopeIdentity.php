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
 * Immutable projection of the tenant, actor, scopes, and scalar claims active inside one {@see RequestScope}.
 *
 * Holds identity metadata only — never raw credentials, bearer tokens, or cookies.
 */
final readonly class ScopeIdentity
{
    /** @var list<string> */
    public array $scopes;

    /** @var array<string, string|int|float|bool|null> */
    public array $claims;

    /**
     * @param list<string>                              $scopes
     * @param array<string, string|int|float|bool|null> $claims
     */
    public function __construct(
        public ?string $tenantId = null,
        public ?string $actorId = null,
        array $scopes = [],
        array $claims = [],
    ) {
        $normalized = [];
        foreach ($scopes as $scope) {
            $trimmed = trim($scope);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }
        $this->scopes = array_values(array_unique($normalized));
        $this->claims = $claims;
    }

    /**
     * Returns an unauthenticated, tenant-less identity baseline.
     */
    public static function anonymous(): self
    {
        return new self();
    }

    /**
     * True when neither tenant nor actor is bound to this identity.
     */
    public function isAnonymous(): bool
    {
        return $this->tenantId === null && $this->actorId === null;
    }

    /**
     * True when the given scope string is present in this identity.
     */
    public function hasScope(string $scope): bool
    {
        return \in_array($scope, $this->scopes, true);
    }

    /**
     * Returns a new identity with the supplied tenant identifier.
     */
    public function withTenant(?string $tenantId): self
    {
        return new self($tenantId, $this->actorId, $this->scopes, $this->claims);
    }

    /**
     * Returns a new identity with the supplied actor identifier.
     */
    public function withActor(?string $actorId): self
    {
        return new self($this->tenantId, $actorId, $this->scopes, $this->claims);
    }

    /**
     * Returns a new identity carrying the supplied scopes.
     *
     * @param list<string> $scopes
     */
    public function withScopes(array $scopes): self
    {
        return new self($this->tenantId, $this->actorId, $scopes, $this->claims);
    }

    /**
     * Returns a new identity with one additional or replaced scalar claim.
     */
    public function withClaim(string $key, string|int|float|bool|null $value): self
    {
        $claims = $this->claims;
        $claims[$key] = $value;

        return new self($this->tenantId, $this->actorId, $this->scopes, $claims);
    }

    /**
     * Serializes the identity into a deterministic associative array.
     *
     * @return array{tenant_id: ?string, actor_id: ?string, scopes: list<string>, claims: array<string, string|int|float|bool|null>}
     */
    public function toArray(): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'actor_id' => $this->actorId,
            'scopes' => $this->scopes,
            'claims' => $this->claims,
        ];
    }
}
