<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Catalog\Application\CommandHandler\FilesDiscoveredHandler;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Reading\Application\Command\RecognizePagesCommand;
use App\Reading\Application\Message\FindLanguagesMessage;
use App\Reading\Application\Message\RecognizePagesMessage;
use App\Reading\Application\Port\PageSearchInterface;
use App\Reading\Application\Settings\ReadingSettingDefinitions;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\SearchedWords;
use App\Tests\Fixtures\Pdf\SamplePdf;
use App\Transcode\Infrastructure\Pdf\PopplerDocument;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Follows a scanned magazine from its file to the search: the image's Tesseract reads it while the queue is worked off. */
final class PageRecognitionTest extends KernelTestCase
{
    private string $root;
    private Library $library;

    protected function setUp(): void
    {
        self::bootKernel();
        $suffix = random_bytes(4) |> bin2hex(...);
        $this->root = sys_get_temp_dir() . '/baander-scans-' . $suffix;
        new Filesystem()->mkdir($this->root);
        $this->library = Library::create('Magazines', new LibrarySlug('magazines-' . $suffix), new LibraryPath($this->root), LibraryType::Publication, FilesystemType::Local);
        self::getContainer()->get(LibraryRepositoryInterface::class)->save($this->library);
    }

    protected function tearDown(): void
    {
        self::getContainer()->get(SystemSettingStoreInterface::class)->delete(ReadingSettingDefinitions::RECOGNIZE_TEXT);
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    public function testAScannedIssueIsSearchableAfterItsImport(): void
    {
        $this->scanned('Sample.Weekly.Week.52.2026.pdf', ['Forside', 'Hjemmelavet ribsgele', '']);

        $this->import();
        self::assertSame([], $this->search('ribsgele'));
        self::assertSame(3, $this->work());

        self::assertSame([2 => 'Hjemmelavet ribsgele'], $this->search('ribsgele'));
        self::assertSame([1, 2], $this->connection()->fetchFirstColumn('SELECT page FROM issue_page_texts WHERE words IS NOT NULL ORDER BY page'));
        self::assertSame(
            ['started' => false, 'running' => false, 'automatic' => true, 'waitingIssues' => 0, 'putOffIssues' => 0, 'recognizedPages' => 2],
            $this->console(['--json' => true]),
        );
    }

    public function testATextLayerIsLeftAlone(): void
    {
        file_put_contents($this->root . '/Sample.Weekly.Week.52.2026.pdf', SamplePdf::document(['Forside', 'to ord'], 'autumn'));

        $this->import();

        self::assertSame(0, $this->work());
        self::assertSame(['Forside', 'to ord'], $this->connection()->fetchFirstColumn('SELECT text FROM issue_page_texts WHERE words IS NULL ORDER BY page'));
    }

    public function testTheLanguageOfATitleIsFoundAfterItsImportAndAfterItsPagesWereRecognized(): void
    {
        $this->danish('Sample.Weekly.Week.52.2026.pdf');
        $this->import();
        $this->work();
        self::assertSame('da', $this->language());

        $this->connection()->executeStatement('UPDATE publications SET language = NULL, language_read_at = now()');
        $this->scanned('Sample.Weekly.Week.53.2026.pdf', ['Forside']);
        $this->import();
        self::assertNull($this->language());
        $this->work();
        self::assertSame('da', $this->language(), 'The words of both issues count.');
    }

    public function testTheHourlyJobFindsLanguagesWhileTheRecognitionIsOff(): void
    {
        self::getContainer()->get(SystemSettingStoreInterface::class)->save([ReadingSettingDefinitions::RECOGNIZE_TEXT => false]);
        $this->danish('Sample.Weekly.Week.52.2026.pdf');
        $this->import();
        $this->transport()->reset();
        self::assertNull($this->language());

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecognizePagesCommand());
        $this->work();

        self::assertSame('da', $this->language());
    }

    public function testTheSwitchStopsTheImportAndTheHourlyJobButNotTheCommand(): void
    {
        self::getContainer()->get(SystemSettingStoreInterface::class)->save([ReadingSettingDefinitions::RECOGNIZE_TEXT => false]);
        $this->scanned('Sample.Weekly.Week.52.2026.pdf', ['Forside']);

        $this->import();
        self::assertSame(0, $this->work());
        $result = self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecognizePagesCommand())->last(HandledStamp::class)?->getResult();
        self::assertSame('skipped: reading.recognize_text is off', $result);
        self::assertSame(['started' => false, 'waitingIssues' => 1], array_intersect_key($this->console(['--json' => true, '--status' => true]), ['started' => 0, 'waitingIssues' => 0]));

        self::assertTrue($this->console(['--json' => true])['started']);
        self::assertSame(1, $this->work());
    }

    public function testAnotherFileAtThePathLosesTheWordsOfTheFormerOne(): void
    {
        $this->scanned('Sample.Weekly.Week.52.2026.pdf', ['Forside']);
        $this->import();
        $this->work();
        self::assertCount(1, $this->search('forside'));

        $this->scanned('Sample.Weekly.Week.52.2026.pdf', ['Nyheder']);
        $this->import();
        self::assertSame([], $this->search('forside'));
        self::assertFalse($this->connection()->fetchOne('SELECT has_recognized_text FROM issue_copies'));

        self::assertSame(1, $this->work());
        self::assertCount(1, $this->search('nyheder'));
    }

    /** A file with a text of its own, a short line on each page. */
    private function danish(string $name): void
    {
        $pages = array_fill(0, 40, 'hun er her efter det, og nu blev der ikke');
        file_put_contents($this->root . '/' . $name, SamplePdf::document($pages, 'autumn'));
    }

    /** @param non-empty-list<string> $texts */
    private function scanned(string $name, array $texts): void
    {
        $printed = $this->root . '/printed';
        $pages = array_map(static function (string $text) use ($printed): string {
            file_put_contents($printed, SamplePdf::document([$text]));

            return new PopplerDocument()->cover($printed, 1600)->jpeg;
        }, $texts);
        unlink($printed);
        file_put_contents($this->root . '/' . $name, SamplePdf::scanned($pages));
        // Another second than that of the file before it.
        touch($this->root . '/' . $name, 1_798_500_000 + random_int(0, 100_000));
    }

    private function import(): void
    {
        $this->transport()->reset();
        $tester = new CommandTester(new Application(self::$kernel)->find('app:library:scan'));
        self::assertSame(0, $tester->execute(['library' => $this->library->getSlug()->toString()]), $tester->getDisplay());
        self::getContainer()->get(RelayOutboxHandler::class)(new RelayOutboxCommand());
        $found = $this->transport()->getSent();
        $this->transport()->reset();
        foreach ($found as $envelope) {
            if ($envelope->getMessage() instanceof FilesDiscovered) {
                self::getContainer()->get(FilesDiscoveredHandler::class)($envelope->getMessage());
            }
        }
    }

    /** @return int the turns that read a page */
    private function work(): int
    {
        $turns = 0;
        while (($sent = $this->transport()->getSent()) !== []) {
            $this->transport()->reset();
            foreach ($sent as $envelope) {
                if ($envelope->getMessage() instanceof FindLanguagesMessage) {
                    self::getContainer()->get(MessageBusInterface::class)->dispatch($envelope->with(new ReceivedStamp('async')));
                }
                if ($envelope->getMessage() instanceof RecognizePagesMessage) {
                    self::getContainer()->get(MessageBusInterface::class)->dispatch($envelope->with(new ReceivedStamp('async')));
                    $turns += count(array_filter($this->transport()->getSent(), static fn ($next): bool => $next->getMessage() instanceof RecognizePagesMessage));
                }
            }
        }

        return $turns;
    }

    private function language(): ?string
    {
        return $this->connection()->fetchOne('SELECT language FROM publications');
    }

    /** @return array<int, string> the text of each page that is found, by its number */
    private function search(string $words): array
    {
        $found = self::getContainer()->get(PageSearchInterface::class)->pages(SearchedWords::in($words), LibraryReadScope::unrestricted());

        return array_column($found['pages'], 'text', 'page');
    }

    /**
     * @param array<string, bool> $options
     *
     * @return array<string, mixed>
     */
    private function console(array $options): array
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:reading:recognize'));
        self::assertSame(0, $tester->execute($options), $tester->getDisplay());

        return json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
