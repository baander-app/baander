<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Books;

use App\Transcode\Application\Port\Document\BookContents;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Infrastructure\Book\BookFacts;
use App\Transcode\Infrastructure\Book\Reader\BookReader;
use Symfony\Component\Filesystem\Filesystem;

/** A book as the archive reader leaves it for the reader of books, which runs in this process here. */
final class UnpackedBook
{
    public readonly string $folder;

    /** @param array<string, string> $files contents by the name in the archive; the container is added */
    public function __construct(array $files)
    {
        $this->folder = sys_get_temp_dir() . '/baander-unpacked-' . bin2hex(random_bytes(8));
        foreach (['texts', 'heads', 'prepared/s', 'prepared/r'] as $folder) {
            mkdir($this->folder . '/' . $folder, 0700, true);
        }
        $files += ['META-INF/container.xml' => '<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/book.opf"/></rootfiles></container>'];
        $list = '';
        foreach (array_keys($files) as $number => $name) {
            $isBinary = preg_match('/\.(?:jpg|png|gif|ttf|otf|woff2?)$/', $name) === 1;
            file_put_contents($this->folder . '/' . ($isBinary ? 'heads' : 'texts') . '/' . $number, $isBinary ? substr($files[$name], 0, 64) : $files[$name]);
            $list .= $number . ' ' . strlen($files[$name]) . ' ' . bin2hex($name) . "\n";
        }
        file_put_contents($this->folder . '/entries', $list);
    }

    public function remove(): void
    {
        new Filesystem()->remove($this->folder);
    }

    public function read(): BookContents
    {
        BookReader::run(BookReader::FACTS, $this->folder);

        return BookFacts::read(DocumentOutcome::Done, $this->folder);
    }

    /** @return array<string, string> the prepared files by their names */
    public function prepare(): array
    {
        BookReader::run(BookReader::PREPARE, $this->folder);
        $files = [];
        foreach (glob($this->folder . '/prepared/{*,*/*}', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                $files[substr($file, strlen($this->folder . '/prepared/'))] = (string) file_get_contents($file);
            }
        }

        return $files;
    }

    /** @return list<array{entry: int, name: string, key: ?string, scrambled: int}> what is still to be unpacked, after prepare() */
    public function resources(): array
    {
        return array_map(
            static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($this->folder . '/' . BookReader::RESOURCES, FILE_IGNORE_NEW_LINES) ?: [],
        );
    }
}
