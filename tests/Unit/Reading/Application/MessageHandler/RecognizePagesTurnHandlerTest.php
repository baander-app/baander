<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Application\MessageHandler;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Reading\Application\DTO\PageToRecognize;
use App\Reading\Application\Message\FindLanguagesMessage;
use App\Reading\Application\Message\RecognizePagesMessage;
use App\Reading\Application\MessageHandler\RecognizePagesTurnHandler;
use App\Reading\Application\Port\PageRecognitionStoreInterface;
use App\Reading\Application\Service\LanguageRound;
use App\Reading\Application\Service\PageRecognition;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\WorkRounds;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PdfPageWords;
use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

final class RecognizePagesTurnHandlerTest extends TestCase
{
    private const string FAULT = 'fault';

    private string $file;

    /** @var array<int, string> what was stored, by page */
    private array $kept = [];

    /** @var list<string> */
    private array $putOff = [];

    /** @var array<int, true> the pages that wait a day */
    private array $waiting = [];

    /** @var array<int, DocumentOutcome|Throwable> how the reading of a page ends */
    private array $endings = [];

    /** @var list<int> the pages that were read */
    private array $read = [];

    /** @var list<RecognizePagesMessage> */
    private array $sent = [];

    /** How many rounds that find languages were asked for. */
    private int $languageRounds = 0;

    private bool $isSwitchedOn = true;
    private bool $settingsFail = false;
    private bool $isCancelled = false;
    private ?Closure $whileReading = null;
    private string $indexedHash = 'hash';
    private WorkRounds $rounds;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'baander-issue-');
        file_put_contents($this->file, 'issue');
        touch($this->file, 1_798_500_000);
        $this->rounds = new WorkRounds(new ArrayAdapter());
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function testATurnReadsOnePageAndQueuesTheNextUntilNoneWaits(): void
    {
        $handler = $this->handler(3);

        $handler(new RecognizePagesMessage(automatic: true));
        self::assertSame([1], $this->read);
        self::assertCount(1, $this->sent);

        $this->work($handler);
        self::assertSame([1 => 'side 1', 2 => 'side 2', 3 => 'side 3'], $this->kept);
        self::assertFalse($this->rounds->isRunning(RecognizePagesTurnHandler::WORK));
    }

    public function testTheSwitchEndsARoundThatNobodyAskedFor(): void
    {
        $handler = $this->handler(3);
        $handler(new RecognizePagesMessage(automatic: true));
        $this->isSwitchedOn = false;

        $this->work($handler);
        self::assertSame([1], $this->read);
        self::assertFalse($this->rounds->isRunning(RecognizePagesTurnHandler::WORK));

        $handler(new RecognizePagesMessage(automatic: false));
        $this->work($handler);
        self::assertSame([1, 2, 3], $this->read);
    }

    public function testAPageThatCannotBeReadIsDoneAndOneOutOfTimeWaits(): void
    {
        $this->endings = [1 => DocumentOutcome::Damaged, 2 => DocumentOutcome::LimitReached];
        $handler = $this->handler(3);

        $handler(new RecognizePagesMessage(automatic: true));
        $this->work($handler);

        self::assertSame([1 => '', 3 => 'side 3'], $this->kept);
        self::assertSame(['page 2 of 3 attempts'], $this->putOff);
    }

    public function testFaultsOfTheServerInARowEndTheRound(): void
    {
        $this->endings = array_fill_keys([1, 3, 4, 5, 6, 7], new RuntimeException('The launcher is gone.'));
        $handler = $this->handler(9);

        $handler(new RecognizePagesMessage(automatic: true));
        $this->work($handler);

        self::assertSame([1, 2, 3, 4, 5, 6, 7], $this->read);
        self::assertSame([2 => 'side 2'], $this->kept);
        self::assertSame(array_fill(0, 6, self::FAULT), $this->putOff);
        self::assertFalse($this->rounds->isRunning(RecognizePagesTurnHandler::WORK));
    }

    public function testAServerThatCannotConfineTheProgramRecordsNothing(): void
    {
        $this->endings = [1 => DocumentOutcome::ConfinementUnavailable];

        $this->handler(3)(new RecognizePagesMessage(automatic: true));

        self::assertSame([[], [], []], [$this->kept, $this->putOff, $this->sent]);
        self::assertFalse($this->rounds->isRunning(RecognizePagesTurnHandler::WORK));
    }

    public function testFilesThatAreAwayDoNotEndTheRound(): void
    {
        touch($this->file, 1_798_500_001);
        $handler = $this->handler(9);

        $handler(new RecognizePagesMessage(automatic: true));
        $this->work($handler);

        self::assertSame([], $this->read);
        self::assertCount(9, $this->putOff);
    }

    public function testNothingIsStoredFromAFileThatChangedBeforeOrMeanwhile(): void
    {
        touch($this->file, 1_798_500_001);
        $this->handler(1)(new RecognizePagesMessage(automatic: true));
        self::assertSame([[], [self::FAULT]], [$this->read, $this->putOff]);

        touch($this->file, 1_798_500_000);
        [$this->putOff, $this->waiting, $this->sent] = [[], [], []];
        $this->rounds = new WorkRounds(new ArrayAdapter());
        $this->whileReading = fn () => file_put_contents($this->file, 'another issue');
        $this->handler(1)(new RecognizePagesMessage(automatic: true));
        self::assertSame([[1], [], [self::FAULT]], [$this->read, $this->kept, $this->putOff]);
    }

    public function testNothingIsStoredOnceAScanFoundAnotherFileAtThePath(): void
    {
        $this->whileReading = function (): void {
            $this->indexedHash = 'other';
        };

        $this->handler(1)(new RecognizePagesMessage(automatic: true));

        self::assertSame([[1], [], []], [$this->read, $this->kept, $this->putOff]);
    }

    public function testASecondRoundDoesNotRunBesideTheFirstAndACancelledOneEnds(): void
    {
        $handler = $this->handler(3);
        $handler(new RecognizePagesMessage(automatic: true));
        [$next] = $this->sent;

        $handler(new RecognizePagesMessage(automatic: false));
        self::assertCount(1, $this->read);

        $this->isCancelled = true;
        try {
            $handler($next);
            self::fail('The cancellation reaches the worker.');
        } catch (JobCancelledException) {
            self::assertCount(1, $this->read);
        }
        self::assertFalse($this->rounds->isRunning(RecognizePagesTurnHandler::WORK));
    }

    public function testACancellationWhileAPageIsReadEndsTheRoundBehindIt(): void
    {
        $this->whileReading = function (): void {
            $this->isCancelled = true;
        };

        try {
            $this->handler(3)(new RecognizePagesMessage(automatic: true));
            self::fail('The cancellation reaches the worker.');
        } catch (JobCancelledException) {
            self::assertSame([1 => 'side 1'], $this->kept);
        }

        self::assertSame([], $this->sent);
        self::assertFalse($this->rounds->isRunning(RecognizePagesTurnHandler::WORK));
    }

    public function testATurnThatFailedStartsAgainWhenItIsRepeated(): void
    {
        $this->settingsFail = true;
        $handler = $this->handler(2);
        $first = new RecognizePagesMessage(automatic: true);
        try {
            $handler($first);
            self::fail('The failure reaches Messenger, which repeats the message.');
        } catch (RuntimeException) {
            self::assertFalse($this->rounds->isRunning(RecognizePagesTurnHandler::WORK));
        }

        $this->settingsFail = false;
        $handler($first);
        $this->work($handler);
        self::assertSame([1, 2], $this->read);
    }

    public function testTheEndOfARoundThatLookedAtPagesAsksForTheLanguages(): void
    {
        $this->handler(0)(new RecognizePagesMessage(automatic: true));
        self::assertSame(0, $this->languageRounds, 'No words have come.');

        $handler = $this->handler(2);
        $handler(new RecognizePagesMessage(automatic: true));
        self::assertSame(0, $this->languageRounds);
        $this->work($handler);
        self::assertSame(1, $this->languageRounds);
    }

    private function work(RecognizePagesTurnHandler $handler): void
    {
        while (($next = array_shift($this->sent)) !== null) {
            $handler($next);
        }
    }

    private function handler(int $pages): RecognizePagesTurnHandler
    {
        $store = $this->createStub(PageRecognitionStoreInterface::class);
        $store->method('next')->willReturnCallback(function () use ($pages): ?PageToRecognize {
            $page = array_find($pages === 0 ? [] : range(1, $pages), fn (int $page): bool => !isset($this->kept[$page]) && !isset($this->waiting[$page]));

            return $page === null ? null : new PageToRecognize(Uuid::v7(), Uuid::v7(), $this->file, 'hash', 5, 1_798_500_000, $page);
        });
        $store->method('hold')->willReturn(true);
        $store->method('keep')->willReturnCallback(function (PageToRecognize $page, string $text): void {
            $this->kept[$page->page] = $text;
        });
        $store->method('putOff')->willReturnCallback(function (PageToRecognize $page): void {
            $this->putOff[] = self::FAULT;
            $this->waiting[$page->page] = true;
        });
        $store->method('putOffPage')->willReturnCallback(function (PageToRecognize $page, int $attempts): void {
            $this->putOff[] = "page {$page->page} of {$attempts} attempts";
            $this->waiting[$page->page] = true;
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('realPath')->willReturnArgument(1);
        $files->method('lockAvailableHashesByPathsForImport')->willReturnCallback(fn (): array => [$this->file => $this->indexedHash]);
        $documents = $this->createStub(PdfDocumentPortInterface::class);
        $documents->method('recognize')->willReturnCallback(function (string $path, int $page): PdfPageWords {
            $this->read[] = $page;
            $this->whileReading?->__invoke();
            $ending = $this->endings[$page] ?? DocumentOutcome::Done;

            return match (true) {
                $ending instanceof Throwable => throw $ending,
                $ending === DocumentOutcome::Done => new PdfPageWords($ending, [
                    ['text' => 'side', 'box' => [1, 2, 3, 4], 'line' => 0, 'block' => 0],
                    ['text' => (string) $page, 'box' => [5, 2, 6, 4], 'line' => 0, 'block' => 0],
                ]),
                default => new PdfPageWords($ending),
            };
        });
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnCallback(fn (): bool => $this->settingsFail ? throw new RuntimeException('The database is away.') : $this->isSwitchedOn);
        $cancellation = $this->createStub(JobCancellationCheckpointInterface::class);
        $cancellation->method('check')->willReturnCallback(function (): void {
            if ($this->isCancelled) {
                throw new JobCancelledException('job');
            }
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            if ($message instanceof FindLanguagesMessage) {
                $this->languageRounds++;
            } else {
                self::assertInstanceOf(RecognizePagesMessage::class, $message);
                $this->sent[] = $message;
            }

            return new Envelope($message);
        });

        return new RecognizePagesTurnHandler(
            $store,
            new PageRecognition($store, $this->createStub(PublicationRepositoryInterface::class), $files, $documents, $transaction),
            $this->rounds,
            $settings,
            $cancellation,
            $bus,
            new LanguageRound($bus, new NullLogger()),
            new NullLogger(),
        );
    }
}
