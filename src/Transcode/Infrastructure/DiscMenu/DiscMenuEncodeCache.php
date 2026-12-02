<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Infrastructure\Storage\DiscMenuFiles;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Finished menu presentations by content key, so a presentation captured again, by a later session
 * or by the same session after a navigation, plays without a new encode. The key covers the
 * captured bytes and the encoder's arguments, never a backup or library, so a session can only
 * find an encode of bytes it captured itself. Entries live beside the session directories and
 * reach a session as hard links; the cache keeps their total under its limit by removing the
 * least recently used.
 */
final readonly class DiscMenuEncodeCache
{
    public const string DIRECTORY = 'encodes';
    public const int LIMIT_BYTES = 1_073_741_824;

    private const string PARTIAL = '.part';
    /** A partial entry this old belongs to a worker that died while it stored it. */
    private const int ABANDONED_SECONDS = 3600;

    public function __construct(
        #[Autowire('%env(CONVERT_STORAGE_PATH)%/' . DiscMenuFiles::DIRECTORY . '/' . self::DIRECTORY)]
        private string $directory,
        private int $limitBytes = self::LIMIT_BYTES,
    ) {
    }

    /** Places the encode kept under the key at the path, and reports whether there was one. */
    public function restore(string $key, string $path): bool
    {
        $entry = $this->entry($key);
        if (!is_file($entry) || is_link($entry)) {
            return false;
        }
        $partial = $path . self::PARTIAL;
        @unlink($partial);
        if (!self::place($entry, $partial)) {
            return false;
        }
        if (!rename($partial, $path)) {
            @unlink($partial);

            return false;
        }
        // The least recently used entries leave first.
        @touch($entry);

        return true;
    }

    /** Keeps the finished encode at the path under the key; a cache that cannot take it stays as it was. */
    public function store(string $key, string $path): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            return;
        }
        $nonce = bin2hex(random_bytes(4));
        $partial = sprintf('%s/%s.%s%s', $this->directory, $key, $nonce, self::PARTIAL);
        if (!self::place($path, $partial)) {
            return;
        }
        if (!@rename($partial, $this->entry($key))) {
            @unlink($partial);

            return;
        }
        $this->trim($this->entry($key));
    }

    /** Removes the least recently used entries beyond the limit, never the one just kept. */
    private function trim(string $kept): void
    {
        $entries = [];
        foreach (array_diff(@scandir($this->directory) ?: [], ['.', '..']) as $name) {
            $file = $this->directory . '/' . $name;
            $stat = @lstat($file);
            if ($stat === false) {
                continue;
            }
            if (str_ends_with($name, self::PARTIAL)) {
                if ($stat['mtime'] < time() - self::ABANDONED_SECONDS) {
                    @unlink($file);
                }
                continue;
            }
            $entries[$file] = ['used' => $stat['mtime'], 'bytes' => $stat['size']];
        }
        $total = array_sum(array_column($entries, 'bytes'));
        uasort($entries, static fn (array $a, array $b): int => $a['used'] <=> $b['used']);
        foreach ($entries as $file => $entry) {
            if ($total <= $this->limitBytes) {
                break;
            }
            if ($file !== $kept && @unlink($file)) {
                $total -= $entry['bytes'];
            }
        }
    }

    private function entry(string $key): string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $key) !== 1) {
            throw new InvalidArgumentException('A disc menu encode key is a SHA-256 hex digest.');
        }

        return $this->directory . '/' . $key . '.mp4';
    }

    /** A hard link when the two paths share a file system, a copy otherwise. */
    private static function place(string $from, string $to): bool
    {
        return @link($from, $to) || @copy($from, $to);
    }
}
