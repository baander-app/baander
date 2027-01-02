<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\DeploymentRuntimeEnvironment;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use Symfony\Component\Finder\Finder;

/**
 * A worker gets only the settings that its environment admits. For any other it silently takes the default in the
 * `.env` of its image, so that links in emails led to localhost and webhooks to the operator's network were refused.
 */
final class WorkerSettingsTest extends TestCase
{
    /** Why a worker does without the setting. */
    private const array LEFT_OUT = [
        'AUTH_EXTRA_ORIGINS' => 'the web server signs people in',
        'AUTH_SPA_CLIENT_ID' => 'the web server signs people in',
        'OAUTH_ACCESS_TOKEN_SECRET_PATH' => 'the web server signs people in',
        'OAUTH_ACCESS_TOKEN_SIGNING' => 'the web server signs people in',
        'OAUTH_PRIVATE_KEY_PATH' => 'the web server signs people in',
        'OAUTH_PUBLIC_KEY_PATH' => 'the web server signs people in',
        'PASSWORD_RESET_EXPIRE' => 'the web server issues the tokens',
        'TRUSTED_PROXIES' => 'the web server answers requests',
        'WEB_DRAIN_SECONDS' => 'the web server answers requests',
        'WEB_QUERIES_YIELD' => 'the web server answers requests',
        'BAANDER_LOG_NODES' => 'the web server shows the logs',
        'HEALTH_MONITOR_INTERVAL_SECONDS' => 'the web server watches the components',
        'JOB_MONITOR_MAX_PAYLOAD_SIZE' => 'the worker keeps the value of its image',
        'FFMPEG_PATH' => 'the image decides',
        'FFPROBE_PATH' => 'the image decides',
        'HW_ACCEL_DEVICE' => 'the supervisor passes the value of the image',
        'HW_BITRATE_MULTIPLIER' => 'the supervisor passes the value of the image',
        'MESSENGER_CONSUMER_NAME' => 'the supervisor names each process',
        'OTEL_SERVICE_NAME' => 'both are one service',
        'DISCOGS_TOKEN' => 'only searches on the web server use it',
        'LASTFM_API_KEY' => 'only searches on the web server use it',
        'SPOTIFY_CLIENT_ID' => 'nothing calls the service',
        'SPOTIFY_CLIENT_SECRET' => 'nothing calls the service',
        'TASTE_DIVE_API_KEY' => 'nothing calls the service',
        'LRCLIB_BASE_URL' => 'the address of the public service, which no operator changes',
    ];

    public function testEverySettingReachesAWorkerOrHasAReasonNotTo(): void
    {
        $admitted = new ReflectionClassConstant(DeploymentRuntimeEnvironment::class, 'ALLOWED_KEYS')->getValue();
        $leftOut = array_values(array_diff($this->settings(), $admitted));

        self::assertSame(array_keys(self::sorted(self::LEFT_OUT)), $leftOut);
    }

    /** @return list<string> */
    private function settings(): array
    {
        $root = dirname(__DIR__, 5);
        $settings = [];
        foreach (new Finder()->files()->in(["{$root}/src", "{$root}/config"])->notPath('secrets')->name(['*.php', '*.yaml']) as $file) {
            preg_match_all("/\\benv(?:\\(|: ')(?:[a-z_]+:)*([A-Z][A-Z0-9_]+)/", $file->getContents(), $found);
            $settings = [...$settings, ...$found[1]];
        }
        $settings = array_unique($settings);
        sort($settings);

        return $settings;
    }

    /**
     * @param array<string, string> $reasons
     * @return array<string, string>
     */
    private static function sorted(array $reasons): array
    {
        ksort($reasons);

        return $reasons;
    }
}
