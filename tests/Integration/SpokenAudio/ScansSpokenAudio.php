<?php

declare(strict_types=1);

namespace App\Tests\Integration\SpokenAudio;

use App\Catalog\Application\CommandHandler\FilesDiscoveredHandler;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\SpokenAudioScanner;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\SpokenAudio\Application\Service\SpokenAudioFolders;
use App\Tests\Fixtures\Library\ImportsBehindTheScan;
use App\Tests\Fixtures\SpokenAudio\SpokenMp3;
use Closure;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** Scans a folder with small audio files and imports what the scan published. */
trait ScansSpokenAudio
{
    private string $root;
    private Library $library;

    private function scanFolderOf(LibraryType $type): void
    {
        $this->root = sys_get_temp_dir() . '/baander-spoken-' . (random_bytes(4) |> bin2hex(...));
        $this->library = $this->libraryAt($this->root, $type);
    }

    private function removeFolders(): void
    {
        new Filesystem()->remove([$this->root, $this->root . '.away', $this->root . '-second']);
    }

    private function libraryAt(string $path, ?LibraryType $type = null): Library
    {
        new Filesystem()->mkdir($path);
        $library = Library::create('Spoken Audio', new LibrarySlug('spoken-' . (random_bytes(4) |> bin2hex(...))), new LibraryPath($path), $type ?? $this->library->getType(), FilesystemType::Local);
        self::getContainer()->get(LibraryRepositoryInterface::class)->save($library);

        return $library;
    }

    /**
     * @param array<string, string|int> $tags
     * @param list<string>              $chapters
     */
    private function mp3(string $name, string $audio, array $tags = [], int $milliseconds = 2400, ?string $picture = null, array $chapters = []): void
    {
        $this->file($name, SpokenMp3::bytes($audio, $tags, $milliseconds, $picture, $chapters));
    }

    private function file(string $name, string $contents): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $name, $contents);
    }

    private static function picture(int $red = 200): string
    {
        $image = imagecreatetruecolor(20, 20);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $red, 20, 20));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    /** @return list<FilesDiscovered> */
    private function scanAndImport(bool $rescan = false, ?Library $library = null): array
    {
        $messages = $this->scan($rescan, $library);
        array_walk($messages, $this->import(...));

        return $messages;
    }

    private function import(FilesDiscovered $message): void
    {
        self::getContainer()->get(FilesDiscoveredHandler::class)($message);
    }

    /**
     * A message with some of the files of another, in the given order, as a scan of a larger folder publishes them.
     *
     * @param list<string> $names below the library's folder
     */
    private static function part(FilesDiscovered $message, array $names): FilesDiscovered
    {
        $files = array_column($message->files, null, 'relativePath');

        return new FilesDiscovered(
            $message->libraryId,
            $message->libraryType,
            $message->directory,
            array_map(static fn (string $name): DiscoveredFile => $files[$name], $names),
        );
    }

    /** Imports what a folder published as soon as the scan goes on to the next one. */
    private function scanAndImportAtOnce(): void
    {
        $imports = new ImportsBehindTheScan($this->library, $this->import(...));
        $this->scanWith($imports, $imports->publish(...));
        $imports->check();
    }

    /** @param Closure(string, list<DiscoveredFile>): mixed $publish */
    private function scanWith(JobCancellationCheckpointInterface $checkpoint, Closure $publish): void
    {
        $container = self::getContainer();
        new SpokenAudioScanner(
            $container->get(DirectoryScannerPortInterface::class),
            $container->get(LibraryFileIndexRepositoryInterface::class),
            new SpokenAudioFolders(),
            new NullLogger(),
            $checkpoint,
            $container->get(TransactionPortInterface::class),
        )->scan($this->library, publishDirectory: $publish);
    }

    /** @return list<FilesDiscovered> */
    private function scan(bool $rescan = false, ?Library $library = null): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $async->reset();
        $tester = new CommandTester(new Application(self::$kernel)->find('app:library:scan'));
        $slug = ($library ?? $this->library)->getSlug()->toString();
        self::assertSame(0, $tester->execute(['library' => $slug] + ($rescan ? ['--rescan' => true] : [])), $tester->getDisplay());
        self::getContainer()->get(RelayOutboxHandler::class)(new RelayOutboxCommand());

        return array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent()),
            static fn (object $message): bool => $message instanceof FilesDiscovered,
        ) |> array_values(...);
    }

    private function dispatch(object $command): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($command);
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return $this->connection()->fetchFirstColumn($sql);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
