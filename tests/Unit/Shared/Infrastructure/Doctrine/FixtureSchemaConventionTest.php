<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Doctrine;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A build of the application's schema runs every migration, which takes longer than most tests that
 * need it. `FixtureSchema::take()` builds once for a test process. A direct call of the build is for
 * a file that tests the build, or a program that builds one schema for itself.
 */
final class FixtureSchemaConventionTest extends TestCase
{
    private const string BUILD = 'FinalSchemaBootstrap';

    private const array OWN_BUILDS = [
        // The build, a comment that names it, and this list.
        'tests/Support/FinalSchemaBootstrap.php',
        'tests/Support/FixtureTables.php',
        'tests/Unit/Shared/Infrastructure/Doctrine/FixtureSchemaConventionTest.php',
        // The helper, and the test that compares its schema with a new build.
        'tests/Support/FixtureSchema.php',
        'tests/Integration/FixtureSchemaTest.php',
        // Tests the migrations and what the build refuses.
        'tests/Integration/InitialSchemaMigrationTest.php',
        // Programs that a runtime test starts once.
        'tests/Fixtures/Session/playback-snapshot-cost.php',
        'tests/Fixtures/Worker/create-deployment.php',
        'tests/Fixtures/messaging-runtime.php',
        'tests/Fixtures/outbox-runtime.php',
        'tests/Fixtures/producer-runtime.php',
    ];

    public function testTestsTakeTheirSchemaFromTheHelper(): void
    {
        $root = dirname(__DIR__, 5);
        $builds = [];
        foreach (Finder::create()->files()->in($root . '/tests')->name('*.php')->contains(self::BUILD) as $file) {
            $builds[] = 'tests/' . $file->getRelativePathname();
        }

        self::assertEqualsCanonicalizing(
            self::OWN_BUILDS,
            $builds,
            'Take the schema with FixtureSchema::take() instead of building it for each test, or list the file here with its reason. Remove a listed file that no longer builds.',
        );
    }
}
