<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Application\Service;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\ReadAudioFile;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\Service\AudioPreparation;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class AudioPreparationTest extends TestCase
{
    public function testFilesWithMoreChaptersThanMemoryHoldsComeInPortions(): void
    {
        $chapters = ['a' => 3, 'b' => 10_000, 'c' => 9_996, 'd' => 1, 'e' => 0, 'f' => 20_000, 'g' => 1];

        self::assertSame([['a', 'b', 'c', 'd'], ['e', 'f'], ['g']], $this->portions($chapters));
        self::assertSame([['a', 'b']], $this->portions(['a' => 1, 'b' => 1]));
        self::assertSame([], $this->portions([]));
    }

    public function testAFileThatCannotBeReadIsLeftOutWithItsReason(): void
    {
        $failures = [];

        self::assertSame([['a', 'c']], $this->portions(['a' => 1, 'b' => null, 'c' => 1], $failures));
        self::assertSame([['path' => '/podcasts/b.mp3', 'error' => 'broken']], $failures);
    }

    public function testAFileWhoseContentsAreKnownIsNotRead(): void
    {
        self::assertSame([['a', 'known']], $this->portions(['a' => 1, 'known' => null]));
    }

    /**
     * @param array<string, ?int>                      $chapters how many each file has; null for one that cannot be read
     * @param list<array{path: string, error: string}> $failures
     *
     * @return list<list<string>> the names in each portion
     */
    private function portions(array $chapters, array &$failures = []): array
    {
        $reader = $this->createStub(AudioFileReaderInterface::class);
        $reader->method('read')->willReturnCallback(static function (string $path) use ($chapters): ReadAudioFile {
            $count = $chapters[pathinfo($path, PATHINFO_FILENAME)] ?? throw new RuntimeException('broken');

            return new ReadAudioFile(new AudioFileContents(AudioCondition::Readable, 'audio', 1000), array_fill(0, $count, new Chapter(null, 0, 1000)));
        });
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('realPath')->willReturnCallback(static fn (Uuid $library, string $path): string => $path);
        $portions = new AudioPreparation($reader, $files, new NullLogger())->portions(
            Uuid::v7(),
            array_map(static fn (string $name): DiscoveredFile => new DiscoveredFile("/podcasts/{$name}.mp3", "{$name}.mp3", 'mp3', 1, 0, $name), array_keys($chapters)),
            static fn (DiscoveredFile $file): bool => $file->hash !== 'known',
            static fn (): null => null,
            $failures,
        );

        return array_map(
            static fn (array $portion): array => array_map(static fn (PreparedAudioFile $entry): string => $entry->file->hash, $portion),
            iterator_to_array($portions, false),
        );
    }
}
