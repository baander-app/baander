<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure;

use App\Library\Application\Port\KeptLibraryFilesInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Infrastructure\EpisodeFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class EpisodeFilesTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/episodes-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    public function testEpisodesLoseTheirFilesAndPartsWhateverContainerTheyAre(): void
    {
        [$gone, $also, $kept] = [new PublicId()->toString(), new PublicId()->toString(), new PublicId()->toString()];
        $target = $this->folder . '/elsewhere.txt';
        foreach (["{$gone}.mp3", "{$gone}.part", "{$also}.m4a", "{$kept}.mp3", "{$gone}.txt", 'elsewhere.txt'] as $file) {
            touch("{$this->folder}/{$file}");
        }
        symlink($target, "{$this->folder}/{$also}.ogg");

        $this->files($this->folder)->drop(new Uuid(), [$gone, $also]);

        $left = array_map(basename(...), glob($this->folder . '/*') ?: []);
        self::assertEqualsCanonicalizing(["{$kept}.mp3", "{$gone}.txt", 'elsewhere.txt', "{$also}.ogg"], $left);
    }

    public function testALibraryThatIsGoneHasNoFiles(): void
    {
        $this->expectNotToPerformAssertions();

        $this->files(null)->drop(new Uuid(), [new PublicId()->toString()]);
    }

    private function files(?string $folder): EpisodeFiles
    {
        $libraries = $this->createStub(KeptLibraryFilesInterface::class);
        $libraries->method('folder')->willReturn($folder);

        return new EpisodeFiles($libraries, new MockClock());
    }
}
