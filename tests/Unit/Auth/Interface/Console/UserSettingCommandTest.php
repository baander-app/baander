<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Interface\Console;

use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Tests\Fixtures\Shared\CollectedAdministratorActions;
use App\Auth\Application\Service\AdminUserSettings;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Interface\Console\UserSettingCommand;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\SystemSettingStoreInterface;
use App\Shared\Application\Service\SettingDefinitionRegistry;
use App\Shared\Application\Service\SettingValueParser;
use App\Shared\Application\Service\SystemSettings;
use App\Shared\Application\Settings\SharedSettingDefinitions;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\CommandHandler\ResetUserSettingHandler;
use App\UserPreference\Application\CommandHandler\SetUserSettingHandler;
use App\UserPreference\Application\Port\UserSettingStoreInterface;
use App\UserPreference\Application\Service\UserSettingsReader;
use App\UserPreference\Application\Settings\AccountPreferenceDefinitions;
use App\UserPreference\Application\Settings\LanguageSettingDefinitions;
use App\UserPreference\Infrastructure\UserSettingsContract;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class UserSettingCommandTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $system = [];
    /** @var array<string, array<string, mixed>> */
    private array $stored = [];
    private User $alice;
    private TestHandler $logs;
    private CollectedAdministratorActions $actions;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->alice = User::register(new Email('alice@baander.app'), 'hash', 'Alice');
        $registry = new SettingDefinitionRegistry([new SharedSettingDefinitions(), new LanguageSettingDefinitions(), new AccountPreferenceDefinitions()]);
        $userStore = $this->userStore();
        $reader = new UserSettingsReader($registry, $userStore, new SystemSettings($registry, $this->systemStore()));
        $contract = new UserSettingsContract(
            $reader,
            new SetUserSettingHandler($reader, new SettingValueParser(), $userStore, new PassThroughTransaction(), []),
            new ResetUserSettingHandler($reader, $userStore, new PassThroughTransaction(), []),
        );
        $this->logs = new TestHandler();
        $this->actions = new CollectedAdministratorActions();

        $this->tester = new CommandTester(new UserSettingCommand(
            new AdminUserSettings(new UserLookup($this->users()), $contract, $this->actions, new PassThroughTransaction(), new Logger('auth', [$this->logs])),
        ));
    }

    public function testFeatureManagedPreferencesAreUnavailableToTheGenericCommand(): void
    {
        foreach ((new AccountPreferenceDefinitions())->definitions() as $definition) {
            foreach (['get', 'set', 'reset'] as $action) {
                $arguments = ['action' => $action, 'identifier' => 'alice@baander.app', 'key' => $definition->key];
                if ($action === 'set') {
                    $arguments['value'] = 'dark';
                }
                $this->assertSame(Command::FAILURE, $this->tester->execute($arguments));
                $this->assertStringContainsString('Unknown setting', $this->tester->getDisplay());
            }
        }
        $this->assertSame([], $this->stored);
        $this->assertSame([], $this->logs->getRecords());
    }

    public function testSetStoresTheLanguageAndLogsAndRecordsTheChangeAsMadeByTheCli(): void
    {
        $exitCode = $this->tester->execute(['action' => 'set', 'identifier' => 'alice@baander.app', 'key' => 'language', 'value' => 'da']);

        $this->assertSame(Command::SUCCESS, $exitCode, $this->tester->getDisplay());
        $this->assertSame('da', $this->stored[$this->aliceId()]['language']);
        $this->assertCount(1, $this->logs->getRecords());
        $this->assertSame([
            'actor_id' => 'cli',
            'target_id' => $this->aliceId(),
            'key' => 'language',
            'old_value' => null,
            'new_value' => 'da',
        ], $this->logs->getRecords()[0]->context);
        $this->assertSame(
            [[AdministratorAction::UserSettingChanged, 'cli', $this->aliceId(), null, ['key' => 'language', 'oldValue' => null, 'newValue' => 'da']]],
            $this->actions->records,
        );
    }

    public function testTheUserCanBeNamedByPublicId(): void
    {
        $exitCode = $this->tester->execute(['action' => 'set', 'identifier' => $this->alice->getPublicId()->toString(), 'key' => 'language', 'value' => 'th']);

        $this->assertSame(Command::SUCCESS, $exitCode, $this->tester->getDisplay());
        $this->assertSame('th', $this->stored[$this->aliceId()]['language']);
    }

    public function testAnUnknownUserFails(): void
    {
        $exitCode = $this->tester->execute(['action' => 'set', 'identifier' => 'nobody@baander.app', 'key' => 'language', 'value' => 'da']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('User "nobody@baander.app" not found.', $this->display());
        $this->assertSame([], $this->stored);
        $this->assertSame([], $this->logs->getRecords());
    }

    public function testAnInvalidValueFailsWithTheViolationAndStoresNothing(): void
    {
        $exitCode = $this->tester->execute(['action' => 'set', 'identifier' => 'alice@baander.app', 'key' => 'language', 'value' => 'de']);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertStringContainsString('language: Must be one of: en, da, th.', $this->display());
        $this->assertSame([], $this->stored);
        $this->assertSame([], $this->logs->getRecords());
    }

    public function testAnUnknownKeyFails(): void
    {
        $exitCode = $this->tester->execute(['action' => 'set', 'identifier' => 'alice@baander.app', 'key' => 'nope.key', 'value' => 'da']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Unknown setting "nope.key".', $this->display());
    }

    public function testSetWithoutAValueFails(): void
    {
        $exitCode = $this->tester->execute(['action' => 'set', 'identifier' => 'alice@baander.app', 'key' => 'language']);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertSame([], $this->stored);
    }

    public function testAnUnknownActionFails(): void
    {
        $exitCode = $this->tester->execute(['action' => 'remove', 'identifier' => 'alice@baander.app', 'key' => 'language']);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertStringContainsString('get, set or reset', $this->display());
    }

    public function testResetWithoutAKeyIsInvalid(): void
    {
        $exitCode = $this->tester->execute(['action' => 'reset', 'identifier' => 'alice@baander.app']);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertStringContainsString('Reset needs a setting key.', $this->display());
    }

    public function testJsonPrintsTheSettingsAsTheApiReturnsThem(): void
    {
        $this->stored[$this->aliceId()]['language'] = 'th';

        $this->assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'get', 'identifier' => 'alice@baander.app', '--json' => true]));
        $listed = $this->json();
        $languages = array_values(array_filter($listed, static fn (array $setting): bool => $setting['key'] === 'language'));
        $this->assertCount(1, $languages);
        $this->assertSame('th', $languages[0]['value']);
        $this->assertSame('user', $languages[0]['source']);

        $this->assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'get', 'identifier' => 'alice@baander.app', 'key' => 'language', '--json' => true]));
        $this->assertSame($languages[0], $this->json());

        $this->assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'set', 'identifier' => 'alice@baander.app', 'key' => 'language', 'value' => 'da', '--json' => true]));
        $set = $this->json();
        $this->assertSame(['language', 'da', 'da', 'user'], [$set['key'], $set['value'], $set['storedValue'], $set['source']]);

        $this->assertSame(Command::SUCCESS, $this->tester->execute(['action' => 'reset', 'identifier' => 'alice@baander.app', 'key' => 'language', '--json' => true]));
        $reset = $this->json();
        $this->assertSame(['language', null], [$reset['key'], $reset['storedValue']]);
    }

    public function testGetMarksAStoredValueThatIsNoLongerAllowedAsInvalid(): void
    {
        $this->system['i18n.default_language'] = 'da';
        $this->stored[$this->aliceId()]['language'] = 'de';

        $exitCode = $this->tester->execute(['action' => 'get', 'identifier' => 'alice@baander.app', 'key' => 'language']);

        $display = $this->display();
        $this->assertSame(Command::SUCCESS, $exitCode, $display);
        $this->assertStringContainsString('"de" (invalid)', $display);
        $this->assertMatchesRegularExpression('/Value\s+"da"/', $display);
        $this->assertMatchesRegularExpression('/Source\s+server_default/', $display);
    }

    public function testGetPrintsAStoredStringLiterallyWithoutTerminalControls(): void
    {
        // The JSON form escapes ESC but leaves C1 controls such as U+009D as raw bytes.
        $this->stored[$this->aliceId()]['language'] = "<href=https://baander.app>x</>\u{9d}0;owned\u{9c}";

        $exitCode = $this->tester->execute(['action' => 'get', 'identifier' => 'alice@baander.app', 'key' => 'language'], ['decorated' => true]);

        $display = $this->tester->getDisplay();
        $this->assertSame(Command::SUCCESS, $exitCode, $display);
        $this->assertStringContainsString('"<href=https://baander.app>x</>0;owned" (invalid)', $display);
        $this->assertStringNotContainsString("\033]", $display, 'An OSC sequence reached the terminal.');
        $this->assertStringNotContainsString("\u{9d}", $display);
    }

    public function testGetWithoutAKeyListsEverySetting(): void
    {
        $this->stored[$this->aliceId()]['language'] = 'th';

        $exitCode = $this->tester->execute(['action' => 'get', 'identifier' => 'alice@baander.app']);

        $display = $this->display();
        $this->assertSame(Command::SUCCESS, $exitCode, $display);
        $this->assertMatchesRegularExpression('/language\s+"th"\s+user\s+"th"/', $display);
    }

    public function testResetRemovesTheChoiceAndLogsTheOldValue(): void
    {
        $this->stored[$this->aliceId()]['language'] = 'th';

        $exitCode = $this->tester->execute(['action' => 'reset', 'identifier' => 'alice@baander.app', 'key' => 'language']);

        $this->assertSame(Command::SUCCESS, $exitCode, $this->tester->getDisplay());
        $this->assertArrayNotHasKey('language', $this->stored[$this->aliceId()] ?? []);
        $this->assertCount(1, $this->logs->getRecords());
        $this->assertSame('cli', $this->logs->getRecords()[0]->context['actor_id']);
        $this->assertSame('th', $this->logs->getRecords()[0]->context['old_value']);
        $this->assertNull($this->logs->getRecords()[0]->context['new_value']);
    }

    private function aliceId(): string
    {
        return $this->alice->getId()->toString();
    }

    /** @return array<array-key, mixed> */
    private function json(): array
    {
        $decoded = json_decode($this->tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function display(): string
    {
        return preg_replace('/\s+/', ' ', $this->tester->getDisplay()) ?? '';
    }

    private function users(): UserRepositoryInterface
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByPublicId')->willReturnCallback(fn (PublicId $id): ?User => $id->equals($this->alice->getPublicId()) ? $this->alice : null);
        $users->method('findByEmail')->willReturnCallback(
            fn (Email $email): ?User => $email->toString() === 'alice@baander.app' ? $this->alice : null,
        );
        $users->method('findByUuid')->willReturnCallback(
            fn (Uuid $id): ?User => $id->toString() === $this->aliceId() ? $this->alice : null,
        );

        return $users;
    }

    private function systemStore(): SystemSettingStoreInterface
    {
        $rows = &$this->system;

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

    private function userStore(): UserSettingStoreInterface
    {
        $rows = &$this->stored;

        return new class ($rows) implements UserSettingStoreInterface {
            /** @param array<string, array<string, mixed>> $rows */
            public function __construct(private array &$rows)
            {
            }

            public function findAll(Uuid $userId): array
            {
                return $this->rows[$userId->toString()] ?? [];
            }

            public function find(Uuid $userId, string $key): mixed
            {
                return $this->rows[$userId->toString()][$key] ?? null;
            }

            public function save(Uuid $userId, string $key, bool|int|string $value): void
            {
                $this->rows[$userId->toString()][$key] = $value;
            }

            public function delete(Uuid $userId, string $key): void
            {
                unset($this->rows[$userId->toString()][$key]);
            }
        };
    }
}
