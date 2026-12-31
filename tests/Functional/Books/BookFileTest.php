<?php

declare(strict_types=1);

namespace App\Tests\Functional\Books;

use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Books\Domain\Model\Book;
use App\Books\Domain\ValueObject\BookFacts;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Domain\Model\Library;
use App\Tests\Fixtures\Books\ScriptedBooks;
use App\Tests\Functional\Auth\SetsUpGuests;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\Port\Document\BookBusyException;
use App\Transcode\Application\Port\Document\BookFailedException;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

/** The prepared files of a book and the original over HTTP; what is prepared is scripted. */
final class BookFileTest extends TestCase
{
    use BuildsBookLibrary;
    use SetsUpGuests;

    private const string COOKIE = 'baander_book';
    private const array SECTIONS = ['Den første aften kom færgen sent.', 'Fyret blinkede to gange.'];

    private string $folder;
    private ScriptedBooks $prepared;
    private User $member;
    private Library $library;
    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = (string) realpath(sys_get_temp_dir()) . '/books-' . (random_bytes(4) |> bin2hex(...));
        new Filesystem()->mkdir($this->folder);
        $this->prepared = new ScriptedBooks();
        self::getContainer()->set(PreparedBooksInterface::class, $this->prepared);
        $this->member = $this->createTestUser();
        $this->library = $this->library($this->folder, $this->member);
        $this->book = $this->bookOnDisk('Fyrmesteren');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        parent::tearDown();
    }

    public function testAnOpenedBookSendsItsFilesToWhoeverHoldsItsCookie(): void
    {
        $address = $this->open();
        self::assertSame($this->read('/api/books/' . $this->book->getPublicId(), $this->member)['revision'], $address['revision']);
        self::assertSame("/api/books/files/{$this->book->getPublicId()}/{$address['revision']}/", $address['url']);

        $section = $this->anonymousRequest('GET', $address['url'] . '2.xhtml');
        self::assertSame([200, self::SECTIONS[1]], [$section->getStatusCode(), $this->body()]);
        self::assertSame('application/xhtml+xml', $section->headers->get('Content-Type'));
        self::assertSame(
            "default-src 'none'; img-src 'self'; font-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; sandbox allow-same-origin",
            $section->headers->get('Content-Security-Policy'),
        );
        self::assertSame('SAMEORIGIN', $section->headers->get('X-Frame-Options'));
        self::assertSame('nosniff', $section->headers->get('X-Content-Type-Options'));
        self::assertTrue($section->headers->hasCacheControlDirective('private'));
        self::assertTrue($section->headers->hasCacheControlDirective('immutable'));
        $left = new \DateTimeImmutable($address['expiresAt'])->getTimestamp() - time();
        self::assertEqualsWithDelta($left, (int) $section->headers->getCacheControlDirective('max-age'), 5);
        self::assertSame([200, 'text/css'], [$this->anonymousRequest('GET', $address['url'] . 's/1.css')->getStatusCode(), explode(';', (string) $this->client->getResponse()->headers->get('Content-Type'))[0]]);

        $this->client->getCookieJar()->clear();
        self::assertSame(404, $this->anonymousRequest('GET', $address['url'] . '2.xhtml')->getStatusCode());
    }

    public function testTheCookieReachesTheFilesOfItsBookAloneAndNoScript(): void
    {
        $this->client->setServerParameter('HTTPS', 'on');
        $address = $this->open();
        [$cookie] = array_filter($this->client->getResponse()->headers->getCookies(), static fn (Cookie $cookie): bool => $cookie->getName() === self::COOKIE) |> array_values(...);

        self::assertSame("/api/books/files/{$this->book->getPublicId()}/", $cookie->getPath());
        self::assertSame([true, true, 'strict', null], [$cookie->isHttpOnly(), $cookie->isSecure(), $cookie->getSameSite(), $cookie->getDomain()]);
        self::assertSame(new \DateTimeImmutable($address['expiresAt'])->getTimestamp(), $cookie->getExpiresTime());
        self::assertGreaterThan(43_000, $cookie->getMaxAge());
        self::assertLessThanOrEqual(86_400, $cookie->getMaxAge());

        $other = $this->bookOnDisk('Havnefogeden');
        $revision = $this->read('/api/books/' . $other->getPublicId(), $this->member)['revision'];
        self::assertSame(404, $this->withCookie((string) $cookie->getValue(), "/api/books/files/{$other->getPublicId()}/{$revision}/1.xhtml")->getStatusCode());
    }

    public function testACapabilityThatWasNotMadeHereOrIsOverOpensNothing(): void
    {
        $address = $this->open();
        $signatures = self::getContainer()->get(StreamAuthPortInterface::class);
        $capability = static fn (string $path, int $expiry): string => $expiry . '.' . $signatures->signUrlUntil($path, $expiry)['sig'];
        $hour = time() + 3600;

        self::assertSame(200, $this->withCookie($capability($address['url'], $hour), $address['url'] . '1.xhtml')->getStatusCode());
        foreach ([
            'over' => $capability($address['url'], time() - 1),
            'for longer than one is made' => $capability($address['url'], time() + 90_000),
            'for another path' => $capability('/api/transcode/job/master.m3u8', $hour),
            'with another expiry' => $hour + 60 . '.' . explode('.', $capability($address['url'], $hour))[1],
            'garbage' => 'garbage',
            'empty' => '',
        ] as $case => $wrong) {
            self::assertSame(404, $this->withCookie($wrong, $address['url'] . '1.xhtml')->getStatusCode(), $case);
        }
    }

    public function testATokenOpensTheFilesOfTheBooksThatItsMemberCanRead(): void
    {
        $address = $this->open();
        $this->client->getCookieJar()->clear();

        self::assertSame(200, $this->authenticatedRequest('GET', $address['url'] . '1.xhtml', $this->member)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $address['url'] . '1.xhtml', $this->createTestUser())->getStatusCode());
        self::assertSame(200, $this->delegatedRequest('GET', $address['url'] . '1.xhtml', $this->member, ['library'])->getStatusCode());
        self::assertSame(403, $this->delegatedRequest('GET', $address['url'] . '1.xhtml', $this->member, ['profile'])->getStatusCode());
    }

    public function testWhatTheBookDoesNotHaveIsNotThere(): void
    {
        $address = $this->open();

        foreach (['3.xhtml', 's/2.css', 'r/1.jpg'] as $name) {
            self::assertSame(404, $this->anonymousRequest('GET', $address['url'] . $name)->getStatusCode(), $name);
        }
        foreach (['../1.xhtml', 'mimetype', 'r/x.jpg', ''] as $name) {
            self::assertContains($this->authenticatedRequest('GET', $address['url'] . $name, $this->member)->getStatusCode(), [404, 301], $name);
        }
        self::assertSame(404, $this->authenticatedRequest('GET', str_replace($address['revision'], '0123456789abcdef', $address['url']) . '1.xhtml', $this->member)->getStatusCode());
    }

    public function testAFileThatChangedIsReadBeforeTheBookOpensAgain(): void
    {
        $address = $this->open();
        $this->connection()->executeStatement("UPDATE library_file_index SET hash = 'changed'");

        $wait = $this->authenticatedRequest('GET', $this->path('/files'), $this->member);
        self::assertSame(['book_not_ready', '2'], [$this->assertJsonResponse($wait, 503)['error']['details']['reason'], $wait->headers->get('Retry-After')]);
        self::assertSame(404, $this->anonymousRequest('GET', $address['url'] . '1.xhtml')->getStatusCode());
    }

    public function testABookThatOlderRulesReadIsQueuedOnceForAllWhoWait(): void
    {
        $this->connection()->executeStatement('UPDATE book_files SET rules_version = 0');
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);

        foreach ([1, 2] as $request) {
            self::assertSame(503, $this->authenticatedRequest('GET', $this->path('/files'), $this->member)->getStatusCode(), (string) $request);
        }

        $messages = array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent()),
            static fn (object $message): bool => $message instanceof FilesDiscovered,
        ) |> array_values(...);
        self::assertCount(1, $messages);
        self::assertSame(['book', $this->folder, $this->folder . '/Fyrmesteren.epub'], [$messages[0]->libraryType, $messages[0]->directory, $messages[0]->files[0]->absolutePath]);
        self::assertSame([], $this->prepared->opened);
    }

    /** @return iterable<string, array{Throwable, int, string, ?string}> */
    public static function failures(): iterable
    {
        yield 'other books are prepared first' => [new BookBusyException(), 503, 'book_not_ready', '2'];
        yield 'the program did not run' => [new BookFailedException(null), 502, 'book_not_prepared', null];
        yield 'the book passes the limits' => [new BookFailedException(DocumentOutcome::LimitReached), 502, 'book_not_prepared', null];
        yield 'the server cannot open books safely' => [new BookFailedException(DocumentOutcome::ConfinementUnavailable), 409, 'unsupported', null];
    }

    #[DataProvider('failures')]
    public function testABookThatIsNotPreparedSaysWhetherToWaitOrToGiveUp(Throwable $cause, int $status, string $reason, ?string $retryAfter): void
    {
        $address = $this->open();
        $this->prepared->failure = $cause;

        foreach ([$this->path('/files'), $address['url'] . '1.xhtml'] as $path) {
            $answer = $this->authenticatedRequest('GET', $path, $this->member);
            self::assertSame($reason, $this->assertJsonResponse($answer, $status)['error']['details']['reason'], $path);
            self::assertSame($retryAfter, $answer->headers->get('Retry-After'));
            self::assertFalse($answer->headers->hasCacheControlDirective('immutable'));
        }
    }

    public function testFilesOfOneNameInTwoLibrariesArePreparedApart(): void
    {
        $other = $this->library($this->folder . '/other', $this->member);
        $facts = new BookFacts('Fyrmesteren');
        $same = Book::create($other->getId(), $facts);
        $this->bookRepository()->add($same);
        new Filesystem()->dumpFile($this->folder . '/other/Fyrmesteren.epub', ScriptedBooks::script([], self::SECTIONS));
        $this->bookFile($same, 'Fyrmesteren.epub', self::SECTIONS, hash: $this->connection()->fetchOne('SELECT hash FROM book_files'));

        $this->open();
        $this->read('/api/books/' . $same->getPublicId() . '/files', $this->member);

        self::assertCount(2, array_unique($this->prepared->opened));
    }

    public function testTheOriginalIsForMembersWhoMayDownload(): void
    {
        $contents = ScriptedBooks::script([], self::SECTIONS);

        $whole = $this->authenticatedRequest('GET', $this->path('/file'), $this->member);
        self::assertSame([200, $contents], [$whole->getStatusCode(), $this->body()]);
        self::assertSame(['application/epub+zip', 'attachment', 'no-store, private'], [$whole->headers->get('Content-Type'), $whole->headers->get('Content-Disposition'), $whole->headers->get('Cache-Control')]);

        $guest = $this->createGuest(GuestAccountExpiry::Never, [$this->library->getSlug()->toString()])->user;
        self::assertFalse($this->read('/api/books/' . $this->book->getPublicId(), $guest)['canDownload']);
        $this->assertJsonResponse($this->authenticatedRequest('GET', $this->path('/file'), $guest), 403);
        self::assertSame(200, $this->authenticatedRequest('GET', $this->path('/files'), $guest)->getStatusCode());
    }

    private function bookOnDisk(string $title): Book
    {
        $contents = ScriptedBooks::script([], self::SECTIONS);
        new Filesystem()->dumpFile("{$this->folder}/{$title}.epub", $contents);

        return $this->book($this->library, new BookFacts($title), self::SECTIONS);
    }

    /** @return array{url: string, expiresAt: string, revision: string} */
    private function open(): array
    {
        return $this->read($this->path('/files'), $this->member);
    }

    private function withCookie(string $capability, string $path): Response
    {
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set(new BrowserCookie(self::COOKIE, $capability));

        return $this->anonymousRequest('GET', $path);
    }

    private function path(string $path): string
    {
        return '/api/books/' . $this->book->getPublicId() . $path;
    }

    private function body(): string
    {
        return $this->client->getInternalResponse()->getContent();
    }
}
