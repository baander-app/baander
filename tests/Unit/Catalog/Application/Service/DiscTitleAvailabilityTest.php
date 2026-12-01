<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Service;

use App\Catalog\Application\Service\DiscTitleAvailability;
use App\Catalog\Domain\Model\DiscTitleBinding;
use App\Catalog\Domain\ReadModel\BoundDiscTitle;
use App\Catalog\Domain\Repository\DiscTitleBindingRepositoryInterface;
use App\Catalog\Domain\ValueObject\DiscSourceRevision;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;

/** @phpstan-import-type DiscMetadata from DiscBackupObserved */
final class DiscTitleAvailabilityTest extends TestCase
{
    private Uuid $library;
    private Uuid $backup;

    protected function setUp(): void
    {
        $this->library = new Uuid();
        $this->backup = new Uuid();
    }

    public function testATitleIsAvailableOnlyWhileItsConfirmedTableListsItAtTheProbedRevisionInScope(): void
    {
        $metadata = self::metadata();
        $playable = $this->bound('dvd:title:1', DiscSourceRevision::of($metadata));
        $unprobed = $this->bound('dvd:title:2', DiscSourceRevision::of($metadata), []);
        $stale = $this->bound('dvd:title:1', hash('sha256', 'earlier disc'));
        $dropped = $this->bound('dvd:title:9', DiscSourceRevision::of($metadata));
        $titles = $this->availability($metadata);
        $bound = [
            'playable' => $playable,
            'unprobed' => $unprobed,
            'stale' => $stale,
            'dropped' => $dropped,
        ];

        self::assertSame(['playable'], array_keys($titles->available($bound, LibraryReadScope::restricted([$this->library]))));
        self::assertSame([], $titles->available($bound, LibraryReadScope::restricted([new Uuid()])));
        self::assertSame($metadata['titles'][0], $titles->available($bound, LibraryReadScope::unrestricted())['playable']->title);
    }

    public function testAnAbsentOrUnconfirmedBackupMakesNoTitleAvailable(): void
    {
        $bound = ['title' => $this->bound('dvd:title:1', DiscSourceRevision::of(self::metadata()))];

        self::assertSame([], $this->availability(null)->available($bound, LibraryReadScope::unrestricted()));
        self::assertNull($this->availability(null)->forTitle($this->backup, 'dvd:title:1', LibraryReadScope::unrestricted()));
    }

    /** @param DiscMetadata|null $metadata confirmed metadata, or null when the backup is absent or unconfirmed */
    private function availability(?array $metadata): DiscTitleAvailability
    {
        $backups = $this->createStub(LibraryDiscBackupsInterface::class);
        $backups->method('findConfirmed')->willReturn($metadata === null ? [] : [
            $this->backup->toString() => new DiscBackupObserved($this->backup, $this->library, 'Heat.iso', DiscCandidateKind::IsoImage, true, $metadata),
        ]);

        return new DiscTitleAvailability($this->createStub(DiscTitleBindingRepositoryInterface::class), $backups);
    }

    /** @param array<string, mixed> $probe */
    private function bound(string $key, string $revision, array $probe = ['videoStreamIndex' => 0]): BoundDiscTitle
    {
        $video = new Uuid();
        $title = DiscTitle::fromKey($key);

        return new BoundDiscTitle(
            new DiscTitleBinding($video, $this->backup, $title, $revision),
            new PublicId(),
            DiscTitleBinding::videoHash($this->backup, $title),
            '/media/Heat.iso',
            $probe,
        );
    }

    /** @return DiscMetadata */
    private static function metadata(): array
    {
        return ['format' => 'dvd', 'titles' => [
            ['key' => 'dvd:title:1', 'number' => 1, 'duration' => 60.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 60.0]]],
            ['key' => 'dvd:title:2', 'number' => 2, 'duration' => 30.0, 'chapters' => []],
        ]];
    }
}
