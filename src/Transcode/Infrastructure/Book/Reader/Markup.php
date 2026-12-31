<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;
use Dom\Document;
use Dom\HTMLDocument;
use Dom\XMLDocument;
use DOMException;

/**
 * Parses the documents of a book. The parser of XML gets no document type and no entity, so nothing in a
 * file can name another one or grow.
 */
final class Markup
{
    private const string DECLARED_ENCODING = '/^\s*<\?xml[^>]*?\sencoding\s*=\s*["\']([A-Za-z0-9._:-]+)["\']/';

    private const string DOCUMENT_TYPE = '~\G<!DOCTYPE(?:[^\[>"\']++|"[^"]*+"|\'[^\']*+\')*+(?:\[(?:[^\]"\'<]++|"[^"]*+"|\'[^\']*+\'|<!--(?:[^-]++|-(?!->))*+-->|<)*+\]\s*+)?+>~i';

    private const string COMMENT = '<!--(?:[^-]++|-(?!->))*+-->';
    private const string INSTRUCTION = '<\?(?:[^?]++|\?(?!>))*+\?>';
    private const string CHARACTER_DATA = '<!\[CDATA\[(?:[^\]]++|\](?!\]>))*+\]\]>';

    private const string ENTITY = '~' . self::COMMENT . '|' . self::INSTRUCTION . '|' . self::CHARACTER_DATA . '|&(?:([A-Za-z][A-Za-z0-9]*)|#(1[2-5][0-9]));~';

    private const array XML_ENTITIES = ['amp', 'lt', 'gt', 'quot', 'apos'];

    /** Characters that XML does not allow, written in UTF-8. */
    private const string FORBIDDEN = '/[\x00-\x08\x0B\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/';

    private const string EMPTY_TAG = '~<([a-zA-Z][^\s/>]*+)((?:[^<>"\'/]++|"[^"]*+"|\'[^\']*+\'|/(?!>))*+)/>~';
    private const array VOID_ELEMENTS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    private const int NO_MEMORY = 2;

    /** A document that a reader sees. One that is no well-formed XML is read as a browser reads HTML. */
    public static function document(string $bytes): Document
    {
        $xml = self::withoutEntities(self::withoutProlog(self::utf8($bytes)));

        return self::parse($xml) ?? self::parseHtml($xml);
    }

    /** A document for programs, of which a damaged one is read as far as it goes. */
    public static function data(string $bytes): ?XMLDocument
    {
        $xml = self::withoutEntities(self::withoutProlog(self::utf8($bytes)));

        return self::parse($xml) ?? self::parse($xml, LIBXML_RECOVER);
    }

    /**
     * The addresses of the sheets that stand before the document, as SVG names them.
     *
     * @return list<string>
     */
    public static function styleSheets(string $bytes): array
    {
        $head = self::utf8(substr($bytes, 0, 4096));
        preg_match_all('/<\?xml-stylesheet\s([^?]*)\?>/', $head, $instructions);
        $addresses = [];
        foreach ($instructions[1] as $attributes) {
            if (!str_contains($attributes, 'alternate="yes"') && preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $attributes, $match) === 1) {
                $addresses[] = html_entity_decode($match[1] . ($match[2] ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }

        return $addresses;
    }

    /** By the byte order mark, then by what the file declares; everything else is read as UTF-8. */
    public static function utf8(string $bytes, ?string $declared = null): string
    {
        $marked = match (true) {
            str_starts_with($bytes, "\xEF\xBB\xBF") => ['UTF-8', 3],
            str_starts_with($bytes, "\xFE\xFF") => ['UTF-16BE', 2],
            str_starts_with($bytes, "\xFF\xFE") => ['UTF-16LE', 2],
            str_starts_with($bytes, "\0<\0") => ['UTF-16BE', 0],
            str_starts_with($bytes, "<\0") => ['UTF-16LE', 0],
            default => null,
        };
        $declared ??= preg_match(self::DECLARED_ENCODING, substr($bytes, 0, 1024), $match) === 1 ? $match[1] : 'UTF-8';
        [$encoding, $mark] = $marked ?? [strtoupper($declared), 0];
        $text = match (true) {
            // A file that can be read this far is not written in 16 bits, whatever it says.
            $encoding === 'UTF-8', $marked === null && str_starts_with($encoding, 'UTF-16') => false,
            // As browsers do: nobody means the control characters by which the two differ.
            $encoding === 'ISO-8859-1', $encoding === 'US-ASCII', $encoding === 'ASCII' => iconv('WINDOWS-1252', 'UTF-8//IGNORE', $bytes),
            default => @iconv($encoding, 'UTF-8//IGNORE', substr($bytes, $mark)),
        };
        $text = $text === false || $text === '' ? mb_scrub(substr($bytes, $mark), 'UTF-8') : $text;

        return (string) preg_replace(self::FORBIDDEN, '', str_replace("\f", ' ', $text));
    }

    private static function withoutProlog(string $text): string
    {
        $at = 0;
        while (preg_match('~\G(?:\s++|' . self::COMMENT . '|' . self::INSTRUCTION . ')~', $text, $match, 0, $at) === 1
            || preg_match(self::DOCUMENT_TYPE, $text, $match, 0, $at) === 1
        ) {
            $at += strlen($match[0]);
        }

        return substr($text, $at);
    }

    private static function withoutEntities(string $text): string
    {
        return preg_replace_callback(self::ENTITY, static function (array $match): string {
            $name = $match[1] ?? '';
            $code = (int) ($match[2] ?? 0);
            if ($code >= 0x80 && $code <= 0x9F) {
                return self::windowsCharacter($code);
            }
            if ($name === '' || in_array($name, self::XML_ENTITIES, true)) {
                return $match[0];
            }
            $character = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return htmlspecialchars($character, ENT_QUOTES | ENT_XML1, 'UTF-8');
        }, $text) ?? throw new UnreadableBookException(ReaderOutcome::LimitReached, 'a document has too many parts');
    }

    /** Old books number the characters of Windows, as HTML allows and XML does not. */
    private static function windowsCharacter(int $code): string
    {
        $character = @iconv('WINDOWS-1252', 'UTF-8', chr($code));

        return $character === false || $character === '' ? '' : $character;
    }

    private static function parse(string $xml, int $options = 0): ?XMLDocument
    {
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $document = XMLDocument::createFromString($xml, LIBXML_NONET | LIBXML_COMPACT | $options);
        } catch (DOMException | \ValueError) {
            $document = null;
        }
        $error = libxml_get_last_error();
        if ($error !== false && $error->code === self::NO_MEMORY) {
            throw new UnreadableBookException(ReaderOutcome::LimitReached, 'a document needs too much memory');
        }

        return $document?->documentElement === null ? null : $document;
    }

    /** In HTML an empty tag opens its element, and a section of character data is a comment. */
    private static function parseHtml(string $xml): HTMLDocument
    {
        $html = preg_replace_callback(
            '~' . self::CHARACTER_DATA . '~',
            static fn(array $match): string => htmlspecialchars(substr($match[0], 9, -3), ENT_NOQUOTES | ENT_XML1, 'UTF-8'),
            $xml,
        );
        $html = preg_replace_callback(self::EMPTY_TAG, static fn(array $match): string => in_array(strtolower($match[1]), self::VOID_ELEMENTS, true)
            ? $match[0]
            : '<' . $match[1] . $match[2] . '></' . $match[1] . '>', $html ?? '');
        if ($html === null) {
            throw new UnreadableBookException(ReaderOutcome::LimitReached, 'a document has too many parts');
        }

        return HTMLDocument::createFromString('<!DOCTYPE html>' . $html, LIBXML_NOERROR, 'UTF-8');
    }
}
