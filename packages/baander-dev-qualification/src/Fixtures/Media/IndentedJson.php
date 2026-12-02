<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

/**
 * JSON with two-space indentation, unescaped slashes, ASCII-escaped Unicode and
 * whole floats kept as floats: the layout of the committed fixture manifests.
 * Decode documents that pass through with objects as stdClass so `{}` stays `{}`.
 */
final class IndentedJson
{
    public static function encode(mixed $value): string
    {
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $lines = preg_replace_callback(
            '/^((?: {4})+)/m',
            static function (array $match): string {
                $indent = strlen($match[1]);
                return str_repeat(' ', intdiv($indent, 2));
            },
            $json,
        ) ?? throw new \RuntimeException('Cannot indent the JSON document.');
        return $lines;
    }

    public static function write(string $path, mixed $value): void
    {
        $contents = self::encode($value) . "\n";
        if (file_put_contents($path, $contents) !== strlen($contents)) {
            throw new \RuntimeException('Cannot write ' . $path . '.');
        }
    }
}
