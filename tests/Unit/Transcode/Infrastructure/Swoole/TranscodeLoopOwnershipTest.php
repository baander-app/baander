<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Swoole;

use App\Transcode\Infrastructure\Swoole\TranscodeLoopOwnership;
use App\Transcode\Infrastructure\Swoole\TranscodeLoopOwnershipLost;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TranscodeLoopOwnershipTest extends TestCase
{
    private ?DriverException $failure = null;

    public function testFreshLoopOwnsItsLease(): void
    {
        $lease = static fn(int $seconds): bool => true;
        $ownership = new TranscodeLoopOwnership($lease);

        self::assertTrue($ownership->renew(60));
        $ownership->assertOwned();

        self::assertTrue($ownership->isActive());
        self::assertFalse($ownership->isLost());
    }

    public function testObservedLossRemainsPermanentAfterRepeatedLossAndClosure(): void
    {
        $ownership = new TranscodeLoopOwnership(static fn(int $seconds): bool => false);
        $ownership->markLost();
        $ownership->markLost();
        $ownership->close();

        self::assertFalse($ownership->isActive());
        self::assertTrue($ownership->isLost());
        $this->expectException(TranscodeLoopOwnershipLost::class);
        $ownership->assertOwned();
    }

    /** @return iterable<string, array{string, bool}> */
    public static function failedRenewals(): iterable
    {
        yield 'no answer within the time limit' => ['57014', false];
        yield 'an answer that the query is wrong' => ['42P01', true];
    }

    /** Nobody else can claim the job before the end that was confirmed last, so a film goes on until then. */
    #[DataProvider('failedRenewals')]
    public function testARenewalWithoutAnAnswerLeavesTheLeaseWhatItHas(string $state, bool $lost): void
    {
        $now = 0;
        $ownership = new TranscodeLoopOwnership(function (): bool {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            return true;
        }, static function () use (&$now): int { return $now; });
        self::assertTrue($ownership->renew(15));
        $noAnswer = $this->failure = new DriverException(new class('The fixture failed.', $state) extends AbstractException {}, null);
        $now = 3_000_000_000;
        self::assertSame(!$lost, $ownership->renew(15));
        self::assertSame($lost, $ownership->isLost());
        $now = 14_999_999_999;
        self::assertSame(!$lost, $ownership->isActive());
        $this->failure = null;
        if (!$lost) {
            self::assertTrue($ownership->renew(15), 'The next answer counts again.');
            $now = 29_999_999_998;
            self::assertTrue($ownership->isActive());
            $this->failure = $noAnswer;
            $now = 29_999_999_999;
            self::assertFalse($ownership->renew(15), 'Without one the lease ends at its time.');
        }
        self::assertTrue($ownership->isLost());
    }

    /** Another worker can claim the job from then on, so what nobody confirmed must not count. */
    public function testARenewalWithoutAnAnswerExtendsNothing(): void
    {
        $now = 0;
        $ownership = new TranscodeLoopOwnership(fn (): bool => $this->failure === null ?: throw $this->failure, static function () use (&$now): int { return $now; });
        self::assertTrue($ownership->renew(15));
        $this->failure = new DriverException(new class('The fixture failed.', '57014') extends AbstractException {}, null);
        $now = 12_000_000_000;
        self::assertTrue($ownership->renew(15));
        $now = 14_999_999_999;
        self::assertTrue($ownership->isActive());
        $now = 15_000_000_000;
        self::assertFalse($ownership->isActive());
        self::assertTrue($ownership->isLost());
    }

    public function testTheFirstRenewalWithoutAnAnswerGrantsNothing(): void
    {
        $ownership = new TranscodeLoopOwnership(static fn (): never => throw new DriverException(new class('The fixture failed.', '57014') extends AbstractException {}, null));
        self::assertFalse($ownership->renew(15));
        self::assertTrue($ownership->isLost());
    }

    public function testClosureRejectsOwnershipWithoutInventingLeaseLoss(): void
    {
        $ownership = new TranscodeLoopOwnership(static fn(int $seconds): bool => false);
        $ownership->close();
        $ownership->close();

        self::assertFalse($ownership->isActive());
        self::assertFalse($ownership->isLost());
        $this->expectException(TranscodeLoopOwnershipLost::class);
        $ownership->assertOwned();
    }

    public function testReplacementLoopHasIndependentOwnershipIdentity(): void
    {
        $old = new TranscodeLoopOwnership(static fn(int $seconds): bool => false);
        $lease = static fn(int $seconds): bool => true;
        $replacement = new TranscodeLoopOwnership($lease);
        $old->markLost();
        $old->close();

        self::assertTrue($replacement->renew(60));
        $replacement->assertOwned();

        self::assertNotSame($old, $replacement);
        self::assertTrue($replacement->isActive());
        self::assertFalse($replacement->isLost());
    }
}
