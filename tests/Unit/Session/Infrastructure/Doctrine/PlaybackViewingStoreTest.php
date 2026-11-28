<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Infrastructure\Doctrine;

use App\Session\Infrastructure\Doctrine\PlaybackViewingStore;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlaybackViewingStoreTest extends TestCase
{
    /** @return iterable<string,array{string,string,bool}> */
    public static function titleKinds(): iterable
    {
        yield 'episode' => ['episode', 'episode', true];
        yield 'movie' => ['movie', 'movie', true];
        yield 'extra' => ['extra', 'extra', true];
        yield 'movie is not an episode' => ['movie', 'episode', false];
        yield 'extra is not a movie' => ['extra', 'movie', false];
    }

    #[DataProvider('titleKinds')]
    public function testThePersistedTitleKindAndIdentityMustMatch(string $storedKind, string $reportedKind, bool $accepted): void
    {
        $member = new Uuid();
        $generation = new Uuid()->toString();
        $video = new PublicId();
        $title = new PublicId();
        $query = $this->createMock(Query::class);
        $query->expects(self::exactly(2))->method('setParameter')->willReturnCallback(function (string $key, string $value) use ($member, $generation, $query): Query {
            self::assertSame($key === 'member' ? $member->toString() : $generation, $value);
            return $query;
        });
        $query->method('getOneOrNullResult')->willReturn(['media' => [
            'kind' => 'video', 'publicId' => $video->toString(),
            'viewing' => ['titleKind' => $storedKind, 'titleId' => $title->toString()],
        ]]);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('createQuery')->willReturn($query);
        self::assertSame($accepted, new PlaybackViewingStore($manager)->accepts($member, $generation, $video, $reportedKind, $title));
    }

    public function testARetiredGenerationHasNoMatchingSession(): void
    {
        $query = $this->createStub(Query::class);
        $query->method('setParameter')->willReturnSelf();
        $query->method('getOneOrNullResult')->willReturn(null);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('createQuery')->willReturn($query);
        self::assertFalse(new PlaybackViewingStore($manager)->accepts(new Uuid(), new Uuid()->toString(), new PublicId(), 'movie', new PublicId()));
    }
}
