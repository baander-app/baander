<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\ReaderOutcome;
use Closure;

/**
 * The pictures and fonts that the sections and styles name, each under a number of its own. A drawing is
 * text and is rewritten here; of the others only the start is known, and the caller unpacks them.
 */
final class Resources
{
    public const string FOLDER = 'r';

    /** Fonts and pictures by how their files begin. */
    private const string PICTURES = '/^(?:(?<jpg>\xFF\xD8\xFF)|(?<png>\x89PNG\r\n\x1A\n)|(?<gif>GIF8)|(?<webp>RIFF....WEBP)|(?<avif>....ftypavi[fs]))/s';
    private const string FONTS = '/^(?:(?<ttf>\x00\x01\x00\x00|true)|(?<otf>OTTO)|(?<ttc>ttcf)|(?<woff>wOFF)|(?<woff2>wOF2))/';

    private const string DATA = '~^data:([a-z0-9.+/-]*)((?:;[^,;]*)*),(.*)$~isD';

    /** @var array<string, ?string> the name in the prepared form by the name in the archive, or by the digest of an address that holds its file */
    private array $names = [];

    /** @var list<array{entry: int, name: string, key: ?string, scrambled: int}> what the caller unpacks */
    public private(set) array $wanted = [];

    private int $count = 0;

    /** @var Closure(string, string): ?string */
    private Closure $draw;

    /**
     * @param list<string> $identifiers of the package, its own first
     * @param string|null  $directory   null to write nothing, for a caller that wants the facts alone
     */
    public function __construct(
        private readonly Files $files,
        private readonly Protection $protection,
        private readonly array $identifiers,
        private readonly ?string $directory,
    ) {
        $this->draw = static fn(): ?string => null;
    }

    /** @param Closure(string, string): ?string $draw rewrites the drawing of a name and a text, which can name other pictures */
    public function drawWith(Closure $draw): void
    {
        $this->draw = $draw;
    }

    /** The name of a picture or a font in the prepared form; null for a file that is gone or is neither. */
    public function name(string $address, string $base, bool $isFont = false): ?string
    {
        if ($this->directory === null) {
            return null;
        }
        if (preg_match('/^\s*data:/i', $address) === 1) {
            return $this->names['data:' . hash('xxh128', $address)] ??= $this->embedded($address, $base, $isFont);
        }
        $file = $this->files->find(Address::of($address, $base));
        if ($file === null || $this->protection->covers($file)) {
            return null;
        }
        if (!array_key_exists($file, $this->names)) {
            $this->names[$file] = null;
            $this->names[$file] = $this->add($file, $isFont);
        }

        return $this->names[$file];
    }

    /** Whether an address names a picture, going by its name: the count of a section depends on it, also where nothing is written. */
    public function isPicture(string $address, string $base): bool
    {
        $file = $this->files->find(Address::of($address, $base));

        return $file !== null && preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg)$/iD', $file) === 1;
    }

    private function add(string $file, bool $isFont): ?string
    {
        $head = $this->files->head($file);
        $key = $this->protection->fontKey($file, $this->identifiers);
        $kind = self::kind($head, $isFont);
        if ($kind !== null) {
            // A font that is whole was not scrambled, whatever the book says.
            return $this->want($file, $kind, null);
        }
        if ($key !== null) {
            $kind = self::kind(Protection::unscramble($head, $key['key'], $key['bytes']), $isFont);

            return $kind === null ? null : $this->want($file, $kind, $key);
        }

        return $isFont || !$this->files->isText($file) ? null : $this->drawing($file, (string) $this->files->text($file));
    }

    private static function kind(string $head, bool $isFont): ?string
    {
        if (preg_match($isFont ? self::FONTS : self::PICTURES, $head, $match) !== 1) {
            return null;
        }

        return array_find_key($match, static fn(string $part, int|string $name): bool => is_string($name) && $part !== '');
    }

    /** @param array{key: string, bytes: int}|null $key */
    private function want(string $file, string $kind, ?array $key): string
    {
        $name = $this->nextName($kind);
        $this->wanted[] = ['entry' => $this->files->number($file), 'name' => $name, 'key' => $key === null ? null : bin2hex($key['key']), 'scrambled' => $key['bytes'] ?? 0];

        return $name;
    }

    private function drawing(string $file, string $text): ?string
    {
        $markup = Markup::utf8($text);
        if (preg_match('/<(?:[\w.-]+:)?svg[\s>]/', $markup) !== 1 || preg_match('/<(?:[\w.-]+:)?html[\s>]/i', $markup) === 1) {
            return null;
        }
        $name = $this->nextName('svg');
        // The drawing can name itself.
        $this->names[$file] = $name;
        $drawing = ($this->draw)($file, $text);
        if ($drawing !== null) {
            $this->write($name, $drawing);
        }

        return $drawing === null ? null : $name;
    }

    /** An address that holds the file itself. */
    private function embedded(string $address, string $base, bool $isFont): ?string
    {
        [$type, $data] = self::data($address) ?? ['', ''];
        $kind = self::kind($data, $isFont);
        if ($kind === null && ($isFont || $type !== 'image/svg+xml')) {
            return null;
        }
        $data = $kind === null ? ($this->draw)($base, $data) : $data;
        if ($data === null) {
            return null;
        }
        $name = $this->nextName($kind ?? 'svg');
        $this->write($name, $data);

        return $name;
    }

    /** @return array{string, string}|null the media type and the contents of an address that holds a file */
    public static function data(string $address): ?array
    {
        if (preg_match(self::DATA, trim($address), $match) !== 1) {
            return null;
        }
        $data = rawurldecode($match[3]);
        $isEncoded = str_contains(strtolower($match[2]), ';base64');

        return [strtolower($match[1]), $isEncoded ? (string) base64_decode((string) preg_replace('/\s+/', '', $data)) : $data];
    }

    private function nextName(string $extension): string
    {
        return self::FOLDER . '/' . ++$this->count . '.' . $extension;
    }

    private function write(string $name, string $contents): void
    {
        if (file_put_contents($this->directory . '/' . $name, $contents) !== strlen($contents)) {
            throw new UnreadableBookException(ReaderOutcome::Fault, 'a file could not be written');
        }
    }
}
