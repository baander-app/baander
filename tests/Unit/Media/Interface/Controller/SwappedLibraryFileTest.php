<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media\Interface\Controller;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Interface\Controller\Subsonic\SubsonicError;
use App\Catalog\Interface\Controller\Subsonic\SubsonicStreamService;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\SpokenSourcePortInterface;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Domain\Model\TrackStreamMetadata;
use App\Media\Application\Service\SpokenConversion;
use App\Media\Interface\Controller\OriginalMediaController;
use App\Media\Interface\Controller\ReceiverMediaController;
use App\Media\Interface\Controller\StreamController;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MediaReadScope;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every route that answers with a file of a library. The library resolves the file, and then somebody
 * who can write into the media folder replaces it with a link before the route opens it.
 */
final class SwappedLibraryFileTest extends TestCase
{
    private string $directory;
    private string $file;
    private PublicId $id;
    private ?string $swappedFor = null;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/baander-swapped-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/library', 0700, true);
        $this->file = $this->directory . '/library/title.mp3';
        file_put_contents($this->file, 'the title');
        file_put_contents($this->directory . '/access-token.secret', 'the secret');
        $this->id = new PublicId();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /** @return iterable<string, array{string}> */
    public static function routes(): iterable
    {
        foreach (['original video', 'original track', 'streamed track', 'received video', 'received track', 'Subsonic stream', 'Subsonic download'] as $route) {
            yield $route => [$route];
        }
    }

    #[DataProvider('routes')]
    public function testTheTitleIsAnsweredFromTheFileThatWasOpened(string $route): void
    {
        $response = $this->answer($route);
        self::assertSame(200, $response->getStatusCode());

        // Swapped after the route opened it.
        unlink($this->file);
        symlink('../access-token.secret', $this->file);
        ob_start();
        $response->sendContent();

        self::assertSame('the title', ob_get_clean());
    }

    #[DataProvider('routes')]
    public function testATitleSwappedForALinkAnswersAsAMissingOneDoes(string $route): void
    {
        $this->swappedFor = '../access-token.secret';
        $swapped = $this->answer($route);

        self::assertTrue(is_link($this->file));
        self::assertSame(404, $swapped->getStatusCode());
        unlink($this->file);
        $this->swappedFor = null;
        self::assertSame($this->answer($route)->getContent(), $swapped->getContent());
    }

    private function answer(string $route): Response
    {
        $request = Request::create('https://baander.app/?' . http_build_query(['id' => $this->id->toString(), 'token' => 'receiver']));

        return match ($route) {
            'original video' => $this->original()->video($request),
            'original track' => $this->original()->track($request),
            'streamed track' => $this->stream()->streamById($request),
            'received video' => $this->receiver('video')->video($request),
            'received track' => $this->receiver('song')->track($request),
            'Subsonic stream' => $this->subsonic(static fn (SubsonicStreamService $streams): Response => $streams->deliver(new PublicId(), 'raw', null)),
            default => $this->subsonic(static fn (SubsonicStreamService $streams): Response => $streams->deliver(new PublicId(), null, null, download: true)),
        };
    }

    private function original(): OriginalMediaController
    {
        return new OriginalMediaController(
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->createStub(SystemSettingsPortInterface::class),
            $this->scopes(),
            $this->createStub(PlaybackMediaAccessInterface::class),
            $this->videos(),
            $this->tracks(),
            $this->createStub(AudioRenditionPortInterface::class),
            $this->createStub(StreamAuthPortInterface::class),
            $this->createStub(SpokenSourcePortInterface::class),
            new SpokenConversion($this->createStub(AudioRenditionPortInterface::class), $this->createStub(SystemSettingsPortInterface::class)),
        );
    }

    private function stream(): StreamController
    {
        $controller = new StreamController(
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->tracks(),
            $this->scopes(),
            $this->createStub(AudioRenditionPortInterface::class),
            $this->createStub(SystemSettingsPortInterface::class),
            $this->createStub(PlaybackMediaAccessInterface::class),
        );
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $controller->setTranslator($translator);

        return $controller;
    }

    private function receiver(string $kind): ReceiverMediaController
    {
        $grants = $this->createStub(ReceiverPlaybackGrantInterface::class);
        $grants->method('resolve')->willReturn([
            'media_kind' => $kind,
            'user_id' => Uuid::v7()->toString(),
            'media_public_id' => $this->id->toString(),
            'delivery' => ['kind' => 'original'],
        ]);

        $access = $this->createStub(PlaybackMediaAccessInterface::class);
        $access->method('videoScope')->willReturn(LibraryReadScope::unrestricted());

        return new ReceiverMediaController(
            $grants,
            $access,
            $this->tracks(),
            $this->videos(),
            $this->createStub(AudioRenditionPortInterface::class),
            $this->createStub(MediaExecutionPolicyInterface::class),
            $this->createStub(SystemSettingsPortInterface::class),
            $this->createStub(SpokenSourcePortInterface::class),
            new SpokenConversion($this->createStub(AudioRenditionPortInterface::class), $this->createStub(SystemSettingsPortInterface::class)),
        );
    }

    /** @param Closure(SubsonicStreamService): Response $deliver */
    private function subsonic(Closure $deliver): Response
    {
        try {
            return $deliver(new SubsonicStreamService(
                $this->tracks(),
                $this->createStub(AudioRenditionPortInterface::class),
                $this->createStub(MediaExecutionPolicyInterface::class),
                $this->createStub(SystemSettingsPortInterface::class),
            ));
        } catch (SubsonicError $error) {
            return new Response($error->getMessage(), 404);
        }
    }

    private function scopes(): MediaReadScopeProviderInterface
    {
        $scope = MediaReadScope::authenticated(new Uuid(), LibraryReadScope::unrestricted());
        $scopes = $this->createStub(MediaReadScopeProviderInterface::class);
        $scopes->method('current')->willReturn($scope);
        $scopes->method('forUser')->willReturn($scope);

        return $scopes;
    }

    private function tracks(): StreamPortInterface
    {
        $tracks = $this->createStub(StreamPortInterface::class);
        $tracks->method('getLibraryIdForTrack')->willReturn(new Uuid());
        $tracks->method('resolveTrackPath')->willReturnCallback($this->resolve(...));
        $tracks->method('getTrackMetadata')->willReturn(
            new TrackStreamMetadata($this->id->toString(), 'title.mp3', $this->file, 'audio/mpeg', 9, 'mp3', 128_000, 44_100, 2, 10.0),
        );

        return $tracks;
    }

    private function videos(): VideoPortInterface
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturnCallback(fn (): VideoSourceMetadata => new VideoSourceMetadata(
            new Uuid(), $this->id->toString(), $this->resolve(), 'title.mp4', 9, 'video/mp4', 'hash', 'mov,mp4', 'h264', 0, [], 1920, 1080, 24.0, 10.0,
        ));

        return $videos;
    }

    /** The path the library resolved; what it names can change from then on. */
    private function resolve(): string
    {
        if ($this->swappedFor !== null) {
            unlink($this->file);
            symlink($this->swappedFor, $this->file);
        }

        return $this->file;
    }
}
