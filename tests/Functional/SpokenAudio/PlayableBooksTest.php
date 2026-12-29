<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\Tests\Functional\TestCase;

final class PlayableBooksTest extends TestCase
{
    use BuildsAudiobookLibrary;

    private User $member;
    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library($this->member);
    }

    public function testABookPlaysAsOneItemOfTheFilesThatAreThere(): void
    {
        $book = $this->book($this->library, new BookFacts(title: 'Salt Road', authors: ['N. O. Ellis', 'Søren Holm']), ['Salt Road/01 - Arrival.mp3', 'Salt Road/02 - Winter.mp3', 'Salt Road/03 - Thaw.mp3']);
        $files = $this->filesOf($book);
        $this->removeFromDisk($files[1]);

        $item = $this->items()->item($book->getPublicId());

        self::assertNotNull($item);
        self::assertTrue($item->libraryId->equals($this->library->getId()));
        self::assertSame(['Salt Road', 'N. O. Ellis, Søren Holm', null], [$item->title, $item->byline, $item->cover]);
        self::assertEquals([$files[0]->getPublicId(), $files[2]->getPublicId()], array_column($item->files, 'publicId'));
        self::assertSame([[0, 60_000], [60_000, 120_000]], array_map(null, array_column($item->chapters, 'startMs'), array_column($item->chapters, 'endMs')));
        self::assertEquals($this->library->getId(), $this->items()->libraryOf($book->getPublicId()));

        $file = $this->items()->file($files[2]->getPublicId());
        self::assertInstanceOf(SpokenFile::class, $file);
        self::assertEquals($item->files[1], $file);
        self::assertSame([$files[2]->getPath(), $files[2]->getHash(), 60_000], [$file->path, $file->sourceHash, $file->lengthMs]);
        self::assertNull($this->items()->file($files[1]->getPublicId()), 'The file is gone.');
    }

    public function testABookWithoutAFileDoesNotPlay(): void
    {
        $gone = $this->book($this->library, new BookFacts(title: 'Gone'), ['Gone/01.mp3'], available: false);

        self::assertNull($this->items()->item($gone->getPublicId()));
        self::assertNull($this->items()->item(new PublicId()));
        self::assertNull($this->items()->libraryOf(new PublicId()));
        self::assertNull($this->items()->file(new PublicId()));
    }

    public function testAMemberGetsTheItemOfAnOpenLibraryAndNoOther(): void
    {
        $book = $this->book($this->library, new BookFacts(title: 'Salt Road'), ['Salt Road/01.mp3', 'Salt Road/02.mp3']);
        $foreign = $this->book($this->library(), new BookFacts(title: 'Foreign'), ['Foreign/01.mp3']);

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', $this->path($book->getPublicId()), $this->member), 200, 'data')['data'];

        self::assertSame(['Salt Road', 120], [$data['title'], $data['duration']]);
        self::assertSame([0, 60], array_column($data['files'], 'start'));
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($foreign->getPublicId()), $this->member)->getStatusCode());
    }

    private function path(PublicId $item): string
    {
        return '/api/spoken-items/' . $item->toString();
    }

    private function items(): SpokenItemsInterface
    {
        return self::getContainer()->get(SpokenItemsInterface::class);
    }
}
