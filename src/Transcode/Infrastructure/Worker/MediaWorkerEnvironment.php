<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\WorkerRoles;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use Baander\Core\EnvironmentVariable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class MediaWorkerEnvironment
{
    /**
     * The launch identity of a process that runs media: the media worker, a process that hosts the
     * media loop among other roles, or a media job child, which inherits its manager's identity.
     *
     * @param array<string, string>|null $environment
     */
    public static function identity(?array $environment = null): MediaWorkerIdentity
    {
        $environment ??= getenv();
        if (!self::runsMedia($environment[EnvironmentVariable::BAANDER_WORKER_ROLES] ?? '')) {
            throw new \InvalidArgumentException('Media requires private supervisor admission.');
        }
        return new MediaWorkerIdentity(
            $environment[EnvironmentVariable::BAANDER_WORKER_NAMESPACE] ?? '',
            $environment[EnvironmentVariable::BAANDER_WORKER_BOOT_ID] ?? '',
            $environment[EnvironmentVariable::BAANDER_WORKER_ID] ?? '',
            self::positiveInteger($environment[EnvironmentVariable::BAANDER_WORKER_GENERATION] ?? ''),
            self::positiveInteger($environment[EnvironmentVariable::BAANDER_WORKER_LEASE_EPOCH] ?? ''),
        );
    }

    /** Whether a role list that is well formed, as the supervisor encodes it, names media. */
    private static function runsMedia(string $roles): bool
    {
        $list = explode(',', $roles);
        try {
            WorkerRoles::encode($list);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return in_array(WorkerRoles::MEDIA, $list, true);
    }

    private static function positiveInteger(string $value): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (preg_match('/\A[1-9][0-9]*\z/D', $value) !== 1 || $integer === false) {
            throw new \InvalidArgumentException('Media requires bounded supervisor identity.');
        }
        return $integer;
    }
}
