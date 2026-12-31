<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;
use Throwable;

/**
 * The program that reads what was unpacked of a book, in a process of its own: bin/book-reader.php starts it.
 * It gets a folder with the files that Files names and writes its answers there.
 *
 * @phpstan-import-type Entry from Contents
 */
final class BookReader
{
    public const string FACTS = 'facts';
    public const string COVER = 'cover';
    public const string PREPARE = 'prepare';

    /**
     * The answers, as lines of JSON that the caller can read one by one: what the package says; where the back
     * matter begins, and a line for each chapter; the covers to try; and what is still to be unpacked. A section is
     * a line, the bytes of its text, and the places of its blocks as little-endian numbers of 32 bits.
     */
    public const string BOOK = 'book.json';
    public const string CHAPTERS = 'chapters.json';
    public const string SECTIONS = 'sections';
    public const string COVERS = 'covers.json';
    public const string RESOURCES = 'resources.json';

    /** The folder of the prepared form, whose own folders are there when the reader starts. */
    public const string PREPARED = 'prepared';

    /** A picture that a cover holds in itself, written beside the answers. */
    public const string EMBEDDED = 'embedded-cover';

    public const int MAX_COVERS = 5;

    /** The import holds the text and the contents of a whole book, in a process with 128 MiB for everything. */
    public const int MAX_TEXT_BYTES = 32 * 1024 ** 2;
    public const int MAX_BLOCKS = 500_000;
    public const int MAX_CHAPTER_BYTES = 8 * 1024 ** 2;

    /** A first page with more characters than this is no cover, even if a picture is on it. */
    private const int COVER_CHARACTERS = 200;

    private readonly Files $files;

    private readonly Package $package;

    private readonly Protection $protection;

    private function __construct(private readonly string $directory)
    {
        $this->files = new Files($directory);
        $this->protection = Protection::read($this->files);
        $this->package = Package::read($this->files);
    }

    /** @param list<string> $arguments */
    public static function main(array $arguments): int
    {
        [$task, $directory] = $arguments + ['', ''];
        try {
            self::run($task, $directory);

            return ReaderOutcome::Done->value;
        } catch (UnreadableBookException $end) {
            fwrite(STDERR, $end->getMessage() . "\n");

            return $end->outcome->value;
        } catch (Throwable $fault) {
            fwrite(STDERR, sprintf("%s: %s in %s:%d\n", $fault::class, $fault->getMessage(), basename($fault->getFile()), $fault->getLine()));

            return ReaderOutcome::Fault->value;
        }
    }

    /** @throws UnreadableBookException */
    public static function run(string $task, string $directory): void
    {
        $reader = new self($directory);
        match ($task) {
            self::FACTS => $reader->facts(),
            self::COVER => $reader->covers(),
            self::PREPARE => $reader->prepare(),
            default => throw new UnreadableBookException(ReaderOutcome::Fault, 'an unknown task'),
        };
    }

    private function facts(): void
    {
        $metadata = $this->package->metadata;
        $book = [
            'title' => $metadata->title,
            'authors' => $metadata->authors,
            'series' => $metadata->series,
            'number' => $metadata->number,
            'language' => $metadata->language,
            'year' => $metadata->year,
            'publisher' => $metadata->publisher,
            'description' => $metadata->description,
            'identifier' => $metadata->identifiers[0] ?? null,
            'rightToLeft' => $this->package->isRightToLeft,
        ];
        // A protected or damaged book is listed with what it says of itself.
        $this->answer(self::BOOK, [$book]);
        $this->assertReadable();

        $contents = Contents::read($this->files, $this->package);
        $wanted = [];
        foreach ([...$contents->entries, ...$contents->backMatter()] as $entry) {
            $wanted[$entry['file'] ?? ''][] = $entry['fragment'] ?? '';
        }
        $places = new Places();
        $sections = new Output($this->directory . '/' . self::SECTIONS);
        [, $writer] = $this->writer(null);
        [$bytes, $blocks] = [0, 0];
        foreach ($this->sections($writer) as $number => [$item, $section]) {
            $places->add($number, $item, $section, $wanted[$item->name] ?? []);
            $text = $section->count->contents();
            $bytes += strlen($text);
            if ($bytes > self::MAX_TEXT_BYTES) {
                throw new UnreadableBookException(ReaderOutcome::LimitReached, 'the text is too long');
            }
            $starts = array_slice($section->count->blocks(), 0, self::MAX_BLOCKS - $blocks);
            $blocks += count($starts);
            $sections->append(self::json([
                'text' => strlen($text),
                'blocks' => count($starts),
                'linear' => $item->isLinear,
                'size' => $section->size,
                'side' => $item->isFixed ? $item->side : null,
            ]) . "\n" . $text . pack('V*', ...$starts));
        }
        $sections->close();
        $chapters = $contents->entries === [] ? $places->headings() : array_map(static fn(array $entry): array => [
            'title' => $entry['title'],
            'depth' => $entry['depth'],
            'place' => $places->of($entry['file'], $entry['fragment']),
        ], $contents->entries);
        $this->answer(self::CHAPTERS, [$places->backMatter($contents->backMatter()), ...$chapters], self::MAX_CHAPTER_BYTES);
    }

    private function prepare(): void
    {
        $this->assertReadable();
        $prepared = $this->directory . '/' . self::PREPARED;
        [$resources, $writer] = $this->writer($prepared);
        foreach ($this->sections($writer) as $number => [, $section]) {
            Output::write($prepared . '/' . $number . '.xhtml', $section->xhtml);
        }
        $this->answer(self::RESOURCES, $resources->wanted);
    }

    /**
     * @param string|null $directory of the prepared form; null for a caller that wants the facts alone
     *
     * @return array{Resources, SectionWriter}
     */
    private function writer(?string $directory): array
    {
        $numbers = [];
        foreach ($this->package->spine as $index => $item) {
            $numbers[$item->name] ??= $index + 1;
        }
        $resources = new Resources($this->files, $this->protection, $this->package->metadata->identifiers, $directory);
        $writer = new SectionWriter(
            $this->files,
            $resources,
            new Styles($this->files, $resources, $directory),
            $numbers,
            $this->package->metadata->language,
            isCounting: $directory === null,
        );
        $resources->drawWith($writer->drawing(...));

        return [$resources, $writer];
    }

    /** @return iterable<int, array{SpineItem, WrittenSection}> by the number of the section */
    private function sections(SectionWriter $writer): iterable
    {
        foreach ($this->package->spine as $index => $item) {
            yield $index + 1 => [$item, $writer->section($item)];
        }
    }

    private function assertReadable(): void
    {
        $isProtected = $this->protection->covers($this->package->name)
            || array_any($this->package->spine, fn(SpineItem $item): bool => $this->protection->covers($item->name));
        if ($isProtected) {
            throw new UnreadableBookException(ReaderOutcome::Protected, 'the book is protected');
        }
        $isWhole = fn(SpineItem $item): bool => $item->kind === 'picture' || $this->files->isWhole($item->name);
        if ($this->package->spine === [] || !$this->files->isWhole($this->package->name) || !array_all($this->package->spine, $isWhole)) {
            throw new UnreadableBookException(ReaderOutcome::Damaged, 'a part of the text is missing');
        }
    }

    /** The pictures that can be the cover, the best first: numbers in the archive, or the name of a file that is written here. */
    private function covers(): void
    {
        $covers = [];
        foreach ($this->package->covers() as $item) {
            $picture = $item->kind() === 'picture' ? $item->name : $this->pictureIn($item);
            if ($picture === self::EMBEDDED) {
                $covers[] = $picture;
            } elseif ($picture !== null && !$this->protection->covers($picture)) {
                $covers[] = $this->files->number($picture);
            }
        }
        $covers = array_unique($covers) |> array_values(...);
        $this->answer(self::COVERS, array_slice($covers, 0, self::MAX_COVERS));
    }

    private function pictureIn(PackageItem $item): ?string
    {
        $text = $item->kind() === null || $this->protection->covers($item->name) || !$this->files->isText($item->name) ? null : $this->files->text($item->name);
        $document = $text === null ? null : Markup::document($text);
        if ($document === null || mb_strlen(Contents::label($document->getElementsByTagNameNS('*', 'body')->item(0)), 'UTF-8') > self::COVER_CHARACTERS) {
            return null;
        }
        foreach ([['img', 'src'], ['image', 'href']] as [$name, $attribute]) {
            $picture = $document->getElementsByTagNameNS('*', $name)->item(0);
            $address = $picture?->getAttribute($attribute) ?? $picture?->getAttributeNS(AllowedNodes::XLINK, $attribute) ?? $picture?->getAttribute('xlink:' . $attribute);
            $data = $address === null ? null : Resources::data($address);
            if ($data !== null) {
                // Two items can name the same page.
                @unlink($this->directory . '/' . self::EMBEDDED);
                Output::write($this->directory . '/' . self::EMBEDDED, $data[1]);

                return self::EMBEDDED;
            }
            $file = $address === null ? null : $this->files->find(Address::of($address, $item->name));
            if ($file !== null) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @param list<mixed> $answer a value for each line
     * @param int         $bytes  what the lines may take together; the rest is left out
     */
    private function answer(string $name, array $answer, int $bytes = PHP_INT_MAX): void
    {
        $output = new Output($this->directory . '/' . $name);
        foreach ($answer as $value) {
            $line = self::json($value) . "\n";
            $bytes -= strlen($line);
            if ($bytes < 0) {
                break;
            }
            $output->append($line);
        }
        $output->close();
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
