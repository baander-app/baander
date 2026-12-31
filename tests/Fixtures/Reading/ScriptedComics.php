<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Reading;

use App\Transcode\Application\Port\Document\ComicArchivePortInterface;
use App\Transcode\Application\Port\Document\ComicPages;
use App\Transcode\Application\Port\Document\DocumentCover;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\PageSize;
use LogicException;

/** Reads files that begin like a ZIP archive and go on with what the reader is to find in them. */
final class ScriptedComics implements ComicArchivePortInterface
{
    /** How many files were read. */
    public int $reads = 0;

    /**
     * @param string $cover names a pattern of grey cells: one name always draws one picture, two names draw different ones
     * @param string $info  the elements of its `ComicInfo.xml`
     */
    public static function file(int $pages, string $cover, string $info = ''): string
    {
        return "PK\x03\x04" . json_encode(['pages' => $pages, 'cover' => $cover, 'info' => $info === '' ? null : "<ComicInfo>{$info}</ComicInfo>"], JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function read(string $path): ComicPages
    {
        ++$this->reads;
        ['pages' => $pages, 'info' => $info] = self::contents($path);

        return new ComicPages(DocumentOutcome::Done, array_fill(0, $pages, new PageSize(1988.0, 3056.0)), $info);
    }

    #[\Override]
    public function cover(string $path, int $width): DocumentCover
    {
        return new DocumentCover(DocumentOutcome::Done, self::picture(self::contents($path)['cover']));
    }

    #[\Override]
    public function draw(string $path, array $pages, int $width, string $directory, callable $follow): never
    {
        throw new LogicException('An import draws no page but the cover.');
    }

    public static function picture(string $name): string
    {
        $picture = imagecreatetruecolor(170, 160);
        mt_srand(crc32($name));
        for ($cell = 0; $cell < 17 * 16; ++$cell) {
            $grey = mt_rand(0, 255);
            [$x, $y] = [$cell % 17 * 10, intdiv($cell, 17) * 10];
            imagefilledrectangle($picture, $x, $y, $x + 9, $y + 9, (int) imagecolorallocate($picture, $grey, $grey, $grey));
        }
        mt_srand();
        ob_start();
        imagejpeg($picture, quality: 95);

        return (string) ob_get_clean();
    }

    /** @return array{pages: int, cover: string, info: ?string} */
    private static function contents(string $path): array
    {
        return json_decode(substr((string) file_get_contents($path), 4), true, flags: JSON_THROW_ON_ERROR);
    }
}
