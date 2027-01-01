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
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use Baander\HttpClient\PublicDownload;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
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

    /** Handles the messages that wait, and those that they send, as a worker does. */
    private function deliver(): void
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $bus = static::getContainer()->get(MessageBusInterface::class);
        for ($turn = 0; $turn < 50; ++$turn) {
            $waiting = array_filter([...$transport->get()], static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof FetchEpisodesMessage || $envelope->getMessage() instanceof ReadPodcastFeedMessage);
            if ($waiting === []) {
                return;
            }
            foreach ($waiting as $envelope) {
                $transport->ack($envelope);
                $bus->dispatch($envelope->with(new ReceivedStamp('async')));
            }
        }
        self::fail('The messages do not end.');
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
