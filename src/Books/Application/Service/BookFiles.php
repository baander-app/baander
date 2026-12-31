<?php

declare(strict_types=1);

namespace App\Books\Application\Service;

use App\Books\Application\DTO\BookFilesAddress;
use App\Books\Application\DTO\OpenedBookFile;
use App\Books\Application\Exception\BookNotPreparedException;
use App\Books\Application\Exception\BookNotReadableException;
use App\Books\Application\Exception\BookNotReadyException;
use App\Books\Application\Exception\BooksNotFoundException;
use App\Books\Application\Port\BookFileResolverInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Domain\ValueObject\BookCondition;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Service\WorkRounds;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Port\Document\BookBusyException;
use App\Transcode\Application\Port\Document\BookFailedException;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PreparedBookFile;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use App\Transcode\Application\Port\StreamAuthPortInterface;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** What a reader opens of a book: its prepared files, and the original file. */
final readonly class BookFiles
{
    public const string PATH = '/api/books/files/';

    /** A capability lasts between one and two of these. */
    private const int PERIOD_SECONDS = 43_200;

    public function __construct(
        private BookFileResolverInterface $files,
        private LibraryMediaFilesInterface $mediaFiles,
        private PreparedBooksInterface $prepared,
        private StreamAuthPortInterface $signatures,
        private WorkRounds $rounds,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Waits while the book is prepared. The address comes with a bearer capability: whoever holds it gets the files
     * of this revision until it expires.
     *
     * @throws NotFoundException
     * @throws BookNotReadableException
     * @throws BookNotReadyException
     * @throws BookNotPreparedException
     */
    public function address(PublicId $book, LibraryReadScope $scope): BookFilesAddress
    {
        $file = $this->files->best($book, $scope) ?? throw BooksNotFoundException::book($book);
        $revision = $file->revision() ?? throw new BookNotReadableException($file->condition);
        if (!self::isCurrent($file)) {
            $this->readAgain($file);

            throw new BookNotReadyException();
        }
        $source = $this->source($file, $book, $revision);
        $this->preparing(fn () => $this->prepared->open($source));
        $path = self::path($book, $revision);
        $expiry = $this->expiry();

        return new BookFilesAddress($path, self::time($expiry), $revision, $expiry . '.' . $this->signatures->signUrlUntil($path, $expiry)['sig']);
    }

    /**
     * A prepared file by its name.
     *
     * @param string           $capability that came with an address, or whatever a client sent in its place
     * @param LibraryReadScope $scope      of the member who asks, for a request without one
     *
     * @throws NotFoundException also without a right to the book, and for a revision that is not the current one
     * @throws BookNotReadyException
     * @throws BookNotPreparedException
     */
    public function prepared(PublicId $book, string $revision, string $name, string $capability, LibraryReadScope $scope): OpenedBookFile
    {
        $expiry = $this->expiryOf($capability, self::path($book, $revision));
        $file = $this->files->best($book, $expiry === null ? $scope : LibraryReadScope::unrestricted());
        $prepared = $file === null || $file->revision() !== $revision || !self::isCurrent($file)
            ? null
            : $this->preparing(fn (): ?PreparedBookFile => $this->prepared->file($this->source($file, $book, $revision), $name));

        return $prepared === null
            ? throw new NotFoundException(sprintf('The book has no file "%s".', $name))
            : new OpenedBookFile($prepared->path, $prepared->mediaType, self::time($expiry ?? $this->expiry()));
    }

    /** That of a capability made now. All that are made in one period end together, so that a book is not signed anew for each request. */
    private function expiry(): int
    {
        return intdiv($this->clock->now()->getTimestamp(), self::PERIOD_SECONDS) * self::PERIOD_SECONDS + 2 * self::PERIOD_SECONDS;
    }

    /** Null for a capability that does not open the path. */
    private function expiryOf(string $capability, string $path): ?int
    {
        return preg_match('/^(\d{10})\.([0-9a-f]{64})$/D', $capability, $parts) === 1 && $this->signatures->validateUrl($path, $parts[2], (int) $parts[1])
            ? (int) $parts[1]
            : null;
    }

    private static function time(int $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $timestamp);
    }

    /** Whether the import read what the last scan found, by the present rules: others would count places in another way. */
    private static function isCurrent(ResolvedBookFile $file): bool
    {
        return $file->rules === PreparedBooksInterface::VERSION && $file->hash === $file->readHash;
    }

    /**
     * The path of the original file, also of a book that cannot be opened.
     *
     * @throws NotFoundException
     */
    public function original(PublicId $book, LibraryReadScope $scope): string
    {
        return $this->realPath($this->files->best($book, $scope) ?? throw BooksNotFoundException::book($book), $book);
    }

    /**
     * @template T
     *
     * @param callable(): T $prepare
     *
     * @return T
     */
    private function preparing(callable $prepare): mixed
    {
        try {
            return $prepare();
        } catch (BookBusyException) {
            throw new BookNotReadyException();
        } catch (BookFailedException $failure) {
            throw match ($failure->outcome) {
                DocumentOutcome::ConfinementUnavailable => new BookNotReadableException(BookCondition::Unsupported),
                DocumentOutcome::Encrypted => new BookNotReadableException(BookCondition::Protected),
                default => new BookNotPreparedException(),
            };
        }
    }

    /** Queues an import of the file, once for all who wait for it. The next scan does it too. */
    private function readAgain(ResolvedBookFile $file): void
    {
        if ($this->rounds->start('books.read.' . $file->id->toString()) === null) {
            return;
        }
        $this->bus->dispatch(new FilesDiscovered(
            $file->libraryId,
            LibraryType::Book->value,
            dirname($file->path),
            [new DiscoveredFile(
                absolutePath: $file->path,
                relativePath: $file->relativePath,
                extension: strtolower(pathinfo($file->path, PATHINFO_EXTENSION)),
                size: $file->size,
                modifiedAt: $file->modifiedAt,
                hash: $file->hash,
            )],
        ));
    }

    /** Where the files of a revision are. A changed book has another address, so that no cache answers with the old files. */
    private static function path(PublicId $book, string $revision): string
    {
        return self::PATH . $book->toString() . '/' . $revision . '/';
    }

    private function source(ResolvedBookFile $file, PublicId $book, string $revision): DocumentSource
    {
        return new DocumentSource($this->realPath($file, $book), $revision, $file->size, $file->modifiedAt);
    }

    private function realPath(ResolvedBookFile $file, PublicId $book): string
    {
        return $this->mediaFiles->realPath($file->libraryId, $file->path) ?? throw BooksNotFoundException::book($book);
    }
}
