<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

use App\Shared\Application\Exception\InvalidInputException;

/** One member input as the menu runtime's command line, built only from these bounded choices. */
final readonly class DiscMenuControl
{
    public const array KEYS = ['up', 'down', 'left', 'right', 'enter'];
    public const array MENUS = ['root', 'title'];
    /** Largest coded frame coordinate a pointer may name; Blu-ray frames are 1920 pixels wide. */
    public const int MAX_COORDINATE = 1919;

    private function __construct(public string $command)
    {
    }

    public static function key(string $key): self
    {
        return new self('key ' . self::choice($key, self::KEYS, 'key'));
    }

    public static function pointer(int $x, int $y): self
    {
        return new self(sprintf('pointer %d %d', self::coordinate($x, 'x'), self::coordinate($y, 'y')));
    }

    public static function activate(int $x, int $y): self
    {
        return new self(sprintf('activate %d %d', self::coordinate($x, 'x'), self::coordinate($y, 'y')));
    }

    public static function menu(string $menu): self
    {
        return new self('menu ' . self::choice($menu, self::MENUS, 'menu'));
    }

    /** @param list<string> $choices */
    private static function choice(string $value, array $choices, string $field): string
    {
        if (!in_array($value, $choices, true)) {
            throw new InvalidInputException('The disc menu input is invalid.', [$field => ['Choose one of: ' . implode(', ', $choices) . '.']]);
        }

        return $value;
    }

    private static function coordinate(int $value, string $field): int
    {
        if ($value < 0 || $value > self::MAX_COORDINATE) {
            throw new InvalidInputException('The disc menu input is invalid.', [$field => ['Use a coordinate from 0 to ' . self::MAX_COORDINATE . '.']]);
        }

        return $value;
    }
}
