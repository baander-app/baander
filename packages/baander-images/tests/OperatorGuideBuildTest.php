<?php

declare(strict_types=1);

namespace Baander\Images\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The operator guide installs the production images through the deployment preset. A development
 * build or the development stack's `app` service in an operator page would hand an operator the
 * stack that runs with APP_ENV=dev, a privileged container and published database ports. An
 * installation host has Docker and a shell but no PHP, so its commands run in an image.
 */
final class OperatorGuideBuildTest extends TestCase
{
    /** @var array<string,string> rule name => pattern */
    private const array RULES = [
        'development image build' => '/--target(?:\s+|=)dev(?![\w-])/',
        'development stack app service' => '/\bdc\s+exec\s+(?:-[A-Za-z]+\s+)*app\b/',
        'host PHP' => '~\bphp\s+(?:-d\s+\S+\s+)*(?:scripts/\S+|bin/worker-deployment\.php)|\b(?:deploy-preset|build-application)\.php\b|(?<! web )\bphp\s+-r\b|\bcomposer\s+(?:--working-dir|-d|install)\b~',
    ];

    public function testOperatorPagesGiveOnlyCommandsOfAnInstallation(): void
    {
        $root = dirname(__DIR__, 3);
        $violations = [];
        foreach (self::operatorPages($root) as $path) {
            foreach (self::violations((string) file_get_contents($path)) as $violation) {
                $violations[] = substr($path, strlen($root) + 1) . ': ' . $violation;
            }
        }
        self::assertSame([], $violations);
    }

    /** @return iterable<string,array{string,list<string>}> */
    public static function pages(): iterable
    {
        yield 'development build' => ["php scripts/build-application.php --target dev --tag baander:local\n", ['development image build', 'host PHP']];
        yield 'development build with equals' => ["build-application.php --target=dev\n", ['development image build', 'host PHP']];
        yield 'console in the development app' => ["dc exec app php bin/console app:user:list\n", ['development stack app service']];
        yield 'console without a terminal in the development app' => ["dc exec -T app php bin/console app:health:check\n", ['development stack app service']];
        yield 'operator image build' => ["The operator image is the target `--target dev-operator` of the Dockerfile.\n", []];
        yield 'deployment tool on the host' => ["php scripts/deploy-preset.php start --config /srv/baander/preset.json\n", ['host PHP']];
        yield 'worker controller on the host' => ["timeout 60s php bin/worker-deployment.php status /etc/baander/manifest.json\n", ['host PHP']];
        yield 'deployment tool with a PHP setting' => ["php -d memory_limit=1G scripts/deploy-preset.php status\n", ['host PHP']];
        yield 'deployment tool named in a sentence' => ["`deploy-preset.php start` runs the migrations.\n", ['host PHP']];
        yield 'one line of PHP in the preset web service' => ["dc exec web php -r 'echo PHP_VERSION;'\n", []];
        yield 'one line of PHP on the host' => ["| `APP_SECRET` | `php -r 'echo bin2hex(random_bytes(32));'` |\n", ['host PHP']];
        yield 'packages of the tooling on the host' => ["composer --working-dir=scripts install --no-dev\n", ['host PHP']];
        yield 'packages of the tooling, short option' => ["composer -d scripts install\n", ['host PHP']];
        yield 'deployment tool through its script' => ["deploy/preset/deploy.sh start --config /srv/baander/preset.json\n", []];
        yield 'console in the preset web service' => ["dc exec web php bin/console app:user:list\ndc exec -T web php bin/console app:health:check\n", []];
    }

    /** @param list<string> $expected */
    #[DataProvider('pages')]
    public function testRulesRecognizeWhatAnInstallationLacks(string $page, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn(string $violation): string => explode(': ', $violation, 2)[0],
            self::violations($page),
        ));
    }

    /** @return list<string> */
    private static function operatorPages(string $root): array
    {
        $pages = [$root . '/deploy/preset/README.md'];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/docs-book/part-1-operator-guide', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'md') {
                $pages[] = $file->getPathname();
            }
        }
        sort($pages);
        return $pages;
    }

    /** @return list<string> each as "rule: matched text" */
    private static function violations(string $page): array
    {
        $violations = [];
        foreach (self::RULES as $rule => $pattern) {
            preg_match_all($pattern, $page, $matches);
            foreach ($matches[0] as $match) {
                $violations[] = $rule . ': ' . $match;
            }
        }
        return $violations;
    }
}
