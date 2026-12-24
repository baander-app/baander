<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use Symfony\Component\HttpFoundation\Response;

/**
 * Renders a Subsonic answer in the protocol's JSON or XML envelope from one array. In XML a scalar
 * is an attribute of its element, an array a child element, a list a child element per item, and
 * a scalar named `value` the text of its element. The scalars of an info element are child elements.
 */
final readonly class SubsonicResponse
{
    public const string API_VERSION = '1.16.1';
    public const string SERVER_TYPE = 'baander';
    public const string SERVER_VERSION = '1.0';

    private const string NAMESPACE = 'http://subsonic.org/restapi';

    private const array INFO_ELEMENTS = ['albumInfo', 'artistInfo', 'artistInfo2'];

    /** @param array<string, mixed> $data */
    public static function ok(array $data, string $format): Response
    {
        return self::render('ok', $data, $format);
    }

    public static function error(int $code, string $message, string $format): Response
    {
        return self::render('failed', ['error' => ['code' => $code, 'message' => $message]], $format);
    }

    /** @param array<string, mixed> $data */
    private static function render(string $status, array $data, string $format): Response
    {
        $envelope = [
            'status' => $status,
            'version' => self::API_VERSION,
            'type' => self::SERVER_TYPE,
            'serverVersion' => self::SERVER_VERSION,
            'openSubsonic' => true,
            ...$data,
        ];
        [$body, $type] = $format === 'json'
            ? [
                json_encode(['subsonic-response' => $envelope], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'application/json; charset=utf-8',
            ]
            : [
                '<?xml version="1.0" encoding="UTF-8"?>' . self::element('subsonic-response', ['xmlns' => self::NAMESPACE, ...$envelope]),
                'text/xml; charset=utf-8',
            ];

        return new Response($body, Response::HTTP_OK, ['Content-Type' => $type, 'Cache-Control' => 'no-store']);
    }

    /** @param array<array-key, mixed>|bool|float|int|string $content */
    private static function element(string $name, array|bool|float|int|string $content): string
    {
        $attributes = '';
        $children = '';
        foreach (is_array($content) ? $content : ['value' => $content] as $key => $value) {
            match (true) {
                $value === null => null,
                is_array($value) && array_is_list($value) => $children .= implode('', array_map(
                    static fn (array|bool|float|int|string $item): string => self::element((string) $key, $item),
                    $value,
                )),
                is_array($value) => $children .= self::element((string) $key, $value),
                $key === 'value' => $children .= self::text($value),
                in_array($name, self::INFO_ELEMENTS, true) => $children .= self::element((string) $key, $value),
                default => $attributes .= sprintf(' %s="%s"', $key, self::attribute($value)),
            };
        }

        return $children === '' ? "<$name$attributes/>" : "<$name$attributes>$children</$name>";
    }

    private static function attribute(bool|float|int|string $value): string
    {
        // A parser turns a bare tab or line end in an attribute into a space.
        return strtr(self::text($value), ["\t" => '&#9;', "\n" => '&#10;', "\r" => '&#13;']);
    }

    private static function text(bool|float|int|string $value): string
    {
        $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }
}
