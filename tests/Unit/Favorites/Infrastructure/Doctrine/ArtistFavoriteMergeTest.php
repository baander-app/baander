<?php

declare(strict_types=1);

namespace App\Tests\Unit\Favorites\Infrastructure\Doctrine;

use App\Favorites\Infrastructure\Doctrine\ArtistFavoriteMerge;
use App\Shared\Domain\Model\PublicId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use PHPUnit\Framework\TestCase;

final class ArtistFavoriteMergeTest extends TestCase
{
    private const string ONE_FAVORITE_KEY = 'uniq_user_favorites_user_id_entity_type_entity_public_id';

    private int $moves = 0;

    public function testTheThirdViolationOfOneFavoritePerArtistIsRethrown(): void
    {
        $violations = [self::oneFavorite(), self::oneFavorite(), self::oneFavorite()];

        self::assertSame($violations[2], $this->failureOf($violations));
        self::assertSame(3, $this->moves);
    }

    public function testAViolationOfAnotherKeyIsRethrownWithoutAnotherAttempt(): void
    {
        $violation = self::violation('uniq_user_favorites_public_id', 'Key (public_id)=(0199bf3c-8a00-7000-8000-c4a1d0000003) already exists.');

        self::assertSame($violation, $this->failureOf([$violation]));
        self::assertSame(1, $this->moves);
    }

    /**
     * Each call of the connection's transactional() takes the next outcome: a violation is thrown,
     * and every call after the listed ones runs the move.
     *
     * @param list<UniqueConstraintViolationException> $outcomes
     */
    private function failureOf(array $outcomes): UniqueConstraintViolationException
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(function (\Closure $move) use (&$outcomes): mixed {
            ++$this->moves;
            $violation = array_shift($outcomes);
            if (null !== $violation) {
                throw $violation;
            }

            return $move();
        });
        $query = $this->createStub(Query::class);
        $query->method('setParameter')->willReturnSelf();
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $manager->method('createQuery')->willReturn($query);

        try {
            new ArtistFavoriteMerge($manager)->merge(new PublicId(), new PublicId());
        } catch (UniqueConstraintViolationException $violation) {
            return $violation;
        }
        self::fail('The merge should rethrow a unique violation.');
    }

    private static function oneFavorite(): UniqueConstraintViolationException
    {
        return self::violation(
            self::ONE_FAVORITE_KEY,
            'Key (user_id, entity_type, entity_public_id)=(0199bf3c-8a00-7000-8000-c4a1d0000001, artist, 0199bf3c-8a00-7000-8000-c4a1d0000002) already exists.',
        );
    }

    /** A unique violation as DBAL raises it from pdo_pgsql: the key on the first line, the row's values on the DETAIL line. */
    private static function violation(string $key, string $detail): UniqueConstraintViolationException
    {
        $message = 'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "' . $key . '"' . "\nDETAIL:  " . $detail;

        return new UniqueConstraintViolationException(new class ($message, '23505') extends AbstractException {}, null);
    }
}
