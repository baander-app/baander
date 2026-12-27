<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use Baander\Deployment\Preset;
use Baander\Deployment\Presets\MediaFoldersRefused;
use Baander\Deployment\Presets\StateStore;
use Baander\Deployment\Turnkey\ConfigurationFile;
use Baander\Deployment\Turnkey\Controller;
use Baander\Images\Inventory\Collector;
use PHPUnit\Framework\TestCase;
use Swoole\Process;
use Swoole\Timer;

/** The one-command installation's controller, over a preset that only records what it was asked for. */
final class TurnkeyControllerTest extends TestCase
{
    private const array FOLDERS = ['films' => '/mnt/films', 'music' => '/srv/music'];

    private string $directory;

    /** @var list<string> */
    private array $actions = [];

    /** @var list<string> */
    private array $output = [];

    /** @var \Closure(int): array<string,mixed> answers the look with this number, from 1 */
    private \Closure $look;

    /** @var array<string,mixed> */
    private array $status = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-controller-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        Collector::remove($this->directory);
    }

    /**
     * @param \Closure(int): array<string,mixed> $start answers the start with this number, from 1
     * @param array<string,string> $environment
     */
    private function controller(\Closure $start, float $seconds = 0.02, array $environment = []): Controller
    {
        return new Controller(
            dirname(__DIR__, 3),
            $this->directory,
            [
                ConfigurationFile::APPLICATION_IMAGE => 'registry.baander.app/baander:qualification',
                ConfigurationFile::WORKER_IMAGE => 'registry.baander.app/baander-worker:qualification',
                ConfigurationFile::OPERATOR_IMAGE => 'registry.baander.app/baander-operator:qualification',
                ConfigurationFile::POSTGRES_IMAGE => 'registry.baander.app/baander-postgres:qualification',
                ConfigurationFile::MEDIA_FOLDERS => 'films=/mnt/films:music=/srv/music',
                ...$environment,
            ],
            function (string $line): void {
                $this->output[] = $line;
            },
            function (string $action, ?string $configuration, bool $workersRemoved, bool $forReturnedFolders) use ($start): array {
                $action = $forReturnedFolders ? $action . ' again' : $action;
                $this->actions[] = $action;
                $starts = array_filter($this->actions, static fn(string $made): bool => str_starts_with($made, 'start'));
                $looks = array_keys($this->actions, Preset::LOOK, true);

                return match ($action) {
                    'start', 'start again' => $start(count($starts)),
                    Preset::LOOK => ($this->look)(count($looks)),
                    'status' => $this->status,
                    default => ['phase' => $action],
                };
            },
            $seconds,
        );
    }

    /** Sends this process the signal that `docker stop` sends, once the controller waits. */
    private static function signalSoon(): void
    {
        Timer::after(20, static fn() => Process::kill((int) getmypid(), 15));
    }

    private function saveDeployment(): void
    {
        new StateStore($this->directory)->save(['version' => 1]);
    }

    public function testAServerThatRunsWithoutAFolderStartsOnceMoreWhenTheFolderIsBack(): void
    {
        $films = '/mnt/films is empty.';
        $this->look = static fn(int $look): array => match ($look) {
            1 => ['returned' => [], 'mediaFoldersLeftOut' => ['films' => $films]],
            2 => throw new \RuntimeException('Docker is being restarted.'),
            3 => ['returned' => [], 'mediaFoldersLeftOut' => ['films' => '/mnt/films cannot be read.']],
            default => ['returned' => ['films'], 'mediaFoldersLeftOut' => []],
        };
        $controller = $this->controller(static function (int $start) use ($films): array {
            if ($start === 1) {
                return ['phase' => 'running', 'mediaFoldersLeftOut' => ['films' => $films]];
            }
            self::signalSoon();

            return ['phase' => 'running'];
        });

        self::assertSame(0, $controller->serve());
        self::assertSame(['pull', 'start', Preset::LOOK, Preset::LOOK, Preset::LOOK, Preset::LOOK, 'start again', 'stop'], $this->actions);
        self::assertSame(
            "Bånder runs without these media folders for now, and their libraries keep their titles:\n- /mnt/films is empty.\n"
            . "  If you no longer want this folder, remove films=/mnt/films from BAANDER_MEDIA_FOLDERS in the file .env, then run docker compose up -d beside it.\n"
            . 'Bånder looks for them every 0 seconds and starts again once one can be read.',
            $this->output[1],
        );
        self::assertStringContainsString('/mnt/films cannot be read.', $this->output[2]);
        self::assertCount(5, $this->output, 'Two reports of a start, one of the stop, and each reason once.');
    }

    public function testAServerWithAllItsFoldersIsLeftAlone(): void
    {
        $this->look = static fn(): never => throw new \LogicException('There is nothing to look for.');
        $controller = $this->controller(static function (): array {
            Timer::after(200, static fn() => Process::kill((int) getmypid(), 15));

            return ['phase' => 'running', 'mediaFolderWarnings' => ['music' => '/srv/music holds private keys.']];
        });

        self::assertSame(0, $controller->serve());
        self::assertSame(['pull', 'start', 'stop'], $this->actions);
        self::assertSame("Bånder reads these media folders, but look at what they hold:\n- /srv/music holds private keys.", $this->output[1]);
    }

    /** Exiting would have Docker restart the controller, and that restarts the server. */
    public function testASecondStartThatFailsBeforeTheStopLeavesTheServerAlone(): void
    {
        $this->look = static fn(): array => ['returned' => ['films'], 'mediaFoldersLeftOut' => []];
        $this->status = ['phase' => 'running', 'workersRunning' => true];
        $controller = $this->controller(static function (int $start): array {
            if ($start === 1) {
                return ['phase' => 'running', 'mediaFoldersLeftOut' => ['films' => '/mnt/films is empty.']];
            }
            if ($start === 2) {
                throw new \RuntimeException('The daemon holds no such image.');
            }
            if ($start === 3) {
                throw new MediaFoldersRefused(['films' => '/mnt/films leads to another folder.']);
            }
            self::signalSoon();

            return ['phase' => 'running'];
        });

        self::assertSame(0, $controller->serve());
        self::assertSame(['start', 'start again', 'start again', 'start again'], array_filter($this->actions, static fn(string $action): bool => str_starts_with($action, 'start')) |> array_values(...));
        self::assertSame('stop', $this->actions[array_key_last($this->actions)]);
        self::assertStringContainsString('/mnt/films leads to another folder.', implode("\n", $this->output));
    }

    public function testASecondStartThatFailsAfterTheStopEndsTheController(): void
    {
        $this->look = static fn(): array => ['returned' => ['films'], 'mediaFoldersLeftOut' => []];
        $this->status = ['phase' => 'starting', 'workersRunning' => false];
        $controller = $this->controller(static fn(int $start): array => $start === 1
            ? ['phase' => 'running', 'mediaFoldersLeftOut' => ['films' => '/mnt/films is empty.']]
            : throw new \RuntimeException('The database did not start.'));

        $this->expectExceptionObject(new \RuntimeException('The database did not start.'));
        $controller->serve();
    }

    public function testTheServerStartsByItselfOnceItsNewDriveIsThere(): void
    {
        $empty = static fn(string $problem): MediaFoldersRefused => new MediaFoldersRefused(['films' => $problem]);
        $controller = $this->controller(static function (int $attempt) use ($empty): array {
            if ($attempt <= 2) {
                throw $empty('/mnt/films is empty.');
            }
            if ($attempt === 3) {
                throw $empty('/mnt/films cannot be read.');
            }
            self::signalSoon();

            return ['phase' => 'running'];
        });

        self::assertSame(0, $controller->serve());
        self::assertSame(['pull', 'start', 'start', 'start', 'start', 'stop'], $this->actions, 'Only the first try downloads the images.');
        self::assertCount(4, $this->output, 'A reason is told once.');
        self::assertSame(
            "Bånder did not start, because of its media folders:\n- /mnt/films is empty.\n"
            . "  If you no longer want this folder, remove films=/mnt/films from BAANDER_MEDIA_FOLDERS in the file .env, then run docker compose up -d beside it.\n"
            . 'Bånder tries again every 0 seconds.',
            $this->output[0],
        );
        self::assertStringContainsString('/mnt/films cannot be read.', $this->output[1]);
        self::assertStringContainsString('running', $this->output[2]);
    }

    public function testAConfigurationFileOfItsOwnIsTheOneToChange(): void
    {
        $configuration = $this->directory . '/own.json';
        file_put_contents($configuration, json_encode([...PresetDeploymentTest::configuration(), 'mediaFolders' => self::FOLDERS], JSON_THROW_ON_ERROR));
        $controller = $this->controller(static function (): array {
            self::signalSoon();

            throw new MediaFoldersRefused(['films' => '/mnt/films is empty.']);
        }, 30, [ConfigurationFile::CONFIG_FILE => $configuration]);

        self::assertSame(0, $controller->serve());
        self::assertStringContainsString('remove "films" from mediaFolders in the configuration.', $this->output[0]);
        self::assertStringEndsWith('Bånder tries again every 30 seconds.', $this->output[0]);
    }

    public function testStoppingTheControllerWhileItWaitsStopsWhatStillRuns(): void
    {
        foreach ([false, true] as $saved) {
            $this->actions = [];
            if ($saved) {
                $this->saveDeployment();
            }
            $controller = $this->controller(static function (): array {
                self::signalSoon();

                throw new MediaFoldersRefused(['films' => '/mnt/films is empty.']);
            }, 30);

            self::assertSame(0, $controller->serve());
            self::assertSame(['pull', 'start', ...($saved ? ['stop'] : [])], $this->actions);
        }
    }

    public function testAnyOtherFailureStillEndsTheController(): void
    {
        $controller = $this->controller(static fn(): never => throw new \RuntimeException('The database volume is gone.'));
        $this->expectExceptionObject(new \RuntimeException('The database volume is gone.'));
        $controller->serve();
    }

    public function testTheFoldersReachThePresetsConfiguration(): void
    {
        $controller = $this->controller(static fn(): array => []);
        $controller->start();
        self::assertSame(self::FOLDERS, $controller->configure()->mediaFolders);
        self::assertSame(self::FOLDERS, json_decode((string) file_get_contents($this->directory . '/preset.json'), true, flags: JSON_THROW_ON_ERROR)['mediaFolders']);
    }
}
