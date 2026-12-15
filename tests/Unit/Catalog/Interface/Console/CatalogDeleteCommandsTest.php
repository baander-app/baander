<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Console;

use App\Catalog\Application\Command\Album\DeleteAlbumCommand;
use App\Catalog\Application\Command\Artist\DeleteArtistCommand;
use App\Catalog\Application\Command\CatalogDeletionResult;
use App\Catalog\Application\Command\Movie\DeleteMovieCommand;
use App\Catalog\Application\Command\Song\DeleteSongCommand;
use App\Catalog\Application\Query\Album\AlbumDeletePreview;
use App\Catalog\Application\Query\Album\GetAlbumDeletePreviewQuery;
use App\Catalog\Application\Query\FileDeletionPreview;
use App\Catalog\Application\Query\Song\GetSongDeletePreviewQuery;
use App\Catalog\Application\Query\Song\SongDeletePreview;
use App\Catalog\Interface\Console\AlbumDeleteCommand;
use App\Catalog\Interface\Console\ArtistDeleteCommand;
use App\Catalog\Interface\Console\CatalogDeleteInterrupted;
use App\Catalog\Interface\Console\MovieDeleteCommand;
use App\Catalog\Interface\Console\SongDeleteCommand;
use App\Catalog\Interface\Resource\AlbumDeletePreviewResource;
use App\Catalog\Interface\Resource\CatalogDeletionResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Interface\Console\AdminCommandSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

final class CatalogDeleteCommandsTest extends TestCase
{
    private const string ALBUM = '01JZ8Y9K2M3N4P5Q6R7S8T9V0W';
    /** Stored text that would render a hyperlink and retitle the terminal if printed as formatter input. */
    private const string HOSTILE = "<href=https://baander.app>x</>\033]0;owned\007";

    /** @var list<object> the messages the commands dispatched */
    private array $dispatched = [];
    private ?\Throwable $failure = null;
    private CatalogDeletionResult $result;
    /** Runs inside the delete's handler, as a signal arriving while the delete runs. */
    private ?\Closure $duringDelete = null;
    private ?AlbumDeletePreview $albumPreview = null;
    /** @var list<string> what the handler's finally blocks did */
    private array $unwound = [];

    protected function setUp(): void
    {
        $this->result = new CatalogDeletionResult(['albums' => 1, 'songs' => 2, 'coverImages' => 1], ['/music/a.flac', '/music/b.flac']);
    }

    public function testDeleteFilesWithoutForceOnATerminalExitsInvalidAndDispatchesNothing(): void
    {
        foreach ([AlbumDeleteCommand::class, SongDeleteCommand::class] as $class) {
            $tester = new CommandTester(new $class($this->support()));
            $tester->setInputs(['yes']);

            self::assertSame(Command::INVALID, $tester->execute(['public-id' => self::ALBUM, '--delete-files' => true]), $class);
            self::assertStringContainsString('needs --force', $tester->getDisplay());
        }

        self::assertSame([], $this->dispatched);
    }

    public function testWithoutATerminalADeleteNeedsForceEvenWithJson(): void
    {
        foreach ([AlbumDeleteCommand::class, SongDeleteCommand::class, MovieDeleteCommand::class, ArtistDeleteCommand::class] as $class) {
            $tester = new CommandTester(new $class($this->support()));

            self::assertSame(Command::INVALID, $tester->execute(['public-id' => self::ALBUM, '--json' => true], ['interactive' => false, 'capture_stderr_separately' => true]), $class);
            self::assertSame('', $tester->getDisplay());
        }

        self::assertSame([], $this->dispatched);
    }

    public function testTheAlbumDeleteDispatchesTheOptionsAndPrintsTheApiData(): void
    {
        $tester = new CommandTester(new AlbumDeleteCommand($this->support()));

        self::assertSame(Command::SUCCESS, $tester->execute(
            ['public-id' => self::ALBUM, '--delete-files' => true, '--keep-cover' => true, '--force' => true, '--json' => true],
            ['interactive' => false],
        ));

        self::assertEquals([new DeleteAlbumCommand(self::ALBUM, deleteFiles: true, deleteCover: false)], $this->dispatched);
        self::assertSame(CatalogDeletionResource::from($this->result), json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testAConfirmedAlbumDeleteKeepsTheFilesAndTheDefaultCover(): void
    {
        $tester = new CommandTester(new AlbumDeleteCommand($this->support()));
        $tester->setInputs(['yes']);

        self::assertSame(Command::SUCCESS, $tester->execute(['public-id' => self::ALBUM]));

        self::assertEquals([new DeleteAlbumCommand(self::ALBUM)], $this->dispatched);
        self::assertStringContainsString('albums: 1, songs: 2, coverImages: 1', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testAFileLeftOnDiskExitsWithFailureAndListsIt(): void
    {
        $this->result = new CatalogDeletionResult(['songs' => 1], left: [['path' => '/music/a.flac', 'reason' => 'unlink_failed', 'detail' => 'Permission denied']]);

        $plain = new CommandTester(new SongDeleteCommand($this->support()));
        self::assertSame(Command::FAILURE, $plain->execute(['public-id' => self::ALBUM, '--delete-files' => true, '--force' => true], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('/music/a.flac (unlink_failed: Permission denied)', $plain->getErrorOutput());

        $json = new CommandTester(new SongDeleteCommand($this->support()));
        self::assertSame(Command::FAILURE, $json->execute(['public-id' => self::ALBUM, '--delete-files' => true, '--force' => true, '--json' => true]));
        self::assertSame(CatalogDeletionResource::from($this->result), json_decode($json->getDisplay(), true, 512, JSON_THROW_ON_ERROR));
        self::assertEquals(new DeleteSongCommand(self::ALBUM, deleteFile: true), $this->dispatched[1]);
    }

    public function testDryRunPrintsThePreviewDataAndDeletesNothing(): void
    {
        $tester = new CommandTester(new AlbumDeleteCommand($this->support()));

        self::assertSame(Command::SUCCESS, $tester->execute(['public-id' => self::ALBUM, '--dry-run' => true, '--delete-files' => true, '--json' => true]));

        self::assertEquals([new GetAlbumDeletePreviewQuery(self::ALBUM, deleteFiles: true)], $this->dispatched);
        self::assertSame(AlbumDeletePreviewResource::from($this->preview()), json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR));

        $plain = new CommandTester(new AlbumDeleteCommand($this->support()));
        self::assertSame(Command::SUCCESS, $plain->execute(['public-id' => self::ALBUM, '--dry-run' => true, '--delete-files' => true]));
        self::assertStringContainsString('outside_root', $plain->getDisplay());
        self::assertStringContainsString('would be refused', $plain->getDisplay());
        self::assertStringContainsString('Dry run: nothing was changed.', $plain->getDisplay());
    }

    public function testADryRunPrintsStoredTextLiterallyWithoutTerminalControls(): void
    {
        $this->albumPreview = new AlbumDeletePreview(self::ALBUM, self::HOSTILE, 1, 14, null, [self::HOSTILE], null);
        $album = new CommandTester(new AlbumDeleteCommand($this->support()));
        $song = new CommandTester(new SongDeleteCommand($this->support()));

        self::assertSame(Command::SUCCESS, $album->execute(['public-id' => self::ALBUM, '--dry-run' => true], ['decorated' => true]));
        self::assertSame(Command::SUCCESS, $song->execute(['public-id' => self::ALBUM, '--dry-run' => true], ['decorated' => true]));

        // The album shows its title and a playlist name; the song also shows its file path.
        foreach (['album' => [$album->getDisplay(), 2], 'song' => [$song->getDisplay(), 3]] as $command => [$display, $count]) {
            self::assertSame($count, substr_count($display, '<href=https://baander.app>x</>'), $command . ': ' . $display);
            self::assertStringNotContainsString("\033]", $display, $command . ': an OSC sequence reached the terminal.');
        }
        self::assertStringContainsString('/music/<href=https://baander.app>x</>.flac', $song->getDisplay());
    }

    public function testOutcomesMapToExitCodes(): void
    {
        $this->failure = new NotFoundException('Movie "x" not found.');
        $missing = new CommandTester(new MovieDeleteCommand($this->support()));
        self::assertSame(Command::FAILURE, $missing->execute(['public-id' => self::ALBUM, '--force' => true]));
        self::assertStringContainsString('Movie "x" not found.', $missing->getDisplay());

        $this->failure = new InvalidInputException('Invalid public ID format.');
        $malformed = new CommandTester(new ArtistDeleteCommand($this->support()));
        self::assertSame(Command::INVALID, $malformed->execute(['public-id' => 'nope', '--force' => true]));

        self::assertEquals([new DeleteMovieCommand(self::ALBUM), new DeleteArtistCommand('nope')], $this->dispatched);
    }

    public function testASignalWhileADeleteRunsUnwindsItsHandlerAndExitsWithTheSignal(): void
    {
        foreach ([AlbumDeleteCommand::class, SongDeleteCommand::class] as $class) {
            $command = new $class($this->support());
            $this->duringDelete = static fn (): int|false => $command->handleSignal(\SIGTERM);
            $tester = new CommandTester($command);

            self::assertSame(128 + \SIGTERM, $tester->execute(
                ['public-id' => self::ALBUM, '--delete-files' => true, '--force' => true],
                ['interactive' => false, 'capture_stderr_separately' => true],
            ), $class);
            self::assertStringContainsString('Interrupted by signal ' . \SIGTERM, $tester->getErrorOutput());
            self::assertSame('', $tester->getDisplay());
        }

        // The handler's finally block, which releases the library claim, ran in both.
        self::assertSame(['finally', 'finally'], $this->unwound);
    }

    /** A second signal while the delete unwinds must not cut short the release in its finally block. */
    public function testOnlyTheFirstSignalOfADeleteThrows(): void
    {
        $command = new AlbumDeleteCommand($this->support());
        $second = null;
        $this->duringDelete = static function () use ($command, &$second): void {
            try {
                $command->handleSignal(\SIGTERM);
            } finally {
                $second = $command->handleSignal(\SIGINT);
            }
        };
        $tester = new CommandTester($command);

        self::assertSame(128 + \SIGTERM, $tester->execute(
            ['public-id' => self::ALBUM, '--delete-files' => true, '--force' => true],
            ['interactive' => false, 'capture_stderr_separately' => true],
        ));
        self::assertFalse($second, 'The second signal lets the delete go on unwinding.');
        self::assertSame(['finally'], $this->unwound);

        // The next delete can be interrupted again.
        $this->duringDelete = static fn (): int|false => $command->handleSignal(\SIGINT);
        self::assertSame(128 + \SIGINT, $tester->execute(
            ['public-id' => self::ALBUM, '--delete-files' => true, '--force' => true],
            ['interactive' => false, 'capture_stderr_separately' => true],
        ));
    }

    /**
     * A catch inside the delete, such as the one that keeps a failed claim release from hiding the
     * delete's outcome, can swallow the interruption; the delete then finishes, and the command
     * reports its result with the signal.
     */
    public function testASignalTheDeleteSwallowedIsReportedWithTheResult(): void
    {
        foreach ([AlbumDeleteCommand::class, SongDeleteCommand::class] as $class) {
            $command = new $class($this->support());
            $this->duringDelete = static function () use ($command): void {
                try {
                    $command->handleSignal(\SIGTERM);
                } catch (CatalogDeleteInterrupted) {
                }
            };
            $tester = new CommandTester($command);

            self::assertSame(Command::SUCCESS, $tester->execute(
                ['public-id' => self::ALBUM, '--delete-files' => true, '--force' => true],
                ['interactive' => false, 'capture_stderr_separately' => true],
            ), $class);
            self::assertStringContainsString('Signal ' . \SIGTERM . ' arrived as the delete was ending', $tester->getErrorOutput());
            self::assertStringContainsString('deleted', $tester->getDisplay());
        }
    }

    public function testASignalWhileNoDeleteRunsEndsTheCommandWithTheSignal(): void
    {
        foreach ([new AlbumDeleteCommand($this->support()), new SongDeleteCommand($this->support())] as $command) {
            self::assertSame([\SIGINT, \SIGTERM], $command->getSubscribedSignals());
            self::assertSame(128 + \SIGINT, $command->handleSignal(\SIGINT));
        }
    }

    private function support(): AdminCommandSupport
    {
        $handle = function (object $message): mixed {
            $this->dispatched[] = $message;
            if ($this->failure !== null) {
                throw $this->failure;
            }
            if ($this->duringDelete !== null) {
                try {
                    ($this->duringDelete)();
                } finally {
                    $this->unwound[] = 'finally';
                }
            }

            return match (true) {
                $message instanceof GetAlbumDeletePreviewQuery => $this->albumPreview ?? $this->preview(),
                $message instanceof GetSongDeletePreviewQuery => new SongDeletePreview(
                    self::ALBUM,
                    self::HOSTILE,
                    ['id' => self::ALBUM, 'title' => 'Album'],
                    '/music/' . self::HOSTILE . '.flac',
                    14,
                    [self::HOSTILE],
                    null,
                ),
                default => $this->result,
            };
        };

        return new AdminCommandSupport(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            DeleteAlbumCommand::class => [$handle],
            DeleteSongCommand::class => [$handle],
            DeleteMovieCommand::class => [$handle],
            DeleteArtistCommand::class => [$handle],
            GetAlbumDeletePreviewQuery::class => [$handle],
            GetSongDeletePreviewQuery::class => [$handle],
        ]))]));
    }

    private function preview(): AlbumDeletePreview
    {
        return new AlbumDeletePreview(
            publicId: self::ALBUM,
            title: 'Album',
            songCount: 2,
            totalSize: 14,
            coverImageId: null,
            playlistNames: [],
            fileDeletion: new FileDeletionPreview(false, false, [
                ['path' => '/music/a.flac', 'verdict' => 'deletable', 'directory' => null],
                ['path' => '/elsewhere/b.flac', 'verdict' => 'outside_root', 'directory' => null],
            ]),
        );
    }
}
