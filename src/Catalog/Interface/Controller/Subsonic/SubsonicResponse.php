<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use Symfony\Component\HttpFoundation\Response;

/** Renders a Subsonic REST response as the protocol's JSON or XML envelope. */
final readonly class SubsonicResponse
{
    public const string API_VERSION = '1.16.1';
    public const string SERVER_TYPE = 'baander';
    public const string SERVER_VERSION = '1.0';

    /** @param array<string, mixed> $data */
    public static function ok(array $data, string $format): Response
    {
        $root = [
            'status' => 'ok',
            'version' => self::API_VERSION,
            'type' => self::SERVER_TYPE,
            'serverVersion' => self::SERVER_VERSION,
            ...$data,
        ];

        return self::render($root, $format);
    }

    public static function error(int $code, string $message, string $format): Response
    {
        $root = [
            'status' => 'failed',
            'version' => self::API_VERSION,
            'type' => self::SERVER_TYPE,
            'serverVersion' => self::SERVER_VERSION,
            'error' => ['code' => $code, 'message' => $message],
        ];

        return self::render($root, $format);
    }

    /** @param array<string, mixed> $root */
    private static function render(array $root, string $format): Response
    {
        $format = strtolower($format);
        if ($format === 'xml' || $format === '') {
            return new Response(self::xml($root), Response::HTTP_OK, [
                'Content-Type' => 'text/xml; charset=utf-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        $body = json_encode(
            ['subsonic-response' => $root],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return new Response($body, Response::HTTP_OK, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param array<string, mixed> $root */
    private static function xml(array $root): string
    {
        $status = (string) $root['status'];
        $version = (string) $root['version'];
        $type = (string) $root['type'];
        $serverVersion = (string) $root['serverVersion'];
        $body = '';
        foreach ($root as $key => $value) {
            if (in_array($key, ['status', 'version', 'type', 'serverVersion'], true)) {
                continue;
            }
            if ($key === 'error' && is_array($value)) {
                $body .= sprintf(
                    '<error code="%d" message="%s"/>',
                    (int) ($value['code'] ?? 0),
                    self::escape((string) ($value['message'] ?? '')),
                );
                continue;
            }
            $body .= self::element((string) $key, $value);
        }

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?><subsonic-response xmlns="http://subsonic.org/restapi" status="%s" version="%s" type="%s" serverVersion="%s">%s</subsonic-response>',
            self::escape($status),
            self::escape($version),
            self::escape($type),
            self::escape($serverVersion),
            $body,
        );
    }

    private static function element(string $name, mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_array($value) && array_is_list($value)) {
            $parts = '';
            foreach ($value as $item) {
                $parts .= self::element($name, $item);
            }

            return $parts;
        }
        if (is_array($value)) {
            $children = '';
            foreach ($value as $key => $child) {
                $children .= self::element((string) $key, $child);
            }

            return '<' . $name . '>' . $children . '</' . $name . '>';
        }
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }

        return '<' . $name . '>' . self::escape((string) $value) . '</' . $name . '>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
