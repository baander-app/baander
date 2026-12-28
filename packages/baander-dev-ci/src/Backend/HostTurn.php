<?php

declare(strict_types=1);

namespace Baander\DevCi\Backend;

use Baander\Filesystem\PrivateDirectory;
use Closure;
use RuntimeException;

/**
 * Lets one complete backend run at a time onto this machine. A complete run uses all of it, so two
 * at once take longer than one after the other, and tests with a time limit fail under the load.
 *
 * The lock ends with the process that took it. A program it starts does not inherit the descriptor:
 * one that outlived the run would hold the turn on, and a run waiting for its own parent forever.
 */
final class HostTurn
{
    private const string LOCK = 'complete-backend-run.lock';
    private const string HOLDER = 'complete-backend-run.json';

    /** @param resource|null $lock */
    private function __construct(private $lock) {}

    /**
     * Waits until no other complete run holds the turn.
     *
     * @param string $directory a directory of this user that every checkout on the machine names alike
     * @param Closure(string): void $say receives one line when there is something to wait for, and one when it ended
     */
    public static function take(string $directory, string $root, Closure $say, int $pauseMicroseconds = 2_000_000): self
    {
        PrivateDirectory::ensure($directory);
        $lock = fopen($directory . '/' . self::LOCK, 'ce');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the lock of complete backend runs in ' . $directory);
        }
        $waited = false;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (!$waited) {
                $say('Waiting for another complete backend run on this machine: ' . self::holder($directory));
                $waited = true;
            }
            usleep($pauseMicroseconds);
        }
        if ($waited) {
            $say('The other run ended; starting.');
        }
        file_put_contents($directory . '/' . self::HOLDER, json_encode(['process' => getmypid(), 'checkout' => $root, 'since' => time()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");

        return new self($lock);
    }

    public function release(): void
    {
        if (is_resource($this->lock)) {
            fclose($this->lock);
        }
        $this->lock = null;
    }

    private static function holder(string $directory): string
    {
        $holder = json_decode((string) @file_get_contents($directory . '/' . self::HOLDER), true);

        return is_array($holder)
            ? sprintf('process %d in %s, started %d minutes ago', $holder['process'] ?? 0, $holder['checkout'] ?? 'an unknown checkout', intdiv(time() - (int) ($holder['since'] ?? time()), 60))
            : 'it has not named itself yet';
    }
}
