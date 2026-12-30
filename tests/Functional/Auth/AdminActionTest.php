<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Domain\Model\User;
use App\Shared\Application\Actor;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\AdministratorActionsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\ReadsAdministratorActions;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AdminActionTest extends TestCase
{
    use ReadsAdministratorActions;

    private const string PATH = '/api/admin/actions';

    public function testASuperAdminReadsTheActionsNewestFirstAndTheConsolePrintsTheSame(): void
    {
        $superAdmin = $this->createSuperAdminUser();
        $member = $this->createTestUser(name: 'Mette');
        $deleted = $this->createSuperAdminUser();
        $party = new PublicId();
        $this->record(AdministratorAction::RateLimitersCleared, Actor::CLI, details: ['limiters' => ['login'], 'failed' => []]);
        $this->record(AdministratorAction::PartyEnded, $deleted->getId()->toString(), $member->getId(), $party);
        $this->record(AdministratorAction::UserSettingChanged, $superAdmin->getId()->toString(), $member->getId(), details: ['key' => 'language', 'oldValue' => null, 'newValue' => 'da']);
        $this->entityManager->getConnection()->executeStatement('DELETE FROM users WHERE id = ?', [$deleted->getId()->toString()]);

        $body = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PATH, $superAdmin), 200, 'data');

        self::assertSame(['total' => 3, 'limit' => 50, 'offset' => 0], $body['meta']);
        $affected = ['publicId' => $member->getPublicId()->toString(), 'name' => 'Mette'];
        self::assertSame(
            [
                ['user_setting_changed', false, self::account($superAdmin), $affected, null],
                ['party_ended', false, null, $affected, $party->toString()],
                ['rate_limiters_cleared', true, null, null, null],
            ],
            array_map(static fn (array $action): array => [$action['action'], $action['byConsole'], $action['actor'], $action['affectedUser'], $action['subjectId']], $body['data']),
        );
        self::assertEquals(['key' => 'language', 'oldValue' => null, 'newValue' => 'da'], $body['data'][0]['details']);
        self::assertStringContainsString('"details":{}', (string) $this->client->getResponse()->getContent(), 'An action without details has an empty object.');

        $json = $this->list(['--json' => true]);
        self::assertSame(Command::SUCCESS, $json->getStatusCode());
        self::assertSame($body['data'], json_decode($json->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testAPageHoldsWhatItsBoundsSayOnBothPaths(): void
    {
        foreach (['first', 'second', 'third'] as $limiter) {
            $this->record(AdministratorAction::RateLimitersCleared, Actor::CLI, details: ['limiters' => [$limiter], 'failed' => []]);
        }

        $body = $this->assertJsonResponse($this->authenticatedRequest('GET', self::PATH . '?limit=1&offset=1', $this->createSuperAdminUser()), 200, 'data');
        self::assertSame([['second'], 3], [$body['data'][0]['details']['limiters'], $body['meta']['total']]);
        self::assertCount(1, $body['data']);

        self::assertStringContainsString('Actions 2-2 of 3.', $this->list(['--limit' => '1', '--offset' => '1'])->getDisplay());
        self::assertSame(400, $this->authenticatedRequest('GET', self::PATH . '?limit=101', $this->createSuperAdminUser())->getStatusCode());
        self::assertSame(Command::INVALID, $this->list(['--limit' => '101'])->getStatusCode());
    }

    #[TestWith(['admin'])]
    #[TestWith(['user'])]
    public function testOnlySuperAdminsReadTheActions(string $role): void
    {
        $caller = $role === 'admin' ? $this->createAdminUser() : $this->createTestUser();

        self::assertSame(403, $this->authenticatedRequest('GET', self::PATH, $caller)->getStatusCode());
        self::assertSame(401, $this->anonymousRequest('GET', self::PATH)->getStatusCode());
    }

    public function testTheTablePrintsAStoredNameLiterallyAndNamesTheConsoleAndADeletedAccount(): void
    {
        $member = $this->createTestUser(name: "<href=https://baander.app>x</>\033]8;;https://baander.app\033\\");
        $this->record(AdministratorAction::PartyEnded, Actor::CLI, $member->getId());
        $this->record(AdministratorAction::PartyEnded, new Uuid()->toString());

        $table = $this->list([], ['decorated' => true]);

        self::assertSame(Command::SUCCESS, $table->getStatusCode());
        self::assertStringContainsString('<href=https://baander.app>x</>', $table->getDisplay());
        self::assertStringNotContainsString("\033]", $table->getDisplay(), 'An OSC sequence reached the terminal.');
        self::assertStringContainsString('console', $table->getDisplay());
        self::assertStringContainsString('deleted account', $table->getDisplay());
    }

    public function testAChangedPersonOfTheCatalogIsRecordedAsTheConsoles(): void
    {
        self::assertNotNull(static::$kernel);
        $person = new CommandTester(new Application(static::$kernel)->find('app:person:manage'));
        self::assertSame(Command::SUCCESS, $person->execute(['action' => 'create', '--fields' => '{"name":"Jesper Langberg"}']), $person->getDisplay());

        $publicId = json_decode($person->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['publicId'];
        self::assertSame(
            [['action' => 'person_changed', 'actor' => 'console', 'affected' => null, 'subject' => $publicId, 'details' => ['operation' => 'create']]],
            $this->administratorActions(),
        );
    }

    public function testAnEmptyListSaysSo(): void
    {
        self::assertStringContainsString('No administrator actions are recorded.', $this->list([])->getDisplay());
    }

    /** @param array<string, mixed> $details */
    private function record(AdministratorAction $action, string $actor, ?Uuid $affected = null, ?PublicId $subject = null, array $details = []): void
    {
        $actions = static::getContainer()->get(AdministratorActionsInterface::class);
        self::assertInstanceOf(AdministratorActionsInterface::class, $actions);
        $this->entityManager->getConnection()->transactional(static fn () => $actions->record($action, $actor, $affected, $subject, $details));
    }

    /**
     * @param array<string, string|bool> $input
     * @param array<string, bool>        $options
     */
    private function list(array $input, array $options = []): CommandTester
    {
        self::assertNotNull(static::$kernel);
        $tester = new CommandTester(new Application(static::$kernel)->find('app:admin-action:list'));
        $tester->execute($input, $options);

        return $tester;
    }

    /** @return array{publicId: string, name: string} */
    private static function account(User $user): array
    {
        return ['publicId' => $user->getPublicId()->toString(), 'name' => $user->getName()];
    }
}
