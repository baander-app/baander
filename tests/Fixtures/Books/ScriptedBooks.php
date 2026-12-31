<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Books;

use App\Tests\Fixtures\Reading\ScriptedComics;
use App\Transcode\Application\Port\Document\BookChapter;
use App\Transcode\Application\Port\Document\BookContents;
use App\Transcode\Application\Port\Document\BookDocumentPortInterface;
use App\Transcode\Application\Port\Document\BookPlace;
use App\Transcode\Application\Port\Document\BookSection;
use App\Transcode\Application\Port\Document\BookStatement;
use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PageSize;
use App\Transcode\Application\Port\Document\PreparedBookFile;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use Throwable;

/** Reads files that begin like a ZIP archive and go on with what the reader is to find in them, and prepares them. */
final class ScriptedBooks implements BookDocumentPortInterface, PreparedBooksInterface
{
    /** How many files were read. */
    public int $reads = 0;

    /** @var list<string> the keys of the books that were opened */
    public array $opened = [];

    /** What the preparation of a book ends with. */
    public ?Throwable $failure = null;

    /**
     * @param array<string, mixed>                       $statement as BookStatement takes it, with the authors as names
     * @param list<string|array{text: string, ...}>      $sections  each as its text, or as BookSection takes it
     * @param list<array{0: string, 1?: int, 2?: int, 3?: int}> $chapters title, section, character and depth
     * @param array{int, int}|null                       $backMatter
     * @param ?string                                    $cover     names a pattern of grey cells
     */
    public static function script(
        array $statement,
        array $sections,
        array $chapters = [],
        ?array $backMatter = null,
        ?string $cover = null,
        DocumentOutcome $outcome = DocumentOutcome::Done,
    ): string {
        return "PK\x03\x04" . json_encode([
            'statement' => $statement,
            'sections' => array_map(static fn (string|array $section): array => is_string($section) ? ['text' => $section] : $section, $sections),
            'chapters' => $chapters,
            'backMatter' => $backMatter,
            'cover' => $cover,
            'outcome' => $outcome->value,
        ], JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function read(string $path): BookContents
    {
        ++$this->reads;
        $file = self::contents($path);
        $statement = new BookStatement(...[
            ...$file['statement'],
            'authors' => array_map(static fn (string $name): array => ['name' => $name, 'sort' => null], $file['statement']['authors'] ?? []),
        ]);
        $outcome = DocumentOutcome::from($file['outcome']);
        if ($outcome !== DocumentOutcome::Done) {
            return new BookContents($outcome, $statement);
        }

        return new BookContents(
            $outcome,
            $statement,
            array_map(static fn (array $section): BookSection => new BookSection(...[
                ...$section,
                'fixedSize' => isset($section['fixedSize']) ? new PageSize(...$section['fixedSize']) : null,
            ]), $file['sections']),
            array_map(static fn (array $chapter): BookChapter => new BookChapter(
                $chapter[0],
                $chapter[3] ?? 0,
                isset($chapter[1]) ? new BookPlace($chapter[1], $chapter[2] ?? 0) : null,
            ), $file['chapters']),
            $file['backMatter'] === null ? null : new BookPlace(...$file['backMatter']),
        );
    }

    #[\Override]
    public function cover(string $path, int $width): DocumentCover
    {
        $cover = self::contents($path)['cover'];

        return $cover === null
            ? new DocumentCover(DocumentOutcome::Damaged)
            : new DocumentCover(DocumentOutcome::Done, ScriptedComics::picture($cover));
    }

    #[\Override]
    public function open(DocumentSource $source): void
    {
        $this->opened[] = $source->key;
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    /** Each section as its text, and one style sheet. */
    #[\Override]
    public function file(DocumentSource $source, string $name): ?PreparedBookFile
    {
        $this->open($source);
        $sections = self::contents($source->path)['sections'];
        [$content, $type] = match (true) {
            $name === 's/1.css' => ['p { color: black }', 'text/css'],
            str_ends_with($name, '.xhtml') => [$sections[(int) $name - 1]['text'] ?? null, 'application/xhtml+xml'],
            default => [null, ''],
        };
        if ($content === null) {
            return null;
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'prepared-book-');
        file_put_contents($path, $content);

        return new PreparedBookFile($path, $type);
    }

    /** @return array{statement: array<string, mixed>, sections: list<array{text: string, ...}>, chapters: list<array{0: string, 1?: int, 2?: int, 3?: int}>, backMatter: ?array{int, int}, cover: ?string, outcome: string} */
    private static function contents(string $path): array
    {
        return json_decode(substr((string) file_get_contents($path), 4), true, flags: JSON_THROW_ON_ERROR);
    }
}
