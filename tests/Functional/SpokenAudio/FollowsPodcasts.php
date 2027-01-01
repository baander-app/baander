<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Application\Message\FetchEpisodesMessage;
use App\SpokenAudio\Application\Message\ReadPodcastFeedMessage;
use App\SpokenAudio\Application\Message\SubscribeFromListMessage;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use Baander\HttpClient\PublicDownload;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** A library that the server keeps in a temporary folder, a publisher in place of the network, and a worker. */
trait FollowsPodcasts
{
    use BuildsPodcastLibrary;

    private PodcastPublisher $publisher;
    private string $folders;

    /** Behind setUp(), which starts the kernel. */
    #[Before(-1)]
    protected function findPublisher(): void
    {
        $this->publisher = new PodcastPublisher();
        $this->folders = sys_get_temp_dir() . '/baander-kept-' . (random_bytes(4) |> bin2hex(...));
        static::getContainer()->set(PublicDownload::class, $this->publisher->download());
    }

    #[After]
    protected function removeKeptFolders(): void
    {
        new Filesystem()->remove($this->folders);
    }

    private function keptLibrary(User ...$members): Library
    {
        $library = Library::createKept('Podcasts', new LibrarySlug('kept-' . (random_bytes(4) |> bin2hex(...))), new LibraryPath($this->folders), LibraryType::Podcast);
        static::getContainer()->get(LibraryRepositoryInterface::class)->save($library);
        new Filesystem()->mkdir($library->getPath()->toString());
        foreach ($members as $member) {
            $this->grant($member, $library);
        }

        return $library;
    }

    private function send(User $member, Library $library, string $address): Response
    {
        return $this->authenticatedRequest('POST', '/api/podcasts/subscriptions', $member, ['address' => $address, 'library' => $library->getPublicId()->toString()]);
    }

    /** @return string the public ID of the show */
    private function subscribe(User $member, Library $library, string $address, int $status): string
    {
        $show = $this->assertJsonResponse($this->send($member, $library, $address), $status, 'data')['data']['show'];
        self::assertMatchesRegularExpression(PublicId::REGEX, $show);

        return $show;
    }

    /** @return array<string, mixed> */
    private function subscriptions(User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/podcasts/subscriptions', $member), 200, 'data')['data'];
    }

    private function refusal(Response $response): string
    {
        $answer = $this->assertJsonResponse($response, 422);

        return $answer['error']['details']['reason'] ?? self::fail((string) $response->getContent());
    }

    /** Takes the right to subscribe away. */
    private function forbid(User $member, User $admin): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('PUT', "/api/admin/users/{$member->getPublicId()->toString()}/settings/podcast.subscribe", $admin, ['value' => false]), 200);
    }

    /** Handles the messages that wait, and those that they send, as a worker does. */
    private function deliver(): void
    {
        $bus = static::getContainer()->get(MessageBusInterface::class);
        for ($turn = 0; $turn < 50; ++$turn) {
            $waiting = $this->queued(FetchEpisodesMessage::class, ReadPodcastFeedMessage::class, SubscribeFromListMessage::class);
            if ($waiting === []) {
                return;
            }
            foreach ($waiting as $envelope) {
                $this->transport()->ack($envelope);
                $bus->dispatch($envelope->with(new ReceivedStamp('async')));
            }
        }
        self::fail('The messages do not end.');
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /**
     * The messages of these kinds that no worker has taken, those with a delay included.
     *
     * @return list<Envelope>
     */
    private function queued(string ...$kinds): array
    {
        $ids = static fn (array $envelopes): array => array_map(static fn (Envelope $envelope): mixed => $envelope->last(TransportMessageIdStamp::class)?->getId(), $envelopes);
        $taken = $ids([...$this->transport()->getAcknowledged(), ...$this->transport()->getRejected()]);

        return array_filter(
            $this->transport()->getSent(),
            static fn (Envelope $envelope): bool => in_array($envelope->getMessage()::class, $kinds, true) && !in_array($ids([$envelope])[0], $taken, true),
        ) |> array_values(...);
    }

    /** @return list<string> */
    private static function files(Library $library): array
    {
        return array_values(array_diff((array) scandir($library->getPath()->toString()), ['.', '..']));
    }

    private static function png(int $blue = 80): string
    {
        $image = imagecreatetruecolor(300, 300);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 20, 80, $blue));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
