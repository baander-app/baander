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

    private const int MAX_ENTRIES = 10_000;

    private const int TEXT_BYTES = 64 * 1024 ** 2;

    /** The launcher's limit for a file of the archive reader. A picture or a font that reaches it is cut there, and left out. */
    private const int FILE_BYTES = 64 * 1024 ** 2;

    /** What all pictures and fonts of a book take together, so that no archive fills the disk. */
    private const int BOOK_BYTES = 1024 ** 3;

    private const int PART_BYTES = ConfinedProgram::SCRATCH_BYTES / 4 * 3;

    /** What PHP writes when its own limit or that of the launcher ends it. */
    private const string NO_MEMORY = '/\bAllowed memory size of |^Out of memory/m';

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

            return BookFacts::read($outcome, $scratch . '/' . BookReader::BOOK, $scratch . '/' . BookReader::SECTIONS);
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
            foreach (self::answer($scratch . '/' . BookReader::COVERS) as $picture) {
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
        $wanted = self::wanted($scratch . '/' . BookReader::RESOURCES);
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

        // What a damaged entry gave before its fault is read as far as it goes.
        return [self::endsWork($outcome) ? $outcome : DocumentOutcome::Done, $entries];
    }

    /**
     * Unpacks the pictures and fonts that the sections and styles name, in parts that fit into the scratch folder.
     *
     * @param list<array{entry: int, name: string, key: ?string, scrambled: int}> $wanted
     * @param array<int, int|null>                                                $sizes
     * @param callable(): bool                                                    $continue
     */
    private function unpackResources(string $path, string $scratch, string $prepared, array $wanted, array $sizes, int $deadline, callable $continue): ?DocumentOutcome
    {
        $wanted = array_column($wanted, null, 'entry');
        ksort($wanted);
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
            $code !== null, ConfinedProgram::isCrash($result['code']) => DocumentOutcome::Damaged,
            default => throw new RuntimeException('The reader of books could not run: ' . trim($result['error'])),
        };
    }

    /** Whether nothing more can come of the archive. A damaged entry leaves the others. */
    private static function endsWork(?DocumentOutcome $outcome): bool
    {
        return $outcome !== DocumentOutcome::Done && $outcome !== DocumentOutcome::Damaged;
    }

    /**
     * The pictures and fonts that the reader asks for. A book that had taken the reader over could name another
     * place than its own.
     *
     * @return list<array{entry: int, name: string, key: ?string, scrambled: int}>
     */
    private static function wanted(string $file): array
    {
        $wanted = self::answer($file);
        foreach ($wanted as $resource) {
            if (!is_int($resource['entry']) || $resource['entry'] < 0 || preg_match(self::RESOURCE, (string) $resource['name']) !== 1) {
                throw new RuntimeException('The reader of books asked for a file that no book can have.');
            }
        }

        return $wanted;
    }

    /** @return list<mixed> */
    private static function answer(string $file): array
    {
        return json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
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
