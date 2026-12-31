<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Books;

use RuntimeException;
use ZipArchive;

/** Writes small EPUB books. Every name in them is made up. */
final class SampleBook
{
    public const string TITLE = 'Fyret ved Havet';

    /**
     * A book from its files, with the container that leads to `OEBPS/book.opf`.
     *
     * @param array<string, string> $files contents by name
     */
    public static function write(string $path, array $files): void
    {
        $files += [
            'mimetype' => 'application/epub+zip',
            'META-INF/container.xml' => '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
                . '<rootfile full-path="OEBPS/book.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
        ];
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The sample book could not be written.');
        }
        foreach ($files as $name => $contents) {
            $archive->addFromString((string) $name, $contents);
        }
        $archive->close();
    }

    /**
     * A package document.
     *
     * @param array<string, string> $items    media types by the name of the file, which is the id, too
     * @param list<string>          $spine    the names in reading order; `name linear="no"` adds an attribute
     * @param string                $metadata elements beside the title and the identifier
     * @param string                $rest     what follows the spine
     */
    public static function package(array $items, array $spine, string $metadata = '', string $rest = '', string $spineAttributes = '', string $title = self::TITLE): string
    {
        $manifest = '';
        foreach ($items as $name => $type) {
            [$type, $attributes] = explode(' ', $type, 2) + [1 => ''];
            $manifest .= '<item id="' . self::id($name) . '" href="' . $name . '" media-type="' . $type . '" ' . $attributes . '/>';
        }
        $references = '';
        foreach ($spine as $entry) {
            [$name, $attributes] = explode(' ', $entry, 2) + [1 => ''];
            $references .= '<itemref idref="' . self::id($name) . '" ' . $attributes . '/>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">'
            . '<dc:identifier id="uid">urn:uuid:6f0c7e52-3b7e-4d0a-9a53-0d5b0c1f7a11</dc:identifier><dc:title>' . $title . '</dc:title>' . $metadata . '</metadata>'
            . '<manifest>' . $manifest . '</manifest><spine ' . $spineAttributes . '>' . $references . '</spine>' . $rest . '</package>';
    }

    public static function section(string $body, string $head = '', string $attributes = ''): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE html><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" ' . $attributes
            . '><head><title>' . self::TITLE . '</title>' . $head . '</head><body>' . $body . '</body></html>';
    }

    private static function id(string $name): string
    {
        return 'i' . bin2hex($name);
    }
}
