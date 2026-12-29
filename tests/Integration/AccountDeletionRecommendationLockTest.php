<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\ValueObject\RecommendationOrigin;
use App\Recommendation\Infrastructure\Doctrine\Repository\RecommendationRepository;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Support\FixtureTables;
use PHPUnit\Framework\TestCase;

/**
 * A member who stores a recommendation at the limit first loses the rows of items that are gone. The
 * deletion of their account waits for the account then, before it locks the member's plays, loves,
 * ratings and recommendations.
 */
final class AccountDeletionRecommendationLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['recommendations', 'albums', 'artists', 'movies', 'songs', 'videos']);
        $this->observer->executeStatement('ALTER TABLE recommendations ADD CONSTRAINT fk_recommendations_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function testARecommendationThatMakesRoomForItselfAndTheDeletionOfTheAccountBothComplete(): void
    {
        $member = $this->user('Member');
        $recommendations = new RecommendationRepository($this->manager);
        $recommendations->insertUnlessStored($this->recommendation($member['id']));
        $deletion = null;
        $wait = null;

        $this->writer->transactional(function () use ($recommendations, $member, &$deletion, &$wait): void {
            $recommendations->lockMemberRecommendations($member['id']);
            self::assertSame(1, $recommendations->deleteMemberRowsOfMissingItems($member['id']));
            $deletion = $this->start('delete', $member['email']);
            $wait = $this->awaitWait($deletion);
            self::assertTrue($recommendations->insertUnlessStored($this->recommendation($member['id'])));
        });

        self::assertNotNull($deletion);
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame('users ' . $member['id'], $wait);
        self::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM recommendations'));
    }

    private function recommendation(Uuid $member): Recommendation
    {
        return Recommendation::create('song', (new Uuid())->toString(), 'song', (new Uuid())->toString(), 0.5, $member, origin: RecommendationOrigin::Member);
    }
}
