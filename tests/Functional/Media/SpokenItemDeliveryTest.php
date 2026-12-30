<?php

declare(strict_types=1);

namespace App\Tests\Functional\Media;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Media\Application\DTO\SpokenChapter;
use App\Media\Application\DTO\SpokenItem;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Session\Application\Port\PlaybackCoordinationInterface;
use App\Session\Application\Port\PlaybackOperation;
use App\Session\Domain\Model\Device\Device;
use App\Session\Domain\Repository\Device\DeviceRepositoryInterface;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Media\InMemorySpokenItems;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use Doctrine\DBAL\Connection;
use Symfony\Component\BrowserKit\Response;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** A member plays the files of a book that lies in a library, and somebody else gets none of them. */
final class SpokenItemDeliveryTest extends TestCase
{
    private const array BROWSER = ['containers' => ['mp3', 'mp4', 'ogg'], 'audioCodecs' => ['mp3', 'aac', 'opus']];

    private string $directory;
    private SpokenItem $book;
    private SpokenItem $rare;
    private PublicId $cover;
    private User $member;
    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/baander-spoken-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory, 0700));
        // A frame with a length header for a constant bit rate, and one without any.
        $frame = static fn (string $name): string => str_pad("\xFF\xFB\x90\x00" . str_repeat("\0", 32) . $name, 417, "\0");
        file_put_contents($this->directory . '/part 1.mp3', $frame('Info') . $frame('') . random_bytes(4096));
        file_put_contents($this->directory . '/part 2.mp3', $frame('') . $frame('') . random_bytes(4096));
        file_put_contents($this->directory . '/rare.wma', random_bytes(4096));
        $library = new LibraryEntity('Books', 'spoken-' . bin2hex(random_bytes(8)), $this->directory, 'audiobook', 'local');
        $this->entityManager->persist($library);
        $this->entityManager->flush();
        $this->cover = new PublicId();
        $this->book = InMemorySpokenItems::book(
            $library->getId(),
            [$this->directory . '/part 1.mp3' => 600_250, $this->directory . '/part 2.mp3' => 930_500],
            [new SpokenChapter('The Storm', 0, 700_000), new SpokenChapter(null, 700_000, 1_530_750)],
            cover: $this->cover,
        );
        $this->rare = InMemorySpokenItems::book($library->getId(), [$this->directory . '/rare.wma' => 60_000], codec: 'wmav2');
        self::getContainer()->set(SpokenItemsInterface::class, new InMemorySpokenItems($this->book, $this->rare));
        $this->member = $this->createTestUser();
        $this->stranger = $this->createTestUser();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($this->member->getId(), $library->getId());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testTheItemNamesItsFilesAndChaptersWithTheirTimesInTheWhole(): void
    {
        $path = '/api/spoken-items/' . $this->book->publicId->toString();

        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $this->member), 200, 'data')['data'];

        self::assertSame([
            'publicId' => $this->book->publicId->toString(),
            'title' => 'The Lighthouse Keeper',
            'byline' => 'Ellen Winther',
            'coverUrl' => '/api/images/' . $this->cover->toString() . '/file',
            'duration' => 1530.75,
            'files' => [
                ['publicId' => $this->fileId(0), 'start' => 0, 'duration' => 600.25],
                ['publicId' => $this->fileId(1), 'start' => 600.25, 'duration' => 930.5],
            ],
            'chapters' => [
                ['title' => 'The Storm', 'start' => 0, 'end' => 700],
                ['title' => null, 'start' => 700, 'end' => 1530.75],
            ],
        ], $data);
        $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $this->stranger), 404);
        $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/spoken-items/' . new PublicId()->toString(), $this->member), 404);
        $this->assertJsonResponse($this->anonymousRequest('GET', $path), 401);
    }

    public function testAFileIsDeliveredAsItIsWithByteRangesToTheMemberAlone(): void
    {
        $decision = $this->negotiate($this->member, $this->fileId(0));
        self::assertSame('original', $decision['kind']);
        $bytes = (string) file_get_contents($this->directory . '/part 1.mp3');

        $whole = $this->fetched($decision['url']);
        self::assertSame([200, 'audio/mpeg', $bytes], [$whole->getStatusCode(), $whole->getHeader('Content-Type'), $whole->getContent()]);
        $range = $this->fetched($decision['url'], ['HTTP_RANGE' => 'bytes=400-499']);
        self::assertSame([206, substr($bytes, 400, 100)], [$range->getStatusCode(), $range->getContent()]);

        self::assertSame(403, $this->fetched($decision['url'] . 'x')->getStatusCode());
        self::assertSame(403, $this->fetched($this->signed($this->stranger, $this->fileId(0)))->getStatusCode());
        self::assertSame(403, $this->fetched($this->signed($this->member, new PublicId()->toString()))->getStatusCode());
        $refused = $this->authenticatedRequest('POST', '/api/stream/delivery', $this->stranger, ['kind' => 'spoken', 'id' => $this->fileId(0)] + self::BROWSER);
        self::assertSame('Playback media is unavailable.', $this->assertJsonResponse($refused, 409)['error']['message']);
    }

    public function testAFileWithoutALengthHeaderIsCopiedForABrowserAndNotForAPlayerThatReadsUpToThePlace(): void
    {
        $browser = $this->negotiate($this->member, $this->fileId(1));
        self::assertSame(['copy', 'mp4'], [$browser['kind'], $browser['selection']['container']]);
        self::assertStringContainsString('&mode=copy&', $browser['url']);
        self::assertSame(1, $this->renditions(), 'Asking begins the copy.');

        $desktop = $this->negotiate($this->member, $this->fileId(1), ['findsPlacesInMp3' => true]);
        self::assertSame('original', $desktop['kind']);
        self::assertSame(200, $this->fetched($desktop['url'])->getStatusCode());
    }

    public function testAskingForARareFormatBeginsItsConversionOnceAndAnswersThatItIsUnderWay(): void
    {
        $file = $this->rare->files[0]->publicId->toString();
        self::assertSame('audio_transcoding_disabled', $this->negotiate($this->member, $file)['reason']);
        self::getContainer()->get(SystemSettingStoreInterface::class)->save([TranscodeSettingDefinitions::ENABLED => true]);

        $first = $this->negotiate($this->member, $file);
        $second = $this->negotiate($this->member, $file);

        self::assertSame(['encoded', 'audio_codec_unsupported'], [$first['kind'], $first['reason']]);
        self::assertSame('encoded', $second['kind']);
        self::assertStringContainsString('&format=opus&', $first['url']);
        self::assertSame(1, $this->renditions());
        $row = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT mode, format, bitrate, state, length_ms, requester_user_id FROM audio_rendition_runtime WHERE track_key = ?', [$file]);
        self::assertSame(
            ['mode' => 'encode', 'format' => 'opus', 'bitrate' => 128_000, 'state' => 'pending', 'length_ms' => 60_000, 'requester_user_id' => $this->member->getId()->toString()],
            $row,
        );
    }

    public function testFetchingARenditionThatNobodyNegotiatedBeginsNoWork(): void
    {
        self::getContainer()->get(SystemSettingStoreInterface::class)->save([TranscodeSettingDefinitions::ENABLED => true]);
        $grant = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/receiver-grants', $this->member, [
            'destinationId' => $this->playOnABrowser()['destinationId'], 'mediaKind' => 'spoken', 'mediaPublicId' => $this->book->publicId->toString(), 'delivery' => 'rendition', 'format' => 'mp3', 'bitrate' => 320_000,
        ]), 200, 'data')['data'];

        $answers = [
            $this->authenticatedRequest('GET', '/api/stream/original/spoken?format=mp3&bitrate=320000&id=' . $this->fileId(0), $this->member)->getStatusCode(),
            $this->authenticatedRequest('GET', '/api/stream/original/spoken?mode=copy&id=' . $this->fileId(0), $this->member)->getStatusCode(),
            $this->fetched($grant['url'] . '&file=' . $this->fileId(0))->getStatusCode(),
        ];

        self::assertSame([409, 409, 409], $answers);
        self::assertSame(0, $this->renditions());
    }

    public function testAFileThatIsGoneSaysSo(): void
    {
        $url = $this->negotiate($this->member, $this->fileId(0))['url'];
        unlink($this->directory . '/part 1.mp3');

        $gone = $this->fetched($url);

        self::assertSame(409, $gone->getStatusCode());
        self::assertSame(['reason' => 'media_unavailable'], json_decode($gone->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']['details']);
    }

    public function testAReceiverGrantForTheBookThatPlaysReachesItsFilesAndNoOthers(): void
    {
        $receiver = $this->playOnABrowser();
        $ask = fn (SpokenItem $item): HttpResponse => $this->authenticatedRequest('POST', '/api/receiver-grants', $this->member, [
            'destinationId' => $receiver['destinationId'], 'mediaKind' => 'spoken', 'mediaPublicId' => $item->publicId->toString(),
        ]);

        $grant = $this->assertJsonResponse($ask($this->book), 200, 'data')['data'];

        self::assertStringStartsWith('/api/receiver/spoken?token=', $grant['url']);
        foreach (['/part 1.mp3', '/part 2.mp3'] as $index => $name) {
            $file = $this->fetched($grant['url'] . '&file=' . $this->fileId($index));
            self::assertSame([200, file_get_contents($this->directory . $name)], [$file->getStatusCode(), $file->getContent()]);
        }
        self::assertSame(404, $this->fetched($grant['url'])->getStatusCode());
        self::assertSame(404, $this->fetched($grant['url'] . '&file=' . $this->rare->files[0]->publicId->toString())->getStatusCode());
        $this->assertJsonResponse($ask($this->rare), 409);
    }

    /** @return array<string, mixed> the endpoint that plays the book */
    private function playOnABrowser(): array
    {
        $owner = $this->member->getId();
        $device = new Uuid();
        self::getContainer()->get(DeviceRepositoryInterface::class)->save(Device::create($owner, $device, 'Browser'));
        $sessions = self::getContainer()->get(PlaybackCoordinationInterface::class);
        $registered = $sessions->execute($owner, PlaybackOperation::Endpoint, [
            'deviceId' => $device->toString(), 'endpointId' => new Uuid()->toString(), 'capabilities' => ['spoken'],
        ]);
        $endpoint = $registered['endpoint'];
        $sessions->execute($owner, PlaybackOperation::Transfer, [
            'requestId' => new Uuid()->toString(), 'expectedRevision' => $registered['revision'], 'targetIncarnationId' => $endpoint['incarnationId'],
            'media' => ['kind' => 'spoken', 'publicId' => $this->book->publicId->toString()],
        ]);

        return $endpoint;
    }

    private function fileId(int $index): string
    {
        return $this->book->files[$index]->publicId->toString();
    }

    /**
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private function negotiate(User $listener, string $file, array $more = []): array
    {
        return $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/stream/delivery', $listener, ['kind' => 'spoken', 'id' => $file] + $more + self::BROWSER),
            200,
        );
    }

    private function signed(User $owner, string $file): string
    {
        return self::getContainer()->get(StreamAuthPortInterface::class)->signUrl('/api/stream/original/spoken?' . http_build_query([
            'id' => $file, 'owner' => $owner->getId()->toString(),
        ]))['url'];
    }

    /** @param array<string, string> $headers */
    private function fetched(string $url, array $headers = []): Response
    {
        $this->client->request('GET', $url, [], [], $headers);

        return $this->client->getInternalResponse();
    }

    private function renditions(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT count(*) FROM audio_rendition_runtime');
    }
}
