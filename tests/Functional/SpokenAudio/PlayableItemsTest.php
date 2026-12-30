<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Media\Application\DTO\SpokenChapter;
use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookChapters;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Infrastructure\Doctrine\Query\BookTimelineQuery;
use App\Tests\Functional\TestCase;

final class PlayableItemsTest extends TestCase
{
    use BuildsPodcastLibrary;

    private const int HOUR = 3_600_000;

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

    public function testOfABookWithTooManyChaptersTheRestOfTheFilesAreAChapterEach(): void
    {
        $book = $this->book($this->library, new BookFacts(title: 'Salt Road'), ['1.mp3', '2.mp3', '3.mp3', '4.mp3'], length: self::HOUR);
        $files = $this->filesOf($book);
        foreach ($files as $index => $file) {
            $this->chapters($file, 4000, 'File ' . $index);
        }

        [$chapters, $loaded] = $this->loadedChapters($book);

        self::assertSame([$files[0]->getId()->toString(), $files[1]->getId()->toString()], $loaded);
        self::assertCount(8002, $chapters);
        self::assertSame([2 * self::HOUR, 3 * self::HOUR], [$chapters[8000]->start, $chapters[8001]->start]);
    }

    public function testTheListOfTheBookInEachOfItsFilesCountsOnce(): void
    {
        $book = $this->book($this->library, new BookFacts(title: 'Salt Road'), ['1.mp3', '2.mp3', '3.mp3'], length: self::HOUR);
        foreach ($this->filesOf($book) as $file) {
            $this->chapters($file, 4000, 'Chapter');
        }

        [$chapters, $loaded] = $this->loadedChapters($book);

        self::assertSame([$this->filesOf($book)[0]->getId()->toString()], $loaded);
        self::assertCount(4000, $chapters);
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

    public function testAnEpisodePlaysAsAnItemWhoseFileHasItsId(): void
    {
        $library = $this->podcastLibrary($this->member);
        $show = $this->show($library, 'Harbour Talk');
        $episode = $this->episode($show, 'The Old Pier', '2026-03-01');
        $this->podcasts()->replaceChapters($episode, [new Chapter('Arrival', 0, 20_000), new Chapter('Winter', 20_000, Chapter::OPEN_END)]);
        $damaged = $this->episode($show, 'Damaged', '2026-03-01', condition: AudioCondition::Damaged);

        $item = $this->items()->item($episode->getPublicId());

        self::assertNotNull($item);
        self::assertSame(['The Old Pier', 'Harbour Talk', null], [$item->title, $item->byline, $item->cover]);
        self::assertSame([['Arrival', 0, 20_000], ['Winter', 20_000, self::HOUR]], array_map(static fn (SpokenChapter $chapter): array => [$chapter->title, $chapter->startMs, $chapter->endMs], $item->chapters));
        self::assertEquals([$this->items()->file($episode->getPublicId())], $item->files);
        self::assertEquals([$episode->getPublicId(), $episode->getPublicId(), $episode->getPath()], [$item->files[0]->publicId, $item->files[0]->item, $item->files[0]->path]);
        self::assertEquals($library->getId(), $this->items()->libraryOf($episode->getPublicId()));
        self::assertSame(200, $this->authenticatedRequest('GET', $this->path($episode->getPublicId()), $this->member)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($episode->getPublicId()), $this->createTestUser('other@baander.app'))->getStatusCode());
        self::assertNull($this->items()->item($damaged->getPublicId()));

        $this->removeFromDisk($episode);
        self::assertNull($this->items()->item($episode->getPublicId()));
        self::assertNull($this->items()->file($episode->getPublicId()));
    }

    private function chapters(AudiobookFile $file, int $count, string $title): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO audiobook_chapters (file_id, position, title, start_ms, end_ms) SELECT ?, n, ? || ' ' || n, (n - 1) * 800, n * 800 FROM generate_series(1, ?) n",
            [$file->getId()->toString(), $title, $count],
        );
    }

    /** @return array{list<Chapter>, list<string>} the chapters of the book, and the IDs of the files whose lists were loaded for them */
    private function loadedChapters(Audiobook $book): array
    {
        $loaded = [];
        $books = $this->createStub(AudiobookRepositoryInterface::class);
        $books->method('findChapters')->willReturnCallback(function (array $files) use (&$loaded): array {
            array_push($loaded, ...$files);

            return $this->audiobooks()->findChapters($files);
        });
        $timelines = new BookTimelineQuery($this->connection(), $books, new BookChapters());

        return [$timelines->files([$book->getId()->toString()]) |> $timelines->chapters(...), $loaded];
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
