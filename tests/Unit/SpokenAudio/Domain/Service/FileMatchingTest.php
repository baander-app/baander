<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Service\FileMatching;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\FoundAudio;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileMatchingTest extends TestCase
{
    /**
     * @param array<string, array{string, ?string}> $found   digest and audio digest by path
     * @param array<string, array{string, string}>  $stored  the same of the stored files
     * @param list<string>                          $left
     * @param array<string, ?string>                $matches the path at which the stored file was, by that of the found one
     */
    #[DataProvider('imports')]
    public function testFindsTheStoredFile(array $found, array $stored, array $left, array $matches): void
    {
        $files = array_map(static fn (string $path): AudiobookFile => AudiobookFile::create(
            Uuid::v7(),
            Uuid::v7(),
            $path,
            $path,
            $stored[$path][0],
            1,
            new AudioFileContents(AudioCondition::Readable, $stored[$path][1], 1),
        ), array_keys($stored));
        $audio = array_map(static fn (string $path): FoundAudio => new FoundAudio($path, ...$found[$path]), array_keys($found));

        foreach ([$files, array_reverse($files)] as $order) {
            $result = new FileMatching()->match($audio, $order, $left);
            self::assertSame($matches, array_combine(
                array_keys($found),
                array_map(static fn (int $key): ?string => isset($result[$key]) ? $result[$key]->getPath() : null, array_keys($audio)),
            ));
        }
    }

    /** @return iterable<string, array{array<string, array{string, ?string}>, array<string, array{string, string}>, list<string>, array<string, ?string>}> */
    public static function imports(): iterable
    {
        yield 'unchanged' => [['a/1' => ['h1', 's1']], ['a/1' => ['h1', 's1']], [], ['a/1' => 'a/1']];
        yield 'retagged in place' => [['a/1' => ['h2', 's1']], ['a/1' => ['h1', 's1']], [], ['a/1' => 'a/1']];
        yield 'moved' => [['b/1' => ['h1', null]], ['a/1' => ['h1', 's1']], ['a/1'], ['b/1' => 'a/1']];
        yield 'moved and retagged' => [['b/1' => ['h2', 's1']], ['a/1' => ['h1', 's1']], ['a/1'], ['b/1' => 'a/1']];
        yield 'copied' => [['b/1' => ['h1', 's1']], ['a/1' => ['h1', 's1']], [], ['b/1' => null]];
        yield 'other audio at the path' => [['a/1' => ['h2', 's2']], ['a/1' => ['h1', 's1']], [], ['a/1' => null]];
        yield 'a new first part, and all others renumbered and retagged' => [
            ['a/1' => ['h9', 's9'], 'a/2' => ['h5', 's1'], 'a/3' => ['h6', 's2']],
            ['a/1' => ['h1', 's1'], 'a/2' => ['h2', 's2']],
            ['a/1', 'a/2'],
            ['a/1' => null, 'a/2' => 'a/1', 'a/3' => 'a/2'],
        ];
        yield 'equal files that moved together keep their order' => [
            ['b/2' => ['h1', 's1'], 'b/10' => ['h1', 's1']],
            ['a/2' => ['h1', 's1'], 'a/10' => ['h1', 's1']],
            ['a/2', 'a/10'],
            ['b/2' => 'a/2', 'b/10' => 'a/10'],
        ];
        yield 'of a moved file and its copy the untouched one is the file' => [
            ['b/1' => ['h2', 's1'], 'b/2' => ['h1', 's1']],
            ['a/1' => ['h1', 's1']],
            ['a/1'],
            ['b/1' => null, 'b/2' => 'a/1'],
        ];
        yield 'files whose audio could not be read are known by their digest alone' => [
            ['a/1' => ['h2', null]],
            ['a/1' => ['h1', 's1']],
            ['a/1'],
            ['a/1' => null],
        ];
    }
}
