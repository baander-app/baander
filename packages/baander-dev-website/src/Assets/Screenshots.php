<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Assets;

use JsonException;
use RuntimeException;

/**
 * The site's application pictures, as `ui/site/features/captures.json` records them. The capture
 * scripts write a picture `music` as `music.webp` and, scaled to half its width, `music-half.webp`,
 * and the same two for the light appearance as `music-light.webp` and `music-light-half.webp`. A
 * picture may bring crops of the same view for narrow pages, `music-tablet.webp` and
 * `music-phone.webp`, each with a light file of its own. A picture that has one appearance, such as
 * a television's, has no light file at all and is shown in both.
 *
 * The record names every file of a picture with its SHA-256. A file is published under a name that
 * carries the start of that hash, so an address always answers with the same bytes and a browser
 * may keep it for good.
 *
 * @phpstan-type PictureFile array{src: string, srcset: string, width: int, height: int}
 * @phpstan-type PictureView array{dark: PictureFile, light: ?PictureFile}
 * @phpstan-type Picture array{full: PictureView, tablet: ?PictureView, phone: ?PictureView}
 */
final readonly class Screenshots
{
    public const string DIRECTORY = 'ui/site/assets/screenshots';
    public const string RECORD = 'ui/site/features/captures.json';
    /** The directory the pictures are published in. */
    public const string PUBLISHED = '/assets/site/screenshots/';
    /** A picture file may be this many bytes at most. */
    private const int FILE_BYTES = 500_000;
    private const array CROPS = ['tablet', 'phone'];

    /** @param array<string, array<string, string>> $files the SHA-256 of every file of each picture, by picture and file name */
    private function __construct(private string $root, private array $files) {}

    /** Reads the capture record. Without a record file no picture is recorded. */
    public static function load(string $root): self
    {
        $root = rtrim($root, '/');
        $path = $root . '/' . self::RECORD;
        try {
            $records = is_file($path) ? json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
        } catch (JsonException $error) {
            throw new RuntimeException(self::RECORD . ': is not valid JSON (' . $error->getMessage() . ')', previous: $error);
        }
        $files = [];
        foreach (is_array($records) ? $records : [] as $name => $record) {
            $listed = is_array($record) ? $record['files'] ?? [] : [];
            $files[(string) $name] = array_filter(is_array($listed) ? $listed : [], is_string(...));
        }

        return new self($root, $files);
    }

    /** @return list<string> the repository paths of a picture's files */
    public function paths(string $name): array
    {
        return array_map(self::path(...), array_keys($this->files[$name] ?? []));
    }

    /** @return list<string> what keeps any recorded picture off the site */
    public function allProblems(): array
    {
        $problems = array_map($this->problems(...), array_keys($this->files));

        return array_merge(...$problems);
    }

    /** @return list<string> what keeps a picture off the site: a file that is not the recorded one, or files that do not belong together */
    public function problems(string $name): array
    {
        $problems = isset($this->files[$name])
            ? ($this->fileProblems($name) ?: $this->missingFiles($name) ?: $this->sizeProblems($name))
            : ['has no record in ' . self::RECORD];

        return array_map(static fn(string $problem): string => 'picture "' . $name . '" ' . $problem, $problems);
    }

    /**
     * Every recorded picture as templates show it. A width and a height are the size a picture
     * takes on a page at most: half the pixels of its largest file, because it is captured at
     * twice the size it is shown at.
     *
     * @return array<string, Picture>
     */
    public function published(): array
    {
        $pictures = [];
        foreach (array_keys($this->files) as $name) {
            $full = $this->view($name, 'full') ?? throw new RuntimeException('The picture "' . $name . '" has no file.');
            $pictures[$name] = ['full' => $full, 'tablet' => $this->view($name, 'tablet'), 'phone' => $this->view($name, 'phone')];
        }

        return $pictures;
    }

    /** Copies the files of every recorded picture into the site under their published names. */
    public function publish(string $staging): void
    {
        foreach (array_keys($this->files) as $name) {
            foreach (array_keys($this->files[$name]) as $file) {
                $destination = $staging . $this->address($name, $file);
                if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0755, true)) {
                    throw new RuntimeException('Cannot create the picture directory: ' . dirname($destination));
                }
                if (!copy($this->root . '/' . self::path($file), $destination)) {
                    throw new RuntimeException('Cannot copy the picture ' . self::path($file));
                }
            }
        }
    }

    /** @return list<string> */
    private function fileProblems(string $name): array
    {
        $problems = [];
        foreach ($this->files[$name] as $file => $hash) {
            $absolute = $this->root . '/' . self::path($file);
            $problem = match (true) {
                !is_file($absolute) => 'does not exist',
                hash_file('sha256', $absolute) !== $hash => 'is not the file recorded in ' . self::RECORD,
                $this->size($file) === null => 'is not a picture',
                filesize($absolute) > self::FILE_BYTES => 'is ' . filesize($absolute) . ' bytes; a picture file has at most ' . self::FILE_BYTES,
                default => null,
            };
            if ($problem !== null) {
                $problems[] = 'cannot be shown: ' . self::path($file) . ' ' . $problem;
            }
        }

        return $problems;
    }

    /**
     * A picture has its full view in two widths, each crop in one, and all of them in the light
     * appearance too when any of them is.
     *
     * @return list<string>
     */
    private function missingFiles(string $name): array
    {
        $wanted = [];
        foreach ($this->appearances($name) as $appearance) {
            $wanted = [...$wanted, self::file($name, 'full', $appearance), self::file($name, 'full', $appearance, half: true)];
            foreach (self::CROPS as $crop) {
                $variants = [self::file($name, $crop, 'dark'), self::file($name, $crop, 'light')];
                if (array_intersect_key(array_flip($variants), $this->files[$name]) !== []) {
                    $wanted[] = self::file($name, $crop, $appearance);
                }
            }
        }
        $recorded = array_keys($this->files[$name]);
        $absent = array_diff($wanted, $recorded) |> array_values(...);
        $unnamed = array_diff($recorded, $wanted) |> array_values(...);

        return [
            ...array_map(static fn(string $file): string => 'has no file ' . $file, $absent),
            ...array_map(static fn(string $file): string => 'records ' . $file . ', which is no name for one of its files', $unnamed),
        ];
    }

    /** @return list<string> */
    private function sizeProblems(string $name): array
    {
        $measure = fn(string $file): string => $file . ' is ' . implode(' × ', $this->size($file) ?? []);
        $problems = [];
        foreach (['full', ...self::CROPS] as $view) {
            $dark = self::file($name, $view, 'dark');
            $light = self::file($name, $view, 'light');
            $size = $this->size($dark);
            if ($size === null) {
                continue;
            }
            if (isset($this->files[$name][$light]) && $this->size($light) !== $size) {
                $problems[] = 'has two sizes: ' . $measure($dark) . ' and ' . $measure($light);
            }
            if ($size['width'] % 2 !== 0 || $size['height'] % 2 !== 0) {
                $problems[] = 'has an odd size: ' . $measure($dark);
            }
        }
        foreach ($problems === [] ? $this->appearances($name) : [] as $appearance) {
            $full = $this->size(self::file($name, 'full', $appearance));
            $half = self::file($name, 'full', $appearance, half: true);
            if ($full !== null && $this->size($half) !== ['width' => intdiv($full['width'], 2), 'height' => intdiv($full['height'], 2)]) {
                $problems[] = 'has a half-width file of another shape: ' . $measure($half);
            }
        }

        return $problems;
    }

    /** @return non-empty-list<'dark'|'light'> the appearances the picture was captured in */
    private function appearances(string $name): array
    {
        $files = $this->files[$name];
        $light = array_any(['full', ...self::CROPS], static fn(string $view): bool => isset($files[self::file($name, $view, 'light')]))
            || isset($files[self::file($name, 'full', 'light', half: true)]);

        return $light ? ['dark', 'light'] : ['dark'];
    }

    /** @return ?PictureView */
    private function view(string $name, string $view): ?array
    {
        $dark = $this->publishedFile($name, $view, 'dark');

        return $dark === null ? null : ['dark' => $dark, 'light' => $this->publishedFile($name, $view, 'light')];
    }

    /** @return ?PictureFile */
    private function publishedFile(string $name, string $view, string $appearance): ?array
    {
        $file = self::file($name, $view, $appearance);
        $size = isset($this->files[$name][$file]) ? $this->size($file) : null;
        if ($size === null) {
            return null;
        }
        $half = self::file($name, $view, $appearance, half: true);
        // The keys are widths, which spreading the arrays into one would number anew.
        $widths = (isset($this->files[$name][$half]) ? [intdiv($size['width'], 2) => $half] : []) + [$size['width'] => $file];
        $candidates = array_map(
            fn(string $candidate, int $width): string => $this->address($name, $candidate) . ' ' . $width . 'w',
            $widths,
            array_keys($widths),
        );

        return [
            'src' => $this->address($name, $file),
            'srcset' => implode(', ', $candidates),
            'width' => intdiv($size['width'], 2),
            'height' => intdiv($size['height'], 2),
        ];
    }

    private function address(string $name, string $file): string
    {
        return self::PUBLISHED . basename($file, '.webp') . '-' . substr($this->files[$name][$file], 0, 16) . '.webp';
    }

    private static function file(string $name, string $view, string $appearance, bool $half = false): string
    {
        return $name . ($view === 'full' ? '' : '-' . $view) . ($appearance === 'light' ? '-light' : '') . ($half ? '-half' : '') . '.webp';
    }

    private static function path(string $file): string
    {
        return self::DIRECTORY . '/' . $file;
    }

    /** @return ?array{width: int, height: int} null when the file is absent or is not a picture */
    private function size(string $file): ?array
    {
        $absolute = $this->root . '/' . self::path($file);
        $size = is_file($absolute) ? @getimagesize($absolute) : false;

        return $size === false ? null : ['width' => $size[0], 'height' => $size[1]];
    }
}
