<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\MusicBrainzMatch;

use App\Catalog\Application\Query\MusicBrainzMatch\MatchEvidence;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzLabel;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzReleaseSummary;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What an album's release search found, and the title that found it, which its candidates are scored against. */
#[Exclude]
final readonly class ReleaseSearchHits
{
    /**
     * @param string                          $title  the title searched last
     * @param list<MusicBrainzReleaseSummary> $hits   in MusicBrainz's order
     * @param list<string>                    $listed what the album's own title lists of its edition; one part may be the catalogue number
     */
    public function __construct(
        public string $title,
        public array $hits,
        private array $listed = [],
    ) {
    }

    /**
     * The hits that the album's files or its title name. A barcode belongs to fewer editions than a
     * catalogue number, and the files are nearer to the edition than the title is, so the first of
     * the three that names a hit decides.
     */
    public function namedEditions(ReleaseTags $tags): NamedEditions
    {
        $barcode = $this->withBarcode($tags->barcode ?? '');
        if ($barcode !== []) {
            return new NamedEditions($barcode, MatchEvidence::FileBarcode);
        }
        $catalogNumber = $this->withCatalogNumber($tags->catalogNumbers);

        return $catalogNumber !== []
            ? new NamedEditions($catalogNumber, MatchEvidence::FileCatalogNumber, $this->unnumbered())
            : new NamedEditions($this->withCatalogNumber($this->listed), MatchEvidence::TitleCatalogNumber, $this->unnumbered());
    }

    /** @return list<string> their release IDs */
    private function withBarcode(string $barcode): array
    {
        // One product's UPC of 12 digits is its EAN of 13 with a zero before it.
        $form = static fn (string $code): string => ltrim(preg_replace('/\D+/', '', $code) ?? '', '0');
        $wanted = $form($barcode);

        return $wanted === '' ? [] : array_filter($this->hits, static fn (MusicBrainzReleaseSummary $hit): bool => $form($hit->barcode ?? '') === $wanted)
            |> (static fn (array $named): array => array_column($named, 'id'));
    }

    /**
     * The hits with one of the catalogue numbers: those that print it alike, or, when none does, those
     * that differ in what separates its letters and digits. MusicBrainz lists "9362-49433-2" and
     * "9362494332" for two editions of one album.
     *
     * @param list<string> $listed
     *
     * @return list<string> their release IDs
     */
    private function withCatalogNumber(array $listed): array
    {
        $exact = $this->editionsNamed($listed, mb_strtolower(...));

        return $exact !== [] ? $exact : $this->editionsNamed(
            $listed,
            static fn (string $number): string => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($number)) ?? '',
        );
    }

    /**
     * @param list<string>            $listed
     * @param Closure(string): string $form how a number is written to compare it
     *
     * @return list<string>
     */
    private function editionsNamed(array $listed, Closure $form): array
    {
        $numbers = array_filter($listed, self::isNumber(...))
            |> (static fn (array $parts): array => array_map($form, $parts));
        $isNamed = static fn (MusicBrainzReleaseSummary $hit): bool => array_any(
            $hit->labels,
            static fn (MusicBrainzLabel $label): bool => $label->catalogNumber !== null && in_array($form($label->catalogNumber), $numbers, true),
        );

        return array_filter($this->hits, $isNamed)
            |> (static fn (array $named): array => array_column($named, 'id'));
    }

    /** @return list<string> the release IDs of the hits without a catalogue number */
    private function unnumbered(): array
    {
        return array_filter(
            $this->hits,
            static fn (MusicBrainzReleaseSummary $hit): bool => !array_any($hit->labels, static fn (MusicBrainzLabel $label): bool => self::isNumber($label->catalogNumber ?? '')),
        ) |> (static fn (array $hits): array => array_column($hits, 'id'));
    }

    /** Text without a digit is a label or a country, or a word such as "none". */
    private static function isNumber(string $text): bool
    {
        return preg_match('/\d/', $text) === 1;
    }
}
