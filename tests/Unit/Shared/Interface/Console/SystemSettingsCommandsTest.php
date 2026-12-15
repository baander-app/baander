<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\Console;

use App\Shared\Application\Command\ResetSystemSettingCommand;
use App\Shared\Application\Command\UpdateSystemSettingsCommand;
use App\Shared\Application\CommandHandler\ResetSystemSettingHandler;
use App\Shared\Application\CommandHandler\UpdateSystemSettingsHandler;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Application\Service\SettingValueParser;
use App\Shared\Application\Service\SystemSettings;
use App\Shared\Application\Settings\SharedSettingDefinitions;
use App\Shared\Interface\Console\SettingsGetCommand;
use App\Shared\Interface\Console\SettingsListCommand;
use App\Shared\Interface\Console\SettingsResetCommand;
use App\Shared\Interface\Console\SettingsSetCommand;
use App\Shared\Interface\Resource\SystemSettingResource;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

final class SystemSettingsCommandsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $rows = [];
    private SystemSettings $settings;
    private MessageBus $bus;

    protected function setUp(): void
    {
        $store = $this->store();
        $this->settings = new SystemSettings(
            new SettingDefinitionRegistry([new TranscodeSettingDefinitions(), new SharedSettingDefinitions()]),
            $store,
        );
        $this->bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            UpdateSystemSettingsCommand::class => [new UpdateSystemSettingsHandler($this->settings, new SettingValueParser(), $store)],
            ResetSystemSettingCommand::class => [new ResetSystemSettingHandler($this->settings, $store)],
        ]))]);
    }

    public function testSetStoresTheParsedValue(): void
    {
        $tester = new CommandTester(new SettingsSetCommand($this->bus, $this->settings));

        $exitCode = $tester->execute(['key' => 'transcode.max_bitrate', 'value' => '192']);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(192, $this->rows['transcode.max_bitrate']);
    }

    public function testSetRejectsAnInvalidValueWithTheViolation(): void
    {
        $tester = new CommandTester(new SettingsSetCommand($this->bus, $this->settings));

        $exitCode = $tester->execute(['key' => 'transcode.max_bitrate', 'value' => 'abc']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('transcode.max_bitrate: Must be one of: 128, 192, 256, 320.', $tester->getDisplay());
        $this->assertArrayNotHasKey('transcode.max_bitrate', $this->rows);
    }

    public function testSetStoresTheAacImplementationAndGetReadsItBack(): void
    {
        $set = new CommandTester(new SettingsSetCommand($this->bus, $this->settings));
        $this->assertSame(Command::SUCCESS, $set->execute(['key' => 'transcode.aac_implementation', 'value' => 'fdk_aac']));
        $this->assertSame('fdk_aac', $this->rows['transcode.aac_implementation']);

        $get = new CommandTester(new SettingsGetCommand($this->settings));
        $this->assertSame(Command::SUCCESS, $get->execute(['key' => 'transcode.aac_implementation']));
        $this->assertMatchesRegularExpression('/Value\s+"fdk_aac"/', $get->getDisplay());
    }

    public function testGetPrintsAStoredStringLiterallyWithoutTerminalControls(): void
    {
        // The JSON form escapes ESC but leaves C1 controls such as U+009D as raw bytes.
        $this->rows['transcode.aac_implementation'] = "<href=https://baander.app>x</>\u{9d}0;owned\u{9c}";

        $get = new CommandTester(new SettingsGetCommand($this->settings));
        $this->assertSame(Command::SUCCESS, $get->execute(['key' => 'transcode.aac_implementation'], ['decorated' => true]));

        $display = $get->getDisplay();
        $this->assertStringContainsString('"<href=https://baander.app>x</>0;owned" (invalid)', $display);
        $this->assertStringNotContainsString("\033]", $display, 'An OSC sequence reached the terminal.');
        $this->assertStringNotContainsString("\u{9d}", $display);
    }

    public function testSetRejectsAnUnknownAacImplementation(): void
    {
        $tester = new CommandTester(new SettingsSetCommand($this->bus, $this->settings));

        $exitCode = $tester->execute(['key' => 'transcode.aac_implementation', 'value' => 'xhe']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('transcode.aac_implementation: Must be one of: bac, fdk_aac, ffmpeg.', $tester->getDisplay());
        $this->assertArrayNotHasKey('transcode.aac_implementation', $this->rows);
    }

    public function testSetRejectsTheAacImplementationValueFromBeforeTheRename(): void
    {
        $tester = new CommandTester(new SettingsSetCommand($this->bus, $this->settings));

        $this->assertSame(Command::FAILURE, $tester->execute(['key' => 'transcode.aac_implementation', 'value' => 'baac']));
        $this->assertStringContainsString('transcode.aac_implementation: Must be one of: bac, fdk_aac, ffmpeg.', $tester->getDisplay());
        $this->assertArrayNotHasKey('transcode.aac_implementation', $this->rows);
    }

    public function testSetRejectsAnUnknownKey(): void
    {
        $tester = new CommandTester(new SettingsSetCommand($this->bus, $this->settings));

        $this->assertSame(Command::FAILURE, $tester->execute(['key' => 'nope.key', 'value' => 'true']));
        $this->assertStringContainsString('nope.key: Unknown setting.', $tester->getDisplay());
    }

    public function testListShowsKeyValueDefaultAndEnforcement(): void
    {
        $this->rows['transcode.enabled'] = true;
        $tester = new CommandTester(new SettingsListCommand($this->settings));

        $tester->execute([]);

        $this->assertMatchesRegularExpression('/transcode\.enabled\s+true\s+false\s+true\s+yes/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/transcode\.max_bitrate\s+320\s+320\s+\(default\)/', $tester->getDisplay());
    }

    public function testGetMarksAStoredValueThatIsNoLongerAllowed(): void
    {
        $this->rows['i18n.default_language'] = 'xx';
        $tester = new CommandTester(new SettingsGetCommand($this->settings));

        $this->assertSame(Command::SUCCESS, $tester->execute(['key' => 'i18n.default_language']));
        $this->assertStringContainsString('"xx" (invalid)', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/Value\s+"en"/', $tester->getDisplay());
    }

    public function testResetRemovesTheStoredValue(): void
    {
        $this->rows['transcode.max_bitrate'] = 128;
        $tester = new CommandTester(new SettingsResetCommand($this->bus, $this->settings));

        $this->assertSame(Command::SUCCESS, $tester->execute(['key' => 'transcode.max_bitrate']));
        $this->assertArrayNotHasKey('transcode.max_bitrate', $this->rows);
        $this->assertStringContainsString('follows its default again: 320', $tester->getDisplay());
    }

    public function testResetOfAnUnknownKeyFails(): void
    {
        $tester = new CommandTester(new SettingsResetCommand($this->bus, $this->settings));

        $this->assertSame(Command::FAILURE, $tester->execute(['key' => 'nope.key']));
    }

    public function testSetJsonPrintsTheSettingsTheApiReturns(): void
    {
        $tester = new CommandTester(new SettingsSetCommand($this->bus, $this->settings));

        $this->assertSame(Command::SUCCESS, $tester->execute(['key' => 'transcode.max_bitrate', 'value' => '192', '--json' => true]));
        $this->assertSame(
            SystemSettingResource::collection($this->settings->entries()),
            json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testSetJsonKeepsViolationsOffStdout(): void
    {
        $tester = new CommandTester(new SettingsSetCommand($this->bus, $this->settings));

        $this->assertSame(Command::FAILURE, $tester->execute(['key' => 'transcode.max_bitrate', 'value' => 'abc', '--json' => true], ['capture_stderr_separately' => true]));
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringContainsString('transcode.max_bitrate', $tester->getErrorOutput());
    }

    public function testResetJsonPrintsTheSettingTheApiReturns(): void
    {
        $this->rows['transcode.max_bitrate'] = 128;
        $tester = new CommandTester(new SettingsResetCommand($this->bus, $this->settings));

        $this->assertSame(Command::SUCCESS, $tester->execute(['key' => 'transcode.max_bitrate', '--json' => true]));
        $this->assertSame(
            SystemSettingResource::from($this->settings->entry('transcode.max_bitrate')),
            json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testResetJsonKeepsFailuresOffStdout(): void
    {
        $tester = new CommandTester(new SettingsResetCommand($this->bus, $this->settings));

        $this->assertSame(Command::FAILURE, $tester->execute(['key' => 'nope.key', '--json' => true], ['capture_stderr_separately' => true]));
        $this->assertSame('', $tester->getDisplay());
    }

    private function store(): SystemSettingStoreInterface
    {
        $rows = &$this->rows;

        return new class ($rows) implements SystemSettingStoreInterface {
            /** @param array<string, mixed> $rows */
            public function __construct(private array &$rows)
            {
            }

            public function all(): array
            {
                return $this->rows;
            }

            public function find(string $key): mixed
            {
                return $this->rows[$key] ?? null;
            }

            public function save(array $values): void
            {
                $this->rows = [...$this->rows, ...$values];
            }

            public function delete(string $key): void
            {
                unset($this->rows[$key]);
            }
        };
    }
}
