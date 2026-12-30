<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookName;

/**
 * Says what a book is from the files beside its audio, then from the tags of its audio files, then
 * from the names of its folders and files. Each fact comes from the first source that states it.
 */
final readonly class BookDescriber
{
    /** LibriVox numbers its recordings of one title. */
    private const string RECORDING_NUMBER = '~\s*\(version \d+\)\s*$~iu';

    private const string BETWEEN_NAMES = '~\s*;\s*|\s+&\s+~u';

    /**
     * @param BookFacts                 $described what the files beside the audio say
     * @param non-empty-list<AudioTags> $tags      of each audio file, in playing order
     * @param string                    $fileName  names a book that nothing else names
     */
    public function describe(BookFacts $described, array $tags, BookName $name, string $fileName): BookFacts
    {
        foreach (array_column($tags, 'feedUrl') |> array_filter(...) |> array_unique(...) as $feed) {
            $described = $described->withoutFeed($feed);
        }

        return $described
            ->completedFrom($this->fromTags($tags))
            ->completedFrom(self::fromName($name))
            ->completedFrom(new BookFacts(title: $fileName))
            ->cut();
    }

    /** @param non-empty-list<AudioTags> $files */
    private function fromTags(array $files): BookFacts
    {
        $narrators = self::names(array_map(static fn (AudioTags $tags): array => $tags->narrators, $files));
        $authors = self::mostFrequent(array_map(
            static fn (AudioTags $tags): array => self::names([$tags->albumArtists]) ?: array_diff_key(self::names([$tags->artists]), $narrators),
            $files,
        )) ?? [];
        $text = static fn (string $tag): ?string => self::mostFrequent(array_map(static fn (AudioTags $tags): ?string => self::text($tags->{$tag}), $files));

        return new BookFacts(
            title: self::title($text('album') ?? (count($files) === 1 ? $text('title') : null), $authors),
            subtitle: $text('subtitle'),
            authors: array_values($authors),
            narrators: array_values($narrators),
            series: $text('series'),
            place: $text('part'),
            year: self::year($text('date')),
            publisher: $text('publisher'),
            description: $text('description'),
            asin: $text('asin'),
            isbn: $text('isbn'),
        );
    }

    private static function fromName(BookName $name): BookFacts
    {
        return new BookFacts(
            // A name of spaces and underscores alone reads as nothing.
            title: mb_trim($name->title ?? '') === '' ? null : $name->title,
            authors: self::names([[$name->author ?? '']]) |> array_values(...),
            narrators: self::names([explode(',', $name->narrator ?? '')]) |> array_values(...),
            series: $name->series,
            place: $name->place,
            year: $name->year,
            asin: $name->asin,
        );
    }

    /** @param array<string> $authors */
    private static function title(?string $title, array $authors): ?string
    {
        $title = self::text(preg_replace(self::RECORDING_NUMBER, '', $title ?? ''));
        $by = ' by ' . implode(', ', $authors);

        return $title !== null && $authors !== [] && mb_strtolower(mb_substr($title, -mb_strlen($by))) === mb_strtolower($by)
            ? mb_substr($title, 0, -mb_strlen($by))
            : $title;
    }

    private static function year(?string $date): ?int
    {
        return preg_match('/^[1-9]\d{3}(?!\d)/', $date ?? '', $match) === 1 ? (int) $match[0] : null;
    }

    /** Null for a tag that is empty or holds the name of a file. */
    private static function text(?string $tag): ?string
    {
        $tag = mb_trim($tag ?? '');

        return $tag === '' || preg_match(NameReading::FILE_NAME, $tag) === 1 ? null : $tag;
    }

    /**
     * Each name once, in the order in which the lists bring them, by its lower-case form.
     *
     * @param list<list<string>> $lists
     *
     * @return array<string>
     */
    private static function names(array $lists): array
    {
        $names = [];
        foreach (array_merge(...$lists) as $list) {
            foreach ((array) preg_split(self::BETWEEN_NAMES, $list) as $name) {
                $name = self::text((string) $name);
                if ($name !== null) {
                    $names[mb_strtolower($name)] ??= $name;
                }
            }
        }

        return $names;
    }

    /**
     * The value that most of the files carry, the earliest of those that are equally frequent.
     *
     * @template T of string|array<string>
     *
     * @param list<T|null> $values
     *
     * @return T|null
     */
    private static function mostFrequent(array $values): string|array|null
    {
        $counts = [];
        foreach ($values as $index => $value) {
            if ($value !== null && $value !== []) {
                $key = serialize($value);
                $counts[$key] ??= [$index, 0];
                ++$counts[$key][1];
            }
        }
        if ($counts === []) {
            return null;
        }
        $most = max(array_column($counts, 1));
        $first = array_find($counts, static fn (array $count): bool => $count[1] === $most);

        return $values[$first[0]];
    }
}
