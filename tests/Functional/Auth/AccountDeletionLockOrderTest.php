<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Tests\Functional\TestCase;
use App\Tests\Support\LockOrder\RecordsTransactions;
use Baander\DevCi\Backend\LockOrders;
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

    /** The check of lock orders looks for this name, and would find no conflict under another. */
    public function testTheTransactionThatDeletesAnAccountIsTheOneTheCheckLooksFor(): void
    {
        $member = $this->createTestUser();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteUserCommand($member->getPublicId()->toString()));

        $openers = [];
        foreach ($this->records() as $record) {
            if (in_array('DELETE FROM users WHERE id = ?', array_column($record['statements'], 0), true)) {
                $openers[] = $record['opener'];
            }
        }
        self::assertSame([LockOrders::ACCOUNT_DELETION], $openers);
    }
}
