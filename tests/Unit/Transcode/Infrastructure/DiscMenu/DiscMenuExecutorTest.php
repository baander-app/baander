<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Tests\Fixtures\Catalog\InMemoryDiscTitleVideoLookup;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuExecutor;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuSessionRun;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;

final class DiscMenuExecutorTest extends TestCase
{
    private const array READY = ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd', 'libdvdnav' => '6.1.1']];
    private const string JAVA_ERROR = "java.lang.NoClassDefFoundError: java/rmi/Remote\n";

    private string $directory;
    private InMemoryDiscMenuSessionStore $sessions;
    private TemporaryDiscMenuFiles $files;
    private RecordingPresentationEncoder $encoder;
    private DiscMenuSessionClaim $claim;
    private Uuid $backupId;
    private Uuid $libraryId;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-disc-menu-executor-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/library/Film', 0700, true);
        $this->sessions = new InMemoryDiscMenuSessionStore();
        $this->files = new TemporaryDiscMenuFiles($this->directory . '/sessions');
        $this->encoder = new RecordingPresentationEncoder();
        $this->claim = new DiscMenuSessionClaim(Uuid::generate(), 'media-token', Uuid::generate(), new PublicId());
        $this->backupId = Uuid::generate();
        $this->libraryId = Uuid::generate();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAMenuSessionEncodesPresentationsForwardsInputsAndHandsTheTitleBack(): void
    {
        $featurette = new PublicId();
        $overlays = [];
        $this->sessions->onPublish(function (DiscMenuStatus $status, DiscMenuState $state) use (&$overlays): void {
            if ($state->overlay !== null) {
                $overlays[$state->overlay->revision] = file_get_contents($this->files->overlayPath($this->claim->sessionId, $state->overlay->revision));
            }
        });
        $firstMenuReady = static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1, 2];
        $this->sessions->queue(1, 'key down', $firstMenuReady);
        $this->sessions->queue(2, 'stop', $firstMenuReady);
        $this->sessions->queue(3, 'key enter', $firstMenuReady);
        $this->sessions->queue(4, 'activate 50 60', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [3]);
        $this->sessions->queue(5, 'ended 2', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->lastStatus() === DiscMenuStatus::Content);
        $scenario = $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'cell-one-a'],
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'cell-one-b'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'once', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1]]],
            ['send' => ['type' => 'cell', 'cell' => 2], 'payload' => 'cell-two'],
            ['send' => ['type' => 'presentation', 'sequence' => 2, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '16:9', 'cells' => [2]]],
            self::overlay(2, 1, 'first'),
            ['await' => 1],
            self::overlay(2, 2, 'second'),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            ['send' => ['type' => 'cell', 'cell' => 3], 'payload' => 'cell-three'],
            ['send' => ['type' => 'presentation', 'sequence' => 3, 'mode' => 'still', 'domain' => 'menu', 'width' => 720, 'height' => 576, 'aspect' => '16:9', 'cells' => [3]]],
            self::overlay(3, 1, 'third'),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            ['send' => ['type' => 'title', 'titleKey' => 'dvd:title:2', 'title' => 2, 'chapter' => 3, 'seconds' => 200.25, 'audio' => 1, 'audioLanguage' => 'fr', 'subtitle' => -1, 'subtitleLanguage' => null]],
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $events = $this->directory . '/events';
        // A regression that never reaches the end ends as an interrupted session instead of hanging.
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId), $this->title(2, $featurette, [0.0, 100.5, 200.25])], events: $events)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        $content = $this->sessions->published[array_key_last($this->sessions->published)];
        self::assertSame(DiscMenuStatus::Content, $content['status']);
        $title = $content['state']->title;
        self::assertNotNull($title);
        self::assertTrue($title->videoPublicId->equals($featurette));
        self::assertSame(
            [2, 1, 3, 200.25, 1, 'fr', null, null],
            [
                $title->number,
                $title->sequence,
                $title->chapter,
                $title->startSeconds,
                $title->audioStream,
                $title->audioLanguage,
                $title->subtitleStream,
                $title->subtitleLanguage,
            ],
        );
        self::assertSame([], $content['state']->presentations, 'The menu is gone once the title plays.');
        self::assertNull($content['state']->overlay);
        self::assertSame(
            [[1, ['cell-one-acell-one-b']], [2, ['cell-two']], [3, ['cell-three']]],
            array_map(static fn (array $encode): array => [$encode['sequence'], $encode['cells']], $this->encoder->encodes),
        );
        self::assertSame(
            [
                [DiscMenuStatus::Preparing, [[1, false]], null],
                [DiscMenuStatus::Preparing, [[1, false], [2, false]], null],
                [DiscMenuStatus::Menu, [[1, false], [2, false]], [1, 2, 1]],
                [DiscMenuStatus::Menu, [[1, true], [2, false]], [1, 2, 1]],
                [DiscMenuStatus::Menu, [[1, true], [2, true]], [1, 2, 1]],
                [DiscMenuStatus::Menu, [[1, true], [2, true]], [2, 2, 2]],
                [DiscMenuStatus::Menu, [[3, false]], null],
                [DiscMenuStatus::Menu, [[3, false]], [3, 3, 1]],
                [DiscMenuStatus::Menu, [[3, true]], [3, 3, 1]],
                [DiscMenuStatus::Content, [], null],
            ],
            array_map(static fn (array $publish): array => [
                $publish['status'],
                array_map(static fn (DiscMenuPresentation $presentation): array => [$presentation->sequence, $presentation->ready], $publish['state']->presentations),
                $publish['state']->overlay === null ? null : [$publish['state']->overlay->revision, $publish['state']->overlay->presentation, $publish['state']->overlay->button],
            ], $this->sessions->published),
        );
        self::assertSame([1 => self::png('first'), 2 => self::png('second'), 3 => self::png('third')], $overlays);
        self::assertSame(3, $this->sessions->published[5]['forwarded'], 'The overlay after the first key records the forwarded inputs.');
        self::assertCount(2, $this->sessions->published[2]['state']->overlay->buttons ?? []);
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(
            [['command' => 'key down'], ['command' => 'key enter'], ['command' => 'activate 50 60'], ['command' => 'ended 2'], ['command' => 'stop']],
            array_slice($log, 1),
        );
        self::assertDirectoryDoesNotExist('/proc/' . $log[0]['pid']);
        self::assertSame($this->bothRemovals(), $this->files->removed);
        self::assertDirectoryDoesNotExist($this->files->root . '/' . $this->claim->sessionId->toString());
        $recorded = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($events, FILE_IGNORE_NEW_LINES) ?: []);
        self::assertSame(
            [
                ['disc_menu_presentation_ready', 'open'],
                ['disc_menu_input_refused', null],
                ['disc_menu_overlay_published', null],
                ['disc_menu_presentation_ready', 'activate'],
                ['disc_menu_slot_released', null],
                ['disc_menu_slot_reacquired', null],
            ],
            array_map(static fn (array $event): array => [$event['event'], $event['trigger'] ?? null], $recorded),
        );
    }

    public function testATitleKeepsTheRuntimeForAMenuCallFromPlaybackAndAResume(): void
    {
        $actions = [];
        $this->sessions->onPublish(function (DiscMenuStatus $status, DiscMenuState $state) use (&$actions): void {
            if ($state->overlay?->action === true) {
                $actions[$state->overlay->revision] = file_get_contents($this->files->actionOverlayPath($this->claim->sessionId, $state->overlay->revision));
            }
        });
        $playing = static fn (int $sequence): \Closure => static fn (InMemoryDiscMenuSessionStore $store): bool => $store->lastTitle()?->sequence === $sequence;
        $this->sessions->queue(1, 'activate 50 60', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1]);
        $this->sessions->queue(2, 'menu root 1 125.500', $playing(1));
        $this->sessions->queue(3, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [2]);
        $this->sessions->queue(4, 'menu root 1 130.000', $playing(2));
        $this->sessions->queue(5, 'key down', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [3]);
        $this->sessions->queue(6, 'ended 1', $playing(3));
        $title = static fn (float $seconds, int $chapter = 2): array => [
            'send' => [
                'type' => 'title',
                'titleKey' => 'dvd:title:1',
                'title' => 1,
                'chapter' => $chapter,
                'seconds' => $seconds,
                'audio' => 1,
                'audioLanguage' => 'de',
                'subtitle' => 3,
                'subtitleLanguage' => 'es',
            ],
        ];
        $scenario = $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'menu-still'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'still', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1], 'stillSeconds' => 4.5]],
            self::overlay(1, 1, 'main'),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            $title(61.2),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'menu']],
            ['send' => ['type' => 'cell', 'cell' => 2], 'payload' => 'resume-menu'],
            ['send' => ['type' => 'presentation', 'sequence' => 2, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [2]]],
            self::overlay(2, 1, 'resume', 'resume-pressed'),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            $title(125.5),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'menu']],
            ['send' => ['type' => 'cell', 'cell' => 3], 'payload' => 'chapter-menu'],
            ['send' => ['type' => 'presentation', 'sequence' => 3, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [3]]],
            self::overlay(3, 1, 'chapters'),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            // The VM clock at a chosen chapter's entry lies outside that chapter here.
            $title(0.0, 3),
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId, [0.0, 60.0, 900.0])])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        $titles = array_map(static fn (array $publish): ?array => $publish['status'] === DiscMenuStatus::Content ? [
            $publish['state']->title?->sequence,
            $publish['state']->title?->startSeconds,
            $publish['state']->title?->number,
            $publish['state']->title?->audioStream,
            $publish['state']->title?->subtitleStream,
        ] : null, $this->sessions->published)
            |> array_filter(...)
            |> array_values(...);
        self::assertSame(
            [[1, 61.2, 1, 1, 3], [2, 125.5, 1, 1, 3], [3, 0.0, 1, 1, 3]],
            $titles,
            'Every title starts where the runtime reports it.',
        );
        $returned = array_find(
            $this->sessions->published,
            static fn (array $publish): bool => $publish['state']->presentations !== [] && $publish['state']->presentations[0]->sequence === 2,
        );
        self::assertNotNull($returned);
        self::assertSame(DiscMenuStatus::Menu, $returned['status']);
        self::assertNull($returned['state']->title, 'The menu replaced the title on screen.');
        self::assertSame(4.5, $this->sessions->published[0]['state']->presentations[0]->stillSeconds);
        self::assertSame([2 => self::png('resume-pressed')], $actions);
        self::assertSame(
            [
                ['command' => 'activate 50 60'],
                ['command' => 'menu root 1 125.500'],
                ['command' => 'key enter'],
                ['command' => 'menu root 1 130.000'],
                ['command' => 'key down'],
                ['command' => 'ended 1'],
                ['command' => 'stop'],
            ],
            array_slice(DiscMenuRuntimeProcessTest::log($scenario), 1),
        );
    }

    public function testAPlayingTitleGivesItsSlotBackAndItsMenuCallWaitsForANewOne(): void
    {
        $slot = new ScriptedDiscMenuSlot(grantAfterPolls: 4);
        $heldAtEncodes = [];
        $this->encoder->onEncode = static function () use ($slot, &$heldAtEncodes): void {
            $heldAtEncodes[] = $slot->granted;
        };
        $this->sessions->queue(1, 'activate 50 60', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1]);
        $this->sessions->queue(2, 'menu root 1 70.000', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->lastStatus() === DiscMenuStatus::Content);
        $this->sessions->queue(3, 'key down', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [2]);
        $scenario = $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'menu'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1]]],
            self::overlay(1, 1, 'main'),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            ['send' => ['type' => 'title', 'titleKey' => 'dvd:title:1', 'title' => 1, 'chapter' => 1, 'seconds' => 0.0, 'audio' => 0, 'audioLanguage' => 'en', 'subtitle' => -1, 'subtitleLanguage' => null]],
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'menu']],
            ['send' => ['type' => 'cell', 'cell' => 2], 'payload' => 'resume-menu'],
            ['send' => ['type' => 'presentation', 'sequence' => 2, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [2]]],
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline, $slot);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertSame(1, $slot->releases, 'The slot went back once, while the title played.');
        self::assertSame(1, $slot->requests, 'The menu call asked for one slot.');
        self::assertGreaterThanOrEqual(4, $slot->polls, 'The menu call waited for the grant.');
        self::assertSame([true, true], $heldAtEncodes, 'Every encode ran on a held slot.');
        self::assertSame(
            [['command' => 'activate 50 60'], ['command' => 'menu root 1 70.000'], ['command' => 'key down'], ['command' => 'stop']],
            array_slice(DiscMenuRuntimeProcessTest::log($scenario), 1),
        );
    }

    public function testABluRayTitleOpensAPopUpOverThePlayingTitleAndJumpsWithinIt(): void
    {
        $this->sessions->queue(1, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1]);
        $this->sessions->queue(2, 'popup 800 125.500', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->lastTitle()?->sequence === 1);
        $this->sessions->queue(3, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->published !== []
            && end($store->published)['state']->overlay?->popup === true);
        $this->sessions->queue(4, 'popup 800 1210.000', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->lastTitle()?->sequence === 2);
        // The closing overlay is the eighth publish.
        $this->sessions->queue(5, 'ended 800', static fn (InMemoryDiscMenuSessionStore $store): bool => count($store->published) === 8);
        $title = static fn (float $seconds, int $chapter): array => ['send' => [
            'type' => 'title',
            'titleKey' => 'bluray:playlist:00800',
            'title' => 800,
            'chapter' => $chapter,
            'seconds' => $seconds,
            'audio' => 0,
            'audioLanguage' => 'eng',
            'subtitle' => 1,
            'subtitleLanguage' => 'spa',
        ]];
        $popup = static fn (bool $open, string $pixels): array => [
            'send' => ['type' => 'overlay', 'presentation' => 0, 'button' => 0, 'buttons' => [], 'width' => 1920, 'height' => 1080, 'actionBytes' => 0, 'popup' => $open],
            'payload64' => base64_encode(self::png($pixels)),
        ];
        $scenario = $this->scenario([
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'bluray', 'libbluray' => '1.3.4', 'bdj' => false]],
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'top-menu'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'loop', 'domain' => 'menu', 'width' => 1920, 'height' => 1080, 'aspect' => '16:9', 'container' => 'mpegts', 'stillSeconds' => null, 'cells' => [1]]],
            ['send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 0, 'buttons' => [['number' => 1, 'x1' => 100, 'y1' => 100, 'x2' => 400, 'y2' => 200]], 'width' => 1920, 'height' => 1080, 'actionBytes' => 0], 'payload64' => base64_encode(self::png('page'))],
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            $title(60.5, 1),
            ['await' => 1],
            $popup(true, 'popup-open'),
            ['await' => 1],
            $popup(true, 'popup-pressed'),
            // The pop-up's button jumps within the title, which the runtime reports again.
            $title(1210.0, 9),
            ['await' => 1],
            $popup(false, 'popup-closed'),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'ended']],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(800, $this->claim->videoPublicId, [0.0, 600.0], DiscFormat::Bluray)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertSame([[1, ['top-menu'], true]], array_map(static fn (array $encode): array => [$encode['sequence'], $encode['cells'], $encode['transport']], $this->encoder->encodes));
        $states = array_map(static fn (array $publish): array => [
            $publish['status'],
            $publish['state']->title?->sequence,
            $publish['state']->title?->startSeconds,
            $publish['state']->overlay === null ? null : [$publish['state']->overlay->presentation, $publish['state']->overlay->popup, $publish['state']->overlay->width],
        ], array_slice($this->sessions->published, 3));
        self::assertSame(
            [
                [DiscMenuStatus::Content, 1, 60.5, null],
                [DiscMenuStatus::Content, 1, 60.5, [0, true, 1920]],
                [DiscMenuStatus::Content, 1, 60.5, [0, true, 1920]],
                [DiscMenuStatus::Content, 2, 1210.0, null],
                [DiscMenuStatus::Content, 2, 1210.0, null],
            ],
            $states,
            'The pop-up opens over the playing title, a jump starts the title again at its position, and the closing overlay removes the pop-up.',
        );
        $title = $this->sessions->published[3]['state']->title;
        self::assertSame(['eng', 'spa', 800], [$title?->audioLanguage, $title?->subtitleLanguage, $title?->number]);
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame('bluray', $log[0]['arguments'][0]);
        self::assertSame($this->files->root . '/scratch-' . $this->claim->sessionId->toString(), $log[0]['arguments'][3] ?? null);
        self::assertDirectoryDoesNotExist($log[0]['arguments'][3], 'The scratch goes with the session.');
        self::assertSame(
            [['command' => 'key enter'], ['command' => 'popup 800 125.500'], ['command' => 'key enter'], ['command' => 'popup 800 1210.000'], ['command' => 'ended 800'], ['command' => 'stop']],
            array_slice($log, 1),
        );
    }

    /** @param list<array<string, mixed>> $menuSteps what follows the presentations in the runtime's output */
    #[DataProvider('menusAfterAnIntro')]
    public function testTheMenuEncodesRightAfterTheFirstPresentation(array $menuSteps): void
    {
        $presentation = static fn (int $sequence, string $mode): array => [
            'send' => ['type' => 'presentation', 'sequence' => $sequence, 'mode' => $mode, 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '16:9', 'cells' => [$sequence]],
        ];
        $scenario = $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'warning'],
            $presentation(1, 'once'),
            ['send' => ['type' => 'cell', 'cell' => 2], 'payload' => 'intro'],
            $presentation(2, 'once'),
            ['send' => ['type' => 'cell', 'cell' => 3], 'payload' => 'menu'],
            $presentation(3, 'loop'),
            ...$menuSteps,
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $this->sessions->queue(1, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1, 2, 3]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertSame(
            [[1, ['warning']], [3, ['menu']], [2, ['intro']]],
            array_map(static fn (array $encode): array => [$encode['sequence'], $encode['cells']], $this->encoder->encodes),
            'The player shows the first presentation first and can skip to the menu; the intro can follow while the first plays.',
        );
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function menusAfterAnIntro(): iterable
    {
        yield 'buttons on the menu' => [[self::overlay(3, 1, 'menu')]];
        yield 'loop the runtime waits in' => [[]];
    }

    public function testABluRayScratchAboveItsLimitFailsTheSessionAndGoesWithIt(): void
    {
        $scenario = $this->scenario([
            ['scratch' => 'persistent-store', 'bytes' => 65_536],
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'bluray', 'libbluray' => '1.3.4', 'bdj' => true]],
            ['await' => 1],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(800, $this->claim->videoPublicId, [0.0], DiscFormat::Bluray)], scratchLimitBytes: 32_768)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('The disc menu stopped: the disc stored more data than a menu may keep.', $this->sessions->finished['state']->error ?? null);
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(['command' => 'stop'], $log[1] ?? null, 'The runtime is stopped before its scratch goes.');
        self::assertDirectoryDoesNotExist($log[0]['arguments'][3]);
    }

    public function testACellWithoutCapturedPacksIsLeftOutOfTheEncode(): void
    {
        $scenario = $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 2], 'payload' => 'cell-two'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1, 2]]],
            ['await' => 1],
        ]);
        $deadline = hrtime(true) + 1_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame([[1, ['cell-two']]], array_map(static fn (array $encode): array => [$encode['sequence'], $encode['cells']], $this->encoder->encodes));
        self::assertTrue($this->sessions->published[1]['state']->presentations[0]->ready);
    }

    public function testAClaimTakenOverFromADeadWorkerStartsFromEmptyDirectories(): void
    {
        $directory = $this->files->directory($this->claim->sessionId);
        file_put_contents($directory . '/cell-1.mpg', 'dead-claim-capture');
        $scratch = $this->files->scratchDirectory($this->claim->sessionId);
        file_put_contents($scratch . '/class-cache', 'dead-claim-scratch');
        $scenario = $this->encodingScenario();
        $scratchAtEncode = null;
        $this->encoder->onEncode = static function () use ($scratch, &$scratchAtEncode): void {
            $scratchAtEncode = is_file($scratch . '/class-cache');
        };
        $deadline = hrtime(true) + 1_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame([[1, ['menu']]], array_map(static fn (array $encode): array => [$encode['sequence'], $encode['cells']], $this->encoder->encodes));
        self::assertFalse($scratchAtEncode, 'The earlier claim\'s scratch is gone too.');
    }

    public function testAnUncertainNativeOutcomeEscapesWithoutFinishingTheSession(): void
    {
        $uncertain = new NativeExecutionException('The native execution peer stopped answering.');
        $this->encoder->onEncode = static function () use ($uncertain): never {
            throw $uncertain;
        };
        $scenario = $this->encodingScenario();

        try {
            $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => false);
            self::fail('An uncertain native outcome reaches the media worker.');
        } catch (NativeExecutionException $error) {
            self::assertSame($uncertain, $error);
        }

        self::assertNull($this->sessions->finished, 'The worker, not the session, settles an uncertain outcome.');
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(['command' => 'stop'], $log[1] ?? null);
        self::assertDirectoryDoesNotExist('/proc/' . $log[0]['pid']);
        self::assertSame($this->bothRemovals(), $this->files->removed);
        self::assertDirectoryDoesNotExist($this->files->root . '/' . $this->claim->sessionId->toString());
    }

    public function testACertainNativeFailureFailsTheSession(): void
    {
        $this->encoder->onEncode = static function (): never {
            throw new NativeExecutionException('The encoder could not start.', uncertain: false);
        };
        $scenario = $this->encodingScenario();

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('A disc menu video could not be prepared.', $this->sessions->finished['state']->error ?? null);
        self::assertDirectoryDoesNotExist('/proc/' . DiscMenuRuntimeProcessTest::log($scenario)[0]['pid']);
        self::assertSame($this->bothRemovals(), $this->files->removed);
    }

    public function testLosingTheLeaseStopsTheRuntimeWithoutFinishing(): void
    {
        $this->sessions->renewal = false;
        $scenario = $this->scenario([self::READY, ['await' => 1]]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => false);

        self::assertNull($this->sessions->finished);
        self::assertSame(1, $this->sessions->renewals);
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(['command' => 'stop'], $log[1] ?? null);
        self::assertDirectoryDoesNotExist('/proc/' . $log[0]['pid']);
        self::assertSame($this->bothRemovals(), $this->files->removed);
    }

    public function testARejectedPublishEndsTheSessionWithoutFinishing(): void
    {
        $this->sessions->publishAccepted = false;
        $scenario = $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'cell'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'still', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1]]],
            ['await' => 1],
        ]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => false);

        self::assertNull($this->sessions->finished);
        self::assertCount(1, $this->sessions->published);
        self::assertSame([], $this->encoder->encodes);
        self::assertSame($this->bothRemovals(), $this->files->removed);
    }

    /** @param list<array<string, mixed>> $steps */
    #[DataProvider('runtimeEndings')]
    public function testTheRuntimeEndingDecidesTheSessionOutcome(array $steps, DiscMenuStatus $status, ?string $error): void
    {
        $scenario = $this->scenario([self::READY, ...$steps]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => false);

        self::assertSame($status, $this->sessions->finished['status'] ?? null);
        self::assertSame($error, $this->sessions->finished['state']->error ?? null);
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertDirectoryDoesNotExist('/proc/' . $log[0]['pid']);
        self::assertSame($this->bothRemovals(), $this->files->removed);
    }

    /** @return iterable<string, array{list<array<string, mixed>>, DiscMenuStatus, ?string}> */
    public static function runtimeEndings(): iterable
    {
        yield 'end of navigation' => [[['send' => ['type' => 'stopped']]], DiscMenuStatus::Closed, null];
        yield 'runtime error' => [
            [['send' => ['type' => 'error', 'message' => 'navigation exceeded its read budget before a stable menu']]],
            DiscMenuStatus::Failed,
            'The disc menu failed: navigation exceeded its read budget before a stable menu',
        ];
        yield 'unexpected exit' => [[['exit' => 3]], DiscMenuStatus::Failed, 'The disc menu stopped unexpectedly.'];
        yield 'protocol violation' => [[['raw' => "not json\n"]], DiscMenuStatus::Failed, 'The disc menu sent an invalid message.'];
        yield 'title without a bound video' => [
            [['send' => ['type' => 'title', 'titleKey' => 'dvd:title:9', 'title' => 9, 'chapter' => 1, 'seconds' => 0.0, 'audio' => 0, 'audioLanguage' => null, 'subtitle' => -1, 'subtitleLanguage' => null]]],
            DiscMenuStatus::Failed,
            'The selected title is not available.',
        ];
    }

    public function testAStopRequestFailsTheSessionAndStopsTheRuntime(): void
    {
        $scenario = $this->scenario([self::READY, ['await' => 1]]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => true);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('The disc menu was interrupted.', $this->sessions->finished['state']->error ?? null);
        self::assertSame(['command' => 'stop'], DiscMenuRuntimeProcessTest::log($scenario)[1] ?? null);
    }

    public function testABdjSessionThatClosesBeforeItShowedAnythingLogsTheRuntimeErrorOutput(): void
    {
        $logger = new BufferingLogger();
        $scenario = $this->scenario([
            self::bluRayReady(bdj: true),
            ['stderr' => self::JAVA_ERROR],
            ['send' => ['type' => 'stopped']],
        ]);

        $this->executor($scenario, [$this->bluRayTitle()], logger: $logger)->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null);
        self::assertNull($this->sessions->finished['state']->error ?? null);
        self::assertOneWarningHoldsTheRuntimeErrorOutput($logger);
    }

    public function testABdjSessionWhosePlayerStopsReadingBeforeAnythingShowedLogsTheRuntimeErrorOutput(): void
    {
        $logger = new BufferingLogger();
        // The lease ends at the publish that acknowledges a key the runtime ignored. The runtime
        // sends that after its ready message and its error output, so the worker has read both.
        $this->sessions->queue(1, 'key down', static fn (): bool => true);
        $this->sessions->onPublish(function (): void {
            $this->sessions->renewal = false;
        });
        $scenario = $this->scenario([
            self::bluRayReady(bdj: true),
            ['stderr' => self::JAVA_ERROR],
            ['await' => 1],
            ['send' => ['type' => 'ignored', 'command' => 'key down']],
            ['await' => 1],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->bluRayTitle()], logger: $logger)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertNull($this->sessions->finished, 'A lost lease leaves the session to whoever holds it now.');
        self::assertEquals(
            [new DiscMenuState()],
            array_column($this->sessions->published, 'state'),
            'The acknowledged key is the only publish, and it shows nothing.',
        );
        self::assertOneWarningHoldsTheRuntimeErrorOutput($logger);
    }

    public function testABdjSessionThatShowedAnOverlayBeforeItClosedLogsNothing(): void
    {
        $logger = new BufferingLogger();
        $scenario = $this->scenario([
            self::bluRayReady(bdj: true),
            ['stderr' => self::JAVA_ERROR],
            [
                'send' => ['type' => 'overlay', 'presentation' => 0, 'button' => 0, 'buttons' => [], 'width' => 1920, 'height' => 1080, 'actionBytes' => 0],
                'payload64' => base64_encode(self::png('java-menu')),
            ],
            ['send' => ['type' => 'stopped']],
        ]);

        $this->executor($scenario, [$this->bluRayTitle()], logger: $logger)->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertNotNull($this->sessions->published[0]['state']->overlay ?? null);
        self::assertSame([], $logger->cleanLogs());
    }

    public function testAnHdmvSessionThatClosesBeforeItShowedAnythingLogsNothing(): void
    {
        $logger = new BufferingLogger();
        $scenario = $this->scenario([
            self::bluRayReady(bdj: false),
            ['stderr' => self::JAVA_ERROR],
            ['send' => ['type' => 'stopped']],
        ]);

        $this->executor($scenario, [$this->bluRayTitle()], logger: $logger)->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertSame([], $logger->cleanLogs());
    }

    public function testABdjSessionTheRuntimeReportsAsFailedLogsTheRuntimeErrorOutputOnce(): void
    {
        $logger = new BufferingLogger();
        $scenario = $this->scenario([
            self::bluRayReady(bdj: true),
            ['stderr' => self::JAVA_ERROR],
            ['send' => ['type' => 'error', 'message' => 'the first title could not start']],
        ]);

        $this->executor($scenario, [$this->bluRayTitle()], logger: $logger)->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('The disc menu failed: the first title could not start', $this->sessions->finished['state']->error ?? null);
        self::assertOneWarningHoldsTheRuntimeErrorOutput($logger);
    }

    #[DataProvider('unavailableDiscs')]
    public function testAnUnavailableDiscFailsWithoutStartingTheRuntime(string $case, string $error): void
    {
        $scenario = $this->scenario([self::READY]);
        $titles = match ($case) {
            'unbound' => [],
            default => [$this->title(1, $this->claim->videoPublicId)],
        };
        $scope = $case === 'foreign library' ? LibraryReadScope::restricted([Uuid::generate()]) : LibraryReadScope::unrestricted();
        $profile = $case === 'remux deployment' ? new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2) : new DeploymentProfile();

        $this->executor($scenario, $titles, $scope, $profile)->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame($error, $this->sessions->finished['state']->error ?? null);
        self::assertSame([], DiscMenuRuntimeProcessTest::log($scenario));
        self::assertSame([$this->claim->sessionId->toString()], $this->files->removed);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unavailableDiscs(): iterable
    {
        yield 'unbound' => ['unbound', 'This disc is not available.'];
        yield 'foreign library' => ['foreign library', 'This disc is not available.'];
        yield 'remux deployment' => ['remux deployment', 'This server does not encode video, which disc menus need.'];
    }

    /** @return list<string> the session's files removed when its claim starts and again when it ends */
    private function bothRemovals(): array
    {
        return [$this->claim->sessionId->toString(), $this->claim->sessionId->toString()];
    }

    /** A menu whose first presentation goes to the encoder, after which the runtime waits. */
    private function encodingScenario(): string
    {
        return $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'menu'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1]]],
            ['await' => 1],
        ]);
    }

    /**
     * @param list<DiscTitleSource> $titles
     */
    private function executor(
        string $scenario,
        array $titles,
        ?LibraryReadScope $scope = null,
        ?DeploymentProfile $profile = null,
        string $events = '/dev/null',
        LoggerInterface $logger = new NullLogger(),
        int $scratchLimitBytes = DiscMenuSessionRun::SCRATCH_LIMIT_BYTES,
    ): DiscMenuExecutor {
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn($scope ?? LibraryReadScope::restricted([$this->libraryId]));
        $lookup = new InMemoryDiscTitleVideoLookup();
        array_map($lookup->add(...), $titles);

        return new DiscMenuExecutor(
            $this->sessions,
            $this->files,
            $lookup,
            $scopes,
            new MediaExecutionPolicy($profile ?? new DeploymentProfile()),
            $this->encoder,
            $logger,
            DiscMenuRuntimeProcessTest::command(),
            $events,
            $scratchLimitBytes,
        );
    }

    /** The whole log of the run is one warning, which holds the runtime's error output. */
    private static function assertOneWarningHoldsTheRuntimeErrorOutput(BufferingLogger $logger): void
    {
        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        [$level, , $context] = $logs[0];
        self::assertSame('warning', $level);
        self::assertStringContainsString(self::JAVA_ERROR, $context['runtimeErrors'] ?? '');
    }

    /** @param list<array<string, mixed>> $steps */
    private function scenario(array $steps): string
    {
        return DiscMenuRuntimeProcessTest::scenario($this->directory . '/library/Film', $steps);
    }

    /** @param list<float> $chapterStarts */
    private function title(int $number, PublicId $video, array $chapterStarts = [0.0], DiscFormat $format = DiscFormat::Dvd): DiscTitleSource
    {
        return new DiscTitleSource(
            $this->backupId,
            $this->libraryId,
            'Film/Film Disc.iso',
            $this->directory . '/library/Film/Film Disc.iso',
            $format,
            $format === DiscFormat::Bluray ? sprintf('bluray:playlist:%05d', $number) : 'dvd:title:' . $number,
            $number,
            $video,
            $chapterStarts,
        );
    }

    /** A Blu-ray title of the session's video, for which the executor starts a Blu-ray runtime. */
    private function bluRayTitle(): DiscTitleSource
    {
        return $this->title(800, $this->claim->videoPublicId, format: DiscFormat::Bluray);
    }

    /** @return array<string, mixed> */
    private static function bluRayReady(bool $bdj): array
    {
        return ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'bluray', 'libbluray' => '1.3.4', 'bdj' => $bdj]];
    }

    /** @return array<string, mixed> */
    private static function overlay(int $presentation, int $button, string $pixels, ?string $actionPixels = null): array
    {
        $action = $actionPixels === null ? '' : self::png($actionPixels);

        return [
            'send' => [
                'type' => 'overlay',
                'presentation' => $presentation,
                'button' => $button,
                'buttons' => [
                    ['number' => 1, 'x1' => 10, 'y1' => 20, 'x2' => 110, 'y2' => 60],
                    ['number' => 2, 'x1' => 10, 'y1' => 80, 'x2' => 110, 'y2' => 120],
                ],
                'width' => 720,
                'height' => 480,
                'bytes' => strlen(self::png($pixels)),
                'actionBytes' => strlen($action),
            ],
            'payload64' => base64_encode(self::png($pixels) . $action),
        ];
    }

    private static function png(string $pixels): string
    {
        return "\x89PNG\r\n\x1a\n" . $pixels;
    }
}
