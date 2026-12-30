<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Parser;

use Baander\MediaMetadata\Model\Chapter;
use Baander\MediaMetadata\Model\ChapterList;

/**
 * Reads fields from parsed Vorbis comments, which FLAC and Ogg files share: each upper-case field
 * name maps to its values in file order, and a field may repeat.
 */
trait VorbisCommentFields
{
    /**
     * @param array<string, list<string>> $comments
     */
    private function first(array $comments, string $field): ?string
    {
        return $this->values($comments, $field)[0] ?? null;
    }

    /**
     * Every value of a field in file order, trimmed, without empty values. A byte sequence that is
     * not UTF-8 is replaced, as PostgreSQL refuses text that is not UTF-8.
     *
     * @param array<string, list<string>> $comments
     *
     * @return list<string>
     */
    private function values(array $comments, string $field): array
    {
        $values = array_map(
            static fn (string $value): string => mb_scrub($value, 'UTF-8') |> trim(...),
            $comments[strtoupper($field)] ?? [],
        );

        return array_values(array_filter($values, static fn (string $value): bool => $value !== ''));
    }

    /**
     * The chapters that comments such as `CHAPTER001=00:04:00.000` and `CHAPTER001NAME=Ferry` list.
     *
     * @param array<string, list<string>> $comments
     *
     * @return list<Chapter>
     */
    private function chapters(array $comments): array
    {
        $list = new ChapterList();
        foreach (array_keys($comments) as $name) {
            $field = (string) $name;
            if (preg_match('/^CHAPTER\d+$/D', $field) === 1
                && preg_match('/^(\d+):(\d\d):(\d\d(?:\.\d+)?)$/D', (string) $this->first($comments, $field), $time) === 1
                && !$list->add((string) $this->first($comments, $field . 'NAME'), (float) $time[1] * 3600 + (int) $time[2] * 60 + (float) $time[3])) {
                break;
            }
        }

        return $list->chapters();
    }
}
