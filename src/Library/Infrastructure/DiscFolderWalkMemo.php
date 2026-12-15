<?php

declare(strict_types=1);

namespace App\Library\Infrastructure;

use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Infrastructure\Scanner\DiscFolderMembers;
use App\Library\Infrastructure\Scanner\DiscFolderRefusal;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Keeps each folder backup's walk verdict, a refusal included, for a minute per process, so repeated source
 * lookups of one backup walk its tree at most once in that time.
 *
 * It is not a ResetInterface on purpose: the coroutine service pool would then give each request its own
 * empty memo.
 */
final class DiscFolderWalkMemo
{
    private const float LIFETIME_SECONDS = 60.0;

    /** @var array<string, array{walkedAt: float, refusal: DiscFolderRefusal|null}> */
    private array $verdicts = [];

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly int $entryLimit = DiscFolderMembers::ENTRY_LIMIT,
    ) {
    }

    /** @see DiscFolderMembers::refusal() */
    public function refusal(string $folder, DiscCandidateKind $kind, string $libraryRoot): ?DiscFolderRefusal
    {
        $now = self::seconds($this->clock->now());
        // No path holds a NUL byte, so the joined key is unambiguous.
        $key = implode("\0", [$kind->value, $libraryRoot, $folder]);
        $verdict = $this->verdicts[$key] ?? null;
        if ($verdict !== null && self::fresh($verdict['walkedAt'], $now)) {
            return $verdict['refusal'];
        }
        $refusal = DiscFolderMembers::refusal($folder, $kind, $libraryRoot, $this->entryLimit);
        $this->verdicts = array_filter(
            $this->verdicts,
            static fn (array $kept): bool => self::fresh($kept['walkedAt'], $now),
        );
        $this->verdicts[$key] = ['walkedAt' => $now, 'refusal' => $refusal];

        return $refusal;
    }

    /** A verdict from a later time, after the clock stepped back, is stale too. */
    private static function fresh(float $walkedAt, float $now): bool
    {
        $age = $now - $walkedAt;

        return $age >= 0.0 && $age < self::LIFETIME_SECONDS;
    }

    private static function seconds(DateTimeImmutable $instant): float
    {
        return (float) $instant->format('U.u');
    }
}
