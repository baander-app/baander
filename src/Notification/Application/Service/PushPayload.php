<?php

declare(strict_types=1);

namespace App\Notification\Application\Service;

use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * What the service worker of the web app gets. It has no declarative form (`web_push`), which Firefox 162 shows
 * without asking the worker. The worker alone knows whether the account is still signed in, and brings an open
 * window to the front instead of loading a page.
 */
final readonly class PushPayload
{
    /** RFC 8291 leaves 3,993 bytes of plain text in the 4,096 that every push service takes. */
    private const int MAX_BYTES = 3_993;

    private const int MAX_TITLE_BYTES = 300;

    /** A text with many quotes or backslashes grows in JSON, so a shorter one is tried until it fits. */
    private const array BODY_BYTES = [2_400, 1_200, 400, 0];

    public function __construct(private JsonEncoder $encoder) {}

    public function encode(string $title, string $body, string $url): string
    {
        $message = ['title' => self::cut($title, self::MAX_TITLE_BYTES), 'icon' => '/icons/notification.png', 'url' => $url];
        foreach (self::BODY_BYTES as $bytes) {
            $payload = $this->encoder->encode(
                [...$message, 'body' => self::cut($body, $bytes)],
                'json',
                ['json_encode_options' => \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR],
            );
            if (strlen($payload) <= self::MAX_BYTES) {
                break;
            }
        }

        return $payload;
    }

    private static function cut(string $text, int $bytes): string
    {
        $text = (string) preg_replace('/\p{Cc}+/u', ' ', mb_scrub($text, 'UTF-8'));

        return match (true) {
            strlen($text) <= $bytes => $text,
            $bytes === 0 => '',
            default => mb_strcut($text, 0, $bytes - strlen('…'), 'UTF-8') . '…',
        };
    }
}
