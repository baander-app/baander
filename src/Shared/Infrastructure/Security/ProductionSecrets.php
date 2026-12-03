<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Security;

use Baander\Core\EnvironmentVariable;
use Baander\Core\Secrets;

/**
 * The secrets a production process refuses to start without, judged by the rules the
 * deployment preset applies too ({@see Secrets}). Each must be set and private: not a value
 * committed to the repository's environment files and not a deployment-example placeholder.
 * APP_SECRET and STREAM_URL_HMAC_SECRET must hold 256 bits, as 64 hexadecimal digits or as
 * base64 or base64url of 32 bytes; the TOTP key keeps its own rule, base64 of exactly 32 bytes.
 *
 * The service credentials are checked too: the Redis password and the database password
 * must be set, at least 32 characters long and not the committed development password, in
 * REDIS_PASSWORD and in each connection URL that carries one, where the password is
 * measured percent-decoded. A Web Push private key, when one is configured, must not be a
 * key the repository ever committed. The test values `.env.test` commits pass this check,
 * because the tests boot production kernels on them; the preset refuses them. The test
 * secrets retired before the floor rose are refused here too: they pass the secret rule, git
 * history publishes them, and no test boots on them. Problems name the variable and never
 * print its value.
 */
final readonly class ProductionSecrets
{
    public const array VARIABLES = [EnvironmentVariable::APP_SECRET, EnvironmentVariable::STREAM_URL_HMAC_SECRET, EnvironmentVariable::AUTH_TOTP_ENCRYPTION_KEY];
    public const array CREDENTIAL_VARIABLES = [
        EnvironmentVariable::REDIS_PASSWORD,
        EnvironmentVariable::REDIS_URL,
        EnvironmentVariable::DATABASE_URL,
        EnvironmentVariable::DATABASE_CONTROL_URL,
        EnvironmentVariable::VAPID_PRIVATE_KEY,
    ];
    public const string PLACEHOLDER_PREFIX = Secrets::PLACEHOLDER_PREFIX;
    private const string BASE64_ENCODED_KEY = EnvironmentVariable::AUTH_TOTP_ENCRYPTION_KEY;

    /**
     * SHA-256 digests of the Web Push private keys the repository committed. The keys stay
     * public in history, so a deployment that copied one would sign pushes anyone can forge.
     */
    private const array COMMITTED_VAPID_KEY_DIGESTS = ['7b6c15f1d701c5f65583bbe323791643a5a38e9caf1382b0d005e44c3e3432b3'];

    /**
     * @param callable(string): ?string $lookup Resolves an environment variable, null when unset
     * @return list<string>
     */
    public function problems(callable $lookup): array
    {
        $problems = [];
        foreach (self::VARIABLES as $variable) {
            $value = $lookup($variable) ?? '';
            $problem = match (true) {
                in_array($value, Secrets::RETIRED_TEST_VALUES, true) => $variable . ' is a retired test value.',
                $variable === self::BASE64_ENCODED_KEY => Secrets::base64KeyProblem($variable, $value),
                default => Secrets::secretProblem($variable, $value),
            };
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }
        foreach (self::CREDENTIAL_VARIABLES as $variable) {
            $problem = self::credentialProblem($variable, $lookup($variable) ?? '');
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * @param callable(string): ?string $lookup
     * @throws ProductionSecretsRefusedException
     */
    public function assertConfigured(callable $lookup): void
    {
        $problems = $this->problems($lookup);
        if ($problems !== []) {
            throw new ProductionSecretsRefusedException($problems);
        }
    }

    /** Reads a variable the way the container's environment resolution does. */
    public static function environmentValue(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : null;
    }

    private static function credentialProblem(string $variable, string $value): ?string
    {
        $unset = trim($value) === '';

        return match ($variable) {
            EnvironmentVariable::REDIS_PASSWORD => $unset ? $variable . ' is not set.' : Secrets::passwordProblem($variable, $value),
            // The application authenticates with the URL's password; REDIS_PASSWORD may differ.
            EnvironmentVariable::REDIS_URL => $unset ? null : self::urlPasswordProblem($variable, $value),
            EnvironmentVariable::DATABASE_URL => $unset ? $variable . ' is not set.' : self::urlPasswordProblem($variable, $value),
            EnvironmentVariable::DATABASE_CONTROL_URL => $unset ? null : self::urlPasswordProblem($variable, $value),
            EnvironmentVariable::VAPID_PRIVATE_KEY => !$unset && in_array(hash('sha256', $value), self::COMMITTED_VAPID_KEY_DIGESTS, true)
                ? $variable . ' is a committed key.'
                : null,
            default => null,
        };
    }

    private static function urlPasswordProblem(string $variable, string $url): ?string
    {
        $password = self::urlPassword($url);

        return $password === ''
            ? $variable . ' has no password.'
            : Secrets::passwordProblem($variable . "'s password", $password);
    }

    private static function urlPassword(string $url): string
    {
        return (string) (parse_url($url, PHP_URL_PASS) ?? '') |> rawurldecode(...);
    }
}
