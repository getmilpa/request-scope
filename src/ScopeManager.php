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
 * Worker-lived lifecycle coordinator that opens a fresh {@see RequestScope} for each HTTP request or job
 * and tears down every scoped service, {@see ResettableInterface} collaborator, and reset hook inside `finally`.
 *
 * Teardown isolates failures: if one resettable throws, all remaining resettables and hooks still run,
 * and an aggregate {@see ScopeResetException} is raised so persistent workers know to recycle instead of
 * serving the next tenant on dirty state.
 */
final class ScopeManager
{
    /** @var array<string, ResettableInterface> */
    private array $resettables = [];

    /** @var array<string, \Closure(RequestScope): object> */
    private array $factories = [];

    /** @var array<string, \Closure(): void> */
    private array $resetHooks = [];

    private int $completedRuns = 0;

    /**
     * Registers a worker-lived stateful collaborator to be reset after every execution.
     */
    public function registerResettable(ResettableInterface $service, ?string $name = null): self
    {
        $key = $name !== null && trim($name) !== ''
            ? trim($name)
            : $service::class . '#' . spl_object_id($service);
        $this->resettables[$key] = $service;

        return $this;
    }

    /**
     * Registers a lazy factory instantiated at most once per {@see RequestScope} and discarded on teardown.
     *
     * @param callable(RequestScope): object $factory
     */
    public function registerFactory(string $id, callable $factory): self
    {
        $trimmed = trim($id);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Scoped factory identifier cannot be empty.');
        }
        $this->factories[$trimmed] = \Closure::fromCallable($factory);

        return $this;
    }

    /**
     * Registers an explicit named cleanup callback invoked during teardown for third-party collaborators.
     *
     * @param callable(): void $hook
     */
    public function registerResetHook(string $name, callable $hook): self
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Reset hook name cannot be empty.');
        }
        $this->resetHooks[$trimmed] = \Closure::fromCallable($hook);

        return $this;
    }

    /**
     * Executes `$callback` inside a fresh isolated {@see RequestScope} and resets all state in `finally`.
     *
     * @template T
     *
     * @param callable(RequestScope): T $callback
     *
     * @return T
     *
     * @throws ScopeResetException when any scope-local resettable, worker resettable, or reset hook fails
     */
    public function run(callable $callback, ?ScopeIdentity $identity = null, ?string $scopeId = null): mixed
    {
        $id = $scopeId !== null && trim($scopeId) !== '' ? trim($scopeId) : 'scope_' . bin2hex(random_bytes(8));
        $scope = new RequestScope($id, $identity ?? ScopeIdentity::anonymous(), $this->factories);
        $callbackError = null;

        try {
            return CurrentScope::withScope($scope, $callback);
        } catch (\Throwable $error) {
            $callbackError = $error;

            throw $error;
        } finally {
            $resetErrors = $this->teardown($scope);
            ++$this->completedRuns;
            if ($resetErrors !== []) {
                throw new ScopeResetException($resetErrors, $callbackError);
            }
        }
    }

    /**
     * Total number of scoped executions completed (including failed executions that were torn down).
     */
    public function completedRuns(): int
    {
        return $this->completedRuns;
    }

    /**
     * Number of worker-lived {@see ResettableInterface} collaborators registered on this manager.
     */
    public function resettableCount(): int
    {
        return \count($this->resettables);
    }

    /**
     * Runs scope close, all worker resettables, and all reset hooks without letting one error skip the rest.
     *
     * @return array<string, \Throwable>
     */
    private function teardown(RequestScope $scope): array
    {
        $errors = $scope->close();

        foreach (array_reverse($this->resettables, true) as $label => $resettable) {
            try {
                $resettable->reset();
            } catch (\Throwable $error) {
                $errors['resettable:' . $label] = $error;
            }
        }

        foreach (array_reverse($this->resetHooks, true) as $name => $hook) {
            try {
                $hook();
            } catch (\Throwable $error) {
                $errors['hook:' . $name] = $error;
            }
        }

        return $errors;
    }
}
