<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Reading\Application\DTO\PageToRecognize;
use App\Reading\Application\Port\PageRecognitionStoreInterface;
use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Shared\Infrastructure\Doctrine\IndexedText;
use App\Tests\Functional\Auth\SetsUpGuests;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Application\Port\Document\PagePictureFailedException;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PagePicturesInterface;
use App\Transcode\Application\Port\Document\PageWordsInterface;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Infrastructure\PagePicture\PageWordsFile;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Pages, page texts and the original file over HTTP, with pictures that a worker drew before. */
final class IssuePageTest extends TestCase
{
    use BuildsReadingLibrary;
    use SetsUpGuests;

    private const string FILE = 'Sample.Weekly.Week.52.2026.pdf';
    private const string CONTENTS = '%PDF-1.4 sample issue';

    private string $folder;
    private string $key;
    private User $member;
    private Library $library;
    private Issue $issue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = (string) realpath(sys_get_temp_dir()) . '/magazines-' . (random_bytes(4) |> bin2hex(...));
        $this->member = $this->createTestUser();
        $this->library = $this->libraryWithFile($this->folder);
        $this->issue = $this->issue($this->publication($this->library, 'Sample Weekly'), self::FILE, pages: 12);
        $this->key = $this->scan($this->library, random_bytes(8) |> bin2hex(...));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove([
            $this->folder,
            $this->folder . '-other',
            $_SERVER['CONVERT_STORAGE_PATH'] . '/page-pictures/' . substr($this->key, 0, 2) . '/' . $this->key,
        ]);
        parent::tearDown();
    }

    public function testAPageAnswersItsPictureInTheWidthThatIsAskedFor(): void
    {
        $this->draw(9, 1600, 'narrow');
        $this->draw(9, 2400, 'wide');
        $this->draw(9, 240, 'small');

        $narrow = $this->request('/pages/9');
        self::assertSame([200, 'narrow'], [$narrow->getStatusCode(), $this->body()]);
        self::assertSame('image/jpeg', $narrow->headers->get('Content-Type'));
        self::assertSame('no-store, private', $narrow->headers->get('Cache-Control'));
        self::assertSame('nosniff', $narrow->headers->get('X-Content-Type-Options'));
        self::assertSame(200, $this->request('/pages/9?width=2400')->getStatusCode());
        self::assertSame('wide', $this->body());
        self::assertSame(200, $this->request('/pages/9?width=240')->getStatusCode());
        self::assertSame('small', $this->body());
    }

    public function testAPageThatIsReadBringsTheSmallPicturesOfTheIssueAndItsDetailsDoNot(): void
    {
        $queued = fn (): array => $this->connection()->fetchAllKeyValue('SELECT batch_key, waiting FROM page_picture_batches');
        $this->draw(9, 1600, 'picture');

        self::assertSame(200, $this->request('')->getStatusCode());
        self::assertSame([], $queued());

        self::assertSame(200, $this->request('/pages/9')->getStatusCode());
        self::assertSame([$this->key . '-240-1' => null], $queued(), 'Nobody waits for them.');
    }

    public function testPagesAreNamedByTheScannedContentWithinItsLibrary(): void
    {
        $sources = [];
        $pictures = $this->pagesOfTheWorker();
        $pictures->method('page')->willReturnCallback(static function (DocumentSource $source) use (&$sources): never {
            $sources[] = $source;
            throw new PagePictureBusyException();
        });
        self::getContainer()->set(PagePicturesInterface::class, $pictures);
        $other = $this->libraryWithFile($this->folder . '-other');
        $sameHash = $this->issue($this->publication($other, 'Sample Weekly'), self::FILE, pages: 12);
        $hash = '0123456789abcdef';
        $keys = [$this->scan($this->library, $hash), $this->scan($other, $hash)];

        $this->request('/pages/1');
        $this->authenticatedRequest('GET', '/api/reading/issues/' . $sameHash->getPublicId()->toString() . '/pages/1', $this->member);

        self::assertEquals([
            new DocumentSource($this->folder . '/' . self::FILE, $keys[0], 4321, 1_798_600_000),
            new DocumentSource($this->folder . '-other/' . self::FILE, $keys[1], 4321, 1_798_600_000),
        ], $sources);
        self::assertNotSame($keys[0], $keys[1], 'A file of one library with the hash of a file in another has pictures of its own.');
    }

    public function testOnlyPagesOfTheIssueAndTheOfferedWidthsAreThere(): void
    {
        foreach (['/pages/0', '/pages/13', '/pages/13/text', '/pages/13/words'] as $path) {
            $this->assertJsonResponse($this->request($path), 404);
        }
        foreach (['800', '241', 'wide', ''] as $width) {
            $refusal = $this->assertJsonResponse($this->request('/pages/1?width=' . $width), 422);
            self::assertSame('Pages are drawn 240, 1600 or 2400 pixels wide.', $refusal['error']['message']);
        }
    }

    public function testAPageThatIsReadyIsGoneForAMemberWhoLostTheLibrary(): void
    {
        $this->draw(9, 1600, 'narrow');
        self::assertSame(200, $this->request('/pages/9')->getStatusCode());

        self::getContainer()->get(LibraryAccessPortInterface::class)->revoke($this->member->getId(), $this->library->getId());

        foreach (['/pages/9', '/pages/9/text', '/pages/9/words', '/file'] as $path) {
            $this->assertJsonResponse($this->request($path), 404);
        }
        $this->assertJsonResponse($this->anonymousRequest('GET', $this->path('/pages/9')), 401);
    }

    public function testAnIssueThatCannotBeReadSaysWhyAndItsFileCanStillBeSaved(): void
    {
        $this->connection()->executeStatement(
            "UPDATE issue_copies SET condition = 'encrypted', page_count = 0 WHERE issue_id = ?",
            [$this->issue->getId()->toString()],
        );

        foreach (['/pages/1', '/pages/1/text', '/pages/1/words'] as $path) {
            $answer = $this->assertJsonResponse($this->request($path), 409, 'error');
            self::assertSame(CopyCondition::Encrypted->value, $answer['error']['details']['reason']);
        }
        self::assertSame(200, $this->request('/file')->getStatusCode());
    }

    #[DataProvider('missingPictures')]
    public function testAPageWithoutAPictureSaysWhetherToWaitOrToGiveUp(Throwable $cause, int $status, string $reason, ?string $retryAfter): void
    {
        $pictures = $this->pagesOfTheWorker();
        $pictures->method('page')->willThrowException($cause);
        self::getContainer()->set(PagePicturesInterface::class, $pictures);

        $response = $this->request('/pages/3');

        self::assertSame($reason, $this->assertJsonResponse($response, $status, 'error')['error']['details']['reason']);
        self::assertSame($retryAfter, $response->headers->get('Retry-After'));
    }

    /** @return iterable<string, array{Throwable, int, string, string|null}> */
    public static function missingPictures(): iterable
    {
        yield 'every page before it is drawn first' => [new PagePictureBusyException(), 503, 'page_not_ready', '2'];
        yield 'the page passes the limits' => [new PagePictureFailedException(DocumentOutcome::LimitReached), 502, 'page_not_drawn', null];
        yield 'the program did not run' => [new PagePictureFailedException(null), 502, 'page_not_drawn', null];
        yield 'the server cannot open PDF files safely' => [new PagePictureFailedException(DocumentOutcome::ConfinementUnavailable), 409, 'unsupported', null];
    }

    public function testAPageAnswersItsWordsWithWhatASearchFindsOnIt(): void
    {
        $this->storeText(2, "Om klimaforandring og\ngrøn energi");
        $this->keepWords(2, [
            ['text' => 'Om', 'box' => [1000, 2000, 1300, 2200], 'line' => 0, 'block' => 0],
            ['text' => 'klima-', 'box' => [1400, 2000, 2000, 2200], 'line' => 0, 'block' => 0],
            ['text' => 'forandring', 'box' => [1000, 2300, 1900, 2500], 'line' => 1, 'block' => 0],
            ['text' => 'grøn', 'box' => [1000, 3000, 1500, 3200], 'line' => 2, 'block' => 1],
            ['text' => 'energi', 'box' => [1600, 3000, 2100, 3200], 'line' => 2, 'block' => 1],
        ]);

        $plain = $this->read($this->path('/pages/2/words'), $this->member);
        $searched = $this->read($this->path('/pages/2/words?q=' . rawurlencode('klimaforandring "groen energi"')), $this->member);

        self::assertSame([2, 0], [$plain['page'], $plain['matches']]);
        self::assertSame(['text' => 'klima', 'box' => [1400, 2000, 2000, 2200], 'line' => 0, 'block' => 0, 'continues' => true, 'match' => null], $plain['words'][1]);
        self::assertSame(['Om', 'klima', 'forandring', 'grøn', 'energi'], array_column($plain['words'], 'text'));
        self::assertSame([2, [null, 1, 1, 2, 2]], [$searched['matches'], array_column($searched['words'], 'match')]);
        self::assertSame(400, $this->request('/pages/2/words?q=' . str_repeat('a', 201))->getStatusCode());
        self::assertSame('no-store, private', $this->request('/pages/2/words')->headers->get('Cache-Control'));
    }

    public function testAPageWithoutTextAnswersNoWordsAndQueuesNothing(): void
    {
        self::assertSame(['page' => 2, 'matches' => 0, 'words' => []], $this->read($this->path('/pages/2/words?q=energi'), $this->member));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM page_picture_batches'));
    }

    public function testARecognizedPageAnswersItsWordsWithoutAJobAndMakesTheIssueSearchable(): void
    {
        self::assertFalse($this->read($this->path(''), $this->member)['hasText']);
        $copy = $this->connection()->fetchAssociative('SELECT id, library_id, path, hash FROM issue_copies WHERE issue_id = ?', [$this->issue->getId()->toString()]);
        self::assertIsArray($copy);
        self::getContainer()->get(PageRecognitionStoreInterface::class)->keep(
            new PageToRecognize(Uuid::fromString($copy['id']), Uuid::fromString($copy['library_id']), $copy['path'], $copy['hash'], 4321, 1_798_600_000, page: 2),
            'klimaforandring',
            [
                ['text' => 'klima-', 'box' => [1400, 2000, 2000, 2200], 'line' => 0, 'block' => 0],
                ['text' => 'forandring', 'box' => [1000, 2300, 1900, 2500], 'line' => 1, 'block' => 0],
            ],
        );

        self::assertTrue($this->read($this->path(''), $this->member)['hasText']);
        self::assertSame('klimaforandring', $this->read($this->path('/pages/2/text'), $this->member)['text']);
        $words = $this->read($this->path('/pages/2/words?q=klimaforandring'), $this->member);
        self::assertSame(1, $words['matches']);
        self::assertSame([
            ['text' => 'klima', 'box' => [1400, 2000, 2000, 2200], 'line' => 0, 'block' => 0, 'continues' => true, 'match' => 1],
            ['text' => 'forandring', 'box' => [1000, 2300, 1900, 2500], 'line' => 1, 'block' => 0, 'continues' => false, 'match' => 1],
        ], $words['words']);
        self::assertSame([2], array_column($this->read($this->path('/search?q=klimaforandring'), $this->member)['pages'], 'page'));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM page_picture_batches'));
    }

    #[DataProvider('missingWords')]
    public function testWordsThatAreNotThereSayWhetherToWaitOrToGiveUp(Throwable $cause, int $status, string $reason, ?string $retryAfter): void
    {
        $this->storeText(3, 'grøn energi');
        $words = $this->pagesOfTheWorker();
        $words->method('words')->willThrowException($cause);
        self::getContainer()->set(PageWordsInterface::class, $words);

        $response = $this->request('/pages/3/words');

        self::assertSame($reason, $this->assertJsonResponse($response, $status, 'error')['error']['details']['reason']);
        self::assertSame($retryAfter, $response->headers->get('Retry-After'));
    }

    /** @return iterable<string, array{Throwable, int, string, string|null}> */
    public static function missingWords(): iterable
    {
        yield 'other pages come first' => [new PagePictureBusyException(), 503, 'page_not_ready', '2'];
        yield 'the page passes the limits' => [new PagePictureFailedException(DocumentOutcome::LimitReached), 502, 'words_not_read', null];
        yield 'the server cannot open PDF files safely' => [new PagePictureFailedException(DocumentOutcome::ConfinementUnavailable), 409, 'unsupported', null];
    }

    public function testAPageAnswersItsText(): void
    {
        $this->storeText(2, 'Lørdag');

        self::assertSame(['page' => 2, 'text' => 'Lørdag'], $this->read($this->path('/pages/2/text'), $this->member));
        self::assertSame(['page' => 3, 'text' => ''], $this->read($this->path('/pages/3/text'), $this->member));
    }

    public function testTheOriginalAnswersWholeAndInParts(): void
    {
        $whole = $this->request('/file');
        self::assertSame([200, self::CONTENTS], [$whole->getStatusCode(), $this->body()]);
        self::assertSame('application/pdf', $whole->headers->get('Content-Type'));
        self::assertSame('attachment', $whole->headers->get('Content-Disposition'));
        self::assertSame('no-store, private', $whole->headers->get('Cache-Control'));
        self::assertSame("default-src 'none'; sandbox", $whole->headers->get('Content-Security-Policy'));

        $this->client->setServerParameter('HTTP_RANGE', 'bytes=1-3');
        $part = $this->request('/file');
        self::assertSame([206, 'bytes 1-3/' . strlen(self::CONTENTS), 'PDF'], [$part->getStatusCode(), $part->headers->get('Content-Range'), $this->body()]);
    }

    public function testAComicHasPagesWithoutWordsAndIsSavedAsWhatItIs(): void
    {
        file_put_contents($this->folder . '/Sample Tales 012.CBR', "Rar!\x1A\x07\x01\x00");
        $comic = '/api/reading/issues/' . $this->issue($this->publication($this->library, 'Sample Tales'), 'Sample Tales 012.CBR', pages: 22)->getPublicId()->toString();

        self::assertSame(['page' => 2, 'matches' => 0, 'words' => []], $this->read($comic . '/pages/2/words?q=energi', $this->member));
        self::assertSame(['page' => 2, 'text' => ''], $this->read($comic . '/pages/2/text', $this->member));
        self::assertSame(['total' => 0, 'pages' => []], $this->read($comic . '/search?q=energi', $this->member));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM page_picture_batches'));
        self::assertSame('cbr', $this->read($comic, $this->member)['fileType']);
        $file = $this->authenticatedRequest('GET', $comic . '/file', $this->member);
        self::assertSame([200, 'application/vnd.comicbook-rar'], [$file->getStatusCode(), $file->headers->get('Content-Type')]);
    }

    public function testAGuestAndAMemberWhoseDownloadsAreOffReadButDoNotSave(): void
    {
        $this->draw(1, 1600, 'first');
        $guest = $this->createGuest(GuestAccountExpiry::Never, [$this->library->getSlug()->toString()])->user;
        self::assertSame(200, $this->request('/pages/1', $guest)->getStatusCode());
        $this->assertJsonResponse($this->request('/file', $guest), 403);

        $permission = '/api/admin/users/' . $this->member->getPublicId()->toString() . '/settings/download.allowed';
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $permission, $this->createSuperAdminUser(), ['value' => false]), 200);
        self::assertSame(200, $this->request('/pages/1')->getStatusCode());
        $this->assertJsonResponse($this->request('/file'), 403);
    }

    public function testAFileThatIsGoneIsNotFound(): void
    {
        unlink($this->folder . '/' . self::FILE);

        $this->assertJsonResponse($this->request('/file'), 404);
    }

    /** One service answers both interfaces, so a stub that takes its place has to as well. */
    private function pagesOfTheWorker(): PagePicturesInterface&PageWordsInterface&Stub
    {
        $pages = self::createStubForIntersectionOfInterfaces([PagePicturesInterface::class, PageWordsInterface::class]);
        self::assertInstanceOf(PagePicturesInterface::class, $pages);
        self::assertInstanceOf(PageWordsInterface::class, $pages);

        return $pages;
    }

    private function storeText(int $page, string $text): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO issue_page_texts (copy_id, page, text, searched) SELECT id, ?, ?, ? FROM issue_copies WHERE issue_id = ?',
            [$page, $text, IndexedText::ofAny($text), $this->issue->getId()->toString()],
        );
    }

    /** @param list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> $words */
    private function keepWords(int $page, array $words): void
    {
        $files = self::getContainer()->get(PagePictureFiles::class);
        $file = $files->scratch('test') . '/words';
        PageWordsFile::write($file, $words);
        $files->publish(PagePictureBatch::around(new DocumentSource('/media/a.pdf', $this->key, 1000, 1_798_500_000), 12, $page, null), $page, $file);
    }

    private function draw(int $page, int $width, string $picture): void
    {
        $files = self::getContainer()->get(PagePictureFiles::class);
        $file = $files->scratch('test') . '/picture.jpg';
        file_put_contents($file, $picture);
        $files->publish(PagePictureBatch::around(new DocumentSource('/media/a.pdf', $this->key, 1000, 1_798_500_000), 12, $page, $width), $page, $file);
    }

    private function libraryWithFile(string $folder): Library
    {
        mkdir($folder);
        file_put_contents($folder . '/' . self::FILE, self::CONTENTS);
        $library = Library::create('Magazines', new LibrarySlug(basename($folder)), new LibraryPath($folder), LibraryType::Publication, FilesystemType::Local);
        self::getContainer()->get(LibraryRepositoryInterface::class)->save($library);
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($this->member->getId(), $library->getId());

        return $library;
    }

    /** Records another content that no import has read yet, and returns the name of its pictures. */
    private function scan(Library $library, string $hash): string
    {
        $this->connection()->executeStatement(
            'UPDATE library_file_index SET hash = ?, size = 4321, modified_at = 1798600000 WHERE library_id = ?',
            [$hash, $library->getId()->toString()],
        );

        return substr(hash('sha256', $library->getId()->toString() . ':' . $hash . ':2'), 0, 16);
    }

    private function request(string $path, ?User $member = null): Response
    {
        return $this->authenticatedRequest('GET', $this->path($path), $member ?? $this->member);
    }

    private function path(string $path): string
    {
        return '/api/reading/issues/' . $this->issue->getPublicId()->toString() . $path;
    }

    private function body(): string
    {
        return $this->client->getInternalResponse()->getContent();
    }
}
