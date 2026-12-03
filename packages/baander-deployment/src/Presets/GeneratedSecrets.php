<?php

declare(strict_types=1);

namespace Baander\Deployment\Presets;

use Baander\Core\EnvironmentVariable;
use Baander\Core\Secrets;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;

/**
 * The secrets and passwords a preset generates for a configuration that leaves them out, one
 * file per variable in a directory of the private state. The preset writes a file once and
 * never again: a later start reads it back, and a file whose content does not meet its
 * variable's rule is refused, not replaced. Only the operator replaces or deletes one.
 *
 * It runs in the preset tooling, without the application kernel: a production kernel refuses
 * to boot without the secrets generated here.
 */
final readonly class GeneratedSecrets
{
    /**
     * The secrets a deployment that already has data may still receive: no stored data is
     * sealed under either. A new stream-URL secret ends the signed URLs issued so far, and the
     * preset gives Redis its password on every start. A new `APP_SECRET` or TOTP key would
     * leave stored webhook and TOTP secrets unreadable, and a new database password would
     * replace the one the roles hold.
     */
    public const array WITHOUT_STORED_DATA = [EnvironmentVariable::STREAM_URL_HMAC_SECRET, EnvironmentVariable::REDIS_PASSWORD];

    public function __construct(public string $directory) {}

    /**
     * The value of each given variable: the kept one, or a new one where the rules allow it.
     * Every refusal is decided before the first file is written, so a refused call generates
     * nothing.
     *
     * A kept value is returned only while it is the one the deployment last used. Where the
     * operator supplied another since and leaves it out again, the kept file holds the value
     * that was replaced: returning to it would change a secret in use, and would bring back
     * one that may have been replaced because it leaked. That holds for all five, so the two
     * that may be generated over data are refused here too; their way to a fresh value is a
     * deleted kept file.
     *
     * @param list<string> $variables The secrets and passwords the configuration leaves out.
     * @param \Closure(string): bool $volumeExists Whether the daemon holds a volume of that name; asked only when a variable has no kept value.
     * @param array<string,string> $lastUsed The environment of the last saved configuration.
     * @return array{secrets: array<string,string>, generated: list<string>}
     */
    public function resolve(array $variables, string $databaseVolume, \Closure $volumeExists, #[\SensitiveParameter] array $lastUsed): array
    {
        $secrets = [];
        foreach ($variables as $variable) {
            $secrets[$variable] = $this->kept($variable);
        }
        $replaced = array_filter($secrets, static fn(?string $kept, string $variable): bool => $kept !== null && isset($lastUsed[$variable]) && !hash_equals($lastUsed[$variable], $kept), ARRAY_FILTER_USE_BOTH)
            |> array_keys(...);
        if ($replaced !== []) {
            throw new \InvalidArgumentException(sprintf(
                'The configuration leaves out %s, but the last render or start did not use what is kept under %s. The preset does not go back to a kept value on its own: '
                . 'set the value in the configuration again, or write that value to the kept file.',
                self::sentence($replaced),
                $this->directory,
            ));
        }
        $absent = array_filter($secrets, is_null(...)) |> array_keys(...);
        if ($absent === []) {
            return ['secrets' => $secrets, 'generated' => []];
        }
        $refused = $volumeExists($databaseVolume) ? array_diff($absent, self::WITHOUT_STORED_DATA) |> array_values(...) : [];
        if ($refused !== []) {
            throw new \InvalidArgumentException(sprintf(
                'The configuration leaves out %s, and the database volume %s already exists. The preset generates %s only for a new installation: '
                . 'set %s in the configuration to the value this installation ran with, or restore the state directory that kept it.',
                self::sentence($refused),
                $databaseVolume,
                count($refused) === 1 ? 'it' : 'them',
                count($refused) === 1 ? 'it' : 'each',
            ));
        }
        foreach ($absent as $variable) {
            $secrets[$variable] = self::generate($variable);
        }
        PrivateDirectory::prepare($this->directory);
        foreach ($absent as $variable) {
            AtomicFile::write($this->path($variable), $secrets[$variable] . "\n");
        }

        return ['secrets' => $secrets, 'generated' => $absent];
    }

    /**
     * What the operator reads after a generation: the variables and the directory, never a value.
     *
     * @param list<string> $generated
     */
    public function notice(array $generated): string
    {
        return sprintf(
            'Generated %s, one file each in %s. Back up the state directory together with the database: '
            . 'for a deployment that has data, the preset never generates %s again.',
            self::sentence($generated),
            $this->directory,
            self::sentence(array_diff(Configuration::secretVariables(), self::WITHOUT_STORED_DATA) |> array_values(...), 'or'),
        );
    }

    /** The kept value of a variable, or null when no file is kept for it. */
    private function kept(string $variable): ?string
    {
        $path = $this->path($variable);
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        PrivateDirectory::assertNoSymlinks($path);
        $content = is_file($path) ? @file_get_contents($path) : false;
        // One trailing newline is the file's own; anything else belongs to the value and is measured with it.
        $value = $content === false || !str_ends_with($content, "\n") ? $content : substr($content, 0, -1);
        // The configuration refuses the same characters in an environment value. The password rule
        // would count a carriage return, and the strict base64 decoder skips one.
        if (is_string($value) && preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new \RuntimeException('The kept secret ' . $path . ' holds a control character, such as the carriage return of a CRLF line ending. The preset does not replace a kept file: restore or correct it.');
        }
        if ($value === false || Configuration::secretProblem($variable, $value) !== null) {
            throw new \RuntimeException('The kept secret ' . $path . ' does not meet the rule for ' . $variable . '. The preset does not replace a kept file: restore or correct it.');
        }

        return $value;
    }

    /**
     * 256 random bits: as base64 of the 32 bytes for the TOTP key, whose cipher takes exactly
     * that key, and as 64 hexadecimal digits otherwise. The digits are this generator's
     * choice, not a rule for passwords, whose floor counts characters of any kind: a password
     * travels in connection URLs and to the Redis and pooler credential helpers, and
     * hexadecimal digits need no encoding in any of them.
     */
    private static function generate(string $variable): string
    {
        $bytes = random_bytes(Secrets::MINIMUM_SECRET_BYTES);

        return (Configuration::SECRETS[$variable] ?? false) ? base64_encode($bytes) : bin2hex($bytes);
    }

    private function path(string $variable): string
    {
        if (!in_array($variable, Configuration::secretVariables(), true)) {
            throw new \InvalidArgumentException($variable . ' is not a deployment secret.');
        }

        return $this->directory . '/' . $variable;
    }

    /** @param list<string> $variables */
    private static function sentence(array $variables, string $conjunction = 'and'): string
    {
        $last = array_pop($variables);

        return $variables === [] ? (string) $last : implode(', ', $variables) . ' ' . $conjunction . ' ' . $last;
    }
}
