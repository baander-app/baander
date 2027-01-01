<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\VideoMatch;

use App\Catalog\Application\Port\EpisodeCreditsInterface;
use App\Catalog\Application\Port\PersonCreditPortInterface;
use App\Catalog\Application\Port\PersonCreditTargetInput;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Repository\TvCatalogRepositoryInterface;
use App\Catalog\Domain\Repository\VideoMatchStateRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

#[AsAlias(EpisodeCreditsInterface::class)]
final readonly class EpisodeCredits implements EpisodeCreditsInterface
{
    /** The credits of about four episodes, which take some 50 milliseconds. */
    private const int CREDITS_AT_ONCE = 60;

    /** How long the recovery leaves the credits to the worker that matched the series. */
    private const string LEASE = '+15 minutes';

    public function __construct(
        private PersonCreditPortInterface $people,
        private TvCatalogRepositoryInterface $catalog,
        private VideoMatchStateRepositoryInterface $states,
        private TransactionPortInterface $transaction,
        private EntityManagerInterface $manager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    #[\Override]
    public function announce(TvSeries $series, array $episodes): ?DateTimeImmutable
    {
        $dueAt = $episodes === [] ? null : $this->clock->now()->modify(self::LEASE);
        $this->states->awaitEpisodeCredits($series->getId(), $dueAt);

        return $dueAt;
    }

    #[\Override]
    public function write(TvSeries $series, array $episodes, ?DateTimeImmutable $announced): bool
    {
        if ($announced === null) {
            return false;
        }
        $isChanged = false;
        $parts = [...self::parts($episodes)];
        try {
            foreach ($parts as $place => $part) {
                // A flush looks at every entity that the manager holds, and the match left the whole series in it.
                $this->manager->clear();
                $isLast = $place === array_key_last($parts);
                $written = $this->transaction->run(fn (): ?bool => $this->writePart($series->getId(), $part, $announced, $isLast));
                if ($written === null) {
                    return $isChanged;
                }
                $isChanged = $isChanged || $written;
            }
        } catch (Throwable $failure) {
            $this->logger->error('The credits of the episodes of series {series_id} are not complete; the series is refreshed for them.', [
                'series_id' => $series->getId()->toString(),
                'exception' => $failure,
            ]);
        }

        return $isChanged;
    }

    /**
     * Every writer of a match holds the series, so that no other match announces its credits before the commit.
     *
     * @param list<PersonCreditTargetInput> $episodes
     *
     * @return ?bool null when the announcement does not stand any more
     */
    private function writePart(Uuid $series, array $episodes, DateTimeImmutable $announced, bool $isLast): ?bool
    {
        if ($this->catalog->lockSeriesForPlacement($series) === null || !$this->states->isAwaitingEpisodeCredits($series, $announced)) {
            return null;
        }
        $isChanged = $this->people->syncCredits($episodes);
        if ($isLast) {
            $this->states->awaitEpisodeCredits($series, null);
        }

        return $isChanged;
    }

    /**
     * @param list<PersonCreditTargetInput> $episodes
     *
     * @return iterable<list<PersonCreditTargetInput>>
     */
    private static function parts(array $episodes): iterable
    {
        $part = [];
        $credits = 0;
        foreach ($episodes as $episode) {
            $part[] = $episode;
            // An episode without credits costs a statement too.
            $credits += 1 + count($episode->cast ?? []) + count($episode->crew ?? []);
            if ($credits >= self::CREDITS_AT_ONCE) {
                yield $part;
                $part = [];
                $credits = 0;
            }
        }
        if ($part !== []) {
            yield $part;
        }
    }
}
