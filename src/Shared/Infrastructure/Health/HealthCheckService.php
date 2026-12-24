<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use App\Auth\Application\Port\SelfRegistrationInterface;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Shared\Infrastructure\Swoole\WorkerMemoryTable;
use Baander\Core\EnvironmentVariable;
use Baander\Core\Secrets;
use Doctrine\DBAL\Connection;
use Swoole\Server;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

final class HealthCheckService
{
    /** The PostgreSQL check's component name; health alerts wait for it before delivering. */
    public const string POSTGRESQL = 'postgresql';
    /** The memory check's component name; it alerts but does not decide the container's health. */
    public const string MEMORY = 'memory';

    private const float MEGABYTE = 1_048_576;
    /** A worker at or above this share of the memory limit makes the memory check unhealthy. */
    private const float MEMORY_UNHEALTHY_SHARE = 0.9;

    /**
     * @param string $accessTokenSigning The configured OAUTH_ACCESS_TOKEN_SIGNING, which decides the key files the web server needs
     * @param array<string, string> $apiKeys External API keys keyed by service name
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly RedisClientFactory $redisClientFactory,
        private readonly string $appEnv,
        private readonly string $appSecret,
        private readonly string $appUrl,
        private readonly string $oauthPrivateKeyPath,
        private readonly string $oauthPublicKeyPath,
        #[Autowire(param: 'auth.access_token.signing')]
        private readonly string $accessTokenSigning,
        #[Autowire(param: 'auth.access_token.secret_path')]
        private readonly string $accessTokenSecretPath,
        private readonly string $vapidPublicKey,
        private readonly string $vapidPrivateKey,
        private readonly ?string $mailerDsn,
        private readonly SelfRegistrationInterface $selfRegistration,
        private readonly MessengerWorkerHealth $messengerWorkerHealth,
        private readonly WorkerProfileHealth $workerProfileHealth,
        private readonly WorkerMemoryTable $workerMemory = new WorkerMemoryTable(),
        private readonly array $apiKeys = [],
    )
    {
    }

    /**
     * @return HealthCheckResult[]
     */
    public function check(): array
    {
        return [
            $this->checkPostgreSQL(),
            $this->checkRedis(),
            $this->messengerWorkerHealth->check(),
            $this->workerProfileHealth->check(),
            $this->checkSwoole(),
            $this->checkMemory(),
        ];
    }

    /**
     * Dependency readiness — checks if PostgreSQL and Redis are available. The
     * background worker, its deployment profile and memory are left out: check() still
     * reports them and the health monitor alerts on them, but none makes the web
     * container unready.
     *
     * @return HealthCheckResult[]
     */
    public function checkReadiness(): array
    {
        return [
            $this->checkPostgreSQL(),
            $this->checkRedis(),
        ];
    }

    /**
     * Whether a result decides the web container's own health. The background
     * worker's, its deployment profile's and memory's do not: they alert
     * administrators instead.
     */
    public static function affectsContainerHealth(HealthCheckResult $result): bool
    {
        return !in_array($result->component, [MessengerWorkerHealth::COMPONENT, WorkerProfileHealth::COMPONENT, self::MEMORY], true);
    }

    /**
     * Whether these results leave the web container healthy: no result that decides its
     * health reads unhealthy.
     *
     * @param HealthCheckResult[] $results
     */
    public static function containerHealthy(array $results): bool
    {
        return !array_any(
            $results,
            static fn (HealthCheckResult $result): bool => $result->status === HealthStatus::Unhealthy && self::affectsContainerHealth($result),
        );
    }

    /**
     * Process liveness — checks if the Swoole worker process is alive.
     * Always returns 200 if the process responds, even if Swoole stats are unavailable.
     */
    public function checkLiveness(): HealthCheckResult
    {
        $start = microtime(true);

        if (!function_exists('swoole_get_vm_status')) {
            return new HealthCheckResult(
                component: 'swoole',
                status: HealthStatus::Healthy,
                responseTimeMs: (microtime(true) - $start) * 1000,
                details: ['reason' => 'Process alive (Swoole extension not loaded)'],
            );
        }

        $stats = swoole_get_vm_status();
        if (count($stats) === 0) {
            return new HealthCheckResult(
                component: 'swoole',
                status: HealthStatus::Healthy,
                responseTimeMs: (microtime(true) - $start) * 1000,
                details: ['reason' => 'Process alive (not inside Swoole worker)'],
            );
        }

        return new HealthCheckResult(
            component: 'swoole',
            status: HealthStatus::Healthy,
            responseTimeMs: (microtime(true) - $start) * 1000,
            details: $stats,
        );
    }

    /**
     * Run all configuration validation checks.
     *
     * @return HealthCheckResult[]
     */
    public function checkConfiguration(): array
    {
        return [
            ...$this->checkRequiredEnvVars(),
            ...$this->checkEnvVarFormats(),
            $this->checkAppSecret(),
            $this->checkAccessTokenSigning(),
            ...$this->checkFrameworkConfig(),
            ...$this->checkRegistrationMailer(),
            ...$this->checkExternalApiKeys(),
            ...self::checkUrlWrappers(ini_get('allow_url_fopen')),
        ];
    }

    /**
     * The configuration problem an allow_url_fopen ini value amounts to. With the setting
     * on, a path that reaches a file function can name an http:// or ftp:// host and make
     * the server connect to it. The setting is INI_SYSTEM, so the application cannot turn
     * it off for itself.
     *
     * @return HealthCheckResult[]
     */
    public static function checkUrlWrappers(string|false $setting): array
    {
        if (!filter_var($setting, FILTER_VALIDATE_BOOL)) {
            return [];
        }

        return [
            new HealthCheckResult(
                component: 'php_settings',
                status: HealthStatus::Unhealthy,
                responseTimeMs: 0.0,
                details: [
                    'severity' => 'error',
                    'var' => 'allow_url_fopen',
                    'message' => 'PHP setting allow_url_fopen is on, so a file path can make the server connect to an http:// or ftp:// host.',
                    'suggestion' => 'Turn allow_url_fopen off in php.ini and in every conf.d file that sets it; the images ship it off.',
                ],
            ),
        ];
    }

    public function checkPostgreSQL(): HealthCheckResult
    {
        $start = microtime(true);

        try {
            $result = $this->connection->executeQuery('SELECT 1')->fetchOne();
            $elapsed = (microtime(true) - $start) * 1000;

            return new HealthCheckResult(
                component: self::POSTGRESQL,
                status: HealthStatus::Healthy,
                responseTimeMs: $elapsed,
                details: ['connected' => true],
            );
        } catch (Throwable $e) {
            return new HealthCheckResult(
                component: self::POSTGRESQL,
                status: HealthStatus::Unhealthy,
                responseTimeMs: (microtime(true) - $start) * 1000,
                details: ['error' => $e->getMessage()],
            );
        }
    }

    public function checkRedis(): HealthCheckResult
    {
        $start = microtime(true);

        try {
            [$pingResult, $dbsize] = $this->redisClientFactory->borrow(function (\Redis $redis): array {
                return [$redis->ping(), $redis->dbsize()];
            });

            $ping = $pingResult === true || $pingResult === 'PONG';
            return new HealthCheckResult(
                component: 'redis',
                status: $ping ? HealthStatus::Healthy : HealthStatus::Unhealthy,
                responseTimeMs: (microtime(true) - $start) * 1000,
                details: [
                    'connected' => true,
                    'dbSize'    => $dbsize,
                ],
            );
        } catch (Throwable $e) {
            return new HealthCheckResult(
                component: 'redis',
                status: HealthStatus::Unhealthy,
                responseTimeMs: (microtime(true) - $start) * 1000,
                details: ['error' => $e->getMessage()],
            );
        }
    }

    private function checkSwoole(): HealthCheckResult
    {
        $start = microtime(true);

        if (!class_exists(Server::class) || !function_exists('swoole_get_vm_status')) {
            return new HealthCheckResult(
                component: 'swoole',
                status: HealthStatus::NotAvailable,
                responseTimeMs: 0.0,
                details: ['reason' => 'Swoole extension not loaded'],
            );
        }

        $stats = swoole_get_vm_status();
        if (count($stats) === 0) {
            return new HealthCheckResult(
                component: 'swoole',
                status: HealthStatus::NotAvailable,
                responseTimeMs: (microtime(true) - $start) * 1000,
                details: ['reason' => 'Not running inside a Swoole worker'],
            );
        }

        return new HealthCheckResult(
            component: 'swoole',
            status: HealthStatus::Healthy,
            responseTimeMs: (microtime(true) - $start) * 1000,
            details: $stats,
        );
    }

    /**
     * The HTTP worker using the most real memory, against PHP's memory limit. Inside
     * the server the workers' own reports decide (WorkerMemoryTable); outside it
     * (console, tests), or before any worker has reported, the calling process is
     * measured and workerId is null.
     */
    private function checkMemory(): HealthCheckResult
    {
        $start = microtime(true);
        $limit = MemoryLimit::parse((string) ini_get('memory_limit'));
        $worst = $this->workerMemory->largest(time());
        $bytes = $worst['bytes'] ?? memory_get_usage(true);
        $share = $limit === null ? null : $bytes / $limit;

        return new HealthCheckResult(
            component: self::MEMORY,
            status: match (true) {
                $share === null => HealthStatus::NotAvailable,
                $share >= self::MEMORY_UNHEALTHY_SHARE => HealthStatus::Unhealthy,
                default => HealthStatus::Healthy,
            },
            responseTimeMs: (microtime(true) - $start) * 1000,
            details: [
                'workerId' => $worst['workerId'] ?? null,
                'usageMb' => round($bytes / self::MEGABYTE, 2),
                'limitMb' => $limit === null ? null : round($limit / self::MEGABYTE, 2),
                'usagePercent' => $share === null ? null : round($share * 100, 1),
            ],
        );
    }

    // --- Configuration validation checks ---

    /**
     * @return HealthCheckResult[]
     */
    private function checkRequiredEnvVars(): array
    {
        $results = [];
        $isProd = $this->appEnv === 'prod';

        // Always required
        foreach ([EnvironmentVariable::DATABASE_URL, EnvironmentVariable::REDIS_URL, EnvironmentVariable::APP_SECRET, EnvironmentVariable::APP_URL, EnvironmentVariable::APP_DOMAIN] as $var) {
            $val = getenv($var);
            if ($val === false || $val === '') {
                $results[] = new HealthCheckResult(
                    component: 'env',
                    status: HealthStatus::Unhealthy,
                    responseTimeMs: 0.0,
                    details: [
                        'severity' => 'error',
                        'var' => $var,
                        'message' => sprintf('Required environment variable %s is missing.', $var),
                        'suggestion' => sprintf('Add %s to your .env file.', $var),
                    ],
                );
            }
        }

        // Production-only
        if ($isProd) {
            foreach ([EnvironmentVariable::REDIS_PASSWORD] as $var) {
                $val = getenv($var);
                if ($val === false || $val === '') {
                    $results[] = new HealthCheckResult(
                        component: 'env',
                        status: HealthStatus::Unhealthy,
                        responseTimeMs: 0.0,
                        details: [
                            'severity' => 'error',
                            'var' => $var,
                            'message' => sprintf('Required production variable %s is missing.', $var),
                            'suggestion' => sprintf('Add %s to your .env file before deploying to production.', $var),
                        ],
                    );
                }
            }
        }

        // Feature-dependent (warn only)
        // Only the rsa signing mode reads the key pair.
        $keyPairVars = $this->accessTokenSigning === 'rsa'
            ? [EnvironmentVariable::OAUTH_PRIVATE_KEY_PATH => 'OAuth', EnvironmentVariable::OAUTH_PUBLIC_KEY_PATH => 'OAuth']
            : [];
        $featureVars = [
            EnvironmentVariable::MAILER_DSN => 'email',
            ...$keyPairVars,
            EnvironmentVariable::MESSENGER_TRANSPORT_DSN => 'async jobs',
        ];
        foreach ($featureVars as $var => $feature) {
            $val = getenv($var);
            if ($val === false || $val === '') {
                $results[] = new HealthCheckResult(
                    component: 'env',
                    status: HealthStatus::NotAvailable,
                    responseTimeMs: 0.0,
                    details: [
                        'severity' => 'warning',
                        'var' => $var,
                        'message' => sprintf('Optional variable %s is not set. %s features will be unavailable.', $var, $feature),
                        'suggestion' => sprintf('Set %s if you need %s functionality.', $var, $feature),
                    ],
                );
            }
        }

        return $results;
    }

    /**
     * @return HealthCheckResult[]
     */
    private function checkEnvVarFormats(): array
    {
        $results = [];
        $isProd = $this->appEnv === 'prod';

        // DATABASE_URL format
        $dbUrl = getenv(EnvironmentVariable::DATABASE_URL);
        if ($dbUrl !== false && $dbUrl !== '') {
            if (!str_starts_with($dbUrl, 'postgresql://') && !str_starts_with($dbUrl, 'pdo-pgsql://')) {
                $results[] = new HealthCheckResult(
                    component: 'env',
                    status: HealthStatus::Unhealthy,
                    responseTimeMs: 0.0,
                    details: [
                        'severity' => 'error',
                        'var' => EnvironmentVariable::DATABASE_URL,
                        'message' => 'DATABASE_URL must start with postgresql:// or pdo-pgsql://.',
                    ],
                );
            }
        }

        // REDIS_URL format
        $redisUrl = getenv(EnvironmentVariable::REDIS_URL);
        if ($redisUrl !== false && $redisUrl !== '') {
            if (preg_match('#^rediss?://#', $redisUrl) !== 1) {
                $results[] = new HealthCheckResult(
                    component: 'env',
                    status: HealthStatus::Unhealthy,
                    responseTimeMs: 0.0,
                    details: [
                        'severity' => 'error',
                        'var' => EnvironmentVariable::REDIS_URL,
                        'message' => 'REDIS_URL must start with redis:// or rediss://.',
                    ],
                );
            }
        }

        // APP_URL format
        if ($isProd && $this->appUrl !== '') {
            $parsed = parse_url($this->appUrl);
            if ($parsed === false || ($parsed['scheme'] ?? '') !== 'https') {
                $results[] = new HealthCheckResult(
                    component: 'env',
                    status: HealthStatus::Unhealthy,
                    responseTimeMs: 0.0,
                    details: [
                        'severity' => 'error',
                        'var' => EnvironmentVariable::APP_URL,
                        'message' => 'APP_URL must be a valid HTTPS URL in production.',
                        'suggestion' => 'Set APP_URL to https://your-domain.com.',
                    ],
                );
            }
        }

        return $results;
    }

    private function checkAppSecret(): HealthCheckResult
    {
        if ($this->appEnv !== 'prod') {
            return new HealthCheckResult(
                component: 'app_secret',
                status: HealthStatus::Healthy,
                responseTimeMs: 0.0,
                details: ['severity' => 'ok'],
            );
        }

        if ($this->appSecret === 'change_me_in_production') {
            return new HealthCheckResult(
                component: 'app_secret',
                status: HealthStatus::Unhealthy,
                responseTimeMs: 0.0,
                details: [
                    'severity' => 'error',
                    'message' => 'APP_SECRET is still set to the default placeholder value.',
                    'suggestion' => 'Generate a secure secret (e.g. php -r \'echo bin2hex(random_bytes(32))\') and set APP_SECRET.',
                ],
            );
        }

        return new HealthCheckResult(
            component: 'app_secret',
            status: HealthStatus::Healthy,
            responseTimeMs: 0.0,
            details: ['severity' => 'ok'],
        );
    }

    /**
     * The key material of the configured access token signing mode, under the component
     * name `oauth_keys`. The web server does not start without it, so a missing or unusable
     * file is an error in production. Key files the mode does not read are named without
     * failing.
     */
    private function checkAccessTokenSigning(): HealthCheckResult
    {
        return match ($this->accessTokenSigning) {
            'hmac' => $this->checkAccessTokenSecret(),
            'rsa' => $this->checkOAuthKeyFiles(),
            default => new HealthCheckResult(
                component: 'oauth_keys',
                status: HealthStatus::Unhealthy,
                responseTimeMs: 0.0,
                details: [
                    'severity' => 'error',
                    'message' => sprintf('OAUTH_ACCESS_TOKEN_SIGNING must be "hmac" or "rsa", got "%s"; the web server does not start.', $this->accessTokenSigning),
                    'suggestion' => 'Set OAUTH_ACCESS_TOKEN_SIGNING to hmac, the default, or to rsa.',
                ],
            ),
        };
    }

    private function checkAccessTokenSecret(): HealthCheckResult
    {
        $problem = $this->accessTokenSecretProblem();
        if ($problem !== null) {
            $isProd = $this->appEnv === 'prod';

            return new HealthCheckResult(
                component: 'oauth_keys',
                status: $isProd ? HealthStatus::Unhealthy : HealthStatus::NotAvailable,
                responseTimeMs: 0.0,
                details: [
                    'severity' => $isProd ? 'error' : 'warning',
                    'message' => $problem . ' The web server does not start without a secret of 256 bits.',
                    'suggestion' => 'Run app:oauth:generate-keys to create the secret, or set OAUTH_ACCESS_TOKEN_SECRET_PATH to its file.',
                ],
            );
        }

        $unused = array_values(array_filter(
            [$this->oauthPrivateKeyPath, $this->oauthPublicKeyPath],
            static fn (string $path): bool => $path !== '' && file_exists($path),
        ));
        if ($unused === []) {
            return new HealthCheckResult(
                component: 'oauth_keys',
                status: HealthStatus::Healthy,
                responseTimeMs: 0.0,
                details: ['severity' => 'ok'],
            );
        }

        return new HealthCheckResult(
            component: 'oauth_keys',
            status: HealthStatus::Healthy,
            responseTimeMs: 0.0,
            details: [
                'severity' => 'warning',
                'message' => sprintf('Access tokens are tagged with HMAC (OAUTH_ACCESS_TOKEN_SIGNING=hmac), so the web server does not read the RSA key files %s.', implode(' and ', $unused)),
                'suggestion' => 'Remove them unless you plan to set OAUTH_ACCESS_TOKEN_SIGNING=rsa again.',
            ],
        );
    }

    /**
     * Why the web server would refuse the access token secret file, by the rule it applies
     * when it starts, or null. The message names the file and never its contents.
     */
    private function accessTokenSecretProblem(): ?string
    {
        $path = $this->accessTokenSecretPath;
        $file = sprintf('The access token secret file "%s"', $path);
        $contents = $path !== '' && is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        if ($contents === false) {
            return $file . ' does not exist or cannot be read.';
        }
        // The floor rule measures the value as given, so the one line ending a text file ends with goes first.
        $secret = (string) preg_replace('/\r?\n\z/', '', $contents);

        return $secret === '' ? $file . ' is empty.' : Secrets::secretProblem($file, $secret);
    }

    private function checkOAuthKeyFiles(): HealthCheckResult
    {
        $isProd = $this->appEnv === 'prod';
        $issues = [];
        $worstStatus = HealthStatus::Healthy;

        $keyPaths = [
            'private' => $this->oauthPrivateKeyPath,
            'public' => $this->oauthPublicKeyPath,
        ];

        foreach ($keyPaths as $type => $path) {
            if ($path === '' || $path === '0') {
                $issues[] = sprintf('OAuth %s key path is not configured.', $type);
                $worstStatus = HealthStatus::NotAvailable;
                continue;
            }

            $resolvedPath = str_replace('%kernel.project_dir%', dirname(__DIR__, 3), $path);
            if (!file_exists($resolvedPath) || !is_readable($resolvedPath)) {
                $status = $isProd ? HealthStatus::Unhealthy : HealthStatus::NotAvailable;
                $issues[] = sprintf('OAuth %s key file not found at: %s.', $type, $path);
                $worstStatus = match (true) {
                    $worstStatus === HealthStatus::Unhealthy => HealthStatus::Unhealthy,
                    $status === HealthStatus::Unhealthy => HealthStatus::Unhealthy,
                    default => $status,
                };
            }
        }

        if ($issues === []) {
            return new HealthCheckResult(
                component: 'oauth_keys',
                status: HealthStatus::Healthy,
                responseTimeMs: 0.0,
                details: ['severity' => 'ok'],
            );
        }

        return new HealthCheckResult(
            component: 'oauth_keys',
            status: $worstStatus,
            responseTimeMs: 0.0,
            details: [
                'severity' => $worstStatus === HealthStatus::Unhealthy ? 'error' : 'warning',
                'message' => implode(' ', $issues),
                'messages' => $issues,
                'suggestion' => 'Run app:oauth:generate-keys to create the key pair, or set OAUTH_PRIVATE_KEY_PATH and OAUTH_PUBLIC_KEY_PATH to its files.',
            ],
        );
    }

    /**
     * @return HealthCheckResult[]
     */
    private function checkFrameworkConfig(): array
    {
        $results = [];

        // VAPID key pairs
        $vapidPub = $this->vapidPublicKey;
        $vapidPriv = $this->vapidPrivateKey;
        $hasPub = $vapidPub !== '' && $vapidPub !== '0';
        $hasPriv = $vapidPriv !== '' && $vapidPriv !== '0';

        if ($hasPub !== $hasPriv) {
            $results[] = new HealthCheckResult(
                component: 'vapid_keys',
                status: HealthStatus::NotAvailable,
                responseTimeMs: 0.0,
                details: [
                    'severity' => 'warning',
                    'message' => 'VAPID keys must both be present or both absent. Only one is currently set.',
                    'suggestion' => 'Set both VAPID_PUBLIC_KEY and VAPID_PRIVATE_KEY, or remove both.',
                ],
            );
        }

        return $results;
    }

    /**
     * Open self-registration needs mail: a new account confirms its address through an
     * emailed link, which a null:// mailer discards.
     *
     * @return HealthCheckResult[]
     */
    private function checkRegistrationMailer(): array
    {
        if (!str_starts_with($this->mailerDsn ?? '', 'null://') || !$this->registrationIsOpen()) {
            return [];
        }

        return [
            new HealthCheckResult(
                component: 'registration',
                status: HealthStatus::NotAvailable,
                responseTimeMs: 0.0,
                details: [
                    'severity' => 'warning',
                    'var' => EnvironmentVariable::MAILER_DSN,
                    'message' => 'Self-registration is open, but MAILER_DSN discards every email, so new accounts never get their verification link.',
                    'suggestion' => 'Point MAILER_DSN at a mail server, or close registration with app:settings:set auth.registration_open false.',
                ],
            ),
        ];
    }

    /**
     * The setting lives in the database. When it cannot be read, the PostgreSQL health check
     * reports why and this one stays quiet: the configuration checks run on a worker's first
     * request and must never throw.
     */
    private function registrationIsOpen(): bool
    {
        try {
            return $this->selfRegistration->isOpen();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return HealthCheckResult[]
     */
    private function checkExternalApiKeys(): array
    {
        $results = [];

        $checks = [
            'DISCOGS_TOKEN' => 'Discogs',
            'LASTFM_API_KEY' => 'Last.fm',
            'SPOTIFY_CLIENT_ID' => 'Spotify',
        ];

        foreach ($checks as $envVar => $service) {
            $val = $this->apiKeys[$service] ?? '';
            if ($val === '') {
                continue; // An empty key produces no result.
            }

            if (trim($val) |> strlen(...) < 8) {
                $results[] = new HealthCheckResult(
                    component: 'api_keys',
                    status: HealthStatus::NotAvailable,
                    responseTimeMs: 0.0,
                    details: [
                        'severity' => 'warning',
                        'var' => $envVar,
                        'message' => sprintf('%s API key value seems too short.', $service),
                        'suggestion' => 'Verify the key is correct.',
                    ],
                );
            }
        }

        return $results;
    }
}
