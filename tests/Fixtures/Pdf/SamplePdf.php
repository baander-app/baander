<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Pdf;

use InvalidArgumentException;

/**
 * Writes small PDF documents as strings, one text per page. The catalog stands last, so a reader
 * that rebuilds a broken cross-reference table cannot open the start of a file alone.
 */
final class SamplePdf
{
    /** The padding that the standard security handler appends to a password. */
    private const string PASSWORD_PADDING = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    private const string ID = 'baander sample 1';

    /**
     * Pages of 595 by 842 points with the given texts in Helvetica, which the file does not embed.
     *
     * @param non-empty-list<string> $texts       a text per page, in characters of Windows-1252
     * @param string|null            $cover       names a pattern of 17 by 16 grey cells behind the text of page 1:
     *                                            one name always draws one picture, two names draw different ones
     * @param string                 $pageEntries further entries of each page's dictionary, such as `/Rotate 90`;
     *                                            a repeated key replaces the default
     */
    public static function document(array $texts, ?string $cover = null, string $pageEntries = ''): string
    {
        $contents = array_map(self::text(...), $texts);
        $contents[0] = ($cover === null ? '' : self::pattern($cover) . '0 g ') . $contents[0];

        return self::write($contents, $pageEntries, null);
    }

    /**
     * The same pages, of which those behind the first take a program seconds each: a test can then see that it ends before
     * the last one, also on a busy computer.
     *
     * @param non-empty-list<string> $texts
     */
    public static function slowBehindTheFirst(array $texts): string
    {
        $work = str_repeat("0.9 g 0 0 595 842 re f\n", 50);
        $contents = array_map(self::text(...), $texts);
        $slow = array_map(static fn (string $content): string => $work . '0 g ' . $content, array_slice($contents, 1));

        return self::write([$contents[0], ...$slow], '', null);
    }

    /**
     * One such page whose words stand where they are told to, each in a color of its own.
     *
     * @param list<array{string, int, int, array{float, float, float}}> $words       the text, the left end of its
     *                                                                              base line in points from the lower
     *                                                                              left corner, and the color
     * @param string                                                    $pageEntries as for document()
     */
    public static function placed(array $words, string $pageEntries = ''): string
    {
        $content = array_map(static fn (array $word): string => vsprintf('%.3F %.3F %.3F rg ', $word[3]) . self::text($word[0], $word[1], $word[2], 20), $words);

        return self::write([implode("\n", $content)], $pageEntries, null);
    }

    /**
     * Such pages that hold nothing but a picture each, as a scanner makes them.
     *
     * @param non-empty-list<string> $jpegs in color
     */
    public static function scanned(array $jpegs): string
    {
        return self::write(array_map(static function (string $jpeg): string {
            [$width, $height] = getimagesizefromstring($jpeg) ?: throw new InvalidArgumentException('The picture is no JPEG.');

            return "q 595 0 0 842 0 0 cm\nBI /W {$width} /H {$height} /CS /RGB /BPC 8 /F /DCT ID {$jpeg}\nEI Q";
        }, $jpegs), '', null);
    }

    /**
     * The same pages, encrypted with 40-bit RC4. An empty password gives a file that opens without
     * asking and only forbids changes.
     *
     * @param non-empty-list<string> $texts
     */
    public static function encrypted(array $texts, string $password): string
    {
        return self::write(array_map(self::text(...), $texts), '', $password);
    }

    /**
     * The first half of a document, which holds its signature but no catalog.
     *
     * @param non-empty-list<string> $texts
     */
    public static function truncated(array $texts): string
    {
        $document = self::document($texts);
        $half = intdiv(strlen($document), 2);

        return substr($document, 0, $half);
    }

    /** @param non-empty-list<string> $contents what each page draws */
    private static function write(array $contents, string $pageEntries, ?string $password): string
    {
        [$key, $encryption] = $password === null ? [null, ''] : self::encryption($password);
        $objects = [];
        $pages = [];
        foreach ($contents as $index => $content) {
            $page = 4 + $index * 2;
            $pages[] = $page . ' 0 R';
            if ($key !== null) {
                $number = substr(pack('V', $page + 1), 0, 3);
                $objectKey = substr(md5($key . $number . "\0\0", true), 0, 10);
                $content = self::rc4($objectKey, $content);
            }
            $objects[$page + 1] = sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($content), $content);
            $objects[$page] = sprintf(
                '<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R /MediaBox [0 0 595 842] %s >>',
                $page + 1,
                $pageEntries,
            );
        }
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[2] = sprintf('<< /Type /Pages /Count %d /Kids [%s] >>', count($pages), implode(' ', $pages));
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';

        $document = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($document);
            $document .= sprintf("%d 0 obj\n%s\nendobj\n", $number, $body);
        }
        ksort($offsets);
        $size = count($offsets) + 1;
        $table = strlen($document);
        $document .= sprintf("xref\n0 %d\n0000000000 65535 f \n", $size);
        foreach ($offsets as $offset) {
            $document .= sprintf("%010d 00000 n \n", $offset);
        }

        return $document . sprintf(
            "trailer\n<< /Size %d /Root 1 0 R /ID [<%2\$s> <%2\$s>] %3\$s >>\nstartxref\n%4\$d\n%%%%EOF\n",
            $size,
            bin2hex(self::ID),
            $encryption,
            $table,
        );
    }

    private static function text(string $text, int $left = 60, int $base = 60, int $size = 24): string
    {
        $encoded = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');

        return sprintf('BT /F1 %d Tf %d %d Td (%s) Tj ET', $size, $left, $base, addcslashes($encoded, '()\\'));
    }

    private static function pattern(string $name): string
    {
        $cells = '';
        for ($cell = 0; $cell < 17 * 16; ++$cell) {
            $grey = ord(hash('xxh3', $name . "\0" . $cell, true)[0]) / 255;
            $cells .= sprintf("%.3F g %d %.3F 35 52.625 re f\n", $grey, $cell % 17 * 35, intdiv($cell, 17) * 52.625);
        }

        return $cells;
    }

    /**
     * Revision 2 of the standard security handler, with one password for owner and reader.
     *
     * @return array{string, string} the file key and the trailer's entry
     */
    private static function encryption(string $password): array
    {
        $padded = substr($password . self::PASSWORD_PADDING, 0, 32);
        $ownerKey = substr(md5($padded, true), 0, 5);
        $owner = self::rc4($ownerKey, $padded);
        $key = substr(md5($padded . $owner . pack('V', -44 & 0xFFFFFFFF) . self::ID, true), 0, 5);

        return [$key, sprintf(
            '/Encrypt << /Filter /Standard /V 1 /R 2 /P -44 /O <%s> /U <%s> >>',
            bin2hex($owner),
            bin2hex(self::rc4($key, self::PASSWORD_PADDING)),
        )];
    }

    private static function rc4(string $key, string $data): string
    {
        $state = range(0, 255);
        for ($i = 0, $j = 0; $i < 256; ++$i) {
            $j = ($j + $state[$i] + ord($key[$i % strlen($key)])) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
        }
        $result = '';
        for ($at = 0, $i = 0, $j = 0; $at < strlen($data); ++$at) {
            $i = ($i + 1) % 256;
            $j = ($j + $state[$i]) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
            $result .= $data[$at] ^ chr($state[($state[$i] + $state[$j]) % 256]);
        }

        return $result;
    }
}
