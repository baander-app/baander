<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Tests\Fixtures;

use Baander\DevWebsite\Assets\Screenshots;

/** The picture files and the capture record of a repository that a test builds. */
final readonly class RecordedPictures
{
    /** The size a picture has unless a test asks for another, in pixels. */
    public const array SIZE = [8, 4];
    /**
     * A lossless WebP of one color without its RIFF header and dimensions. A picture of one color
     * spends no bits on a pixel, so these bytes hold a picture of any size.
     */
    private const string PIXELS = "\x07\x50\x9d\xf2\xb5\xbd\xff\x81\x88\xe8\x7f\x00\x00";

    public function __construct(private string $root)
    {
        mkdir($this->path(''), 0700, true);
        if (!is_dir(dirname($root . '/' . Screenshots::RECORD))) {
            mkdir(dirname($root . '/' . Screenshots::RECORD), 0700, true);
        }
    }

    /** @return list<string> the files of a picture without crops */
    public static function files(string $name, bool $light = true): array
    {
        $dark = [$name . '.webp', $name . '-half.webp'];

        return $light ? [...$dark, $name . '-light.webp', $name . '-light-half.webp'] : $dark;
    }

    /** The absolute path of a picture file. */
    public function path(string $file): string
    {
        return $this->root . '/' . Screenshots::DIRECTORY . '/' . $file;
    }

    public function write(string $file, int $width, int $height): void
    {
        $dimensions = pack('V', ($width - 1) | ($height - 1) << 14);
        file_put_contents($this->path($file), "RIFF\x1e\0\0\0WEBPVP8L\x11\0\0\0\x2f" . $dimensions . self::PIXELS);
    }

    /** Appends bytes no reader of the picture looks at. */
    public function pad(string $file, int $bytes): void
    {
        file_put_contents($this->path($file), str_repeat("\0", $bytes), FILE_APPEND);
    }

    /** Writes the files of a picture without crops, each half-width file at half the size. */
    public function picture(string $name, bool $light = true): void
    {
        [$width, $height] = self::SIZE;
        foreach (self::files($name, $light) as $file) {
            $scale = str_ends_with($file, '-half.webp') ? 2 : 1;
            $this->write($file, intdiv($width, $scale), intdiv($height, $scale));
        }
    }

    /**
     * Writes the capture record of these pictures alone, with the hash each file has now; a file
     * that does not exist gets the hash of nothing.
     *
     * @param array<string, list<string>> $pictures the files of each picture
     */
    public function record(array $pictures): void
    {
        $records = array_map(fn(array $files): array => [
            'scene' => 'equalizer',
            'commit' => '0326c6acb67e44ab6ac79bac9bb61e230e04c878',
            'date' => '2026-11-17',
            'text' => [],
            'files' => array_combine($files, array_map($this->hash(...), $files)),
        ], $pictures);
        file_put_contents($this->root . '/' . Screenshots::RECORD, json_encode($records, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    public function hash(string $file): string
    {
        $content = is_file($this->path($file)) ? (string) file_get_contents($this->path($file)) : '';

        return hash('sha256', $content);
    }

    /** The address a file is published at: its name and the start of its hash. */
    public function address(string $file): string
    {
        return '/assets/site/screenshots/' . basename($file, '.webp') . '-' . substr($this->hash($file), 0, 16) . '.webp';
    }
}
