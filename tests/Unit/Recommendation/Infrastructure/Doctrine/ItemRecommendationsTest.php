<?php

declare(strict_types=1);

namespace App\Tests\Unit\Recommendation\Infrastructure\Doctrine;

use App\Recommendation\Domain\ValueObject\RecommendationType;
use App\Recommendation\Infrastructure\Doctrine\Entity\RecommendationEntity;
use App\Recommendation\Infrastructure\Doctrine\ItemRecommendations;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;

final class ItemRecommendationsTest extends TestCase
{
    private const string SAME_RECOMMENDATION_KEY = 'uniq_recommendations_source_target_name_user_id';

    private Uuid $source;

    private Uuid $target;

    /** A recommendation from the source that the manager holds; a merge that completes detaches it. */
    private RecommendationEntity $held;

    private int $moves = 0;

    /** @var list<object> */
    private array $detached = [];

    protected function setUp(): void
    {
        $this->source = new Uuid();
        $this->target = new Uuid();
        $this->held = new RecommendationEntity('artist', $this->source->toString(), 'artist', new Uuid()->toString());
    }

    public function testTheThirdViolationOfTheSameRecommendationIsRethrown(): void
    {
        $violations = [self::sameRecommendation(), self::sameRecommendation(), self::sameRecommendation()];

        self::assertSame($violations[2], $this->failureOf($violations));
        self::assertSame(3, $this->moves);
        self::assertSame([], $this->detached);
    }

    public function testAViolationOfAnotherKeyIsRethrownWithoutAnotherAttempt(): void
    {
        $violation = self::violation('uniq_recommendations_public_id', 'Key (public_id)=(0199bf3c-8a00-7000-8000-c4a1d0000003) already exists.');

        self::assertSame($violation, $this->failureOf([$violation]));
        self::assertSame(1, $this->moves);
    }

    public function testAMoveThatSucceedsOnItsThirdAttemptReleasesWhatTheManagerHoldsOfTheItem(): void
    {
        new ItemRecommendations($this->manager([self::sameRecommendation(), self::sameRecommendation()]))->move([[RecommendationType::artist(), $this->source, $this->target]]);

        self::assertSame(3, $this->moves);
        self::assertSame([$this->held], $this->detached);
    }

    /** @param list<UniqueConstraintViolationException|null> $outcomes */
    private function failureOf(array $outcomes): UniqueConstraintViolationException
    {
        try {
            new ItemRecommendations($this->manager($outcomes))->move([[RecommendationType::artist(), $this->source, $this->target]]);
        } catch (UniqueConstraintViolationException $violation) {
            return $violation;
        }
        self::fail('The merge should rethrow a unique violation.');
    }

    /**
     * Each call of the connection's transactional() takes the next outcome: a violation is thrown,
     * and null, like every call after the listed ones, runs the move.
     *
     * @param list<UniqueConstraintViolationException|null> $outcomes
     */
    private function manager(array $outcomes): EntityManagerInterface
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(function (\Closure $move) use (&$outcomes, $connection): mixed {
            ++$this->moves;
            $violation = array_shift($outcomes);
            if (null !== $violation) {
                throw $violation;
            }

            return $move($connection);
        });
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getIdentityMap')->willReturn([RecommendationEntity::class => [$this->held]]);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $manager->method('getUnitOfWork')->willReturn($unitOfWork);
        $manager->method('detach')->willReturnCallback(function (object $entity): void {
            $this->detached[] = $entity;
        });

        return $manager;
    }

    private static function sameRecommendation(): UniqueConstraintViolationException
    {
        return self::violation(
            self::SAME_RECOMMENDATION_KEY,
            'Key (source_type, source_id, target_type, target_id, name, user_id)=(artist, 0199bf3c-8a00-7000-8000-c4a1d0000001, artist, 0199bf3c-8a00-7000-8000-c4a1d0000002, default, null) already exists.',
        );
    }

    /** A unique violation as DBAL raises it from pdo_pgsql: the key on the first line, the row's values on the DETAIL line. */
    private static function violation(string $key, string $detail): UniqueConstraintViolationException
    {
        $message = 'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "' . $key . '"' . "\nDETAIL:  " . $detail;

        return new UniqueConstraintViolationException(new class ($message, '23505') extends AbstractException {}, null);
    }
}
