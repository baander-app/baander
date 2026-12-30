<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Application\Service\TextFileDecoder;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Service\CoverPicture;
use DOMDocument;

/** Finds and reads the files that other programs write beside the audio. */
final readonly class SidecarFiles
{
    public const int TEXT_BYTES = 1_048_576;

    public function __construct(private LibraryMediaFilesInterface $files) {}

    /**
     * macOS writes `._metadata.opf` beside `metadata.opf`, which holds no package.
     *
     * @return array<string, string> the names of the files in a folder that are not hidden, by their lower-case forms and in the order of these
     */
    public static function names(string $folder): array
    {
        $names = array_filter(@scandir($folder) ?: [], static fn (string $name): bool => !str_starts_with($name, '.'));
        $byLowerCase = array_combine(array_map(strtolower(...), $names), $names);
        ksort($byLowerCase, SORT_STRING);

        return $byLowerCase;
    }

    /**
     * @param ?string      $name  null reads nothing
     * @param positive-int $bytes a larger file is not read
     */
    public function contents(Uuid $libraryId, string $folder, ?string $name, int $bytes = self::TEXT_BYTES): ?string
    {
        return $name === null ? null : $this->files->readSidecar($libraryId, "{$folder}/{$name}", $bytes);
    }

    /**
     * The first picture that has one of the names.
     *
     * @param array<string, string> $names of the folder, as names() gives them
     * @param list<string>          $stems in lower case and without the extension
     */
    public function picture(Uuid $libraryId, string $folder, array $names, array $stems): ?string
    {
        foreach ($stems as $stem) {
            foreach (['jpg', 'jpeg', 'png', 'webp'] as $extension) {
                $picture = $this->contents($libraryId, $folder, $names["{$stem}.{$extension}"] ?? null, CoverPicture::MAX_BYTES);
                if ($picture !== null) {
                    return $picture;
                }
            }
        }

        return null;
    }

    /** The text in UTF-8, empty when nothing but signs of damage would be left. */
    public static function decoded(?string $contents): string
    {
        $text = TextFileDecoder::utf8($contents ?? '');

        return preg_match('/[^\x{FFFD}\s]/u', $text) === 1 ? $text : '';
    }

    /** Null for a text that is no XML. A document names its own encoding. */
    public static function xml(?string $contents): ?DOMDocument
    {
        $document = new DOMDocument();

        // Without LIBXML_NOENT and LIBXML_DTDLOAD no entity is replaced and nothing outside the text is read.
        return trim($contents ?? '') !== '' && @$document->loadXML((string) $contents, LIBXML_NONET) ? $document : null;
    }

    /** The text of a description in HTML. */
    public static function plain(?string $description): ?string
    {
        if ($description === null || preg_match('~</?[a-z][^>]*>~i', $description) !== 1) {
            return $description;
        }

        return preg_replace('~<br\s*/?>|</(?:p|div|li|h\d)>~i', "\n", $description)
            |> strval(...)
            |> strip_tags(...)
            |> (static fn (string $text): string => html_entity_decode($text, ENT_QUOTES | ENT_HTML5))
            |> OutsideText::clean(...);
    }
}
