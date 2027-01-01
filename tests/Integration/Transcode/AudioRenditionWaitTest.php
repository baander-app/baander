<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transcode;

use App\Library\Domain\ValueObject\LibraryType;
use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\DTO\SpokenItem;
use App\Tests\Fixtures\Media\InMemorySpokenItems;
use App\Tests\Fixtures\Transcode\SpokenListenersKernel;
use App\Tests\Fixtures\Transcode\WebWorkerWithTwoConnections;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Requests that wait for a copy or play a conversion while it is written. They run in a child process (spoken-listeners.php). */
final class AudioRenditionWaitTest extends TestCase
{
    /** @use WebWorkerWithTwoConnections<SpokenListenersKernel> */
    use WebWorkerWithTwoConnections {
        tearDown as private closeWebWorker;
    }

    private SpokenItem $book;

    protected function tearDown(): void
    {
        if (isset($this->book)) {
            $this->manager->getConnection()->executeStatement(
                'DELETE FROM audio_rendition_runtime WHERE track_key IN (?)',
                [$this->fileIds()],
                [ArrayParameterType::STRING],
            );
        }
        $this->closeWebWorker();
    }

    private function kernel(string $directory, string $databaseUrl): SpokenListenersKernel
    {
        return new SpokenListenersKernel($directory, $databaseUrl);
    }

    #[TestWith([false], 'queries hold the worker')]
    #[TestWith([true], 'queries let other requests run')]
    public function testMoreListenersThanConnectionsDoNotHoldUpAnotherRequestAndGetTheirAudio(bool $queriesYield): void
    {
        $this->queriesYield = $queriesYield;
        $this->openLibrary(LibraryType::Audiobook);
        $lengths = [];
        foreach (['part 1.mp3', 'part 2.mp3', 'part 3.mp3', 'part 4.mp3', 'part 5.wma'] as $name) {
            $path = $this->directory . '/library/' . $name;
            file_put_contents($path, 'audio of ' . $name);
            $lengths[$path] = 3_600_000;
        }
        $this->book = InMemorySpokenItems::book($this->library->getId(), $lengths);
        SpokenListenersKernel::leaveBook($this->directory, $this->book);

        $answers = $this->answers('spoken-listeners.php', $this->member->getId()->toString());

        self::assertLessThan(5.0, $answers['/api/auth/me']['seconds'], 'A copy is waited for 60 seconds.');
        self::assertSame(200, $answers['/api/auth/me']['status']);
        $files = $this->fileIds();
        $converted = array_pop($files);
        foreach ($files as $file) {
            self::assertSame([200, 'audio/mp4', 10], [$answers[$file]['status'], $answers[$file]['type'], $answers[$file]['bytes']]);
        }
        self::assertSame([200, 'audio/ogg', 10], [$answers[$converted]['status'], $answers[$converted]['type'], $answers[$converted]['bytes']], 'The bytes that were there, and those that came later.');
    }

    /** @return list<string> */
    private function fileIds(): array
    {
        return array_map(static fn (SpokenFile $file): string => $file->publicId->toString(), $this->book->files);
    }
}
