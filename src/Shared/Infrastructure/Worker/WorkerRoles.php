<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Baander\Core\EnvironmentVariable;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The roles a worker process runs, carried in BAANDER_WORKER_ROLES as a comma-separated list:
 * one role, or several for a process that hosts more than one loop or consumes more than one
 * queue. A process checks its own role here instead of matching its worker ID.
 */
#[Exclude]
final class WorkerRoles
{
    public const string RELAY = 'relay';
    public const string SCHEDULER = 'scheduler';
    public const string MEDIA = 'media';
    public const string AUTOSCALER = 'autoscaler';
    public const string CONSUMER = 'consumer';
    public const string SCHEDULED_CONSUMER = 'scheduled-consumer';
    public const string NATIVE = 'native';
    private const int MAXIMUM_ROLES = 4;

    /**
     * @param list<string> $roles
     * @throws InvalidArgumentException when the list is empty, too long, repeats a role or names one outside the worker ID pattern
     */
    public static function encode(array $roles): string
    {
        if (!self::valid($roles)) {
            throw new InvalidArgumentException(sprintf('Worker roles require 1 to %d distinct names shaped like worker IDs.', self::MAXIMUM_ROLES));
        }

        return implode(',', $roles);
    }

    /**
     * The roles this process was launched with; empty when the variable is unset or malformed,
     * so every role check fails closed.
     *
     * @return list<string>
     */
    public static function fromEnvironment(): array
    {
        $raw = getenv(EnvironmentVariable::BAANDER_WORKER_ROLES);
        if (!is_string($raw)) {
            return [];
        }
        $roles = explode(',', $raw);

        return self::valid($roles) ? $roles : [];
    }

    public static function includes(string $role): bool
    {
        return in_array($role, self::fromEnvironment(), true);
    }

    /** @param list<string> $roles */
    private static function valid(array $roles): bool
    {
        if ($roles === [] || count($roles) > self::MAXIMUM_ROLES || count(array_unique($roles)) !== count($roles)) {
            return false;
        }
        foreach ($roles as $role) {
            if (preg_match('/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/D', $role) !== 1) {
                return false;
            }
        }

        return true;
    }
}
