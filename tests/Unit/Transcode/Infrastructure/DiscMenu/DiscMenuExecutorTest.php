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
use App\Transcode\Infrastructure\DiscMenu\DiscMenuRuntimeProcess;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuSessionRun;
use App\Transcode\Infrastructure\Worker\ChannelDiscMenuSlot;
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
    /** What either runtime sends when a timed still's time runs out. */
    private const array STILL_ENDED = ['send' => ['type' => 'navigate', 'reason' => 'still']];

    private string $directory;
    private InMemoryDiscMenuSessionStore $sessions;
    private TemporaryDiscMenuFiles $files;
    private RecordingPresentationEncoder $encoder;
    private DiscMenuSessionClaim $claim;
    private Uuid $backupId;
    private Uuid $libraryId;
    /** What the session's owner may read now; a test changes it while the session runs. */
    private LibraryReadScope $ownerScope;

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
        $events = $this->directory . '/events';
        // A busy host can answer the title and its end in one turn, and the slot would never go back.
        $this->sessions->queue(5, 'ended 2', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->lastStatus() === DiscMenuStatus::Content
            && str_contains((string) file_get_contents($events), 'disc_menu_slot_released'));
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
            ['dvd', $this->directory . '/library', 'Film/Film Disc.iso'],
            $log[0]['arguments'],
            'The runtime opens the backup beneath its library root.',
        );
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

    public function testAParkedSessionThatTheMediaWorkerEndsFailsWithItsMessageAndLeavesNoFiles(): void
    {
        $slot = new ScriptedDiscMenuSlot(grantAfterPolls: 1, endWhileParked: ChannelDiscMenuSlot::ENDED);
        $this->sessions->queue(1, 'activate 50 60', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1]);
        $scenario = $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'menu'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1]]],
            self::overlay(1, 1, 'main'),
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            ['send' => ['type' => 'title', 'titleKey' => 'dvd:title:1', 'title' => 1, 'chapter' => 1, 'seconds' => 0.0, 'audio' => 0, 'audioLanguage' => 'en', 'subtitle' => -1, 'subtitleLanguage' => null]],
            ['await' => 1],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline, $slot);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame(ChannelDiscMenuSlot::ENDED, $this->sessions->finished['state']->error ?? null);
        self::assertSame(1, $slot->releases, 'The session parked behind its title before the worker ended it.');
        self::assertSame(
            [['command' => 'activate 50 60'], ['command' => 'stop']],
            array_slice(DiscMenuRuntimeProcessTest::log($scenario), 1),
            'The runtime is stopped before its files go.',
        );
        self::assertDirectoryDoesNotExist($this->files->root . '/' . $this->claim->sessionId->toString());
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
        self::assertSame(
            ['bluray', $this->directory . '/library', 'Film/Film Disc.iso', $this->files->root . '/scratch-' . $this->claim->sessionId->toString()],
            $log[0]['arguments'],
        );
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

    public function testACellFloodAboveTheDirectoryBudgetFailsTheSessionBeforeTheNextRenewal(): void
    {
        // One mebibyte cells, each under its own number and never named by a presentation, so
        // the flood only grows and no encode removes any of it.
        $cell = str_repeat('c', 1_048_576);
        $scenario = $this->scenario([
            self::READY,
            ...array_map(static fn (int $number): array => ['send' => ['type' => 'cell', 'cell' => $number], 'payload' => $cell], range(1, 20)),
            ['await' => 1],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], directoryLimitBytes: 8 * 1_048_576)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('The disc menu stopped: the disc wrote more data than a menu may keep.', $this->sessions->finished['state']->error ?? null);
        self::assertSame(
            1,
            $this->sessions->renewals,
            'The session fails at a cell append once the directory holds past the budget, before the renewal that would measure it.',
        );
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(['command' => 'stop'], $log[1] ?? null, 'The runtime is stopped before its files go.');
        self::assertDirectoryDoesNotExist($this->files->root . '/' . $this->claim->sessionId->toString());
    }

    public function testOneByteCellsUnderDistinctNumbersFailTheSessionAtARenewalByTheirEntryCount(): void
    {
        // One-byte payloads stay far under the budget as bytes; one block per entry is what
        // passes it, so the renewal's measurement, not the append check, ends the session.
        $steps = [self::READY];
        foreach (range(1, 100_000) as $number) {
            $steps[] = ['send' => ['type' => 'cell', 'cell' => $number], 'payload' => 'x'];
        }
        $steps[] = ['await' => 1];
        $scenario = $this->scenario($steps);
        unset($steps);
        $deadline = hrtime(true) + 30_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], directoryLimitBytes: 64 * 1_048_576)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('The disc menu stopped: the disc wrote more data than a menu may keep.', $this->sessions->finished['state']->error ?? null);
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(['command' => 'stop'], $log[1] ?? null, 'The runtime is stopped before its files go.');
        self::assertDirectoryDoesNotExist($this->files->root . '/' . $this->claim->sessionId->toString());
    }

    public function testARuntimeAboveTheThreadCeilingFailsTheSessionAtItsFirstRenewal(): void
    {
        $scenario = $this->scenario([self::READY, ['await' => 1]]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], threadCeiling: 0)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('The disc menu stopped: the disc started more threads than a menu may use.', $this->sessions->finished['state']->error ?? null);
        self::assertSame(
            1,
            $this->sessions->renewals,
            'The renewal reads the runtime\'s thread count from /proc and fails the session at once.',
        );
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(['command' => 'stop'], $log[1] ?? null, 'The runtime is stopped before its files go.');
        self::assertDirectoryDoesNotExist($this->files->root . '/' . $this->claim->sessionId->toString());
    }

    public function testARuntimeUnderTheThreadCeilingRunsTheSessionAsBefore(): void
    {
        $this->sessions->queue(1, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->published !== []);
        $scenario = $this->scenario([
            self::READY,
            self::overlay(1, 1, 'menu'),
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], threadCeiling: 2)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertGreaterThanOrEqual(1, $this->sessions->renewals, 'The renewal checked the live runtime and let it run.');
    }

    #[DataProvider('lostAccess')]
    public function testASessionWhoseOwnerLosesTheDiscsLibraryFailsAtTheNextRenewal(LibraryReadScope $lost): void
    {
        $renewalsAtLoss = null;
        $this->sessions->onPublish(function () use ($lost, &$renewalsAtLoss): void {
            $renewalsAtLoss ??= $this->sessions->renewals;
            $this->ownerScope = $lost;
        });
        $scenario = $this->scenario([self::READY, self::overlay(1, 1, 'menu'), ['await' => 1]]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('This disc is not available.', $this->sessions->finished['state']->error ?? null);
        self::assertNotNull($renewalsAtLoss, 'The menu showed before the owner lost the library.');
        self::assertSame($renewalsAtLoss + 1, $this->sessions->renewals, 'The first renewal after the loss fails the session.');
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(['command' => 'stop'], $log[1] ?? null, 'The runtime is stopped before its files go.');
        self::assertDirectoryDoesNotExist($this->files->root . '/' . $this->claim->sessionId->toString());
    }

    /** @return iterable<string, array{LibraryReadScope}> */
    public static function lostAccess(): iterable
    {
        yield 'access to the library removed' => [LibraryReadScope::restricted([Uuid::generate()])];
        yield 'owner disabled' => [LibraryReadScope::none()];
    }

    public function testASessionWhoseOwnerKeepsTheDiscsLibraryRunsAcrossItsRenewals(): void
    {
        $this->sessions->queue(1, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->renewals >= 2);
        $scenario = $this->scenario([
            self::READY,
            self::overlay(1, 1, 'menu'),
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertGreaterThanOrEqual(2, $this->sessions->renewals);
    }

    public function testARuntimeThatExitsBetweenRenewalsFailsAsStoppedUnexpectedly(): void
    {
        // The input is released only after the first renewal has checked the live runtime, so
        // the exit lands strictly between two renewals.
        $this->sessions->queue(1, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->renewals >= 1);
        $scenario = $this->scenario([
            self::READY,
            ['await' => 1],
            ['exit' => 0],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], threadCeiling: 2)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame(
            'The disc menu stopped unexpectedly.',
            $this->sessions->finished['state']->error ?? null,
            'A closed output reports a runtime that is gone, not the thread check that passed it.',
        );
        self::assertGreaterThanOrEqual(1, $this->sessions->renewals);
    }

    public function testANavigationOfMoreThanSixtyFourPresentationsFailsTheSession(): void
    {
        $scenario = $this->scenario([
            self::READY,
            ...self::presentations(1, 65),
            ['await' => 1],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame(
            'The disc menu stopped: the disc showed more videos in one step than a menu may.',
            $this->sessions->finished['state']->error ?? null,
        );
        $listed = array_map(static fn (array $published): int => count($published['state']->presentations), $this->sessions->published);
        self::assertSame(64, max($listed), 'The 65th presentation is never published.');
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertSame(['command' => 'stop'], $log[1] ?? null, 'The runtime is stopped before its files go.');
        self::assertDirectoryDoesNotExist($this->files->root . '/' . $this->claim->sessionId->toString());
    }

    public function testEachNavigationMayShowSixtyFourPresentations(): void
    {
        $secondListShown = static function (InMemoryDiscMenuSessionStore $store): bool {
            $presentations = $store->published === [] ? [] : end($store->published)['state']->presentations;

            return count($presentations) === 64 && $presentations[0]->sequence === 65;
        };
        $this->sessions->queue(1, 'key enter', $secondListShown);
        $scenario = $this->scenario([
            self::READY,
            ...self::presentations(1, 64),
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            ...self::presentations(65, 128),
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
    }

    public function testABluRayChainOfTimedStillsStartsTheCountAgainAtEachStillsEnd(): void
    {
        $chain = [];
        foreach (range(1, 80) as $sequence) {
            array_push($chain, ...self::stills($sequence, $sequence, 1.0));
            $chain[] = self::STILL_ENDED;
        }
        $scenario = $this->scenario([
            self::bluRayReady(bdj: false),
            ...$chain,
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(800, $this->claim->videoPublicId, [0.0], DiscFormat::Bluray)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
    }

    public function testTheEndOfABluRayTimedStillStartsANewListAndRetiresTheListBeforeThePrevious(): void
    {
        $onDisk = null;
        // The player's key only holds the runtime until the still is encoded; the still's time ends it.
        $this->sessions->queue(1, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1]);
        $this->sessions->queue(2, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [2]);
        $this->sessions->queue(3, 'key enter', function (InMemoryDiscMenuSessionStore $store) use (&$onDisk): bool {
            if ($store->readySequences() !== [3]) {
                return false;
            }
            $onDisk ??= $this->sessionFiles('presentation-*.mp4');

            return true;
        });
        $still = static fn (int $sequence): array => [...self::stills($sequence, $sequence, 1.0), ['await' => 1]];
        $scenario = $this->scenario([
            self::bluRayReady(bdj: false),
            ...$still(1),
            self::STILL_ENDED,
            ...$still(2),
            self::STILL_ENDED,
            ...$still(3),
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->bluRayTitle()], replacedFileWindowNanoseconds: 0)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        $lists = array_map(
            static fn (array $published): array => array_map(
                static fn (DiscMenuPresentation $presentation): int => $presentation->sequence,
                $published['state']->presentations,
            ),
            $this->sessions->published,
        );
        $distinctLists = array_unique($lists, SORT_REGULAR);
        self::assertSame([[1], [2], [3]], array_values($distinctLists), 'Each still is a list of its own.');
        self::assertSame(['presentation-2.mp4', 'presentation-3.mp4'], $onDisk);
    }

    public function testAChainOfStillsWithoutATimeIsOneNavigation(): void
    {
        $scenario = $this->scenario([
            self::bluRayReady(bdj: false),
            ...self::stills(1, 65, null),
            ['await' => 1],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(800, $this->claim->videoPublicId, [0.0], DiscFormat::Bluray)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame(
            'The disc menu stopped: the disc showed more videos in one step than a menu may.',
            $this->sessions->finished['state']->error ?? null,
        );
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

    public function testOnlyTheCurrentAndThePreviousOverlayRevisionsStayOnceTheWindowHasPassed(): void
    {
        $previousAtPublish = [];
        $this->sessions->onPublish(function (DiscMenuStatus $status, DiscMenuState $state) use (&$previousAtPublish): void {
            $revision = $state->overlay?->revision;
            if ($revision !== null && $revision > 1) {
                $previousAtPublish[$revision] = is_file($this->files->overlayPath($this->claim->sessionId, $revision - 1));
            }
        });
        $onDisk = null;
        $this->sessions->queue(1, 'key down', function (InMemoryDiscMenuSessionStore $store) use (&$onDisk): bool {
            if (self::lastOverlayRevision($store) !== 5) {
                return false;
            }
            $onDisk ??= $this->sessionFiles('{overlay,action}-*.png');

            return true;
        });
        $scenario = $this->scenario([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'menu'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1]]],
            ...array_map(static fn (int $revision): array => self::overlay(1, 1 + $revision % 2, 'overlay-' . $revision, 'action-' . $revision), range(1, 5)),
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], replacedFileWindowNanoseconds: 0)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertSame(['action-4.png', 'action-5.png', 'overlay-4.png', 'overlay-5.png'], $onDisk);
        self::assertSame([2 => true, 3 => true, 4 => true, 5 => true], $previousAtPublish, 'The previous revision stays for a fetch in flight.');
    }

    public function testARefusedPublishDeletesNothing(): void
    {
        $this->sessions->onPublish(function (DiscMenuStatus $status, DiscMenuState $state): void {
            if ($state->overlay?->revision === 3) {
                $this->sessions->publishAccepted = false;
            }
        });
        // The files stay after the run when their removal fails, so the test can look at them.
        $this->files->failingRemovals = [2];
        $scenario = $this->scenario([
            self::READY,
            ...array_map(static fn (int $revision): array => self::overlay(1, 1, 'overlay-' . $revision), range(1, 4)),
            ['await' => 1],
        ]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], replacedFileWindowNanoseconds: 0)
            ->run($this->claim, static fn (): bool => false);

        self::assertNull($this->sessions->finished);
        self::assertCount(3, $this->sessions->published, 'The refused publish ends the loop.');
        self::assertSame(['overlay-1.png', 'overlay-2.png', 'overlay-3.png'], $this->sessionFiles('overlay-*.png'));
    }

    public function testAReplacedPresentationListGoesWhenTheListAfterTheNextStarts(): void
    {
        $onDisk = null;
        $this->sessions->queue(1, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1]);
        $this->sessions->queue(2, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [2]);
        $this->sessions->queue(3, 'key enter', function (InMemoryDiscMenuSessionStore $store) use (&$onDisk): bool {
            if ($store->readySequences() !== [3]) {
                return false;
            }
            $onDisk ??= $this->sessionFiles('presentation-*.mp4');

            return true;
        });
        $list = static fn (int $sequence): array => [
            ['send' => ['type' => 'cell', 'cell' => $sequence], 'payload' => 'menu-' . $sequence],
            ['send' => ['type' => 'presentation', 'sequence' => $sequence, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [$sequence]]],
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
        ];
        $scenario = $this->scenario([self::READY, ...$list(1), ...$list(2), ...$list(3), ['send' => ['type' => 'stopped']]]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], replacedFileWindowNanoseconds: 0)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertSame(['presentation-2.mp4', 'presentation-3.mp4'], $onDisk);
    }

    public function testATitleStartReplacesTheMenusPresentationsByTheSameRule(): void
    {
        $onDisk = null;
        $this->sessions->queue(1, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [1]);
        $this->sessions->queue(2, 'key enter', static fn (InMemoryDiscMenuSessionStore $store): bool => $store->readySequences() === [2]);
        $this->sessions->queue(3, 'ended 2', function (InMemoryDiscMenuSessionStore $store) use (&$onDisk): bool {
            if ($store->lastStatus() !== DiscMenuStatus::Content) {
                return false;
            }
            $onDisk ??= $this->sessionFiles('presentation-*.mp4');

            return true;
        });
        $list = static fn (int $sequence): array => [
            ['send' => ['type' => 'cell', 'cell' => $sequence], 'payload' => 'menu-' . $sequence],
            ['send' => ['type' => 'presentation', 'sequence' => $sequence, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [$sequence]]],
            ['await' => 1],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
        ];
        $scenario = $this->scenario([
            self::READY,
            ...$list(1),
            ...$list(2),
            ['send' => ['type' => 'title', 'titleKey' => 'dvd:title:2', 'title' => 2, 'chapter' => 1, 'seconds' => 0.0, 'audio' => 0, 'audioLanguage' => null, 'subtitle' => -1, 'subtitleLanguage' => null]],
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId), $this->title(2, new PublicId())], replacedFileWindowNanoseconds: 0)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertSame(['presentation-2.mp4'], $onDisk);
    }

    /** @return iterable<string, array{int, int, int}> window, the most overlay files seen at a publish, the overlay files left */
    public static function overlayFloods(): iterable
    {
        yield 'window passed' => [0, 3, 2];
        yield 'within the window, at the ceiling' => [
            DiscMenuSessionRun::REPLACED_FILE_WINDOW_NANOSECONDS,
            DiscMenuSessionRun::REPLACED_FILE_CEILING + 3,
            DiscMenuSessionRun::REPLACED_FILE_CEILING + 2,
        ];
    }

    #[DataProvider('overlayFloods')]
    public function testAFloodOfOverlaysKeepsABoundedNumberOfFiles(int $window, int $mostAtAPublish, int $left): void
    {
        $most = 0;
        $this->sessions->onPublish(function () use (&$most): void {
            $most = max($most, count($this->sessionFiles('overlay-*.png')));
        });
        $onDisk = null;
        $this->sessions->queue(1, 'key down', function (InMemoryDiscMenuSessionStore $store) use (&$onDisk): bool {
            if (self::lastOverlayRevision($store) !== 1000) {
                return false;
            }
            $onDisk ??= count($this->sessionFiles('overlay-*.png'));

            return true;
        });
        $scenario = $this->scenario([
            self::READY,
            ...array_map(static fn (int $revision): array => self::overlay(1, 1 + $revision % 2, 'menu'), range(1, 1000)),
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 30_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], replacedFileWindowNanoseconds: $window)
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null, $this->sessions->finished['state']->error ?? '');
        self::assertSame($mostAtAPublish, $most);
        self::assertSame($left, $onDisk);
    }

    public function testRevisionsReplacedWithinTheWindowStay(): void
    {
        $onDisk = null;
        $this->sessions->queue(1, 'key down', function (InMemoryDiscMenuSessionStore $store) use (&$onDisk): bool {
            if (self::lastOverlayRevision($store) !== 3) {
                return false;
            }
            $onDisk ??= $this->sessionFiles('overlay-*.png');

            return true;
        });
        $scenario = $this->scenario([
            self::READY,
            ...array_map(static fn (int $revision): array => self::overlay(1, 1, 'overlay-' . $revision), range(1, 3)),
            ['await' => 1],
            ['send' => ['type' => 'stopped']],
        ]);
        $deadline = hrtime(true) + 10_000_000_000;

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])
            ->run($this->claim, static fn (): bool => hrtime(true) >= $deadline);

        self::assertSame(['overlay-1.png', 'overlay-2.png', 'overlay-3.png'], $onDisk, 'A player that applied revision 1 may still fetch it.');
    }

    public function testARuntimeErrorWithANulShowsTheFixedMessageAndStoresNoNul(): void
    {
        $scenario = $this->scenario([self::READY, ['send' => ['type' => 'error', 'message' => "\u{0}"]]]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('The disc menu failed.', $this->sessions->finished['state']->error ?? null);
    }

    public function testARuntimeErrorTheRuntimeSendsReachesTheMember(): void
    {
        $scenario = $this->scenario([self::READY, ['send' => ['type' => 'error', 'message' => 'menu presentation exceeded its size limit']]]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => false);

        self::assertSame('The disc menu failed: menu presentation exceeded its size limit', $this->sessions->finished['state']->error ?? null);
    }

    public function testOtherRuntimeErrorTextShowsTheFixedMessageAndIsLoggedScrubbed(): void
    {
        $logger = new BufferingLogger();
        $text = str_repeat('forged ', 25) . "\e[31m\u{202E}x";
        $scenario = $this->scenario([self::READY, ['send' => ['type' => 'error', 'message' => $text]]]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], logger: $logger)->run($this->claim, static fn (): bool => false);

        self::assertSame('The disc menu failed.', $this->sessions->finished['state']->error ?? null);
        $warnings = self::contexts($logger->cleanLogs(), 'warning');
        self::assertCount(1, $warnings);
        $diagnostics = $warnings[0]['diagnostics'] ?? '';
        self::assertStringContainsString(str_repeat('forged ', 25), $diagnostics);
        self::assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $diagnostics);
    }

    public function testTheLoggedRuntimeErrorOutputIsBoundedAtWarningAndWholeAtDebug(): void
    {
        $logger = new BufferingLogger();
        $output = str_repeat("disc\x01output\x1b\n", 6_000) . 'the newest line';
        self::assertGreaterThan(65_536, strlen($output));
        $scenario = $this->scenario([self::READY, ['stderr' => $output], ['send' => ['type' => 'error', 'message' => 'navigation reported a fatal error']]]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], logger: $logger)->run($this->claim, static fn (): bool => false);

        $logs = $logger->cleanLogs();
        $warnings = self::contexts($logs, 'warning');
        self::assertCount(1, $warnings);
        $logged = $warnings[0]['runtimeErrors'] ?? '';
        self::assertLessThanOrEqual(4_096, strlen($logged));
        self::assertStringEndsWith('the newest line', $logged);
        self::assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $logged);
        $debug = self::contexts($logs, 'debug');
        self::assertCount(1, $debug);
        self::assertSame($this->claim->sessionId->toString(), $debug[0]['session'] ?? null);
        self::assertGreaterThan(60_000, strlen($debug[0]['runtimeErrors'] ?? ''));
        self::assertStringEndsWith('the newest line', $debug[0]['runtimeErrors'] ?? '');
    }

    public function testTheRuntimesOwnErrorMessagesAreTheOnesAMemberSees(): void
    {
        $sent = [];
        foreach (['menu.cpp', 'bluray_menu.cpp'] as $source) {
            $code = (string) file_get_contents(dirname(__DIR__, 5) . '/packages/baander-disc-runtime/src/' . $source);
            preg_match_all('/\bfail\("((?:[^"\\\\]|\\\\.)*)"\)/', $code, $calls);
            array_push($sent, ...$calls[1]);
        }

        self::assertNotEmpty($sent);
        self::assertEqualsCanonicalizing(array_unique($sent) |> array_values(...), DiscMenuRuntimeProcess::FAILURES);
    }

    public function testFilesThatCannotBeRemovedAtTheEndKeepTheOutcomeAndAreLogged(): void
    {
        $logger = new BufferingLogger();
        $this->files->failingRemovals = [2];
        $scenario = $this->scenario([self::READY, ['send' => ['type' => 'stopped']]]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)], logger: $logger)->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Closed, $this->sessions->finished['status'] ?? null);
        self::assertSame($this->bothRemovals(), $this->files->removed);
        self::assertDirectoryDoesNotExist('/proc/' . DiscMenuRuntimeProcessTest::log($scenario)[0]['pid']);
        $errors = array_values(array_filter($logger->cleanLogs(), static fn (array $log): bool => $log[0] === 'error'));
        self::assertCount(1, $errors);
        self::assertSame($this->claim->sessionId->toString(), $errors[0][2]['session'] ?? null);
        self::assertSame(\RuntimeException::class, $errors[0][2]['exception'] ?? null);
    }

    public function testFilesThatCannotBeRemovedAtTheStartFailTheSession(): void
    {
        $this->files->failingRemovals = [1];
        $scenario = $this->scenario([self::READY, ['send' => ['type' => 'stopped']]]);

        $this->executor($scenario, [$this->title(1, $this->claim->videoPublicId)])->run($this->claim, static fn (): bool => false);

        self::assertSame(DiscMenuStatus::Failed, $this->sessions->finished['status'] ?? null);
        self::assertSame('The disc menu failed.', $this->sessions->finished['state']->error ?? null);
        self::assertSame([], DiscMenuRuntimeProcessTest::log($scenario), 'The runtime never starts.');
        self::assertSame($this->bothRemovals(), $this->files->removed);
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
        self::assertSame('The disc menu failed.', $this->sessions->finished['state']->error ?? null);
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
        int $replacedFileWindowNanoseconds = DiscMenuSessionRun::REPLACED_FILE_WINDOW_NANOSECONDS,
        int $directoryLimitBytes = DiscMenuSessionRun::DIRECTORY_LIMIT_BYTES,
        int $threadCeiling = DiscMenuSessionRun::THREAD_CEILING,
    ): DiscMenuExecutor {
        $this->ownerScope = $scope ?? LibraryReadScope::restricted([$this->libraryId]);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturnCallback(
            fn (Uuid $userId): LibraryReadScope => $userId->equals($this->claim->ownerId) ? $this->ownerScope : LibraryReadScope::none(),
        );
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
            $replacedFileWindowNanoseconds,
            DiscMenuSessionRun::REPLACED_FILE_CEILING,
            $directoryLimitBytes,
            $threadCeiling,
        );
    }

    /** @return list<string> the names of the session's files that match the pattern, sorted */
    private function sessionFiles(string $pattern): array
    {
        $names = array_map(basename(...), glob($this->files->directory($this->claim->sessionId) . '/' . $pattern, GLOB_BRACE) ?: []);
        sort($names);

        return $names;
    }

    /** The revision of the newest published overlay, or null. */
    private static function lastOverlayRevision(InMemoryDiscMenuSessionStore $store): ?int
    {
        return $store->published === [] ? null : end($store->published)['state']->overlay?->revision;
    }

    /** The run logs one warning, which holds the runtime's error output, and nothing above it. */
    private static function assertOneWarningHoldsTheRuntimeErrorOutput(BufferingLogger $logger): void
    {
        $logs = $logger->cleanLogs();
        $louder = array_filter($logs, static fn (array $log): bool => !in_array($log[0], ['warning', 'debug'], true));
        self::assertSame([], $louder);
        $warnings = self::contexts($logs, 'warning');
        self::assertCount(1, $warnings);
        self::assertStringContainsString(rtrim(self::JAVA_ERROR), $warnings[0]['runtimeErrors'] ?? '');
    }

    /**
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $logs
     *
     * @return list<array<string, mixed>> the context of each log at the level
     */
    private static function contexts(array $logs, string $level): array
    {
        return array_filter($logs, static fn (array $log): bool => $log[0] === $level)
            |> (static fn (array $matching): array => array_map(static fn (array $log): array => $log[2], $matching))
            |> array_values(...);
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
            $this->directory . '/library',
            'Film/' . DiscMenuRuntimeProcessTest::BACKUP,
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

    /**
     * Menu presentations numbered from first to last, each after the capture of its own cell,
     * which its encode consumes.
     *
     * @return list<array<string, mixed>>
     */
    private static function presentations(int $first, int $last): array
    {
        $steps = [];
        foreach (range($first, $last) as $sequence) {
            $steps[] = ['send' => ['type' => 'cell', 'cell' => $sequence], 'payload' => 'cell-' . $sequence];
            $steps[] = [
                'send' => ['type' => 'presentation', 'sequence' => $sequence, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [$sequence]],
            ];
        }

        return $steps;
    }

    /**
     * Blu-ray still presentations, each on its own cell, timed when $seconds is set.
     *
     * @return list<array<string, mixed>>
     */
    private static function stills(int $first, int $last, ?float $seconds): array
    {
        $steps = [];
        foreach (range($first, $last) as $sequence) {
            $steps[] = ['send' => ['type' => 'cell', 'cell' => $sequence], 'payload' => 'cell-' . $sequence];
            $steps[] = [
                'send' => ['type' => 'presentation', 'sequence' => $sequence, 'mode' => 'still', 'domain' => 'menu', 'width' => 1920, 'height' => 1080, 'aspect' => '16:9', 'container' => 'mpegts', 'stillSeconds' => $seconds, 'cells' => [$sequence]],
            ];
        }

        return $steps;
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
