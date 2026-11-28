<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Console;

use App\Catalog\Application\Command\Intro\RequestSeasonIntroCommand;
use App\Catalog\Application\Command\Intro\SetEpisodeIntroCommand;
use App\Catalog\Application\Query\Intro\ReadIntroSettingsQuery;
use App\Catalog\Interface\Console\EpisodeIntroSetCommand;
use App\Catalog\Interface\Console\LibraryIntroCommand;
use App\Catalog\Interface\Console\SeasonIntroAnalyzeCommand;
use App\Catalog\Interface\Controller\IntroAdministrationController;
use App\Shared\Interface\Console\AdminCommandSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use ReflectionClass;

final class IntroCommandsTest extends TestCase
{
    public function testCliAndHttpReturnTheSameSettingsPayload(): void
    {
        $payload = ['enabled' => false, 'seasons' => []];
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            ReadIntroSettingsQuery::class => [static fn () => $payload],
        ]))]);
        $tester = new CommandTester(new LibraryIntroCommand(new AdminCommandSupport($bus)));
        self::assertSame(Command::SUCCESS, $tester->execute(['library' => 'television', '--json' => true]));
        $http = (new IntroAdministrationController($bus))->settings('television');
        self::assertSame(json_decode($http->getContent(), true)['data'], json_decode($tester->getDisplay(), true));
    }

    public function testInvalidToggleFailsWithoutDispatch(): void
    {
        $tester = new CommandTester(new LibraryIntroCommand(new AdminCommandSupport(new MessageBus())));
        self::assertSame(Command::INVALID, $tester->execute(['library' => 'television', '--enabled' => 'yes'], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getDisplay());
    }

    public function testCorrectionDispatchesTheEpisodeAndPlacementPublicIdsTogether(): void
    {
        $episode = str_repeat('e', 21);
        $placement = str_repeat('p', 21);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SetEpisodeIntroCommand::class => [static function (SetEpisodeIntroCommand $command) use ($episode, $placement): array {
                self::assertSame($episode, $command->episodeId);
                self::assertSame($placement, $command->placementId);
                self::assertTrue($command->noIntro);

                return ['episodeId' => $episode, 'placementId' => $placement, 'noIntro' => true];
            }],
        ]))]);
        $tester = new CommandTester(new EpisodeIntroSetCommand(new AdminCommandSupport($bus)));
        self::assertSame(Command::SUCCESS, $tester->execute([
            'library' => 'television',
            'season' => str_repeat('s', 21),
            'episode' => $episode,
            'placement' => $placement,
            '--no-intro' => true,
            '--json' => true,
        ]));
        self::assertSame(['episodeId' => $episode, 'placementId' => $placement, 'noIntro' => true], json_decode($tester->getDisplay(), true));
    }

    public function testInvalidSecondsFailWithoutDispatch(): void
    {
        $tester = new CommandTester(new EpisodeIntroSetCommand(new AdminCommandSupport(new MessageBus())));
        self::assertSame(Command::INVALID, $tester->execute([
            'library' => 'television',
            'season' => 'season',
            'episode' => 'episode',
            'placement' => 'placement',
            '--start' => 'NaN',
            '--end' => '50',
        ], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getDisplay());
    }

    public function testQueuedAnalysisDispatchesTheQueueMode(): void
    {
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            RequestSeasonIntroCommand::class => [static function (RequestSeasonIntroCommand $command): array {
                self::assertFalse($command->inline);
                return ['queued' => true];
            }],
        ]))]);
        $tester = new CommandTester(new SeasonIntroAnalyzeCommand(new AdminCommandSupport($bus)));
        self::assertSame(Command::SUCCESS, $tester->execute(['library' => 'television', 'season' => 'season', '--queue' => true, '--json' => true]));
        self::assertSame(['queued' => true], json_decode($tester->getDisplay(), true));
    }

    public function testAnalysisDefaultsToInlineAndIncludesItsJobId(): void
    {
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            RequestSeasonIntroCommand::class => [static function (RequestSeasonIntroCommand $command): array {
                self::assertTrue($command->inline);

                return ['queued' => false, 'jobId' => 'job-id'];
            }],
        ]))]);
        $tester = new CommandTester(new SeasonIntroAnalyzeCommand(new AdminCommandSupport($bus)));
        self::assertSame(Command::SUCCESS, $tester->execute([
            'library' => 'television',
            'season' => 'season',
            '--json' => true,
        ]));
        self::assertSame(['queued' => false, 'jobId' => 'job-id'], json_decode($tester->getDisplay(), true));
    }

    public function testEveryIntroRouteRequiresAdministratorAuthority(): void
    {
        $attribute = new ReflectionClass(IntroAdministrationController::class)->getAttributes(IsGranted::class)[0]->newInstance();
        self::assertSame('ROLE_ADMIN', $attribute->attribute);
    }
}
