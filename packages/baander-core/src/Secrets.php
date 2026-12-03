<?php

declare(strict_types=1);

namespace Baander\Core;

/**
 * The rules a deployment's secrets and service passwords meet. The production boot check and
 * the deployment preset both apply them, so the placeholder, committed-value, encoding and
 * length rules cannot drift between render and boot. A problem names the variable and never
 * its value.
 *
 * The rules bound a value's alphabet and length, not its randomness: a value that passes
 * holds 256 bits only when it was drawn at random.
 *
 * The committed values are listed rather than read from the environment files, so an operator
 * who writes a real secret into a deployed `.env` is not refused for it.
 */
final class Secrets
{
    public const string PLACEHOLDER_PREFIX = 'replace-with-';
    public const int MINIMUM_SECRET_BYTES = 32;
    public const int MINIMUM_SECRET_HEX_CHARACTERS = 2 * self::MINIMUM_SECRET_BYTES;
    public const int MINIMUM_PASSWORD_CHARACTERS = 32;

    /** The values `.env.dev` and `.env.example` commit for the application secrets. */
    public const array COMMITTED_DEFAULTS = [
        'change_me_in_production',
        'aba6bf1488f290aaaf6f5a8371bd0f6c',
        'dev-secret-change-me-in-production',
        'change-me-to-a-random-64-char-secret-in-production',
        'vhDAUukeCl95XW2ZyaTcQbB67hk3cv0yLDiezobAarA=',
    ];

    /** The Redis and database password the development environment files commit. */
    public const array COMMITTED_PASSWORDS = ['baander'];

    /**
     * The secrets and passwords `.env.test` and the test stack's `compose.test.yaml` commit:
     * the application secret, the stream-URL secret, the TOTP key, and the database, Redis,
     * PostgreSQL superuser and Redis administrator passwords. After them, the application
     * secret, stream-URL secret and TOTP key the fixture workflows give their production
     * containers. The tests boot production kernels on those, so the boot check accepts them.
     * The last entry is the access-token secret the test environment reads from
     * `tests/Fixtures/Auth/access-token.secret`, which the web start check accepts outside the
     * prod environment. The preset refuses every one of them.
     */
    public const array COMMITTED_TEST_VALUES = [
        '5f013684378e17fd12b7ffdb3d52015d1ab933f3a78d0bfa81acef48d9eb62e8',
        '6f2a2e0d3dfcc8e3ee51e876637e2b34204c0c3de3fe35a7ff26266925fa99e9',
        '5IG63F//ty2qMfGR70X0miwxsdGGVFfIpy61FUgK5Qc=',
        '013fea06e80783d46de8a1782c1e6d0a',
        '6706af0164f758b3cf2c9fe7d5446dbb',
        'test-only-postgres-superuser-password',
        'da78baf8b2baebe8a2e4cdb3a472cebe',
        'f53b448377c08b87b20ddbc0ccd5f0c476ceae6896f61e29eeba5b6b09cf92a2',
        '2ccbcc3ee7bb72bcc73abe4ed37fe587a0b4105244a904813435f4fb0eb85ec3',
        'Zml4dHVyZS10ZXN0LW9ubHktdG90cC1rZXktMzJiISE=',
        'fd5a43a039afeffb0e284ab871a530ce58706b3f68fcf0d6212319d89facf4c2',
    ];

    /**
     * The test secrets `.env.test` and the fixture workflows committed while the floor was 32
     * bytes of any text. Git history keeps them, and each still passes the secret rule as
     * unpadded base64url, so the preset and the production boot check refuse them by value.
     * The passwords retired with them are under the password floor and need no entry.
     */
    public const array RETIRED_TEST_VALUES = [
        'test-only-app-secret-never-use-in-production',
        'test-only-stream-url-secret-never-use-in-production',
        'fixture-test-only-app-secret-not-for-production',
        'fixture-test-only-stream-secret-not-for-production',
    ];

    private const string HEXADECIMAL_PATTERN = '/^[0-9A-Fa-f]+$/D';
    /** Digits of the standard or of the URL-safe base64 alphabet, never both, and optional padding. */
    private const string BASE64_PATTERN = '/^(?<digits>[A-Za-z0-9+\/]+|[A-Za-z0-9_-]+)(?<padding>={0,2})$/D';

    /**
     * A problem with an application secret, or null. A value made only of hexadecimal digits
     * is measured as hexadecimal, because every such value is also base64 and would count for
     * more there: 44 hexadecimal digits hold 176 bits and decode as base64 to 33 bytes. Any
     * other value must be base64 or base64url of at least 32 bytes, padded or not. The value is
     * measured as given, so surrounding whitespace is refused, not trimmed.
     */
    public static function secretProblem(string $variable, string $value): ?string
    {
        $problem = self::unusableProblem($variable, $value);
        if ($problem !== null) {
            return $problem;
        }
        if (preg_match(self::HEXADECIMAL_PATTERN, $value) === 1) {
            return strlen($value) < self::MINIMUM_SECRET_HEX_CHARACTERS
                ? sprintf('%s holds less than %d bits: a hexadecimal value needs %d characters.', $variable, 8 * self::MINIMUM_SECRET_BYTES, self::MINIMUM_SECRET_HEX_CHARACTERS)
                : null;
        }
        $bytes = self::base64Bytes($value);

        return match (true) {
            $bytes === null => $variable . ' is neither hexadecimal nor base64 or base64url.',
            $bytes < self::MINIMUM_SECRET_BYTES => sprintf('%s holds less than %d bits: a base64 or base64url value must decode to %d bytes.', $variable, 8 * self::MINIMUM_SECRET_BYTES, self::MINIMUM_SECRET_BYTES),
            default => null,
        };
    }

    /**
     * A problem with a key that is base64 of its bytes, such as the TOTP encryption key, or
     * null. The key is measured decoded and by PHP's own strict decoder, as its consumer reads it,
     * and must hold exactly 32 bytes: the TOTP cipher refuses any other length when it is built.
     */
    public static function base64KeyProblem(string $variable, string $value): ?string
    {
        $problem = self::unusableProblem($variable, $value);
        if ($problem !== null) {
            return $problem;
        }
        $bytes = base64_decode($value, true);

        return match (true) {
            $bytes === false => $variable . ' is not base64.',
            strlen($bytes) < self::MINIMUM_SECRET_BYTES => sprintf('%s is shorter than %d bytes.', $variable, self::MINIMUM_SECRET_BYTES),
            strlen($bytes) > self::MINIMUM_SECRET_BYTES => sprintf('%s is longer than %d bytes.', $variable, self::MINIMUM_SECRET_BYTES),
            default => null,
        };
    }

    /**
     * A problem with a Redis or database password that is set, or null. Every character
     * counts, whatever it is; a password that is not UTF-8 is counted in bytes.
     */
    public static function passwordProblem(string $variable, string $password): ?string
    {
        $characters = preg_match_all('/./su', $password);
        $length = $characters === false ? strlen($password) : $characters;

        return match (true) {
            in_array($password, self::COMMITTED_PASSWORDS, true) => $variable . ' is a committed default.',
            str_starts_with($password, self::PLACEHOLDER_PREFIX) => $variable . ' is a placeholder.',
            $length < self::MINIMUM_PASSWORD_CHARACTERS => sprintf('%s is shorter than %d characters.', $variable, self::MINIMUM_PASSWORD_CHARACTERS),
            default => null,
        };
    }

    /** Whether a value is one the repository commits or committed, its test values included. */
    public static function committed(string $value): bool
    {
        return in_array($value, [...self::COMMITTED_DEFAULTS, ...self::COMMITTED_PASSWORDS, ...self::COMMITTED_TEST_VALUES, ...self::RETIRED_TEST_VALUES], true);
    }

    private static function unusableProblem(string $variable, string $value): ?string
    {
        return match (true) {
            trim($value) === '' => $variable . ' is not set.',
            in_array($value, self::COMMITTED_DEFAULTS, true) => $variable . ' is a committed default.',
            str_starts_with($value, self::PLACEHOLDER_PREFIX) => $variable . ' is a placeholder.',
            default => null,
        };
    }

    /**
     * The bytes a base64 or base64url text encodes, or null when it is neither. Counted from
     * the digits instead of decoded: PHP's strict decoder skips whitespace. Four digits carry
     * three bytes, a lone fifth digit carries none, and padding, when present, must complete
     * the last group of four.
     */
    private static function base64Bytes(string $value): ?int
    {
        if (preg_match(self::BASE64_PATTERN, $value, $match) !== 1) {
            return null;
        }
        $digits = strlen($match['digits']);
        $padding = strlen($match['padding']);
        if ($digits % 4 === 1 || ($padding > 0 && ($digits + $padding) % 4 !== 0)) {
            return null;
        }

        return intdiv($digits * 3, 4);
    }
}
