<?php

declare(strict_types=1);

namespace Baander\PHPStan\Tests\Rules\Data\ConsoleOutput;

/** Stands in for the application's sanitizer, whose class the rule takes as an argument. */
final class TerminalText
{
    public static function clean(string $text): string
    {
        return $text;
    }

    public static function literal(string $text): string
    {
        return $text;
    }

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array<array-key, mixed>
     */
    public static function literalRows(array $rows): array
    {
        return $rows;
    }

    public static function clip(string $text, int $width): string
    {
        return substr($text, 0, $width);
    }
}

final class AdminCommandSupport
{
    public static function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    public static function prettyJson(mixed $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}

final readonly class PublicId
{
    public function toString(): string
    {
        return 'V1StGXR8_Z5jdHi6B-myT';
    }
}

enum Kind: string
{
    case Album = 'album';
    case Song = 'song';

    public function noun(): string
    {
        return $this === self::Album ? 'release' : 'recording';
    }
}

/** The fields the song delete preview printed before its values were escaped. */
final readonly class SongDeletePreview
{
    /**
     * @param array{id: string, title: string}|null $album
     * @param list<string>                          $playlistNames
     */
    public function __construct(
        public string $publicId,
        public string $title,
        public ?array $album,
        public string $path,
        public int $size,
        public array $playlistNames,
    ) {
    }
}
