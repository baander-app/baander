<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Port\UserPortInterface;
use App\Auth\Domain\Model\User;
use App\Tests\Functional\TestCase;
use App\Tests\Support\LockOrder\RecordsTransactions;
use Baander\DevCi\Backend\LockOrders;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\MessageBusInterface;

final class AccountDeletionLockOrderTest extends TestCase
{
    use RecordsTransactions;

    protected function setUp(): void
    {
        $this->startRecording();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->stopRecording();
    }

    /** @return iterable<string, array{\Closure(User): mixed}> */
    public static function deletions(): iterable
    {
        yield 'the command' => [static fn (User $member): mixed => self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteUserCommand($member->getPublicId()->toString()))];
        yield 'the port of other contexts' => [static fn (User $member): mixed => self::getContainer()->get(UserPortInterface::class)->delete($member->getId())];
    }

    /**
     * The check of lock orders looks for this name, and would find no conflict under another.
     *
     * @param \Closure(User): mixed $delete
     */
    #[DataProvider('deletions')]
    public function testTheTransactionThatDeletesAnAccountIsTheOneTheCheckLooksFor(\Closure $delete): void
    {
        $member = $this->createTestUser();

        $delete($member);

        $openers = [];
        foreach ($this->records() as $record) {
            foreach (array_column($record['statements'], 0) as $statement) {
                if (str_starts_with($statement, 'UPDATE users SET disabled = TRUE, deletion_began_at') || $statement === 'DELETE FROM users WHERE id = ?') {
                    $openers[] = $record['opener'];
                }
            }
        }
        self::assertSame(LockOrders::ACCOUNT_DELETION, $openers);
    }
}
