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
use App\Transcode\Application\DTO\DiscMenu\DiscMenuButton;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuInput;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuOverlay;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuTitle;
use App\Transcode\Infrastructure\Doctrine\DiscMenuSessionStore;
use App\Transcode\Infrastructure\Storage\DiscMenuFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class DiscMenuControllerTest extends TestCase
{
    private User $member;
    private Uuid $player;
    private DiscMenuFiles $files;
    /** @var list<Uuid> */
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->player = Uuid::v7();
        $this->files = new DiscMenuFiles((string) ($_SERVER['CONVERT_STORAGE_PATH'] ?? $_ENV['CONVERT_STORAGE_PATH']));
    }

    protected function tearDown(): void
    {
        foreach ($this->opened as $session) {
            $this->files->remove($session);
        }
        parent::tearDown();
    }

    public function testOpeningAMenuNeedsAnAccessibleDiscTitle(): void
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
        self::assertSame(201, $this->open($this->member, $bluray, Uuid::v7())->getStatusCode(), 'A Blu-ray title opens its menu too.');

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
        $player = Uuid::v7()->toString();
        yield 'empty video' => [['videoPublicId' => '', 'requestId' => $player]];
        yield 'numeric video' => [['videoPublicId' => 12, 'requestId' => $player]];
        yield 'malformed video' => [['videoPublicId' => 'not-a-public-id', 'requestId' => $player]];
        yield 'no player' => [['videoPublicId' => new PublicId()->toString()]];
        yield 'malformed player' => [['videoPublicId' => new PublicId()->toString(), 'requestId' => 'player-1']];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidOpenings')]
    public function testOpeningValidatesTheVideoAndThePlayer(array $body): void
    {
        self::assertSame(422, $this->authenticatedRequest('POST', '/api/disc-menus', $this->member, $body)->getStatusCode());
    }

    public function testOnlyThePlayerReadsTheSessionAndItsFiles(): void
    {
        $session = $this->openedSession();
        $stranger = $this->createTestUser();

        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($session), $stranger)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($session, player: Uuid::v7()), $this->member)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path(Uuid::v7()), $this->member)->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('GET', '/api/disc-menus/' . $session->toString(), $this->member)->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('GET', '/api/disc-menus/' . $session->toString() . '?requestId=player', $this->member)->getStatusCode());
        $read = $this->authenticatedRequest('GET', $this->path($session), $this->member);
        self::assertSame(200, $read->getStatusCode());
        self::assertSame('preparing', $this->json($read)['data']['status']);

        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($session, '/presentations/1'), $this->member)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($session, '/overlays/2'), $this->member)->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($session, '/overlays/2/action'), $this->member)->getStatusCode());
        $this->files->directory($session);
        file_put_contents($this->files->presentationPath($session, 1), 'menu video');
        file_put_contents($this->files->overlayPath($session, 2), 'menu overlay');
        file_put_contents($this->files->actionOverlayPath($session, 2), 'pressed overlay');

        $presentation = $this->authenticatedRequest('GET', $this->path($session, '/presentations/1'), $this->member);
        self::assertSame(200, $presentation->getStatusCode());
        self::assertSame('video/mp4', $presentation->headers->get('Content-Type'));
        self::assertSame('menu video', $this->body($presentation));
        $overlay = $this->authenticatedRequest('GET', $this->path($session, '/overlays/2'), $this->member);
        self::assertSame(200, $overlay->getStatusCode());
        self::assertSame('image/png', $overlay->headers->get('Content-Type'));
        self::assertSame('menu overlay', $this->body($overlay));
        $action = $this->authenticatedRequest('GET', $this->path($session, '/overlays/2/action'), $this->member);
        self::assertSame(200, $action->getStatusCode());
        self::assertSame('image/png', $action->headers->get('Content-Type'));
        self::assertSame('pressed overlay', $this->body($action));

        foreach (['/presentations/1', '/overlays/2', '/overlays/2/action'] as $file) {
            self::assertSame(404, $this->authenticatedRequest('GET', $this->path($session, $file), $stranger)->getStatusCode(), $file);
            self::assertSame(404, $this->authenticatedRequest('GET', $this->path($session, $file, Uuid::v7()), $this->member)->getStatusCode(), $file);
        }
        foreach (['/presentations/0', '/presentations/one', '/overlays/-2', '/overlays/1.5', '/overlays/0/action'] as $file) {
            self::assertSame(404, $this->authenticatedRequest('GET', $this->path($session, $file), $this->member)->getStatusCode(), $file);
        }
    }

    public function testTheSessionShowsItsStillsActionImagesAndStartedTitle(): void
    {
        $session = $this->openedSession();
        $store = new DiscMenuSessionStore($this->entityManager);
        $claim = $this->claim($store, $session);
        self::assertTrue($store->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(
            [new DiscMenuPresentation(1, 'still', '16:9', 720, 576, true, 8.5)],
            new DiscMenuOverlay(3, 1, 2, [new DiscMenuButton(2, 10, 20, 110, 60)], true, 720, 576),
        ), 0));

        $menu = $this->json($this->authenticatedRequest('GET', $this->path($session), $this->member))['data'];

        self::assertSame(
            [['sequence' => 1, 'mode' => 'still', 'aspect' => '16:9', 'width' => 720, 'height' => 576, 'ready' => true, 'stillSeconds' => 8.5]],
            $menu['presentations'],
        );
        self::assertSame('/api/disc-menus/' . $session->toString() . '/overlays/3/action', $menu['overlay']['actionUrl']);
        self::assertSame([720, 576, false], [$menu['overlay']['width'], $menu['overlay']['height'], $menu['overlay']['popup']]);

        $video = new PublicId();
        self::assertTrue($store->publish($claim, DiscMenuStatus::Content, new DiscMenuState(
            title: new DiscMenuTitle($video, 17, 3819.673333, 'en', 'es', 1, 2, 0, 1),
        ), 0));
        $content = $this->json($this->authenticatedRequest('GET', $this->path($session), $this->member))['data'];

        self::assertSame('content', $content['status']);
        self::assertSame([
            'videoPublicId' => $video->toString(),
            'number' => 1,
            'sequence' => 2,
            'chapter' => 17,
            'startSeconds' => 3819.673333,
            'audioStream' => 0,
            'audioLanguage' => 'en',
            'subtitleStream' => 1,
            'subtitleLanguage' => 'es',
        ], $content['title']);
        self::assertNull($content['overlay']);
    }

    public function testInputIsAcceptedWhileItsStatusTakesItAndReachesTheRuntimeAsCommandLines(): void
    {
        $session = $this->openedSession();
        $input = $this->path($session, '/input');

        $early = $this->authenticatedRequest('POST', $input, $this->member, ['kind' => 'key', 'key' => 'up']);
        self::assertSame(409, $early->getStatusCode());
        self::assertSame('disc_menu_not_in_menu', $this->json($early)['error']['details']['reason']);

        $store = new DiscMenuSessionStore($this->entityManager);
        $claim = $this->claim($store, $session);
        self::assertTrue($store->publish($claim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        self::assertSame(404, $this->authenticatedRequest('POST', $input, $this->createTestUser(), ['kind' => 'key', 'key' => 'up'])->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('POST', $this->path($session, '/input', Uuid::v7()), $this->member, ['kind' => 'key', 'key' => 'up'])->getStatusCode());
        $ended = $this->authenticatedRequest('POST', $input, $this->member, ['kind' => 'ended', 'title' => 1]);
        self::assertSame(409, $ended->getStatusCode());
        self::assertSame('disc_menu_not_in_title', $this->json($ended)['error']['details']['reason']);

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

        self::assertTrue($store->publish($claim, DiscMenuStatus::Content, new DiscMenuState(title: new DiscMenuTitle(new PublicId(), 3, 412.0, null, null)), 4));
        $key = $this->authenticatedRequest('POST', $input, $this->member, ['kind' => 'key', 'key' => 'enter']);
        self::assertSame(409, $key->getStatusCode());
        self::assertSame('disc_menu_not_in_menu', $this->json($key)['error']['details']['reason']);
        foreach ([
            ['kind' => 'menu', 'menu' => 'root', 'title' => 1, 'seconds' => 3825.2],
            ['kind' => 'menu', 'menu' => 'root', 'title' => 1, 'seconds' => 0],
            ['kind' => 'ended', 'title' => 1],
            ['kind' => 'popup', 'title' => 0, 'seconds' => 125.25],
        ] as $body) {
            $accepted = $this->authenticatedRequest('POST', $input, $this->member, $body);
            self::assertSame(202, $accepted->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
            self::assertSame('content', $this->json($accepted)['data']['status']);
        }

        self::assertEquals([
            new DiscMenuInput(1, 'key up'),
            new DiscMenuInput(2, 'pointer 12 34'),
            new DiscMenuInput(3, 'activate 0 1919'),
            new DiscMenuInput(4, 'menu title'),
            new DiscMenuInput(5, 'menu root 1 3825.200'),
            new DiscMenuInput(6, 'menu root 1 0.000'),
            new DiscMenuInput(7, 'ended 1'),
            new DiscMenuInput(8, 'popup 0 125.250'),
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
        yield 'menu with a title but no position' => [['kind' => 'menu', 'menu' => 'root', 'title' => 1]];
        yield 'menu with a position but no title' => [['kind' => 'menu', 'menu' => 'root', 'seconds' => 12.5]];
        yield 'menu at a negative position' => [['kind' => 'menu', 'menu' => 'root', 'title' => 1, 'seconds' => -0.5]];
        yield 'menu beyond a day' => [['kind' => 'menu', 'menu' => 'root', 'title' => 1, 'seconds' => 86_400.5]];
        yield 'menu at a negative title' => [['kind' => 'menu', 'menu' => 'root', 'title' => -1, 'seconds' => 1]];
        yield 'pop-up without a position' => [['kind' => 'popup', 'title' => 800]];
        yield 'pop-up without a title' => [['kind' => 'popup', 'seconds' => 12.5]];
        yield 'pop-up naming a menu' => [['kind' => 'popup', 'title' => 800, 'seconds' => 12.5, 'menu' => 'root']];
        yield 'pop-up beyond a day' => [['kind' => 'popup', 'title' => 800, 'seconds' => 86_400.5]];
        yield 'menu at a textual position' => [['kind' => 'menu', 'menu' => 'root', 'title' => 1, 'seconds' => '12.5']];
        yield 'ended without a title' => [['kind' => 'ended']];
        yield 'ended with a position' => [['kind' => 'ended', 'title' => 1, 'seconds' => 12.5]];
        yield 'ended beyond the title range' => [['kind' => 'ended', 'title' => 100_000]];
        yield 'ended with a menu' => [['kind' => 'ended', 'title' => 1, 'menu' => 'root']];
        yield 'key with a title' => [['kind' => 'key', 'key' => 'up', 'title' => 1]];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidInputs')]
    public function testInputIsValidatedStrictly(array $body): void
    {
        $session = $this->openedSession();
        $store = new DiscMenuSessionStore($this->entityManager);
        $claim = $this->claim($store, $session);
        self::assertTrue($store->publish($claim, DiscMenuStatus::Content, new DiscMenuState(), 0));

        $response = $this->authenticatedRequest('POST', $this->path($session, '/input'), $this->member, $body);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $store->inputsAfter($claim, 0));
    }

    public function testTwoPlayersOfOneMemberKeepTheirOwnSessionsOnTheSameDisc(): void
    {
        $video = $this->video(DiscFormat::Dvd);
        $secondPlayer = Uuid::v7();
        $first = $this->openedSession($video);
        $second = $this->openedSession($video, $secondPlayer);
        $store = new DiscMenuSessionStore($this->entityManager);
        $firstClaim = $this->claim($store, $first);
        $secondClaim = $this->claim($store, $second);
        self::assertTrue($store->publish($firstClaim, DiscMenuStatus::Menu, new DiscMenuState(), 0));
        self::assertTrue($store->publish($secondClaim, DiscMenuStatus::Menu, new DiscMenuState(), 0));

        self::assertSame(202, $this->authenticatedRequest('POST', $this->path($first, '/input'), $this->member, ['kind' => 'key', 'key' => 'down'])->getStatusCode());
        self::assertSame(202, $this->authenticatedRequest('POST', $this->path($second, '/input', $secondPlayer), $this->member, ['kind' => 'key', 'key' => 'right'])->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('POST', $this->path($second, '/input'), $this->member, ['kind' => 'key', 'key' => 'up'])->getStatusCode());
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($second), $this->member)->getStatusCode());
        self::assertSame(204, $this->authenticatedRequest('DELETE', $this->path($second), $this->member)->getStatusCode());

        self::assertEquals([new DiscMenuInput(1, 'key down')], $store->inputsAfter($firstClaim, 0));
        self::assertEquals([new DiscMenuInput(1, 'key right')], $store->inputsAfter($secondClaim, 0));
        self::assertSame('menu', $this->json($this->authenticatedRequest('GET', $this->path($first), $this->member))['data']['status']);
        self::assertSame('menu', $this->json($this->authenticatedRequest('GET', $this->path($second, player: $secondPlayer), $this->member))['data']['status']);
    }

    public function testClosingIsLimitedToThePlayerAndRepeatable(): void
    {
        $session = $this->openedSession();

        self::assertSame(204, $this->authenticatedRequest('DELETE', $this->path($session), $this->createTestUser())->getStatusCode());
        self::assertSame(204, $this->authenticatedRequest('DELETE', $this->path($session, player: Uuid::v7()), $this->member)->getStatusCode());
        self::assertSame('preparing', $this->json($this->authenticatedRequest('GET', $this->path($session), $this->member))['data']['status']);

        $closed = $this->authenticatedRequest('DELETE', $this->path($session), $this->member)->getStatusCode();
        $repeated = $this->authenticatedRequest('DELETE', $this->path($session), $this->member)->getStatusCode();
        self::assertSame([204, 204], [$closed, $repeated]);
        self::assertSame(204, $this->authenticatedRequest('DELETE', $this->path(Uuid::v7()), $this->member)->getStatusCode());
        self::assertSame(422, $this->authenticatedRequest('DELETE', '/api/disc-menus/' . $session->toString(), $this->member)->getStatusCode());
        self::assertSame('closed', $this->json($this->authenticatedRequest('GET', $this->path($session), $this->member))['data']['status']);
    }

    public function testOpeningAnotherMenuClosesThePlayersPreviousOne(): void
    {
        $first = $this->openedSession();
        $second = $this->openedSession();

        self::assertSame('closed', $this->json($this->authenticatedRequest('GET', $this->path($first), $this->member))['data']['status']);
        self::assertSame('preparing', $this->json($this->authenticatedRequest('GET', $this->path($second), $this->member))['data']['status']);
    }

    private function openedSession(?PublicId $video = null, ?Uuid $player = null): Uuid
    {
        $response = $this->open($this->member, $video ?? $this->video(DiscFormat::Dvd), $player);
        self::assertSame(201, $response->getStatusCode());

        return Uuid::fromString($this->json($response)['data']['id']);
    }

    private function open(User $user, PublicId $video, ?Uuid $player = null): Response
    {
        $response = $this->authenticatedRequest('POST', '/api/disc-menus', $user, [
            'videoPublicId' => $video->toString(),
            'requestId' => ($player ?? $this->player)->toString(),
        ]);
        if ($response->getStatusCode() === 201) {
            $this->opened[] = Uuid::fromString($this->json($response)['data']['id']);
        }

        return $response;
    }

    /** A session route as the given player, by default the test's own. */
    private function path(Uuid $session, string $suffix = '', ?Uuid $player = null): string
    {
        return sprintf('/api/disc-menus/%s%s?requestId=%s', $session->toString(), $suffix, ($player ?? $this->player)->toString());
    }

    private function claim(DiscMenuSessionStore $store, Uuid $session): DiscMenuSessionClaim
    {
        return $store->claim($session, 'functional-worker-' . $session->toString(), 30) ?? throw new \LogicException('The session could not be claimed.');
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
