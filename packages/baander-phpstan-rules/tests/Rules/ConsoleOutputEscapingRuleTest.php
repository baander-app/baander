<?php

declare(strict_types=1);

namespace Baander\PHPStan\Tests\Rules;

use Baander\PHPStan\Rules\ConsoleOutputEscapingRule;
use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\AdminCommandSupport;
use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\PublicId;
use Baander\PHPStan\Tests\Rules\Data\ConsoleOutput\TerminalText;
use PhpParser\Node\Expr\CallLike;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * The fixtures mark each reported line with a comment that names the error and the sink, such as
 * "// unescaped text()"; every unmarked sink call must pass.
 *
 * @extends RuleTestCase<ConsoleOutputEscapingRule>
 */
final class ConsoleOutputEscapingRuleTest extends RuleTestCase
{
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/rules-test.neon'];
    }

    protected function getRule(): Rule
    {
        return new ConsoleOutputEscapingRule(TerminalText::class, AdminCommandSupport::class, [PublicId::class]);
    }

    public function testNodeTypeCoversMethodAndStaticCalls(): void
    {
        self::assertSame(CallLike::class, $this->getRule()->getNodeType());
    }

    public function testFormatterSinksAcceptOnlyEscapedOrMarkupFreeValues(): void
    {
        $this->analyseMarked(__DIR__ . '/data/console-output-formatter.php');
    }

    public function testBlockRawAndPlainOutputAndEscapingTwice(): void
    {
        $this->analyseMarked(__DIR__ . '/data/console-output-blocks.php');
    }

    public function testTestCodeSwooleTablesAndCodeOutsideTheApplicationAreIgnored(): void
    {
        $this->analyse([__DIR__ . '/data/console-output-outside.php'], []);
    }

    public function testTheDefaultSanitizerIsTheApplicationsTerminalText(): void
    {
        // The package names the class instead of importing it, so a rename must be caught here.
        $default = new \ReflectionClass(ConsoleOutputEscapingRule::class)->getConstructor()?->getParameters()[0]->getDefaultValue();

        self::assertSame('App\Shared\Interface\Console\TerminalText', $default);
    }

    private function analyseMarked(string $fixture): void
    {
        $expected = [];
        foreach (file($fixture, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
            if (preg_match('~// (unescaped|escapedBlock|raw|plain|doubleEscape) (\S+)$~', $line, $marker) === 1) {
                $expected[] = [self::message($marker[1], $marker[2]), $index + 1, ConsoleOutputEscapingRule::TIP];
            }
        }
        self::assertNotSame([], $expected, 'The fixture marks no reported line.');

        $this->analyse([$fixture], $expected);
    }

    private static function message(string $error, string $sink): string
    {
        return match ($error) {
            'unescaped' => $sink . ' prints a value the formatter would read as markup or that may carry terminal controls; pass it through TerminalText::literal(), or TerminalText::literalRows() for table rows.',
            'escapedBlock' => 'The message of ' . $sink . ' is escaped by the block; TerminalText::literal() in it prints the escaping backslashes. Use TerminalText::clean() to drop terminal controls.',
            'raw' => 'Raw output of ' . $sink . ' skips the formatter, so it must carry no terminal controls: pass a constant, TerminalText::clean(), TerminalText::clip() or JSON that escapes non-ASCII characters.',
            'plain' => 'Plain output of ' . $sink . ' strips tags from the formatted text and cuts stored text at its first "<"; print it in normal output with TerminalText::literal().',
            'doubleEscape' => 'TerminalText::' . $sink . '() of an escaped value escapes it twice and prints the backslashes.',
        };
    }
}
