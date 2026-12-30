<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\BesideEpisode;
use App\SpokenAudio\Application\Port\PodcastSidecarsInterface;
use App\SpokenAudio\Application\Service\CoverPicture;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use DOMElement;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** One that cannot be understood says nothing. */
#[AsAlias(PodcastSidecarsInterface::class)]
final readonly class PodcastSidecars implements PodcastSidecarsInterface
{
    /** yt-dlp lists every format and caption track of an episode. */
    private const int INFO_BYTES = 2_097_152;

    public function __construct(private SidecarFiles $files) {}

    #[\Override]
    public function describeShow(Uuid $libraryId, string $folder): ShowFacts
    {
        $names = SidecarFiles::names($folder);
        $facts = new ShowFacts();
        foreach (['podcast.nfo', 'tvshow.nfo', 'album.nfo'] as $name) {
            $text = $this->files->contents($libraryId, $folder, $names[$name] ?? null) |> self::elements(...);
            $facts = $facts->completedFrom(new ShowFacts(
                title: $text('title'),
                author: $text('author', 'artist', 'albumartist', 'studio'),
                description: $text('plot', 'description', 'outline', 'review') |> SidecarFiles::plain(...),
            ));
        }

        return $facts->cut();
    }

    #[\Override]
    public function showPicture(Uuid $libraryId, string $folder): ?string
    {
        return $this->files->picture($libraryId, $folder, SidecarFiles::names($folder), ['folder', 'cover', 'poster']);
    }

    #[\Override]
    public function besideEpisodes(Uuid $libraryId, array $audioPaths): array
    {
        $names = $beside = [];
        foreach ($audioPaths as $path) {
            $folder = dirname($path);
            $names[$folder] ??= SidecarFiles::names($folder);
            $stem = self::stem($path);
            $beside[$path] = new BesideEpisode(
                self::fromInfo($this->files->contents($libraryId, $folder, $names[$folder]["{$stem}.info.json"] ?? null, self::INFO_BYTES))
                    ->completedFrom(self::fromNfo($this->files->contents($libraryId, $folder, $names[$folder]["{$stem}.nfo"] ?? null)))
                    ->cut(),
                $this->files->picture($libraryId, $folder, $names[$folder], [$stem]) |> CoverPicture::of(...) |> (static fn (?CoverPicture $picture): ?string => $picture?->hash()),
            );
        }

        return $beside;
    }

    #[\Override]
    public function episodePicture(Uuid $libraryId, string $audioPath): ?string
    {
        $folder = dirname($audioPath);

        return $this->files->picture($libraryId, $folder, SidecarFiles::names($folder), [self::stem($audioPath)]);
    }

    /** The lower-case name without the extension, as the names of a folder are compared. */
    private static function stem(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_FILENAME));
    }

    /** What yt-dlp knew of an episode when it saved it. */
    private static function fromInfo(?string $json): EpisodeFacts
    {
        $data = json_decode(SidecarFiles::decoded($json), true);
        if (!is_array($data)) {
            return new EpisodeFacts();
        }
        $value = static fn (string ...$keys): int|float|string|null => array_find(
            array_map(static fn (string $key): mixed => $data[$key] ?? null, $keys),
            static fn (mixed $value): bool => is_int($value) || is_float($value) || (is_string($value) && trim($value) !== ''),
        );
        $text = static fn (string ...$keys): ?string => OutsideText::clean((string) $value(...$keys));
        $hasTime = preg_match('/^\d{1,11}(?=\.\d+$|$)/D', (string) $value('release_timestamp', 'timestamp'), $seconds) === 1;

        return new EpisodeFacts(
            title: $text('title', 'fulltitle'),
            date: ($hasTime ? EpisodeDate::fromTimestamp((int) $seconds[0], DateSource::Sidecar) : null)
                ?? EpisodeDate::fromText($text('release_date', 'upload_date'), DateSource::Sidecar),
            season: self::number($text('season_number')),
            number: self::number($text('episode_number')),
            description: $text('description') |> SidecarFiles::plain(...),
            guid: $text('id'),
        );
    }

    /** The description of an episode that Kodi and others read. */
    private static function fromNfo(?string $xml): EpisodeFacts
    {
        $text = self::elements($xml);

        return new EpisodeFacts(
            title: $text('title'),
            date: EpisodeDate::fromText($text('aired', 'premiered', 'releasedate', 'pubdate', 'date'), DateSource::Sidecar),
            season: self::number($text('season')),
            number: self::number($text('episode')),
            description: $text('plot', 'description', 'outline') |> SidecarFiles::plain(...),
            guid: $text('guid', 'uniqueid'),
        );
    }

    /**
     * Reads the elements directly below the root of an XML text.
     *
     * @return callable(string...): ?string the text of the first of the named elements that has one
     */
    private static function elements(?string $xml): callable
    {
        // A file that names no encoding is in UTF-8 or in the one of the computer that wrote it.
        $document = SidecarFiles::xml($xml) ?? SidecarFiles::decoded($xml) |> SidecarFiles::xml(...);
        $texts = [];
        foreach ($document->documentElement->childNodes ?? [] as $node) {
            if ($node instanceof DOMElement) {
                $texts[strtolower((string) $node->localName)] ??= OutsideText::clean($node->textContent);
            }
        }

        return static function (string ...$names) use ($texts): ?string {
            $named = array_find($names, static fn (string $name): bool => isset($texts[$name]));

            return $named === null ? null : $texts[$named];
        };
    }

    /** Media centers write -1 for a number that they do not know. */
    private static function number(?string $text): ?int
    {
        return preg_match('/^\d{1,5}$/D', $text ?? '') === 1 ? (int) $text : null;
    }
}
