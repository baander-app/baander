<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Application\Service\TextFileDecoder;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Port\BookSidecarsInterface;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Reads the files that other audiobook programs write beside a book. One that cannot be understood says nothing. */
#[AsAlias(BookSidecarsInterface::class)]
final readonly class BookSidecars implements BookSidecarsInterface
{
    private const int TEXT_BYTES = 1_048_576;
    private const int PICTURE_BYTES = 10_485_760;

    private const string DUBLIN_CORE = 'http://purl.org/dc/elements/1.1/';

    /** Audiobookshelf writes the place of a book behind the name of its series. */
    private const string SERIES_AND_PLACE = '~^(?<series>.+?)\s+#(?<place>\S+)$~uD';

    public function __construct(private LibraryMediaFilesInterface $files) {}

    #[\Override]
    public function describe(Uuid $libraryId, string $folder): BookFacts
    {
        $names = self::names($folder);
        $contents = fn (?string $name): ?string => $name === null ? null : $this->files->readSidecar($libraryId, "{$folder}/{$name}", self::TEXT_BYTES);
        $text = static fn (?string $name): string => self::decoded($contents($name) ?? '');
        $package = array_find($names, static fn (string $name): bool => str_ends_with(strtolower($name), '.opf'));
        $readers = preg_split('/[\r\n,;]+/', $text($names['reader.txt'] ?? null));

        return self::fromJson($text($names['metadata.json'] ?? null))
            // XML names its own encoding.
            ->completedFrom($contents($package) |> self::fromPackage(...))
            ->completedFrom(new BookFacts(
                narrators: OutsideText::cleanAll((array) $readers),
                description: $text($names['desc.txt'] ?? null) |> OutsideText::clean(...),
            ))
            ->cut();
    }

    /** Empty when nothing but signs of damage would be left. */
    private static function decoded(string $contents): string
    {
        $text = TextFileDecoder::utf8($contents);

        return preg_match('/[^\x{FFFD}\s]/u', $text) === 1 ? $text : '';
    }

    #[\Override]
    public function picture(Uuid $libraryId, string $folder): ?string
    {
        $names = self::names($folder);
        foreach (['cover', 'folder'] as $stem) {
            foreach (['jpg', 'jpeg', 'png', 'webp'] as $extension) {
                $name = $names["{$stem}.{$extension}"] ?? null;
                $picture = $name === null ? null : $this->files->readSidecar($libraryId, "{$folder}/{$name}", self::PICTURE_BYTES);
                if ($picture !== null) {
                    return $picture;
                }
            }
        }

        return null;
    }

    #[\Override]
    public function cueSheet(Uuid $libraryId, string $audioPath): ?string
    {
        $name = self::names(dirname($audioPath))[strtolower(pathinfo($audioPath, PATHINFO_FILENAME) . '.cue')] ?? null;

        return $name === null ? null : $this->files->readSidecar($libraryId, dirname($audioPath) . '/' . $name, self::TEXT_BYTES);
    }

    /**
     * macOS writes `._metadata.opf` beside `metadata.opf`, which holds no package.
     *
     * @return array<string, string> the names of the files in a folder that are not hidden, by their lower-case forms and in the order of these
     */
    private static function names(string $folder): array
    {
        $names = array_filter(@scandir($folder) ?: [], static fn (string $name): bool => !str_starts_with($name, '.'));
        $byLowerCase = array_combine(array_map(strtolower(...), $names), $names);
        ksort($byLowerCase, SORT_STRING);

        return $byLowerCase;
    }

    /** The `metadata.json` of Audiobookshelf. */
    private static function fromJson(string $json): BookFacts
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return new BookFacts();
        }
        $text = static fn (string $key): ?string => is_scalar($data[$key] ?? null) ? OutsideText::clean((string) $data[$key]) : null;
        $list = static fn (string $key): array => OutsideText::cleanAll((array) ($data[$key] ?? []));
        $series = $list('series')[0] ?? null;
        $isPlaced = preg_match(self::SERIES_AND_PLACE, $series ?? '', $match) === 1;

        return new BookFacts(
            title: $text('title'),
            subtitle: $text('subtitle'),
            authors: $list('authors'),
            narrators: $list('narrators'),
            series: $isPlaced ? $match['series'] : $series,
            place: $isPlaced ? $match['place'] : null,
            year: self::year($text('publishedYear')),
            publisher: $text('publisher'),
            description: self::plain($text('description')),
            asin: $text('asin'),
            isbn: $text('isbn'),
        );
    }

    /** The OPF package that Calibre and others write. */
    private static function fromPackage(?string $xml): BookFacts
    {
        $document = new DOMDocument();
        // Without LIBXML_NOENT and LIBXML_DTDLOAD no entity is replaced and nothing outside the text is read.
        if ($xml === null || !@$document->loadXML($xml, LIBXML_NONET)) {
            return new BookFacts();
        }
        $path = new DOMXPath($document);
        $path->registerNamespace('dc', self::DUBLIN_CORE);
        $elements = /** @return list<DOMElement> */ static fn (string $name): array => array_filter(
            iterator_to_array($path->query("//dc:{$name}") ?: [], false),
            static fn (object $node): bool => $node instanceof DOMElement,
        );
        $first = static fn (string $name): ?string => OutsideText::clean(($elements($name)[0] ?? null)?->textContent);
        $people = static fn (string $role): array => array_filter(
            [...$elements('creator'), ...$elements('contributor')],
            static fn (DOMElement $person): bool => (self::attribute($person, 'role') ?? ($person->localName === 'creator' ? 'aut' : null)) === $role,
        ) |> self::texts(...);
        $identifier = static fn (string ...$schemes): ?string => array_filter(
            $elements('identifier'),
            static fn (DOMElement $id): bool => in_array(strtolower(self::attribute($id, 'scheme') ?? ''), $schemes, true),
        ) |> self::texts(...) |> array_first(...);
        $calibre = static fn (string $name): ?string => $path->evaluate("string(//*[local-name() = 'meta'][@name = 'calibre:{$name}'][1]/@content)")
            |> strval(...)
            |> OutsideText::clean(...);
        $series = $calibre('series');
        $place = $calibre('series_index');

        return new BookFacts(
            title: $first('title'),
            authors: $people('aut'),
            narrators: $people('nrt'),
            series: $series,
            place: $series === null || !is_numeric($place) ? null : (string) (float) $place,
            year: self::year($first('date')),
            publisher: $first('publisher'),
            description: self::plain($first('description')),
            asin: $identifier('asin', 'mobi-asin', 'amazon', 'audible'),
            isbn: $identifier('isbn'),
        );
    }

    /** An attribute whose prefix some programs leave out. */
    private static function attribute(DOMElement $element, string $name): ?string
    {
        foreach ($element->attributes as $attribute) {
            if ($attribute->localName === $name) {
                return $attribute->value;
            }
        }

        return null;
    }

    /**
     * @param array<DOMElement> $elements
     *
     * @return list<string>
     */
    private static function texts(array $elements): array
    {
        return array_map(static fn (DOMElement $element): string => $element->textContent, $elements) |> OutsideText::cleanAll(...);
    }

    /** Calibre writes year 101 for a book without a date. */
    private static function year(?string $date): ?int
    {
        return preg_match('/^[1-9]\d{3}(?!\d)/', $date ?? '', $match) === 1 ? (int) $match[0] : null;
    }

    /** The text of a description in HTML. */
    private static function plain(?string $description): ?string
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
