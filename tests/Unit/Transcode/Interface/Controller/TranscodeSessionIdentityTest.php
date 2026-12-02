<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Interface\Controller;

use App\Auth\Infrastructure\Security\SecurityUser;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Transcode\PublicViewStub;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\Command\UpdateTranscodePositionCommand;
use App\Transcode\Application\Exception\RequestedQualityUnavailableException;
use App\Transcode\Application\Port\PlaybackPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Query\TranscodeSessionQueryPort;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Interface\Controller\TranscodeSessionController;
use App\Transcode\Interface\Request\CreateTranscodeSessionRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\Translator;

final class TranscodeSessionIdentityTest extends TestCase
{
    #[DataProvider('invalidIdentities')]
    public function testInvalidIdentityIsUnauthorizedBeforeAnyApplicationAccess(string $action, bool $anonymous): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($anonymous ? null : $this->createStub(UserInterface::class));
        $bus = $this->createMock(MessageBusInterface::class);
        $sessions = $this->createMock(TranscodeSessionPortInterface::class);
        $playback = $this->createMock(PlaybackPortInterface::class);
        $query = $this->createMock(TranscodeSessionQueryPort::class);
        $this->expectNoCalls($bus, MessageBusInterface::class);
        $this->expectNoCalls($sessions, TranscodeSessionPortInterface::class);
        $this->expectNoCalls($playback, PlaybackPortInterface::class);
        $this->expectNoCalls($query, TranscodeSessionQueryPort::class);
        $controller = new TranscodeSessionController($security, $bus, $sessions, $playback, new PublicViewStub());
        $controller->setTranslator(new Translator('en'));

        $response = match ($action) {
            'create' => $controller->create(new CreateTranscodeSessionRequest(videoId: Uuid::generate()->toString())),
            'index' => $controller->index(),
            'listSessions' => $controller->listSessions($query),
            default => throw new \LogicException('Unknown test action.'),
        };

        self::assertSame(401, $response->getStatusCode());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function invalidIdentities(): iterable
    {
        foreach (['create', 'index', 'listSessions'] as $action) {
            yield $action . '/anonymous' => [$action, true];
            yield $action . '/no UUID identity' => [$action, false];
        }
    }

    #[DataProvider('listActions')]
    public function testValidIdentityListsUsingItsUuid(string $action): void
    {
        $owner = Uuid::generate();
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($owner->toString(), 'viewer@baander.app', ''));
        $bus = $this->createMock(MessageBusInterface::class);
        $playback = $this->createMock(PlaybackPortInterface::class);
        $sessions = $this->createMock(TranscodeSessionPortInterface::class);
        $query = $this->createMock(TranscodeSessionQueryPort::class);
        $this->expectNoCalls($bus, MessageBusInterface::class);
        $this->expectNoCalls($playback, PlaybackPortInterface::class);
        if ($action === 'index') {
            $this->expectNoCalls($query, TranscodeSessionQueryPort::class);
            $sessions->expects(self::once())->method('findActiveByUser')->with($owner)->willReturn([]);
        } else {
            $this->expectNoCalls($sessions, TranscodeSessionPortInterface::class);
            $query->expects(self::once())->method('findByUser')->with($owner)->willReturn([]);
        }
        $controller = new TranscodeSessionController($security, $bus, $sessions, $playback, new PublicViewStub());

        $response = $action === 'index' ? $controller->index() : $controller->listSessions($query);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['data' => []], json_decode((string) $response->getContent(), true));
    }

    /** @return iterable<array{string}> */
    public static function listActions(): iterable
    {
        yield ['index'];
        yield ['listSessions'];
    }

    public function testValidIdentityCreatesSessionWithItsUuid(): void
    {
        $owner = Uuid::generate();
        $requestId = Uuid::generate()->toString();
        $videoModel = Video::create('/video.mp4', 'hash');
        $video = $videoModel->getId();
        $session = TranscodeSession::create($owner, Uuid::generate(), $video, AudioProfile::streamingStereo());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($owner->toString(), 'viewer@baander.app', ''));
        $sessions = $this->createMock(TranscodeSessionPortInterface::class);
        $this->expectNoCalls($sessions, TranscodeSessionPortInterface::class);
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::once())->method('assertAccess')->with($video);
        $playback->expects(self::once())->method('availableTier')->with($video, '720p')->willReturn(QualityTier::p720());
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (CreateTranscodeSessionCommand $command) use ($owner, $video, $session, $requestId): Envelope {
                self::assertTrue($command->getUserId()->equals($owner));
                self::assertTrue($command->getVideoId()->equals($video));
                self::assertSame('720p', $command->getQualityTier()->name);
                self::assertSame($requestId, $command->requestId);

                return new Envelope($command, [new HandledStamp($session, 'test-handler')]);
            },
        );
        $controller = new TranscodeSessionController($security, $bus, $sessions, $playback, new PublicViewStub($video));

        $response = $controller->create(new CreateTranscodeSessionRequest(videoId: $videoModel->getPublicId()->toString(), qualityTier: '720p', requestId: $requestId));

        self::assertSame(201, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame($session->getPublicId()->toString(), $body['publicId']);
    }

    public function testATierTheSourceCannotTakeIsRefusedBeforeDispatch(): void
    {
        $owner = Uuid::generate();
        $videoModel = Video::create('/video.mp4', 'hash');
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($owner->toString(), 'viewer@baander.app', ''));
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::once())->method('availableTier')->with($videoModel->getId(), '12K')
            ->willThrowException(RequestedQualityUnavailableException::for('12K'));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = new TranscodeSessionController($security, $bus, $this->createStub(TranscodeSessionPortInterface::class), $playback, new PublicViewStub($videoModel->getId()));

        $this->expectException(RequestedQualityUnavailableException::class);
        $controller->create(new CreateTranscodeSessionRequest(videoId: $videoModel->getPublicId()->toString(), qualityTier: '12K', requestId: Uuid::generate()->toString()));
    }

    public function testTheSourceQualityCreatesASessionAtTheFrameThePortResolved(): void
    {
        $owner = Uuid::generate();
        $videoModel = Video::create('/video.mkv', 'hash');
        $session = TranscodeSession::create($owner, Uuid::generate(), $videoModel->getId(), AudioProfile::streamingStereo());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($owner->toString(), 'viewer@baander.app', ''));
        $playback = $this->createMock(PlaybackPortInterface::class);
        $playback->expects(self::once())->method('availableTier')->with($videoModel->getId(), 'source')
            ->willReturn(QualityTier::source(720, 480));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (CreateTranscodeSessionCommand $command) use ($session): Envelope {
                self::assertSame(['source', 720, 480], [$command->getQualityTier()->name, $command->getQualityTier()->width, $command->getQualityTier()->height]);

                return new Envelope($command, [new HandledStamp($session, 'test-handler')]);
            },
        );
        $controller = new TranscodeSessionController($security, $bus, $this->createStub(TranscodeSessionPortInterface::class), $playback, new PublicViewStub($videoModel->getId()));

        $response = $controller->create(new CreateTranscodeSessionRequest(videoId: $videoModel->getPublicId()->toString(), qualityTier: 'source', requestId: Uuid::generate()->toString()));

        self::assertSame(201, $response->getStatusCode());
    }

    #[DataProvider('seekResults')]
    public function testPositionResponseCarriesOnlyTheHandledSeekGeneration(?int $generation): void
    {
        $owner = Uuid::generate();
        $session = TranscodeSession::create($owner, Uuid::generate(), Uuid::generate(), AudioProfile::streamingStereo());
        $requestId = Uuid::generate()->toString();
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new SecurityUser($owner->toString(), 'viewer@baander.app', ''));
        $sessions = $this->createStub(TranscodeSessionPortInterface::class);
        $sessions->method('findByPublicId')->willReturn($session);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (UpdateTranscodePositionCommand $command) use ($generation, $requestId): Envelope {
                self::assertSame($requestId, $command->requestId);
                self::assertSame(3, $command->expectedGeneration);
                return new Envelope($command, [new HandledStamp($generation, 'test-handler')]);
            },
        );
        $controller = new TranscodeSessionController($security, $bus, $sessions, $this->createStub(PlaybackPortInterface::class), new PublicViewStub());
        $request = new Request(content: json_encode(['position' => 61, 'action' => 'seek', 'generation' => 3, 'requestId' => $requestId], JSON_THROW_ON_ERROR));

        $response = $controller->updatePosition($session->getPublicId()->toString(), $request);

        self::assertSame(200, $response->getStatusCode());
        $expected = ['status' => 'ok', 'position' => 61, 'requestId' => $requestId];
        if ($generation !== null) {
            $expected['acceptedGeneration'] = $generation;
        }
        self::assertEquals(['data' => $expected], json_decode((string) $response->getContent(), true));
    }

    /** @return iterable<string, array{?int}> */
    public static function seekResults(): iterable
    {
        yield 'fresh accepted seek' => [8];
        yield 'no continuation authority' => [null];
    }

    /** @param class-string $contract */
    private function expectNoCalls(MockObject $mock, string $contract): void
    {
        foreach ((new ReflectionClass($contract))->getMethods() as $method) {
            $mock->expects(self::never())->method($method->getName());
        }
    }
}
