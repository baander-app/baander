<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Application\MessageHandler;

use App\Reading\Application\DTO\TitleToRead;
use App\Reading\Application\Message\FindLanguagesMessage;
use App\Reading\Application\MessageHandler\FindLanguagesTurnHandler;
use App\Reading\Application\Port\PublicationLanguageStoreInterface;
use App\Reading\Domain\Service\TextLanguage;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Service\WorkRounds;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class FindLanguagesTurnHandlerTest extends TestCase
{
    /** @var array<string, string> the words of the titles that wait, by ID */
    private array $waiting = [];

    /** @var list<?string> what was stored */
    private array $kept = [];

    /** @var list<array{message: FindLanguagesMessage, delay: ?int}> */
    private array $sent = [];

    private bool $isHeldByAnother = false;
    private bool $storeFails = false;
    private bool $isCancelled = false;
    private WorkRounds $rounds;

    protected function setUp(): void
    {
        $this->rounds = new WorkRounds(new ArrayAdapter());
    }

    public function testATurnReadsOneTitleAndQueuesTheNextUntilNoneWaits(): void
    {
        $this->waiting = self::titles(str_repeat('hun blev her efter mødet, og det er ikke noget nyt ', 100), 'Forside');
        $handler = $this->handler();

        $handler(new FindLanguagesMessage());
        self::assertSame(['da'], $this->kept);
        self::assertCount(1, $this->sent);

        $this->work($handler);
        self::assertSame(['da', null], $this->kept);
        self::assertFalse($this->rounds->isRunning(FindLanguagesTurnHandler::WORK));
    }

    public function testASecondRoundEndsWithoutWorkWhileOneRuns(): void
    {
        $this->waiting = self::titles('Forside', 'Bagside');
        $handler = $this->handler();
        $handler(new FindLanguagesMessage());

        $handler(new FindLanguagesMessage());

        self::assertCount(1, $this->kept);
        self::assertCount(1, $this->sent);
    }

    public function testATitleThatAnotherTransactionHoldsIsTriedAgainAfterAWhile(): void
    {
        $this->waiting = self::titles('Forside');
        $this->isHeldByAnother = true;
        $handler = $this->handler();

        $handler(new FindLanguagesMessage());
        self::assertSame([], $this->kept);
        self::assertGreaterThanOrEqual(1_000, $this->sent[0]['delay'] ?? 0);

        $this->isHeldByAnother = false;
        $this->work($handler);
        self::assertSame([null], $this->kept);
    }

    public function testACancelledRoundEnds(): void
    {
        $this->waiting = self::titles('Forside');
        $this->isCancelled = true;
        try {
            $this->handler()(new FindLanguagesMessage());
            self::fail('The cancellation reaches the worker.');
        } catch (JobCancelledException) {
            self::assertSame([[], []], [$this->kept, $this->sent]);
        }

        self::assertFalse($this->rounds->isRunning(FindLanguagesTurnHandler::WORK));
    }

    public function testATurnThatFailedStartsAgainWhenItIsRepeated(): void
    {
        $this->waiting = self::titles('Forside');
        $this->storeFails = true;
        $handler = $this->handler();
        try {
            $handler(new FindLanguagesMessage());
            self::fail('The failure reaches Messenger, which repeats the message.');
        } catch (RuntimeException) {
            self::assertFalse($this->rounds->isRunning(FindLanguagesTurnHandler::WORK));
        }

        $this->storeFails = false;
        $handler(new FindLanguagesMessage());
        self::assertSame([null], $this->kept);
    }

    /** @return array<string, string> */
    private static function titles(string ...$texts): array
    {
        return array_combine(array_map(static fn (): string => Uuid::v7()->toString(), $texts), $texts);
    }

    private function work(FindLanguagesTurnHandler $handler): void
    {
        while (($next = array_shift($this->sent)) !== null) {
            $handler($next['message']);
        }
    }

    private function handler(): FindLanguagesTurnHandler
    {
        $store = $this->createStub(PublicationLanguageStoreInterface::class);
        $store->method('next')->willReturnCallback(function (): ?TitleToRead {
            $id = $this->storeFails ? throw new RuntimeException('The database is away.') : array_key_first($this->waiting);

            return $id === null ? null : new TitleToRead(Uuid::fromString($id), new DateTimeImmutable());
        });
        $store->method('pages')->willReturnCallback(fn (Uuid $title): array => [$this->waiting[$title->toString()]]);
        $store->method('keep')->willReturnCallback(function (TitleToRead $title, ?string $language): bool {
            if ($this->isHeldByAnother) {
                return false;
            }
            unset($this->waiting[$title->id->toString()]);
            $this->kept[] = $language;

            return true;
        });
        $cancellation = $this->createStub(JobCancellationCheckpointInterface::class);
        $cancellation->method('check')->willReturnCallback(function (): void {
            if ($this->isCancelled) {
                throw new JobCancelledException('job');
            }
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []): Envelope {
            self::assertInstanceOf(FindLanguagesMessage::class, $message);
            $envelope = new Envelope($message, $stamps);
            $this->sent[] = ['message' => $message, 'delay' => $envelope->last(DelayStamp::class)?->getDelay()];

            return $envelope;
        });

        return new FindLanguagesTurnHandler($store, new TextLanguage(), $this->rounds, $cancellation, $bus);
    }
}
