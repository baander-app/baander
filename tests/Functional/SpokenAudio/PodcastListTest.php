<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Application\Service\WorkRounds;
use App\SpokenAudio\Application\Command\ReadDueFeedsCommand;
use App\SpokenAudio\Application\DTO\ListedPodcast;
use App\SpokenAudio\Application\Message\SubscribeFromListMessage;
use App\SpokenAudio\Application\MessageHandler\SubscribeFromListHandler;
use App\SpokenAudio\Application\Port\AwaitedSubscriptionsInterface;
use App\SpokenAudio\Application\Port\PodcastListFormatInterface;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/** From the list of another app to its podcasts, and back to a list. */
final class PodcastListTest extends TestCase
{
    use FollowsPodcasts;

    private const string MOLE = 'https://media.baander.app/molen.xml?key=hemmelig';
    private const string PIER = 'https://media.baander.app/kajen.xml';
    private const string LIGHT = 'https://media.baander.app/fyret.xml';

    public function testAListIsSubscribedToInTheBackground(): void
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');
        $library = $this->keptLibrary($member);
        $this->publish([self::MOLE => 'Molen', self::PIER => 'Kajen']);
        $this->publisher->answers[self::LIGHT] = static fn (): MockResponse => new MockResponse('', ['http_code' => 404]);
        $this->subscribe($member, $library, self::PIER, 201);

        $brought = $this->bring($member, $library, [self::MOLE => 'Om molen', self::PIER => 'Kajen', self::LIGHT => 'Fyret', 'havnen' => 'Havnen']);

        self::assertSame(['found' => 4, 'known' => 1, 'added' => 2], $brought);
        self::assertSame([2, [['Havnen', null, 'This is no address. That of a podcast begins with https://.']]], $this->list($member));
        $this->deliver();

        self::assertSame(['Kajen', 'Molen'], array_column($this->subscriptions($member)['subscriptions'], 'title'));
        self::assertSame(
            [0, [['Fyret', self::LIGHT, 'There is nothing at this address. Check the spelling.'], ['Havnen', null, 'This is no address. That of a podcast begins with https://.']]],
            $this->list($member),
        );
    }

    public function testTheSameListAgainAddsWhatIsMissing(): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $library = $this->keptLibrary($member);
        $list = [self::MOLE => 'Molen', self::PIER => 'Kajen'];
        $this->publish([self::MOLE => 'Molen']);
        $this->publisher->answers[self::PIER] = static fn (): MockResponse => new MockResponse('', ['http_code' => 404]);
        $this->bring($member, $library, $list);
        $this->deliver();
        self::assertSame(0, $this->list($member)[0]);
        $this->publish([self::PIER => 'Kajen']);

        self::assertSame(['found' => 2, 'known' => 1, 'added' => 1], $this->bring($member, $library, $list));
        self::assertSame([1, []], $this->list($member));
        $this->deliver();

        self::assertSame([0, []], $this->list($member));
        self::assertCount(2, $this->subscriptions($member)['subscriptions']);
        self::assertSame(['found' => 2, 'known' => 2, 'added' => 0], $this->bring($member, $library, $list));
    }

    public function testAPasswordInAnAddressIsKeptNowhere(): void
    {
        $member = $this->createTestUser(name: 'Dirch Passer');
        $library = $this->keptLibrary($member);

        $this->bring($member, $library, ['https://dirch:hemmelig@media.baander.app/a.xml' => 'https://dirch:hemmelig@media.baander.app/a.xml', 'ftp://dirch:hemmelig@baander.app/b' => 'Broen']);

        self::assertSame(['media.baander.app', 'Broen'], array_column($this->list($member)[1], 0));
        self::assertStringNotContainsString('hemmelig', json_encode($this->connection()->fetchAllAssociative('SELECT * FROM podcast_awaited_subscriptions'), JSON_THROW_ON_ERROR));
    }

    public function testAnAddressThatNothingAnswersAtIsTriedThreeTimes(): void
    {
        $member = $this->createTestUser(name: 'Lily Broberg');
        $this->publisher->answers[self::MOLE] = static fn (): MockResponse => new MockResponse('', ['error' => 'No connection']);
        $this->bring($member, $this->keptLibrary($member), [self::MOLE => 'Molen']);

        foreach ([1, 2, 3] as $try) {
            $this->deliver();
            self::assertSame($try, $this->connection()->fetchOne('SELECT tries FROM podcast_awaited_subscriptions'));
            self::assertSame($try === 3 ? [0, 1] : [1, 0], [$this->list($member)[0], count($this->list($member)[1])]);
            // Nothing is due for ten minutes.
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());
            $this->deliver();
            self::assertSame($try, $this->connection()->fetchOne('SELECT tries FROM podcast_awaited_subscriptions'));
            $this->later();
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());
        }

        self::assertSame('Nothing answered at this address. Check it, or try again later.', $this->list($member)[1][0][2]);
    }

    /** As a feed on which the reading stumbles, or a worker that dies. */
    public function testAnAddressThatEndsTheWorkIsRefusedInTheEnd(): void
    {
        $member = $this->createTestUser(name: 'Preben Kaas');
        $library = $this->keptLibrary($member);
        $this->publish([self::PIER => 'Kajen']);
        $this->publisher->answers[self::MOLE] = static fn () => throw new RuntimeException('Broken.');
        $this->bring($member, $library, [self::MOLE => 'Molen', self::PIER => 'Kajen']);

        for ($try = 1; $try <= 3; ++$try) {
            $failure = null;
            try {
                $this->deliver();
            } catch (HandlerFailedException $thrown) {
                $failure = $thrown;
            }
            self::assertInstanceOf(HandlerFailedException::class, $failure, 'A failure is not hidden.');
            self::assertCount($try, array_keys($this->publisher->asked, self::MOLE, true));
            $this->later();
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new SubscribeFromListMessage($member->getId()->toString()));
        }
        $this->deliver();

        self::assertSame([0, [['Molen', self::MOLE, 'Nothing answered at this address. Check it, or try again later.']]], $this->list($member));
        self::assertSame(['Kajen'], array_column($this->subscriptions($member)['subscriptions'], 'title'));
    }

    public function testARightThatIsTakenAwayEndsTheListWithoutARequest(): void
    {
        $member = $this->createTestUser(name: 'Kirsten Walther');
        $this->bring($member, $this->keptLibrary($member), [self::MOLE => 'Molen', self::PIER => 'Kajen']);
        $this->forbid($member, $this->createSuperAdminUser());

        $this->deliver();

        self::assertSame([], $this->publisher->asked);
        self::assertSame(array_fill(0, 2, 'Your account may not subscribe to podcasts. An administrator can allow it.'), array_column($this->list($member)[1], 2));
    }

    public function testALibraryThatIsClosedEndsItsPartOfTheListsAlone(): void
    {
        $member = $this->createTestUser(name: 'Ulf Pilgaard');
        [$closed, $open] = [$this->keptLibrary($member), $this->keptLibrary($member)];
        $this->publish([self::LIGHT => 'Fyret']);
        $this->bring($member, $closed, [self::MOLE => 'Molen', self::PIER => 'Kajen']);
        $this->bring($member, $open, [self::LIGHT => 'Fyret']);
        $this->connection()->executeStatement('DELETE FROM user_library_access WHERE library_id = ?', [$closed->getId()->toString()]);

        $this->deliver();

        self::assertSame([self::LIGHT], $this->askedFeeds());
        self::assertSame(array_fill(0, 2, 'You can no longer open the library that this podcast was meant for.'), array_column($this->list($member)[1], 2));
        self::assertSame(['Fyret'], array_column($this->subscriptions($member)['subscriptions'], 'title'));
    }

    public function testAMemberStopsAListAndRemovesTheNote(): void
    {
        $member = $this->createTestUser(name: 'Bodil Udsen');
        $other = $this->createTestUser(name: 'Jørgen Ryg');
        $library = $this->keptLibrary($member, $other);
        $this->bring($member, $library, [self::MOLE => 'Molen', 'havnen' => 'Havnen']);
        $this->bring($other, $library, [self::PIER => 'Kajen', 'broen' => 'Broen']);

        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/podcasts/subscriptions/list/waiting', $member)->getStatusCode());
        self::assertSame([0, 1], [$this->list($member)[0], count($this->list($member)[1])]);
        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/podcasts/subscriptions/list/refused', $member)->getStatusCode());
        self::assertSame([0, []], $this->list($member));
        self::assertSame([1, 1], [$this->list($other)[0], count($this->list($other)[1])]);
        self::assertSame(404, $this->authenticatedRequest('DELETE', '/api/podcasts/subscriptions/list/all', $member)->getStatusCode());
    }

    public function testTheAppsOfTheMemberLearnOfIt(): void
    {
        $member = $this->createTestUser(name: 'Arthur Jensen');
        $library = $this->keptLibrary($member);
        $announced = fn (): array => $this->connection()->fetchAllNumeric('DELETE FROM query_change_inbox RETURNING family, scope_kind, scope_id');
        $forMember = [['catalog', 'user', $member->getId()->toString()]];
        $announced();

        $this->bring($member, $library, [self::MOLE => 'Molen']);
        self::assertSame($forMember, $announced());
        self::assertNotNull(static::getContainer()->get(AwaitedSubscriptionsInterface::class)->take($member->getId(), new DateTimeImmutable()));
        self::assertSame([], $announced(), 'A try changes nothing that anybody sees.');
        $this->later();
        $this->deliver();
        self::assertSame($forMember, $announced(), 'It was refused.');
        $this->authenticatedRequest('DELETE', '/api/podcasts/subscriptions/list/refused', $member);
        self::assertSame($forMember, $announced());
    }

    public function testAListIsOneRoundWithAPauseBetweenItsPodcasts(): void
    {
        $member = $this->createTestUser(name: 'Karl Stegger');
        $library = $this->keptLibrary($member);
        $this->publish([self::MOLE => 'Molen', self::PIER => 'Kajen', self::LIGHT => 'Fyret']);
        $this->bring($member, $library, [self::MOLE => 'Molen', self::PIER => 'Kajen']);
        $message = $this->queued(SubscribeFromListMessage::class)[0]->getMessage();
        self::assertInstanceOf(SubscribeFromListMessage::class, $message);
        $this->transport()->reset();

        static::getContainer()->get(SubscribeFromListHandler::class)($message);

        [$next] = $this->queued(SubscribeFromListMessage::class);
        self::assertSame(6000, $next->last(DelayStamp::class)?->getDelay());
        // Another list and the job come while the round goes on.
        $this->bring($member, $library, [self::LIGHT => 'Fyret']);
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());
        $others = array_filter($this->queued(SubscribeFromListMessage::class), static fn (Envelope $envelope): bool => $envelope->getMessage() != $next->getMessage());
        $this->transport()->reset();
        foreach ($others as $envelope) {
            static::getContainer()->get(SubscribeFromListHandler::class)($envelope->getMessage());
        }

        self::assertCount(2, $others);
        self::assertSame([], $this->queued(SubscribeFromListMessage::class));
        self::assertSame([self::MOLE], $this->askedFeeds());
        self::assertTrue(static::getContainer()->get(WorkRounds::class)->isRunning(SubscribeFromListHandler::WORK . $member->getId()->toString()));
    }

    public function testAnAccountAwaitsAThousandPodcasts(): void
    {
        $member = $this->createTestUser(name: 'Buster Larsen');
        $library = $this->keptLibrary($member);
        $many = static fn (int $from, int $to): array => range($from, $to)
            |> (static fn (array $numbers): array => array_map(static fn (int $number): string => "https://media.baander.app/{$number}.xml", $numbers))
            |> (static fn (array $addresses): array => array_fill_keys($addresses, 'Molen'));

        // What waits already needs no room.
        $list = $many(1, 1000);
        for ($time = 0; $time < 2; ++$time) {
            self::assertSame(['found' => 1000, 'known' => 0, 'added' => 1000], $this->bring($member, $library, $list));
        }
        $next = $many(1000, 1001);
        $response = $this->sendList($member, $library, $next);
        self::assertSame('too_many_awaited', $this->refusal($response));
        self::assertSame(1000, $this->list($member)[0]);
    }

    #[TestWith(['no_list', '<html><body>Molen</body></html>'])]
    #[TestWith(['no_list', ''])]
    public function testAnythingElseIsRefused(string $reason, string $file): void
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');

        self::assertSame($reason, $this->refusal($this->sendFile($member, $this->keptLibrary($member)->getPublicId()->toString(), $file)));
    }

    public function testWhoMayBringAListAndWhere(): void
    {
        $member = $this->createTestUser();
        foreach (['', 'podcasts'] as $none) {
            self::assertSame(400, $this->sendFile($member, $none, '<opml/>')->getStatusCode());
        }
        $library = $this->keptLibrary($member);
        $list = [self::MOLE => 'Molen'];

        self::assertSame('library_not_kept', $this->refusal($this->sendList($member, $this->podcastLibrary($member), $list)));
        self::assertSame(404, $this->sendList($this->createTestUser('stranger@baander.app'), $library, $list)->getStatusCode());
        $this->assertJsonResponse($this->delegatedRequest('GET', '/api/podcasts/subscriptions/list', $member, ['library']), 403);
        $this->forbid($member, $this->createSuperAdminUser());
        self::assertSame('subscribing_disabled', $this->refusal($this->sendList($member, $library, $list)));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM podcast_awaited_subscriptions'));
    }

    public function testTheSubscriptionsAreSavedAsAList(): void
    {
        $member = $this->createTestUser(name: 'Ghita Nørby');
        $other = $this->createTestUser(name: 'Ove Sprogøe');
        $library = $this->keptLibrary($member, $other);
        $this->publish([self::MOLE => 'Molen & "havet"', self::PIER => 'Kajen']);
        $this->subscribe($member, $library, self::MOLE, 201);
        $this->subscribe($other, $library, self::PIER, 201);

        $response = $this->authenticatedRequest('GET', '/api/podcasts/subscriptions/list', $member);

        self::assertSame(['text/x-opml; charset=UTF-8', 'attachment; filename=podcasts.opml'], [$response->headers->get('Content-Type'), $response->headers->get('Content-Disposition')]);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertEquals([new ListedPodcast('Molen & "havet"', self::MOLE)], static::getContainer()->get(PodcastListFormatInterface::class)->read((string) $response->getContent()));
    }

    /** @param array<string, string> $feeds the titles by the addresses */
    private function publish(array $feeds): void
    {
        foreach ($feeds as $address => $title) {
            $this->publisher->answers[$address] = PodcastPublisher::feed($title, [md5($address) => ['Første', 1]]);
        }
    }

    /**
     * @param array<string, string> $podcasts the names by the addresses
     *
     * @return array{found: int, known: int, added: int}
     */
    private function bring(User $member, Library $library, array $podcasts): array
    {
        return $this->assertJsonResponse($this->sendList($member, $library, $podcasts), 202, 'data')['data'];
    }

    /** @param array<string, string> $podcasts */
    private function sendList(User $member, Library $library, array $podcasts): Response
    {
        $list = [];
        foreach ($podcasts as $address => $name) {
            $list[] = new ListedPodcast($name, $address);
        }
        $file = static::getContainer()->get(PodcastListFormatInterface::class)->write($list);

        return $this->sendFile($member, $library->getPublicId()->toString(), $file);
    }

    private function sendFile(User $member, string $library, string $file): Response
    {
        $headers = ['CONTENT_TYPE' => 'application/octet-stream', BaanderHeader::TestUserId->serverKey() => $member->getId()->toString()];
        $this->client->request('POST', "/api/podcasts/subscriptions/list?library={$library}", server: $headers, content: $file);

        return $this->client->getResponse();
    }

    /** @return array{int, list<array{string, ?string, string}>} how many wait, and the names, addresses and reasons of those that were refused */
    private function list(User $member): array
    {
        $list = $this->subscriptions($member)['list'];

        return [$list['waiting'], array_map(array_values(...), $list['refused'])];
    }

    /** @return list<string> */
    private function askedFeeds(): array
    {
        return array_intersect($this->publisher->asked, [self::MOLE, self::PIER, self::LIGHT]) |> array_values(...);
    }

    private function later(): void
    {
        $this->connection()->executeStatement("UPDATE podcast_awaited_subscriptions SET next_try_at = next_try_at - INTERVAL '11 minutes' WHERE state = 'waiting'");
    }
}
