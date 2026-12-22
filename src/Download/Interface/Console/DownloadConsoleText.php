<?php

declare(strict_types=1);

namespace App\Download\Interface\Console;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\Console\Helper\Helper;

/** How the app:download:* commands read the public IDs they are given and print sizes and ages. */
final class DownloadConsoleText
{
    private function __construct()
    {
    }

    /**
     * @param string $label what the value identifies, such as "The download ID", as the error message names it
     *
     * @throws InvalidInputException when the value is not a public ID
     */
    public static function publicId(mixed $value, string $label): PublicId
    {
        try {
            return PublicId::fromString(is_string($value) ? $value : '');
        } catch (\InvalidArgumentException $error) {
            throw new InvalidInputException(sprintf('%s must be a public ID.', $label), previous: $error);
        }
    }

    public static function size(int $bytes): string
    {
        return sprintf('%s (%d bytes)', Helper::formatMemory(max(0, $bytes)), max(0, $bytes));
    }

    public static function age(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds >= 86_400) {
            return sprintf('%dd %dh', intdiv($seconds, 86_400), intdiv($seconds % 86_400, 3600));
        }
        if ($seconds >= 3600) {
            return sprintf('%dh %dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
        }
        if ($seconds >= 60) {
            return sprintf('%dm', intdiv($seconds, 60));
        }

        return sprintf('%ds', $seconds);
    }
}
