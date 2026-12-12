<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Domain\Model;

use App\Party\Domain\Exception\MediaKindMismatchException;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyItemState;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PartyItemTest extends TestCase
{
    /** @return iterable<string, array{PartyKind, MediaKind}> */
    public static function playableMedia(): iterable
    {
        yield 'a video in a watch party' => [PartyKind::WatchParty, MediaKind::Video];
        yield 'a song in a jam' => [PartyKind::Jam, MediaKind::Song];
    }

    #[DataProvider('playableMedia')]
    public function testMediaOfThePartysKindIsQueued(PartyKind $kind, MediaKind $media): void
    {
        $party = SyncedPartySession::create(Uuid::v4(), $kind);
        $mediaId = Uuid::v4();
        $adder = Uuid::v4();

        $item = PartyItem::queue($party, $media, $mediaId, $adder, 3);

        self::assertTrue($party->getId()->equals($item->getSessionId()));
        self::assertSame($media, $item->getMediaKind());
        self::assertTrue($mediaId->equals($item->getMediaId()));
        self::assertTrue($adder->equals($item->getAddedBy()));
        self::assertSame(3, $item->getPosition());
        self::assertSame(ItemState::Queued, $item->getItemState());
        self::assertFalse($item->isUnavailable());
    }

    /** @return iterable<string, array{PartyKind, MediaKind, string}> */
    public static function mismatchedMedia(): iterable
    {
        yield 'a song in a watch party' => [PartyKind::WatchParty, MediaKind::Song, 'A watch party plays videos only.'];
        yield 'a video in a jam' => [PartyKind::Jam, MediaKind::Video, 'A jam plays songs only.'];
    }

    #[DataProvider('mismatchedMedia')]
    public function testMediaOfAnotherKindIsRefused(PartyKind $kind, MediaKind $media, string $message): void
    {
        $party = SyncedPartySession::create(Uuid::v4(), $kind);

        $this->expectException(MediaKindMismatchException::class);
        $this->expectExceptionMessage($message);

        PartyItem::queue($party, $media, Uuid::v4(), Uuid::v4(), 0);
    }

    public function testAnItemWhoseMediaIsGoneIsUnavailable(): void
    {
        $item = PartyItem::reconstitute(new PartyItemState(
            id: Uuid::v4(),
            sessionId: Uuid::v4(),
            position: 0,
            mediaKind: MediaKind::Video,
            mediaId: null,
            state: ItemState::Queued,
            addedBy: null,
            addedAt: new DateTimeImmutable(),
        ));

        self::assertTrue($item->isUnavailable());
        self::assertNull($item->getAddedBy());
    }
}
