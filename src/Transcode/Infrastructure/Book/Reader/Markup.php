<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;
use Dom\Document;
use Dom\HTMLDocument;
use Dom\XMLDocument;
use DOMException;
use ValueError;

/**
 * Parses the documents of a book. The parser of XML gets no document type and no entity, so nothing in a
 * file can name another one or grow.
 */
final class Markup
{
    /**
     * What a name means, by the Encoding Standard: programs wrote the larger sets that grew out of the old ones,
     * and under their names. All others mean what they say.
     */
    private const array ENCODINGS = [
        'ISO-8859-1' => 'Windows-1252', 'ISO8859-1' => 'Windows-1252', 'ISO_8859-1' => 'Windows-1252', 'LATIN1' => 'Windows-1252', 'US-ASCII' => 'Windows-1252', 'ASCII' => 'Windows-1252',
        'ISO-8859-9' => 'Windows-1254', 'LATIN5' => 'Windows-1254', 'ISO-8859-11' => 'WINDOWS-874', 'TIS-620' => 'WINDOWS-874',
        'GB2312' => 'GB18030', 'GB_2312-80' => 'GB18030', 'CHINESE' => 'GB18030', 'GBK' => 'GB18030', 'X-GBK' => 'GB18030', 'CP936' => 'GB18030', 'BIG5' => 'BIG5-HKSCS', 'BIG-5' => 'BIG5-HKSCS',
        'SHIFT_JIS' => 'CP932', 'SHIFT-JIS' => 'CP932', 'SJIS' => 'CP932', 'X-SJIS' => 'CP932', 'MS_KANJI' => 'CP932', 'WINDOWS-31J' => 'CP932', 'EUC-JP' => 'CP51932',
        'EUC-KR' => 'CP949', 'KS_C_5601-1987' => 'CP949', 'KS_C_5601' => 'CP949', 'KOREAN' => 'CP949',
    ];

    /** The longest character of all encodings. */
    private const int CHARACTER_BYTES = 4;

    /** mbstring counts ways to pack bytes among its encodings, and some that guess. */
    private const string NO_ENCODING = '/^(?:BASE64|HTML.*|(?:X-)?UUENCODE|QPRINT|QUOTED-PRINTABLE|[78]BIT|BINARY|AUTO|PASS|UTF-?7.*)$/D';

    private const string DECLARED_ENCODING = '/^\s*<\?xml[^>]*?\sencoding\s*=\s*["\']([A-Za-z0-9._:-]+)["\']/';

    private const string DOCUMENT_TYPE = '~\G<!DOCTYPE(?:[^\[>"\']++|"[^"]*+"|\'[^\']*+\')*+(?:\[(?:[^\]"\'<]++|"[^"]*+"|\'[^\']*+\'|<!--(?:[^-]++|-(?!->))*+-->|<)*+\]\s*+)?+>~i';

    private const string COMMENT = '<!--(?:[^-]++|-(?!->))*+-->';
    private const string INSTRUCTION = '<\?(?:[^?]++|\?(?!>))*+\?>';
    private const string CHARACTER_DATA = '<!\[CDATA\[(?:[^\]]++|\](?!\]>))*+\]\]>';

    private const string ENTITY = '~' . self::COMMENT . '|' . self::INSTRUCTION . '|' . self::CHARACTER_DATA . '|&(?:([A-Za-z][A-Za-z0-9]*)|#0*(1[2-5][0-9])|#x0*([89][0-9A-Fa-f]));~';

    private const array XML_ENTITIES = ['amp', 'lt', 'gt', 'quot', 'apos'];

    /** Characters that XML does not allow, written in UTF-8. */
    private const string FORBIDDEN = '/[\x00-\x08\x0B\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/';

    private const string NOT_XML = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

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
        // A file that can be read this far is not written in 16 bits, whatever it says.
        $isUtf8 = ($marked === null && str_starts_with($encoding, 'UTF-16')) || preg_match(self::NO_ENCODING, $encoding) === 1;
        $text = self::decode(substr($bytes, $mark), $isUtf8 ? 'UTF-8' : self::ENCODINGS[$encoding] ?? $encoding);

        return (string) preg_replace(self::FORBIDDEN, '', str_replace("\f", ' ', $text));
    }

    /** A byte that means nothing becomes U+FFFD and costs no other one. */
    private static function decode(string $bytes, string $encoding): string
    {
        $substitute = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_convert_encoding($bytes, 'UTF-8', $encoding);
        } catch (ValueError) {
            return self::decodeByIconv($bytes, $encoding) ?? mb_scrub($bytes, 'UTF-8');
        } finally {
            mb_substitute_character($substitute);
        }
    }

    /**
     * For what mbstring does not know. iconv gives nothing back when a single byte is wrong, so the text goes to
     * it in parts, down to the wrong one.
     */
    private static function decodeByIconv(string $bytes, string $encoding): ?string
    {
        if (@iconv($encoding, 'UTF-8', ' ') !== ' ') {
            return null;
        }
        $text = '';
        $size = 65_536;
        for ($at = 0; $at < strlen($bytes);) {
            $part = @iconv($encoding, 'UTF-8', substr($bytes, $at, $size));
            if ($part !== false) {
                $text .= $part;
                $at += $size;
                $size = min(65_536, 2 * $size);
            } elseif ($size > self::CHARACTER_BYTES) {
                $size = intdiv($size, 2);
            } else {
                [$character, $length] = self::character(substr($bytes, $at, self::CHARACTER_BYTES), $encoding);
                $text .= $character;
                $at += $length;
            }
        }

        return $text;
    }

    /** @return array{string, int} the first character and its length, which only the encoding knows */
    private static function character(string $bytes, string $encoding): array
    {
        for ($length = 1; $length <= strlen($bytes); ++$length) {
            $character = @iconv($encoding, 'UTF-8', substr($bytes, 0, $length));
            if ($character !== false && $character !== '') {
                return [$character, $length];
            }
        }

        return ["\u{FFFD}", 1];
    }

    /** Without the characters that XML does not allow, which a document can name by their numbers when HTML reads it. */
    public static function clean(string $text): string
    {
        return preg_match(self::NOT_XML, $text) === 1 ? (string) preg_replace(self::NOT_XML, '', str_replace("\f", ' ', $text)) : $text;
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
            $code = isset($match[3]) ? (int) hexdec($match[3]) : (int) ($match[2] ?? 0);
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
        return mb_convert_encoding(chr($code), 'UTF-8', 'Windows-1252');
    }

    private static function parse(string $xml, int $options = 0): ?XMLDocument
    {
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $document = XMLDocument::createFromString($xml, LIBXML_NONET | LIBXML_COMPACT | $options);
        } catch (DOMException | ValueError) {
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
