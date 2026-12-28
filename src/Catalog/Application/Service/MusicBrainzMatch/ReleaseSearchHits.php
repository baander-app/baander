<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\MusicBrainzMatch;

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
     * The hits whose catalogue number the album's title names: those that print it as the title does,
     * or, when none does, those that differ in what separates its letters and digits. MusicBrainz lists
     * "9362-49433-2" and "9362494332" for two editions of one album.
     *
     * @return list<string> their release IDs
     */
    public function editionsTheTitleNames(): array
    {
        $exact = $this->editionsNamed(static fn (string $number): string => mb_strtolower($number));

        return $exact !== [] ? $exact : $this->editionsNamed(
            static fn (string $number): string => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($number)) ?? '',
        );
    }

    /**
     * @param Closure(string): string $form how a number is written to compare it
     *
     * @return list<string>
     */
    private function editionsNamed(Closure $form): array
    {
        // Text without a digit is a label or a country, or a word such as "none".
        $numbers = array_filter($this->listed, static fn (string $part): bool => preg_match('/\d/', $part) === 1)
            |> (static fn (array $parts): array => array_map($form, $parts));
        $isNamed = static fn (MusicBrainzReleaseSummary $hit): bool => array_any(
            $hit->labels,
            static fn (MusicBrainzLabel $label): bool => $label->catalogNumber !== null && in_array($form($label->catalogNumber), $numbers, true),
        );

        return array_filter($this->hits, $isNamed)
            |> (static fn (array $named): array => array_column($named, 'id'));
    }
}
