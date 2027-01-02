<?php

declare(strict_types=1);

/*
 * Child process of the reading race tests: runs one write of the production code over its own
 * PostgreSQL session, so it can wait on a lock that another session holds.
 *
 * Arguments: schema, application name, and
 *   join <public ID of the issue that stays> <that of the joined one>
 *   change-mark <member's ID> <public ID of the mark> <color>
 *   bookmark <member's ID> <public ID of the issue> <page>, without a note
 *   report <member's ID> <public ID of the issue> <page>, observed now
 *   mark-read <member's ID> <public ID of the title>
 *   undo-read <member's ID> <public ID of the title> <the time of the mark>, without places
 *   keep-words <library's ID> <copy's ID> <path> <hash>, recognized on page 1
 *   take-path <library's ID> <hash of a known file> <its former path> <the path it took from another file>
 *   find-language, one turn of a round of its own
 * Prints {"done": true}, for mark-read with its "issues" and "places", for undo-read with the "count"
 * of issues and for find-language with the "delay" of the next turn, or {"failed": the database error}.
 */

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\Filesystem\LibraryMediaFiles;
use App\Reading\Application\Command\ChangeMarkCommand;
use App\Reading\Application\Command\JoinIssuesCommand;
use App\Reading\Application\Command\MarkPublicationReadCommand;
use App\Reading\Application\Command\ReportReadingPositionCommand;
use App\Reading\Application\Command\SetBookmarkCommand;
use App\Reading\Application\Command\UndoPublicationReadCommand;
use App\Reading\Application\CommandHandler\ChangeMarkHandler;
use App\Reading\Application\CommandHandler\IssueCorrection;
use App\Reading\Application\CommandHandler\JoinIssuesHandler;
use App\Reading\Application\CommandHandler\MarkPublicationReadHandler;
use App\Reading\Application\CommandHandler\ReportReadingPositionHandler;
use App\Reading\Application\CommandHandler\SetBookmarkHandler;
use App\Reading\Application\CommandHandler\UndoPublicationReadHandler;
use App\Reading\Application\DTO\PageToRecognize;
use App\Reading\Application\DTO\PreparedIssueFile;
use App\Reading\Application\Message\FindLanguagesMessage;
use App\Reading\Application\MessageHandler\FindLanguagesTurnHandler;
use App\Reading\Application\Query\PublicationRead;
use App\Reading\Application\Service\IssueCoverStore;
use App\Reading\Application\Service\IssueFiling;
use App\Reading\Application\Service\PageRecognition;
use App\Reading\Domain\Service\ComicNameParser;
use App\Reading\Domain\Service\IssueFileNaming;
use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\Service\PublicationTitleKey;
use App\Reading\Domain\Service\TextLanguage;
use App\Reading\Infrastructure\Doctrine\PageMarkStore;
use App\Reading\Infrastructure\Doctrine\PageRecognitionStore;
use App\Reading\Infrastructure\Doctrine\PublicationLanguageStore;
use App\Reading\Infrastructure\Doctrine\ReadingPositionStore;
use App\Reading\Infrastructure\Doctrine\Repository\PublicationRepository;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Service\WorkRounds;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyCreationRace;
use App\Tests\Fixtures\Reading\ListedPublications;
use App\Tests\Fixtures\Reading\ReadableIssueCopies;
use App\Transcode\Infrastructure\Pdf\PopplerDocument;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $schema, $application, $command] = $arguments = array_map(strval(...), $_SERVER['argv'] ?? []);
$arguments = array_slice($arguments, 4);

$connection = PartyCreationRace::connect($schema, $application);
// Bounds a wait the test does not release; the test fails on the resulting error.
$connection->executeStatement("SET lock_timeout = '10s'");
$manager = ArtistImportIdentityRace::entityManager($connection);
$transaction = PartyCreationRace::transaction($manager, null);
$publications = new PublicationRepository($manager);
$marks = new PageMarkStore($manager);
// None of the writes stores a cover, and of the files on disk they ask only the index.
$covers = new ReflectionClass(IssueCoverStore::class)->newInstanceWithoutConstructor();
$files = new ReflectionClass(LibraryMediaFiles::class)->newInstanceWithoutConstructor();
new ReflectionProperty($files, 'fileIndex')->setValue($files, new LibraryFileIndexRepository($manager));
$magazines = new IssueNameParser();
$naming = new IssueFileNaming($magazines, new ComicNameParser($magazines));
$filing = new IssueFiling($publications, new ReadingPositionStore($manager), $marks, $files, $covers, $naming, new PublicationTitleKey());

$write = match ($command) {
    'join' => static fn () => new JoinIssuesHandler(new IssueCorrection($publications, $transaction), $publications, $filing)(
        new JoinIssuesCommand(...array_map(PublicId::fromString(...), $arguments)),
    ),
    'bookmark' => static fn () => new SetBookmarkHandler(ReadableIssueCopies::memberWrite($manager, $transaction), $marks, new NativeClock())(
        new SetBookmarkCommand(Uuid::fromString($arguments[0]), PublicId::fromString($arguments[1]), LibraryReadScope::unrestricted(), (int) $arguments[2], null),
    ),
    'change-mark' => static fn () => new ChangeMarkHandler(ReadableIssueCopies::memberWrite($manager, $transaction), $marks, new NativeClock())(
        new ChangeMarkCommand(Uuid::fromString($arguments[0]), PublicId::fromString($arguments[1]), LibraryReadScope::unrestricted(), null, $arguments[2]),
    ),
    'report' => static fn () => new ReportReadingPositionHandler(ReadableIssueCopies::memberWrite($manager, $transaction), new ReadingPositionStore($manager), new NativeClock())(
        new ReportReadingPositionCommand(Uuid::fromString($arguments[0]), PublicId::fromString($arguments[1]), LibraryReadScope::unrestricted(), (int) $arguments[2], new DateTimeImmutable()),
    ),
    'mark-read' => static fn () => new MarkPublicationReadHandler(ListedPublications::memberWrite($manager, $transaction), new ReadingPositionStore($manager), new NativeClock())(
        new MarkPublicationReadCommand(Uuid::fromString($arguments[0]), PublicId::fromString($arguments[1]), LibraryReadScope::unrestricted()),
    ),
    'undo-read' => static fn () => new UndoPublicationReadHandler(ListedPublications::memberWrite($manager, $transaction), new ReadingPositionStore($manager), new NativeClock())(
        new UndoPublicationReadCommand(Uuid::fromString($arguments[0]), PublicId::fromString($arguments[1]), LibraryReadScope::unrestricted(), new DateTimeImmutable($arguments[2]), []),
    ),
    'take-path' => static fn () => $transaction->run(static function () use ($publications, $filing, $arguments): void {
        [$library, $hash, $former, $path] = $arguments;
        $publications->lockLibrary(Uuid::fromString($library));
        $filing->file(Uuid::fromString($library), new PreparedIssueFile(new DiscoveredFile($path, basename($path), 'pdf', 1000, 1_798_500_000, $hash), [$former]));
    }),
    'keep-words' => static function () use ($manager, $publications, $files, $transaction, $arguments): void {
        [$library, $copy, $path, $hash] = $arguments;
        $page = new PageToRecognize(Uuid::fromString($copy), Uuid::fromString($library), $path, $hash, 1000, 1_798_500_000, page: 1);
        $store = new PageRecognitionStore($manager->getConnection());
        $recognition = new PageRecognition($store, $publications, $files, new ReflectionClass(PopplerDocument::class)->newInstanceWithoutConstructor(), $transaction);
        // The words were read from the file that is being replaced.
        new ReflectionMethod($recognition, 'change')->invoke($recognition, $page, static fn () => $store->keep($page, 'gammel', [
            ['text' => 'gammel', 'box' => [1, 2, 3, 4], 'line' => 0, 'block' => 0],
        ]));
    },
    'find-language' => static function () use ($manager): array {
        $bus = new class implements MessageBusInterface {
            public ?int $delay = null;

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = new Envelope($message, $stamps);
                $this->delay = $envelope->last(DelayStamp::class)?->getDelay();

                return $envelope;
            }
        };
        $cancellation = new class implements JobCancellationCheckpointInterface {
            public function check(): void
            {
            }
        };
        new FindLanguagesTurnHandler(new PublicationLanguageStore($manager), new TextLanguage(), new WorkRounds(new ArrayAdapter()), $cancellation, $bus)(new FindLanguagesMessage());

        return ['delay' => $bus->delay];
    },
    default => throw new InvalidArgumentException('Unknown command: ' . $command),
};

try {
    $result = $write();
    $outcome = ['done' => true] + match (true) {
        is_int($result) => ['count' => $result],
        is_array($result) => $result,
        $result instanceof PublicationRead => ['issues' => $result->issues, 'places' => $result->places],
        default => [],
    };
} catch (DriverException $failure) {
    $outcome = ['failed' => $failure->getSQLState() . ' ' . $failure->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR);
