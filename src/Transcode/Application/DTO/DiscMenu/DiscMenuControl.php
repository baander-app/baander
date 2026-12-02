<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;

/** One member input as the menu runtime's command line, built only from these bounded choices. */
final readonly class DiscMenuControl
{
    public const array KEYS = ['up', 'down', 'left', 'right', 'enter'];
    public const array MENUS = ['root', 'title'];

    /** Largest coded frame coordinate a pointer may name; Blu-ray frames are 1920 pixels wide. */
    public const int MAX_COORDINATE = 1919;

    /** Title numbers the runtime grammar admits; a Blu-ray playlist number can be 0. */
    public const int MIN_TITLE = 0;
    public const int MAX_TITLE = 99_999;

    /** Largest title position a menu call may name, one day in seconds. */
    public const int MAX_SECONDS = 86_400;

    /**
     * @param list<DiscMenuStatus> $statuses   the session statuses that accept the input
     * @param bool                 $duringPopup whether a pop-up menu open over the playing title takes it too
     */
    private function __construct(
        public string $command,
        private array $statuses,
        private bool $duringPopup = false,
    ) {
    }

    public static function key(string $key): self
    {
        return self::duringMenu('key ' . self::choice($key, self::KEYS, 'key'));
    }

    public static function pointer(int $x, int $y): self
    {
        return self::duringMenu(sprintf('pointer %d %d', self::coordinate($x, 'x'), self::coordinate($y, 'y')));
    }

    public static function activate(int $x, int $y): self
    {
        return self::duringMenu(sprintf('activate %d %d', self::coordinate($x, 'x'), self::coordinate($y, 'y')));
    }

    /**
     * A call of an authored menu, from a menu or from title playback. With a position the runtime
     * first places its navigation in that title at that title time, so the menu's resume button
     * returns there.
     */
    public static function menu(string $menu, ?int $title = null, ?float $seconds = null): self
    {
        $command = 'menu ' . self::choice($menu, self::MENUS, 'menu');
        $statuses = [DiscMenuStatus::Menu, DiscMenuStatus::Content];
        if ($title === null && $seconds === null) {
            return new self($command, $statuses);
        }
        if ($title === null || $seconds === null) {
            throw self::invalid($title === null ? 'title' : 'seconds', 'Give the title and the position in it together.');
        }

        return new self(sprintf('%s %d %s', $command, self::title($title), self::seconds($seconds)), $statuses);
    }

    /** The viewer's playback reached the end of the title the session started. */
    public static function ended(int $title): self
    {
        return new self('ended ' . self::title($title), [DiscMenuStatus::Content]);
    }

    /**
     * Opens the Blu-ray pop-up menu of the playing title at the viewer's position, or closes the
     * open one.
     */
    public static function popup(int $title, float $seconds): self
    {
        return new self(sprintf('popup %d %s', self::title($title), self::seconds($seconds)), [DiscMenuStatus::Content]);
    }

    /** Whether a session in the status takes the input; menu input also reaches an open pop-up. */
    public function acceptedIn(DiscMenuStatus $status, bool $popupOpen = false): bool
    {
        return in_array($status, $this->statuses, true)
            || ($this->duringPopup && $popupOpen && $status === DiscMenuStatus::Content);
    }

    /** Why a session in another status refuses the input. */
    public function refusal(): ConflictException
    {
        return $this->statuses === [DiscMenuStatus::Content]
            ? new ConflictException('The disc menu is not playing a title.', ['reason' => 'disc_menu_not_in_title'])
            : new ConflictException('The disc menu is not showing a menu.', ['reason' => 'disc_menu_not_in_menu']);
    }

    private static function duringMenu(string $command): self
    {
        return new self($command, [DiscMenuStatus::Menu], duringPopup: true);
    }

    /** @param list<string> $choices */
    private static function choice(string $value, array $choices, string $field): string
    {
        if (!in_array($value, $choices, true)) {
            throw self::invalid($field, 'Choose one of: ' . implode(', ', $choices) . '.');
        }

        return $value;
    }

    private static function coordinate(int $value, string $field): int
    {
        if ($value < 0 || $value > self::MAX_COORDINATE) {
            throw self::invalid($field, 'Use a coordinate from 0 to ' . self::MAX_COORDINATE . '.');
        }

        return $value;
    }

    private static function title(int $title): int
    {
        if ($title < self::MIN_TITLE || $title > self::MAX_TITLE) {
            throw self::invalid('title', sprintf('Use a title number from %d to %d.', self::MIN_TITLE, self::MAX_TITLE));
        }

        return $title;
    }

    /** Millisecond precision in the locale-independent decimal form the runtime parses. */
    private static function seconds(float $seconds): string
    {
        if (!is_finite($seconds) || $seconds < 0 || $seconds > self::MAX_SECONDS) {
            throw self::invalid('seconds', 'Use a title position from 0 to ' . self::MAX_SECONDS . ' seconds.');
        }

        return sprintf('%.3F', $seconds);
    }

    private static function invalid(string $field, string $message): InvalidInputException
    {
        return new InvalidInputException('The disc menu input is invalid.', [$field => [$message]]);
    }
}
