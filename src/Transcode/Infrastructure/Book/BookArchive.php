<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book;

use App\Transcode\Application\Port\BookPreparationInterface;
use App\Transcode\Application\Port\Document\BookContents;
use App\Transcode\Application\Port\Document\BookDocumentPortInterface;
use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Infrastructure\Book\Reader\BookReader;
use App\Transcode\Infrastructure\Book\Reader\Files;
use App\Transcode\Infrastructure\Book\Reader\Protection;
use App\Transcode\Infrastructure\Book\Reader\Resources;
use App\Transcode\Infrastructure\Book\Reader\Styles;
use App\Transcode\Infrastructure\Comic\PageDrawing;
use App\Transcode\Infrastructure\Document\ArchiveProgram;
use App\Transcode\Infrastructure\Document\ConfinedProgram;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Has a book unpacked by the archive reader and read by PHP in a process of its own, both under the disc
 * runtime's `confine` mode. This process sees the names of the entries, the answers of the reader and the
 * first bytes of pictures and fonts, and parses nothing of the book.
 */
final readonly class BookArchive implements BookDocumentPortInterface, BookPreparationInterface
{
    private const string SCRATCH = 'baander-book-';

    private const string ZIP = "PK\x03\x04";
    private const string ZIP_DIRECTORY = "PK\x01\x02";
    private const string ZIP_END = "PK\x05\x06";
    private const string ZIP64_END = "PK\x06\x07";

    /** The record at the end of a ZIP with the longest comment behind it. */
    private const int ZIP_END_BYTES = 22 + 65_535;

    /** Where the record has this number, a larger one stands in the record of ZIP64. */
    private const int ZIP64_ELSEWHERE = 0xFFFFFFFF;

    private const int MAX_ENTRIES = 10_000;

    private const int TEXT_BYTES = 64 * 1024 ** 2;

    /** The launcher's limit for a file of the archive reader. A picture or a font that reaches it is cut there, and left out. */
    private const int FILE_BYTES = 64 * 1024 ** 2;

    /** What all pictures and fonts of a book take together, so that no archive fills the disk. */
    private const int BOOK_BYTES = 1024 ** 3;

    private const int PART_BYTES = ConfinedProgram::SCRATCH_BYTES / 4 * 3;

    /** What PHP writes when its own limit or that of the launcher ends it. */
    private const string NO_MEMORY = '/\bAllowed memory size of |^Out of memory/m';

    /** The longest lines in which the reader asks for a picture. */
    private const int COVER_BYTES = 64;
    private const int RESOURCE_BYTES = 512;

    /** The digest or the UUID that scrambled a font. */
    private const string KEY = '/^(?:[0-9a-f]{32}|[0-9a-f]{40})$/D';

    private const string RESOURCE = '~^' . Resources::FOLDER . '/[1-9]\d{0,5}\.[a-z0-9]{3,5}$~D';

    /**
     * @param int $unpackSeconds for one run of the archive reader
     * @param int $readSeconds   for one run of the reader of books
     * @param int $drawSeconds   for a cover
     * @param int $bookSeconds   for all of prepare(), which holds the only slot that draws pages
     */
    public function __construct(
        private LoggerInterface $logger,
        private int $unpackSeconds = 60,
        private int $readSeconds = 120,
        private int $drawSeconds = 30,
        private int $bookSeconds = 150,
    ) {
    }

    #[\Override]
    public function read(string $path): BookContents
    {
        return ConfinedProgram::inScratch(self::SCRATCH, function (string $scratch) use ($path): BookContents {
            [$outcome] = $this->unpackTexts($path, $scratch);
            if ($outcome !== DocumentOutcome::Done) {
                return new BookContents($outcome ?? DocumentOutcome::LimitReached);
            }
            $outcome = $this->runReader(BookReader::FACTS, $path, $scratch, $this->readSeconds) ?? DocumentOutcome::LimitReached;

            // What is left of a cut book can still say which one it is.
            return BookFacts::read($outcome === DocumentOutcome::Done && self::isCut($path) ? DocumentOutcome::Damaged : $outcome, $scratch);
        });
    }

    #[\Override]
    public function cover(string $path, int $width): DocumentCover
    {
        return ConfinedProgram::inScratch(self::SCRATCH, function (string $scratch) use ($path, $width): DocumentCover {
            [$outcome] = $this->unpackTexts($path, $scratch);
            $outcome = $outcome === DocumentOutcome::Done ? $this->runReader(BookReader::COVER, $path, $scratch, $this->readSeconds) : $outcome;
            if ($outcome !== DocumentOutcome::Done) {
                return new DocumentCover($outcome ?? DocumentOutcome::LimitReached);
            }
            foreach (Answers::lines($scratch . '/' . BookReader::COVERS, BookReader::MAX_COVERS, self::COVER_BYTES) as $picture) {
                if (is_int($picture)) {
                    ArchiveProgram::extract($path, $scratch, $scratch, self::FILE_BYTES, [$picture], $this->unpackSeconds);
                } elseif ($picture !== BookReader::EMBEDDED) {
                    continue;
                }
                [$file, $jpeg] = [$scratch . '/' . $picture, $scratch . '/cover.jpg'];
                if (is_file($file) && PageDrawing::draw($file, $jpeg, $width, PageDrawing::COVER_PIXELS, $scratch, $this->drawSeconds)) {
                    return new DocumentCover(DocumentOutcome::Done, (string) file_get_contents($jpeg));
                }
                @unlink($file);
            }

            return new DocumentCover(DocumentOutcome::Damaged);
        });
    }

    #[\Override]
    public function prepare(string $path, string $directory, callable $follow): ?DocumentOutcome
    {
        $deadline = hrtime(true) + $this->bookSeconds * 1_000_000_000;
        // The caller asks its owner only now and then, so an answer false must be kept.
        $goesOn = true;
        $continue = static function () use ($follow, &$goesOn): bool {
            return $goesOn = $goesOn && $follow();
        };
        // What the programs write is limited; the finished book lies beside it.
        [$scratch, $prepared] = [$directory . '/scratch', $directory . '/' . self::PREPARED];
        self::createFolder($scratch);
        [$outcome, $entries] = $this->unpackTexts($path, $scratch, $deadline, $continue);
        $outcome = $outcome === DocumentOutcome::Done && self::isCut($path) ? DocumentOutcome::Damaged : $outcome;
        if ($outcome !== DocumentOutcome::Done) {
            return $outcome;
        }
        self::createFolder($scratch . '/' . Files::HEADS);
        foreach (['', '/' . Styles::FOLDER, '/' . Resources::FOLDER] as $folder) {
            // The web server reads what lies here.
            self::createFolder($scratch . '/' . BookReader::PREPARED . $folder, 0755);
        }
        if ($entries->binaries !== []) {
            // A picture that the archive does not give is missing in the book, as it is in the archive.
            $heads = $scratch . '/' . Files::HEADS;
            $outcome = ArchiveProgram::extract($path, $scratch, $heads, Files::HEAD_BYTES, $entries->binaries, self::secondsUntil($deadline, $this->unpackSeconds), $continue);
            if (self::endsWork($outcome)) {
                return $outcome;
            }
        }
        $outcome = $this->runReader(BookReader::PREPARE, $path, $scratch, self::secondsUntil($deadline, $this->readSeconds), $continue);
        if ($outcome !== DocumentOutcome::Done) {
            return $outcome;
        }
        $wanted = self::wanted($scratch . '/' . BookReader::RESOURCES, $entries);
        if (!@rename($scratch . '/' . BookReader::PREPARED, $prepared)) {
            throw new RuntimeException('A prepared book could not be moved.');
        }
        self::remove($scratch . '/' . Files::TEXTS);

        return $this->unpackResources($path, $scratch, $prepared, $wanted, $entries->sizes, $deadline, $continue);
    }

    /**
     * @param null|callable(): bool $continue
     *
     * @return array{?DocumentOutcome, BookEntries} null when `$continue` stopped the work
     */
    private function unpackTexts(string $path, string $scratch, ?int $deadline = null, ?callable $continue = null): array
    {
        $none = BookEntries::read('', 0);
        if (@file_get_contents($path, length: strlen(self::ZIP)) !== self::ZIP) {
            return [DocumentOutcome::Damaged, $none];
        }
        $deadline ??= hrtime(true) + 2 * $this->unpackSeconds * 1_000_000_000;
        $list = $scratch . '/' . Files::LIST;
        $outcome = ArchiveProgram::list($path, $scratch, $list, self::secondsUntil($deadline, $this->unpackSeconds), $continue);
        if ($outcome !== DocumentOutcome::Done) {
            return [$outcome, $none];
        }
        $entries = BookEntries::read((string) file_get_contents($list), Files::TEXT_BYTES + 1);
        if (count($entries->sizes) > self::MAX_ENTRIES || $entries->textBytes > self::TEXT_BYTES) {
            return [DocumentOutcome::LimitReached, $entries];
        }
        if ($entries->texts === []) {
            return [DocumentOutcome::Damaged, $entries];
        }
        $texts = $scratch . '/' . Files::TEXTS;
        self::createFolder($texts);
        $outcome = ArchiveProgram::extract($path, $scratch, $texts, Files::TEXT_BYTES + 1, $entries->texts, self::secondsUntil($deadline, $this->unpackSeconds), $continue);

        // The reader looks whether the documents are whole. A style that is not is read as far as it goes.
        return [self::endsWork($outcome) ? $outcome : DocumentOutcome::Done, $entries];
    }

    /**
     * Unpacks the pictures and fonts that the sections and styles name, in parts that fit into the scratch folder.
     *
     * @param array<int, array{entry: int, name: string, key: ?string, scrambled: int}> $wanted   by the number of the entry
     * @param array<int, int|null>                                                      $sizes
     * @param callable(): bool                                                          $continue
     */
    private function unpackResources(string $path, string $scratch, string $prepared, array $wanted, array $sizes, int $deadline, callable $continue): ?DocumentOutcome
    {
        $bytes = 0;
        foreach (self::parts($wanted, $sizes) as $part) {
            $outcome = ArchiveProgram::extract($path, $scratch, $scratch, self::FILE_BYTES, array_keys($part), self::secondsUntil($deadline, $this->unpackSeconds), $continue);
            if (self::endsWork($outcome)) {
                return $outcome;
            }
            foreach ($part as $number => $resource) {
                $file = $scratch . '/' . $number;
                $size = is_file($file) ? (int) filesize($file) : self::FILE_BYTES;
                if ($size >= self::FILE_BYTES) {
                    @unlink($file);
                    continue;
                }
                $bytes += $size;
                if ($resource['key'] !== null) {
                    self::unscramble($file, (string) hex2bin($resource['key']), $resource['scrambled']);
                }
                if (!@chmod($file, 0644) || !@rename($file, $prepared . '/' . $resource['name'])) {
                    throw new RuntimeException('A file of a book could not be moved.');
                }
            }
            if ($bytes > self::BOOK_BYTES || hrtime(true) >= $deadline) {
                return DocumentOutcome::LimitReached;
            }
            if (!$continue()) {
                return null;
            }
        }

        return DocumentOutcome::Done;
    }

    /**
     * @param array<int, array{entry: int, name: string, key: ?string, scrambled: int}> $wanted
     * @param array<int, int|null>                                                      $sizes
     *
     * @return iterable<non-empty-array<int, array{entry: int, name: string, key: ?string, scrambled: int}>>
     */
    private static function parts(array $wanted, array $sizes): iterable
    {
        $part = [];
        $filled = 0;
        foreach ($wanted as $number => $resource) {
            $size = min($sizes[$number] ?? self::FILE_BYTES, self::FILE_BYTES);
            if ($part !== [] && $filled + $size > self::PART_BYTES) {
                yield $part;
                [$part, $filled] = [[], 0];
            }
            $part[$number] = $resource;
            $filled += $size;
        }
        if ($part !== []) {
            yield $part;
        }
    }

    private static function unscramble(string $file, string $key, int $bytes): void
    {
        $start = (string) file_get_contents($file, length: $bytes);
        $handle = fopen($file, 'r+b');
        if ($handle === false || fwrite($handle, Protection::unscramble($start, $key, $bytes)) !== strlen($start) || !fclose($handle)) {
            throw new RuntimeException('A font of a book could not be restored.');
        }
    }

    /**
     * @param null|callable(): bool $continue
     *
     * @return DocumentOutcome|null null when `$continue` stopped the reader
     */
    private function runReader(string $task, string $path, string $scratch, int $seconds, ?callable $continue = null): ?DocumentOutcome
    {
        $stopped = false;
        $result = ConfinedProgram::readBook($task, $scratch, $seconds, static function () use ($continue, &$stopped): bool {
            $stopped = $stopped || ($continue !== null && !$continue());

            return !$stopped;
        });
        if ($stopped) {
            return null;
        }
        $outcome = ConfinedProgram::outcome($result);
        if ($outcome !== null) {
            return $outcome;
        }
        $code = ReaderOutcome::tryFrom($result['code']);
        if ($code === ReaderOutcome::Fault) {
            $this->logger->error('The reader of books failed at {path}: {reason}', ['path' => $path, 'reason' => trim($result['error'])]);
        }

        return match (true) {
            $code === ReaderOutcome::Done => DocumentOutcome::Done,
            $code === ReaderOutcome::Protected => DocumentOutcome::Encrypted,
            $code === ReaderOutcome::LimitReached, preg_match(self::NO_MEMORY, $result['error']) === 1 => DocumentOutcome::LimitReached,
            $code === ReaderOutcome::NoSpace => throw new RuntimeException('The reader of books could not write: ' . trim($result['error'])),
            $code !== null, ConfinedProgram::isCrash($result['code']) => DocumentOutcome::Damaged,
            default => throw new RuntimeException('The reader of books could not run: ' . trim($result['error'])),
        };
    }

    /**
     * A ZIP ends with its directory and a record of where that is. One that was cut has lost them: the archive
     * reader goes through it from the start then, and nothing in it says what is missing.
     */
    private static function isCut(string $path): bool
    {
        $from = max(0, (int) filesize($path) - self::ZIP_END_BYTES);
        $tail = (string) file_get_contents($path, offset: $from);
        $at = strrpos($tail, self::ZIP_END);
        $record = $at === false ? false : @unpack('Vbytes/Voffset', $tail, $at + 12);
        if ($record === false) {
            return true;
        }
        if (max($record) === self::ZIP64_ELSEWHERE) {
            return !str_contains($tail, self::ZIP64_END);
        }
        $end = $from + (int) $at;
        $isDirectory = static fn(int $offset): bool => $offset > 0 && file_get_contents($path, offset: $offset, length: strlen(self::ZIP_DIRECTORY)) === self::ZIP_DIRECTORY;

        // An archive in the archive has such a record, too, but its numbers mean nothing here.
        return $record['offset'] + $record['bytes'] > $end || !($isDirectory($record['offset']) || $isDirectory($end - $record['bytes']));
    }

    /** Whether nothing more can come of the archive. A damaged entry leaves the others. */
    private static function endsWork(?DocumentOutcome $outcome): bool
    {
        return $outcome !== DocumentOutcome::Done && $outcome !== DocumentOutcome::Damaged;
    }

    /**
     * The pictures and fonts that the reader asks for, in the order of the archive. A book that had taken the
     * reader over could name another place than its own, or a font without an end.
     *
     * @return array<int, array{entry: int, name: string, key: ?string, scrambled: int}> by the number of the entry
     */
    private static function wanted(string $file, BookEntries $entries): array
    {
        $wanted = [];
        foreach (Answers::lines($file, self::MAX_ENTRIES, self::RESOURCE_BYTES) as $resource) {
            [$entry, $name, $key, $scrambled] = [$resource['entry'] ?? null, $resource['name'] ?? null, $resource['key'] ?? null, $resource['scrambled'] ?? null];
            $isPossible = is_int($entry) && array_key_exists($entry, $entries->sizes)
                && is_string($name) && preg_match(self::RESOURCE, $name) === 1
                && ($key === null || (is_string($key) && preg_match(self::KEY, $key) === 1))
                && is_int($scrambled) && $scrambled >= 0 && $scrambled <= Protection::MAX_SCRAMBLED_BYTES;
            if (!$isPossible) {
                throw Answers::refusal();
            }
            $wanted[$entry] = ['entry' => $entry, 'name' => $name, 'key' => $key, 'scrambled' => $scrambled];
        }
        ksort($wanted);

        return $wanted;
    }

    private static function createFolder(string $folder, int $mode = 0700): void
    {
        if (!mkdir($folder, $mode)) {
            throw new RuntimeException('A folder for the files of a book could not be created.');
        }
    }

    private static function remove(string $folder): void
    {
        foreach (glob($folder . '/*') ?: [] as $file) {
            @unlink($file);
        }
    }

    private static function secondsUntil(int $deadline, int $most): int
    {
        return max(1, min($most, (int) ceil(($deadline - hrtime(true)) / 1e9)));
    }
}
