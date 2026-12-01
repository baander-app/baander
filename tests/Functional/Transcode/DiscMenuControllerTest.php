<?php

declare(strict_types=1);

namespace App\Tests\Functional\Transcode;

use App\Auth\Domain\Model\User;
use App\Catalog\Application\Port\DiscTitleSource;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Tests\Fixtures\Catalog\InMemoryDiscTitleVideoLookup;
use App\Tests\Fixtures\Catalog\TvPlaybackPlacement;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuInput;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use App\Transcode\Infrastructure\Storage\DiscMenuFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class DiscMenuControllerTest extends TestCase
{
    private User $member;
    private DiscMenuFiles $files;
    /** @var list<Uuid> */
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->files = new DiscMenuFiles((string) ($_SERVER['CONVERT_STORAGE_PATH'] ?? $_ENV['CONVERT_STORAGE_PATH']));
    }

    protected function tearDown(): void
    {
        foreach ($this->opened as $session) {
            $this->files->remove($session);
        }
        parent::tearDown();
    }

    public function testOpeningAMenuNeedsAnAccessibleDvdTitle(): void
    {
        $dvd = $this->video(DiscFormat::Dvd);
        $bluray = $this->video(DiscFormat::Bluray);
        $file = $this->video(null);

        self::assertSame(404, $this->open($this->member, new PublicId())->getStatusCode());
        self::assertSame(404, $this->open($this->createTestUser(), $dvd)->getStatusCode(), 'A member without access to the library.');

        $unavailable = $this->open($this->member, $file);
        self::assertSame(409, $unavailable->getStatusCode());
        self::assertSame('disc_menu_unavailable', $this->json($unavailable)['error']['details']['reason']);
        self::assertNotSame('', $this->json($unavailable)['error']['message']);
        $unsupported = $this->open($this->member, $bluray);
        self::assertSame(409, $unsupported->getStatusCode());
        self::assertSame('disc_menu_unsupported', $this->json($unsupported)['error']['details']['reason']);

        $created = $this->open($this->member, $dvd);
        self::assertSame(201, $created->getStatusCode());
        $session = $this->json($created)['data'];
        self::assertSame([
            'id' => $session['id'],
            'status' => 'preparing',
            'revision' => 0,
            'presentations' => [],
            'overlay' => null,
            'title' => null,
            'error' => null,
        ], $session);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidOpenings(): iterable
    {
        yield 'empty video' => [['videoPublicId' => '']];
        yield 'numeric video' => [['videoPublicId' => 12]];
        yield 'malformed video' => [['videoPublicId' => 'not-a-public-id']];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidOpenings')]
    public function testOpeningValidatesTheVideo(array $body): void
    {
        self::assertSame(422, $this->authenticatedRequest('POST', '/api/disc-menus', $this->member, $body)->getStatusCode());
    }

    public function testOnlyTheOwnerReadsTheSessionAndItsFiles(): void
    {
        $session = $this->openedSession();
        $stranger = $this->createTestUser();
        $base = '/api/disc-menus/' . $session->toString();

        self::assertSame(404, $this->authenticatedRequest('GET', $base, $stranger)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', '/api/disc-menus/' . Uuid::v7()->toString(), $this->member)->getStatusCode());
        $read = $this->authenticatedRequest('GET', $base, $this->member);
        self::assertSame(200, $read->getStatusCode());
        self::assertSame('preparing', $this->json($read)['data']['status']);

        self::assertSame(404, $this->authenticatedRequest('GET', $base . '/presentations/1', $this->member)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $base . '/overlays/2', $this->member)->getStatusCode());
        $this->files->directory($session);
        file_put_contents($this->files->presentationPath($session, 1), 'menu video');
        file_put_contents($this->files->overlayPath($session, 2), 'menu overlay');

        $presentation = $this->authenticatedRequest('GET', $base . '/presentations/1', $this->member);
        self::assertSame(200, $presentation->getStatusCode());
        self::assertSame('video/mp4', $presentation->headers->get('Content-Type'));
        self::assertSame('menu video', $this->body($presentation));
        $overlay = $this->authenticatedRequest('GET', $base . '/overlays/2', $this->member);
        self::assertSame(200, $overlay->getStatusCode());
        self::assertSame('image/png', $overlay->headers->get('Content-Type'));
        self::assertSame('menu overlay', $this->body($overlay));

        self::assertSame(404, $this->authenticatedRequest('GET', $base . '/presentations/1', $stranger)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $base . '/overlays/2', $stranger)->getStatusCode());
        foreach (['/presentations/0', '/presentations/one', '/overlays/-2', '/overlays/1.5'] as $path) {
            self::assertSame(404, $this->authenticatedRequest('GET', $base . $path, $this->member)->getStatusCode(), $path);
        }
    }

    public function testInputIsAcceptedOnlyWhileAMenuShowsAndReachesTheRuntimeAsCommandLines(): void
    {
        $session = $this->openedSession();
        $input = '/api/disc-menus/' . $session->toString() . '/input';

        $early = $this->authenticatedRequest('POST', $input, $this->member, ['kind' => 'key', 'key' => 'up']);
        self::assertSame(409, $early->getStatusCode());
        self::assertSame('disc_menu_not_in_menu', $this->json($early)['error']['details']['reason']);

        $store = new DiscMenuSessionStore($this->entityManager);
        $claim = $store->claim($session, 'functional-worker', 30) ?? throw new \LogicException('The session could not be claimed.');
        self::assertTrue($store->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        self::assertSame(404, $this->authenticatedRequest('POST', $input, $this->createTestUser(), ['kind' => 'key', 'key' => 'up'])->getStatusCode());

        foreach ([
            ['kind' => 'key', 'key' => 'up'],
            ['kind' => 'pointer', 'x' => 12, 'y' => 34],
            ['kind' => 'activate', 'x' => 0, 'y' => 1919],
            ['kind' => 'menu', 'menu' => 'title'],
        ] as $body) {
            $accepted = $this->authenticatedRequest('POST', $input, $this->member, $body);
            self::assertSame(202, $accepted->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
            self::assertSame('menu', $this->json($accepted)['data']['status']);
        }

        self::assertEquals([
            new DiscMenuInput(1, 'key up'),
            new DiscMenuInput(2, 'pointer 12 34'),
            new DiscMenuInput(3, 'activate 0 1919'),
            new DiscMenuInput(4, 'menu title'),
        ], $store->inputsAfter($claim, 0));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidInputs(): iterable
    {
        yield 'unknown kind' => [['kind' => 'scroll']];
        yield 'missing kind' => [['key' => 'up']];
        yield 'unknown key' => [['kind' => 'key', 'key' => 'escape']];
        yield 'key without key' => [['kind' => 'key']];
        yield 'key with a position' => [['kind' => 'key', 'key' => 'up', 'x' => 1]];
        yield 'pointer without row' => [['kind' => 'pointer', 'x' => 1]];
        yield 'pointer beyond the frame' => [['kind' => 'pointer', 'x' => 1920, 'y' => 0]];
        yield 'negative activation' => [['kind' => 'activate', 'x' => -1, 'y' => 0]];
        yield 'textual coordinate' => [['kind' => 'activate', 'x' => '12', 'y' => 0]];
        yield 'unsupported menu' => [['kind' => 'menu', 'menu' => 'chapter']];
        yield 'menu with a key' => [['kind' => 'menu', 'menu' => 'root', 'key' => 'up']];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidInputs')]
    public function testInputIsValidatedStrictly(array $body): void
    {
        $session = $this->openedSession();
        $store = new DiscMenuSessionStore($this->entityManager);
        $claim = $store->claim($session, 'functional-worker', 30) ?? throw new \LogicException('The session could not be claimed.');
        self::assertTrue($store->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));

        $response = $this->authenticatedRequest('POST', '/api/disc-menus/' . $session->toString() . '/input', $this->member, $body);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $store->inputsAfter($claim, 0));
    }

    public function testClosingIsLimitedToTheOwnerAndRepeatable(): void
    {
        $session = $this->openedSession();
        $path = '/api/disc-menus/' . $session->toString();

        self::assertSame(204, $this->authenticatedRequest('DELETE', $path, $this->createTestUser())->getStatusCode());
        self::assertSame('preparing', $this->json($this->authenticatedRequest('GET', $path, $this->member))['data']['status']);

        $closed = $this->authenticatedRequest('DELETE', $path, $this->member)->getStatusCode();
        $repeated = $this->authenticatedRequest('DELETE', $path, $this->member)->getStatusCode();
        self::assertSame([204, 204], [$closed, $repeated]);
        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/disc-menus/' . Uuid::v7()->toString(), $this->member)->getStatusCode());
        self::assertSame('closed', $this->json($this->authenticatedRequest('GET', $path, $this->member))['data']['status']);
    }

    public function testOpeningAnotherMenuClosesTheMembersPreviousOne(): void
    {
        $first = $this->openedSession();
        $second = $this->openedSession();

        self::assertSame('closed', $this->json($this->authenticatedRequest('GET', '/api/disc-menus/' . $first->toString(), $this->member))['data']['status']);
        self::assertSame('preparing', $this->json($this->authenticatedRequest('GET', '/api/disc-menus/' . $second->toString(), $this->member))['data']['status']);
    }

    private function openedSession(): Uuid
    {
        $response = $this->open($this->member, $this->video(DiscFormat::Dvd));
        self::assertSame(201, $response->getStatusCode());

        return Uuid::fromString($this->json($response)['data']['id']);
    }

    private function open(User $user, PublicId $video): Response
    {
        $response = $this->authenticatedRequest('POST', '/api/disc-menus', $user, ['videoPublicId' => $video->toString()]);
        if ($response->getStatusCode() === 201) {
            $this->opened[] = Uuid::fromString($this->json($response)['data']['id']);
        }

        return $response;
    }

    /** A video the member may play; a format makes it a title of a disc backup of that format. */
    private function video(?DiscFormat $format): PublicId
    {
        $directory = '/media/disc-menu-test/' . bin2hex(random_bytes(8));
        $library = new LibraryEntity('Disc menus', 'disc-menus-' . bin2hex(random_bytes(8)), $directory, 'tv_show', 'local');
        $video = new VideoEntity(new PublicId(), $directory . '/Film/VIDEO_TS', hash('sha256', $directory));
        $this->entityManager->persist($library);
        $this->entityManager->persist($video);
        foreach (TvPlaybackPlacement::entities($library, $video, 'extra', 'Film/VIDEO_TS') as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($this->member->getId(), $library->getId());
        if ($format !== null) {
            self::getContainer()->get(InMemoryDiscTitleVideoLookup::class)->add(new DiscTitleSource(
                Uuid::v7(),
                $library->getId(),
                'Film',
                $directory . '/Film/VIDEO_TS',
                $format,
                $format === DiscFormat::Dvd ? 'dvd:title:1' : 'bluray:playlist:00800',
                1,
                $video->getPublicId(),
                [0.0, 312.5],
            ));
        }

        return $video->getPublicId();
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function body(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }
}
