<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Model\StoredAudio;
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
    private function library(User ...$members): Library
    {
        return $this->libraryOf(LibraryType::Audiobook, ...$members);
    }

    private function libraryOf(LibraryType $type, User ...$members): Library
    {
        $slug = $type->value . '-' . (random_bytes(4) |> bin2hex(...));
        $library = Library::create('Spoken Audio', new LibrarySlug($slug), new LibraryPath('/media/' . $slug), $type, FilesystemType::Local);
        static::getContainer()->get(LibraryRepositoryInterface::class)->save($library);
        foreach ($members as $member) {
            $this->grant($member, $library);
        }

        return $library;
    }

    private function grant(User $member, Library $library): void
    {
        static::getContainer()->get(LibraryAccessPortInterface::class)->grant(Uuid::fromString($member->getId()->toString()), $library->getId());
    }

    /**
     * A book with one file for each name, each of the same length.
     *
     * @param list<string> $files
     */
    private function book(Library $library, BookFacts $facts, array $files, bool $available = true, int $length = 60_000): Audiobook
    {
        $book = Audiobook::create($library->getId(), $facts);
        $book->describe($facts, new BookFacts(), $length * count($files));
        $this->audiobooks()->add($book);
        foreach ($files as $index => $name) {
            $this->file($book, $library, $name, $index + 1, available: $available, length: $length);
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
        int $length = 60_000,
    ): AudiobookFile {
        $path = $library->getPath()->toString() . '/' . $name;
        $hash = random_bytes(8) |> bin2hex(...);
        $file = AudiobookFile::create($book->getId(), $library->getId(), $path, $name, $hash, 1000, new AudioFileContents(
            $condition,
            audioHash: $condition === AudioCondition::Readable ? random_bytes(16) |> bin2hex(...) : null,
            length: $condition === AudioCondition::Readable ? $length : 0,
            tags: new AudioTags(album: $book->getFacts()->title, artists: $book->getFacts()->authors),
        ));
        $file->playAt($position);
        $this->audiobooks()->addFile($file);
        $this->index($library, $path, $hash, $available);

        return $file;
    }

    /** Stores that the last scan found a file, or found it gone. */
    private function index(Library $library, string $path, string $hash, bool $available = true): void
    {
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
    }

    private function removeFromDisk(StoredAudio ...$files): void
    {
        foreach ($files as $file) {
            $this->connection()->update('library_file_index', ['available' => false], ['path' => $file->getPath()], ['available' => ParameterType::BOOLEAN]);
        }
    }

    /** @return list<AudiobookFile> in playing order */
    private function filesOf(Audiobook $book): array
    {
        $files = $this->audiobooks()->findFilesOfBooks([$book->getId()->toString()]);
        usort($files, static fn (AudiobookFile $a, AudiobookFile $b): int => $a->getState()->position <=> $b->getState()->position);

        return $files;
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
