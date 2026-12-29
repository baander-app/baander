<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Stores audiobooks as an import would, without files on disk. */
trait BuildsAudiobookLibrary
{
    private function library(): Library
    {
        $slug = 'audiobooks-' . (random_bytes(4) |> bin2hex(...));
        $library = Library::create('Audiobooks', new LibrarySlug($slug), new LibraryPath('/media/' . $slug), LibraryType::Audiobook, FilesystemType::Local);
        static::getContainer()->get(LibraryRepositoryInterface::class)->save($library);

        return $library;
    }

    /**
     * A book with one file for each name, each of a minute.
     *
     * @param list<string> $files
     */
    private function book(Library $library, BookFacts $facts, array $files, bool $available = true): Audiobook
    {
        $book = Audiobook::create($library->getId(), $facts);
        $book->describe($facts, new BookFacts(), 60_000 * count($files));
        $this->audiobooks()->add($book);
        foreach ($files as $index => $name) {
            $this->file($book, $library, $name, $index + 1, available: $available);
        }

        return $book;
    }

    private function file(
        Audiobook $book,
        Library $library,
        string $name,
        ?int $position,
        AudioCondition $condition = AudioCondition::Readable,
        bool $available = true,
    ): AudiobookFile {
        $path = $library->getPath()->toString() . '/' . $name;
        $hash = random_bytes(8) |> bin2hex(...);
        $file = AudiobookFile::create($book->getId(), $library->getId(), $path, $name, $hash, 1000, new AudioFileContents(
            $condition,
            audioHash: $condition === AudioCondition::Readable ? random_bytes(16) |> bin2hex(...) : null,
            length: $condition === AudioCondition::Readable ? 60_000 : 0,
            tags: new AudioTags(album: $book->getFacts()->title, artists: $book->getFacts()->authors),
        ));
        $file->playAt($position);
        $this->audiobooks()->addFile($file);
        $this->connection()->insert('library_file_index', [
            'id' => Uuid::v7()->toString(),
            'library_id' => $library->getId()->toString(),
            'path' => $path,
            'hash' => $hash,
            'size' => 1000,
            'extension' => 'mp3',
            'modified_at' => 1_798_500_000,
            'discovered_at' => '2026-12-29 12:00:00+00',
            'available' => $available,
        ], ['available' => ParameterType::BOOLEAN]);

        return $file;
    }

    private function audiobooks(): AudiobookRepositoryInterface
    {
        return static::getContainer()->get(AudiobookRepositoryInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
