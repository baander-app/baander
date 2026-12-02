<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\DTO\DiscMenu;

use App\Shared\Application\Exception\InvalidInputException;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuRuntimeProcess;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiscMenuControlTest extends TestCase
{
    public function testEachControlIsALineOfTheRuntimeGrammarTakenInItsOwnStatuses(): void
    {
        $controls = [
            [DiscMenuControl::key('enter'), 'key enter', [DiscMenuStatus::Menu]],
            [DiscMenuControl::pointer(12, 34), 'pointer 12 34', [DiscMenuStatus::Menu]],
            [DiscMenuControl::activate(0, 1919), 'activate 0 1919', [DiscMenuStatus::Menu]],
            [DiscMenuControl::menu('title'), 'menu title', [DiscMenuStatus::Menu, DiscMenuStatus::Content]],
            [DiscMenuControl::menu('root', 1, 3825.2), 'menu root 1 3825.200', [DiscMenuStatus::Menu, DiscMenuStatus::Content]],
            [DiscMenuControl::menu('root', 99_999, 86_400.0), 'menu root 99999 86400.000', [DiscMenuStatus::Menu, DiscMenuStatus::Content]],
            [DiscMenuControl::menu('root', 2, 0.0004), 'menu root 2 0.000', [DiscMenuStatus::Menu, DiscMenuStatus::Content]],
            [DiscMenuControl::ended(1), 'ended 1', [DiscMenuStatus::Content]],
        ];

        foreach ($controls as [$control, $command, $statuses]) {
            $accepting = array_filter(DiscMenuStatus::cases(), $control->acceptedIn(...)) |> array_values(...);

            self::assertSame($command, $control->command);
            self::assertTrue(DiscMenuRuntimeProcess::accepts($control->command), $command);
            self::assertSame($statuses, $accepting, $command);
        }
    }

    public function testARefusalNamesWhatTheSessionIsNotShowing(): void
    {
        self::assertSame('disc_menu_not_in_menu', DiscMenuControl::key('up')->refusal()->details['reason'] ?? null);
        self::assertSame('disc_menu_not_in_menu', DiscMenuControl::menu('root', 1, 1.0)->refusal()->details['reason'] ?? null);
        self::assertSame('disc_menu_not_in_title', DiscMenuControl::ended(1)->refusal()->details['reason'] ?? null);
    }

    /** @param Closure(): DiscMenuControl $control */
    #[DataProvider('invalidControls')]
    public function testAControlOutsideItsBoundsIsInvalidInput(Closure $control, string $field): void
    {
        try {
            $control();
            self::fail('The control was accepted.');
        } catch (InvalidInputException $invalid) {
            self::assertArrayHasKey($field, $invalid->details);
        }
    }

    /** @return iterable<string, array{Closure(): DiscMenuControl, string}> */
    public static function invalidControls(): iterable
    {
        yield 'menu at a position without a title' => [static fn (): DiscMenuControl => DiscMenuControl::menu('root', null, 12.5), 'title'];
        yield 'menu in a title without a position' => [static fn (): DiscMenuControl => DiscMenuControl::menu('root', 1), 'seconds'];
        yield 'menu at a negative title' => [static fn (): DiscMenuControl => DiscMenuControl::menu('root', -1, 1.0), 'title'];
        yield 'menu before the title starts' => [static fn (): DiscMenuControl => DiscMenuControl::menu('root', 1, -0.001), 'seconds'];
        yield 'menu beyond a day' => [static fn (): DiscMenuControl => DiscMenuControl::menu('root', 1, 86_400.5), 'seconds'];
        yield 'menu at no number' => [static fn (): DiscMenuControl => DiscMenuControl::menu('root', 1, NAN), 'seconds'];
        yield 'unsupported menu' => [static fn (): DiscMenuControl => DiscMenuControl::menu('chapter'), 'menu'];
        yield 'end of a negative title' => [static fn (): DiscMenuControl => DiscMenuControl::ended(-1), 'title'];
        yield 'pop-up beyond a day' => [static fn (): DiscMenuControl => DiscMenuControl::popup(800, 86_400.5), 'seconds'];
        yield 'end beyond the title range' => [static fn (): DiscMenuControl => DiscMenuControl::ended(100_000), 'title'];
    }
}
