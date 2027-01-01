<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application\Service;

use App\Library\Application\Exception\LibraryBusyException;
use App\Library\Application\Port\KeptLibraryFoldersInterface;
use App\Library\Application\Service\AbandonedLibraryFolders;
use App\Library\Application\Service\LibraryDeletion;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryClaimAttempt;
use App\Library\Domain\ValueObject\LibraryClaimKind;
use App\Library\Domain\ValueObject\LibraryClaimRelease;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Media\Application\Port\LibraryImagesInterface;
use App\Shared\Application\Exception\DeletionInterruptedException;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Port\LibraryDeletionParticipantInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Tests\Fixtures\Shared\Deletions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class LibraryDeletionTest extends TestCase
{
    private MockClock $clock;
    private Library $library;

    /** @var list<LibraryClaimAttempt> what the next claims find */
    private array $attempts = [];
    private bool $held = true;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2027-01-01 20:00:00');
        $this->library = Library::create('Podcasts', new LibrarySlug('podcasts'), new LibraryPath('/media/podcasts'), LibraryType::Podcast, FilesystemType::Local);
    }

    /** As after a scan that runs, or a deletion whose process died. */
    public function testItTakesTheLibraryFromWhoeverHoldsIt(): void
    {
        $this->attempts = [LibraryClaimAttempt::heldBy(LibraryClaimKind::Scan)];

        $this->delete(fn (): bool => $this->logs('part', false));

        self::assertSame(['claim', 'end the live claim', 'claim', 'part', 'delete library'], $this->log);
    }

    public function testALongDeletionRenewsItsClaim(): void
    {
        $parts = 0;

        $this->delete(function () use (&$parts): bool {
            $this->clock->sleep(40);

            return ++$parts < 4;
        });

        self::assertSame(['claim', 'renew', 'renew', 'delete library'], $this->log);
    }

    public function testADeletionWhoseLibraryAnotherOneTookOverEnds(): void
    {
        $this->expectException(LibraryBusyException::class);

        $this->delete(function (): bool {
            $this->clock->sleep(61);
            $this->held = false;

            return true;
        });
    }

    public function testADeletionThatOthersWereInTheWayOfSaysHowItGoesOn(): void
    {
        $message = null;
        try {
            $this->delete(static fn (): bool => throw new class('lock timeout') extends \RuntimeException implements LockWaitFault {});
        } catch (DeletionInterruptedException $interrupted) {
            $message = $interrupted->getMessage();
        }

        self::assertSame('"Podcasts" is not deleted yet, because it was in use all the time. Some of its titles may be gone already. Delete it again to go on.', $message);
        self::assertSame(['claim', 'end claim'], $this->log, 'A scan is possible again.');
    }

    /** @param \Closure(): bool $part */
    private function delete(\Closure $part): void
    {
        $libraries = $this->createStub(LibraryRepositoryInterface::class);
        $libraries->method('claimDelete')->willReturnCallback(function (): LibraryClaimAttempt {
            $this->log[] = 'claim';

            return array_shift($this->attempts) ?? LibraryClaimAttempt::claimed();
        });
        $libraries->method('releaseClaim')->willReturnCallback(function (Uuid $id, bool $evenIfLive): LibraryClaimRelease {
            self::assertTrue($evenIfLive);
            $this->log[] = 'end the live claim';

            return LibraryClaimRelease::released(LibraryClaimKind::Scan);
        });
        $libraries->method('renewClaim')->willReturnCallback(fn (): bool => $this->held && $this->logs('renew', true));
        $libraries->method('endDeleteClaim')->willReturnCallback(fn (): bool => $this->logs('end claim', true));
        $libraries->method('liveClaimKind')->willReturn(LibraryClaimKind::Delete);
        $libraries->method('delete')->willReturnCallback(fn (): bool => $this->logs('delete library', true));
        $participant = $this->createStub(LibraryDeletionParticipantInterface::class);
        // The stub answers as soon as it locks, and what deletes has nothing left to do.
        $participant->method('lockSome')->willReturnCallback(static fn (): ?\Closure => $part() ? static function (): void {} : null);
        $sleeper = $this->createStub(SleeperInterface::class);
        $transaction = new PassThroughTransaction();

        new LibraryDeletion(
            $libraries,
            $this->createStub(LibraryFileIndexRepositoryInterface::class),
            $this->createStub(LibraryImagesInterface::class),
            Deletions::withoutLock($transaction),
            new DeletionInParts($sleeper, $this->clock),
            $this->clock,
            new NullLogger(),
            new AbandonedLibraryFolders($libraries, $this->createStub(KeptLibraryFoldersInterface::class), $transaction, new NullLogger()),
            [$participant],
        )->delete($this->library);
    }

    private function logs(string $entry, bool $result): bool
    {
        $this->log[] = $entry;

        return $result;
    }
}
