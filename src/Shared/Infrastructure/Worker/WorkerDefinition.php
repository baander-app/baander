<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Explicit child configuration. Process reservations admit descendants; deployment containment owns them. */
#[Exclude]
final readonly class WorkerDefinition
{
    public RestartPolicy $restartPolicy;
    /** @var list<string> */
    public array $roles;

    /**
     * @param list<string> $argv Fresh-exec argument vector; never interpreted by a shell.
     * @param array<string, string>|null $environment Complete child environment, or null to inherit.
     * @param int $descendantProcessReservation Additional process slots reserved for this role's descendants.
     * @param list<string>|null $roles Roles the child runs (WorkerRoles); null means the one role its ID names.
     */
    public function __construct(
        public string $id,
        public array $argv,
        public string $directory,
        public float $stopGraceSeconds = 30.0,
        public ?array $environment = null,
        ?RestartPolicy $restartPolicy = null,
        public int $descendantProcessReservation = 0,
        ?array $roles = null,
    ) {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Worker ID must start with a letter and contain at most 64 letters, digits, dots, underscores or hyphens.');
        }
        if ($argv === [] || $argv[0] === '') {
            throw new InvalidArgumentException('Worker requires a non-empty argument vector.');
        }
        foreach ($argv as $argument) {
            if (str_contains($argument, "\0")) {
                throw new InvalidArgumentException('Worker arguments must not contain NUL bytes.');
            }
        }
        if (!str_starts_with($directory, '/') || !is_dir($directory)) {
            throw new InvalidArgumentException('Worker directory must be an existing absolute directory.');
        }
        if (!is_finite($stopGraceSeconds) || $stopGraceSeconds < 0) {
            throw new InvalidArgumentException('Worker shutdown grace must be finite and non-negative.');
        }
        if ($descendantProcessReservation < 0 || $descendantProcessReservation > 4096) {
            throw new InvalidArgumentException('Worker descendant process reservation must be between 0 and 4096.');
        }
        foreach ($environment ?? [] as $name => $value) {
            if ($name === '' || str_contains($name, '=') || str_contains($name, "\0") || str_contains($value, "\0")) {
                throw new InvalidArgumentException('Worker environment names and values must be valid environment entries.');
            }
        }
        $this->restartPolicy = $restartPolicy ?? new RestartPolicy();
        $this->roles = $roles ?? [$id];
        WorkerRoles::encode($this->roles);
    }
}
