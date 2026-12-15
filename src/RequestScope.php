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

use Psr\Container\ContainerInterface;

/**
 * Isolated execution scope for a single HTTP request or background job inside a persistent PHP worker.
 *
 * Holds per-execution {@see ScopeIdentity}, arbitrary attributes, and PSR-11 scoped services instantiated
 * on demand from factories or bound directly via {@see self::set()}. Once torn down via {@see self::close()},
 * every read or mutation fails closed with {@see ScopeClosedException} so lingering references cannot leak state.
 */
final class RequestScope implements ContainerInterface
{
    /** @var array<string, object> */
    private array $services = [];

    /** @var array<string, mixed> */
    private array $attributes = [];

    private bool $closed = false;

    /**
     * @param array<string, \Closure(self): object> $factories
     */
    public function __construct(
        private readonly string $id,
        private ScopeIdentity $identity = new ScopeIdentity(),
        private array $factories = [],
    ) {
    }

    /**
     * Returns the unique identifier of this request or job scope.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Returns the active identity bound to this scope.
     *
     * @throws ScopeClosedException when the scope has already been closed
     */
    public function identity(): ScopeIdentity
    {
        $this->assertOpen();

        return $this->identity;
    }

    /**
     * Replaces the active identity for the remainder of this scope.
     *
     * @throws ScopeClosedException when the scope has already been closed
     */
    public function setIdentity(ScopeIdentity $identity): void
    {
        $this->assertOpen();
        $this->identity = $identity;
    }

    /**
     * Resolves a scoped service instance, invoking its registered factory once for this scope when needed.
     *
     * @throws ScopeClosedException          when the scope has already been closed
     * @throws ScopeServiceNotFoundException when no instance or factory exists for `$id`
     */
    public function get(string $id): mixed
    {
        $this->assertOpen();
        if (\array_key_exists($id, $this->services)) {
            return $this->services[$id];
        }
        if (\array_key_exists($id, $this->factories)) {
            $instance = ($this->factories[$id])($this);
            $this->services[$id] = $instance;

            return $instance;
        }

        throw new ScopeServiceNotFoundException(\sprintf('Service "%s" is not registered in request scope "%s".', $id, $this->id));
    }

    /**
     * True when `$id` is bound in this scope or has a registered scoped factory.
     *
     * @throws ScopeClosedException when the scope has already been closed
     */
    public function has(string $id): bool
    {
        $this->assertOpen();

        return \array_key_exists($id, $this->services) || \array_key_exists($id, $this->factories);
    }

    /**
     * Binds an object instance exclusively into this execution scope.
     *
     * @throws ScopeClosedException when the scope has already been closed
     */
    public function set(string $id, object $service): void
    {
        $this->assertOpen();
        $this->services[$id] = $service;
    }

    /**
     * Stores an arbitrary request- or job-local attribute.
     *
     * @throws ScopeClosedException when the scope has already been closed
     */
    public function setAttribute(string $key, mixed $value): void
    {
        $this->assertOpen();
        $this->attributes[$key] = $value;
    }

    /**
     * Reads a scope-local attribute or returns `$default` when absent.
     *
     * @throws ScopeClosedException when the scope has already been closed
     */
    public function attribute(string $key, mixed $default = null): mixed
    {
        $this->assertOpen();

        return \array_key_exists($key, $this->attributes) ? $this->attributes[$key] : $default;
    }

    /**
     * True when the named attribute exists in this scope (even if its value is `null`).
     *
     * @throws ScopeClosedException when the scope has already been closed
     */
    public function hasAttribute(string $key): bool
    {
        $this->assertOpen();

        return \array_key_exists($key, $this->attributes);
    }

    /**
     * Returns all attributes currently stored in this scope.
     *
     * @return array<string, mixed>
     *
     * @throws ScopeClosedException when the scope has already been closed
     */
    public function attributes(): array
    {
        $this->assertOpen();

        return $this->attributes;
    }

    /**
     * True after {@see self::close()} has torn down this scope.
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Tears down this scope, resets every scope-local {@see ResettableInterface} instance,
     * wipes all references, and marks the scope closed fail-closed.
     *
     * @return array<string, \Throwable> errors thrown by scope-local resettables, keyed by service id
     */
    public function close(): array
    {
        if ($this->closed) {
            return [];
        }

        $errors = [];
        $services = $this->services;
        $this->services = [];
        $this->attributes = [];
        $this->factories = [];
        $this->identity = ScopeIdentity::anonymous();
        $this->closed = true;

        foreach (array_reverse($services, true) as $serviceId => $service) {
            if (!$service instanceof ResettableInterface) {
                continue;
            }
            try {
                $service->reset();
            } catch (\Throwable $error) {
                $errors['scope:' . $serviceId] = $error;
            }
        }

        return $errors;
    }

    /**
     * Fails closed when this scope has already been torn down.
     */
    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new ScopeClosedException(\sprintf('Request scope "%s" is closed and cannot be accessed across executions.', $this->id));
        }
    }
}
