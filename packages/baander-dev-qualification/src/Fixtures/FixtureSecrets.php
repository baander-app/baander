<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures;

/**
 * Test-only secrets for the disposable production containers the fixture workflows start.
 * A production kernel refuses to boot on the committed `.env` defaults, on placeholders and
 * on secrets below 256 bits, so every fixture that runs `APP_ENV=prod` supplies these. They
 * are public: `Baander\Core\Secrets::COMMITTED_TEST_VALUES` lists each one, so the
 * deployment preset refuses them.
 */
final class FixtureSecrets
{
    public const array ENVIRONMENT = [
        'APP_SECRET' => 'f53b448377c08b87b20ddbc0ccd5f0c476ceae6896f61e29eeba5b6b09cf92a2',
        'STREAM_URL_HMAC_SECRET' => '2ccbcc3ee7bb72bcc73abe4ed37fe587a0b4105244a904813435f4fb0eb85ec3',
        'AUTH_TOTP_ENCRYPTION_KEY' => 'Zml4dHVyZS10ZXN0LW9ubHktdG90cC1rZXktMzJiISE=',
    ];

    /** @return list<string> `KEY=VALUE` assignments. */
    public static function assignments(): array
    {
        return array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys(self::ENVIRONMENT), self::ENVIRONMENT);
    }

    /** @return list<string> Docker `-e KEY=VALUE` arguments. */
    public static function dockerFlags(): array
    {
        return array_merge(...array_map(static fn(string $assignment): array => ['-e', $assignment], self::assignments()));
    }
}
