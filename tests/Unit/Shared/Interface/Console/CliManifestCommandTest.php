<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\Console;

use App\Shared\Interface\Console\CliManifestCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CliManifestCommandTest extends TestCase
{
    /** The manifest is machine output: formatter tags and escaping backslashes in it stay as written. */
    public function testTheManifestIsJsonThatCarriesEveryDescriptionAsWritten(): void
    {
        $description = 'Reads C:\\<dir> and prints <info>styled</info> text';
        $application = new Application();
        $application->addCommand(new Command('app:test:described')->setDescription($description));
        $application->addCommand(new CliManifestCommand());

        $tester = new CommandTester($application->find('app:cli:manifest'));
        self::assertSame(Command::SUCCESS, $tester->execute([], ['decorated' => true]));

        $manifest = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        $described = array_column($manifest['console']['commands'], 'description', 'name');
        self::assertSame($description, $described['app:test:described']);
    }
}
