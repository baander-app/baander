<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reading;

use App\Auth\Domain\Model\User;
use App\Catalog\Application\CommandHandler\FilesDiscoveredHandler;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Pdf\SamplePdf;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** What members and administrators stored outlives changes of the files, seen through the API. */
final class ReadingRescanTest extends TestCase
{
    use BuildsReadingLibrary;

    private User $member;
    private User $administrator;
    private Library $library;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->administrator = $this->createAdminUser();
        $slug = 'magazines-' . (random_bytes(4) |> bin2hex(...));
        $this->root = sys_get_temp_dir() . '/baander-' . $slug;
        new Filesystem()->mkdir($this->root);
        $this->library = Library::create('Magazines', new LibrarySlug($slug), new LibraryPath($this->root), LibraryType::Publication, FilesystemType::Local);
        static::getContainer()->get(LibraryRepositoryInterface::class)->save($this->library);
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant(Uuid::fromString($this->member->getId()->toString()), $this->library->getId());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    public function testAPageOutlivesARenamedFileAndALostCopy(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a', 'b', 'c']);
        $this->pdf('Sample.Weekly.19.December.2026.pdf', ['a', 'b', 'c, scanned again']);
        $this->scanAndImport();
        $issue = '/api/reading/issues/' . $this->onlyIssue()['publicId'];
        $this->send('PUT', $issue . '/position', $this->member, ['page' => 2, 'observedAt' => '2026-12-28T10:00:00Z']);

        new Filesystem()->rename($this->root . '/Sample.Weekly.Week.52.2026.pdf', $this->root . '/Sample.Weekly.51.2026.pdf');
        new Filesystem()->remove($this->root . '/Sample.Weekly.19.December.2026.pdf');
        $this->scanAndImport();

        self::assertSame(2, $this->read($issue, $this->member)['reading']['page']);
        self::assertSame([true, false], array_column($this->read($issue, $this->administrator)['copies'], 'available'));
    }

    public function testCorrectionsOutliveARescanAndANewFileName(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a']);
        $this->scanAndImport();
        $issue = $this->onlyIssue();
        $corrected = $this->send('PATCH', '/api/admin/reading/issues/' . $issue['publicId'], $this->administrator, ['date' => '2026-12-24', 'week' => null]);
        $this->send('PATCH', '/api/admin/reading/publications/' . $issue['publication']['publicId'], $this->administrator, ['title' => 'Prøveugen']);

        $this->scanAndImport(rescan: true);
        self::assertSame($corrected['designation'], $this->onlyIssue()['designation']);

        new Filesystem()->rename($this->root . '/Sample.Weekly.Week.52.2026.pdf', $this->root . '/SAMPLE.WEEKLY.Week.50.2026.pdf');
        $this->scanAndImport();

        self::assertSame($issue['publicId'], $this->onlyIssue()['publicId']);
        self::assertSame(['date' => '2026-12-24', 'week' => null, 'number' => null, 'year' => 2026, 'name' => null], $this->onlyIssue()['designation']);
        self::assertSame('Prøveugen', $this->onlyIssue()['publication']['title']);
    }

    public function testAMovedIssueStaysWhereItWasPlaced(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a']);
        $this->scanAndImport();
        $this->send('PATCH', '/api/admin/reading/issues/' . $this->onlyIssue()['publicId'], $this->administrator, ['newPublicationTitle' => 'Special Issues']);

        new Filesystem()->rename($this->root . '/Sample.Weekly.Week.52.2026.pdf', $this->root . '/Other.Weekly.Week.51.2026.pdf');
        $this->scanAndImport();

        self::assertSame('Special Issues', $this->onlyIssue()['publication']['title']);
        self::assertSame(51, $this->onlyIssue()['designation']['week']);
    }

    public function testSeparatedCopiesStaySeparateAndJoinedOnesTogether(): void
    {
        $this->pdf('Sample.Weekly.Week.52.2026.pdf', ['a']);
        $this->pdf('Sample.Weekly.Week.51.2026.pdf', ['a, scanned again']);
        $this->scanAndImport();
        $issue = '/api/admin/reading/issues/' . $this->onlyIssue()['publicId'];
        $copy = $this->read('/api/reading/issues/' . $this->onlyIssue()['publicId'], $this->administrator)['copies'][1];

        $separated = $this->send('POST', $issue . '/separate', $this->administrator, ['copy' => $copy['publicId']]);
        $this->scanAndImport(rescan: true);
        self::assertSame([52, 51], array_map(static fn (array $issue): ?int => $issue['designation']['week'], $this->issues()));

        $this->send('POST', $issue . '/join', $this->administrator, ['issue' => $separated['publicId']]);
        $this->scanAndImport(rescan: true);
        self::assertCount(1, $this->issues());
    }

    /** @param non-empty-list<string> $texts */
    private function pdf(string $name, array $texts): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $name, SamplePdf::document($texts, 'one cover'));
    }

    /** @return array<string, mixed> */
    private function onlyIssue(): array
    {
        $issues = $this->issues();
        self::assertCount(1, $issues);

        return $issues[0];
    }

    /** @return list<array<string, mixed>> the issues of every title, newest first within each */
    private function issues(): array
    {
        $publications = $this->read('/api/reading/publications?library=' . $this->library->getPublicId()->toString(), $this->member);

        $issues = [];
        foreach ($publications as $publication) {
            array_push($issues, ...$this->read('/api/reading/publications/' . $publication['publicId'] . '/issues', $this->member));
        }

        return $issues;
    }

    private function scanAndImport(bool $rescan = false): void
    {
        $async = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        self::assertNotNull(self::$kernel);
        $async->reset();
        $tester = new CommandTester(new Application(self::$kernel)->find('app:library:scan'));
        self::assertSame(0, $tester->execute(['library' => $this->library->getSlug()->toString()] + ($rescan ? ['--rescan' => true] : [])), $tester->getDisplay());
        static::getContainer()->get(RelayOutboxHandler::class)(new RelayOutboxCommand());
        foreach ($async->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof FilesDiscovered) {
                static::getContainer()->get(FilesDiscoveredHandler::class)($message);
            }
        }
    }
}
