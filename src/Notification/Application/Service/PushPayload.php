<?php

declare(strict_types=1);

namespace App\Notification\Application\Service;

use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * What a browser gets. Its `notification` part is the form that Safari and Firefox show by themselves when the
 * service worker does not; `mutable` lets the worker handle the message first.
 */
final readonly class PushPayload
{
    /** RFC 8291 leaves 3,993 bytes of plain text in the 4,096 that every push service takes. */
    private const int MAX_BYTES = 3_993;

    private const int MAX_TITLE_BYTES = 300;

    /** A text with many quotes or backslashes grows in JSON, so a shorter one is tried until it fits. */
    private const array BODY_BYTES = [1_200, 600, 200, 0];

    /** Both stand beside `notification`, not in it: a browser ignores them there and shows the message without the worker. */
    private const array DECLARATIVE = ['web_push' => 8030, 'mutable' => true];

    public function __construct(private JsonEncoder $encoder) {}

    public function encode(string $title, string $body, string $url): string
    {
        $title = self::cut($title, self::MAX_TITLE_BYTES);
        foreach (self::BODY_BYTES as $bytes) {
            $text = self::cut($body, $bytes);
            $payload = $this->encoder->encode([
                'title' => $title,
                'body' => $text,
                'icon' => '/icons/notification.png',
                'url' => $url,
                ...self::DECLARATIVE,
                'notification' => ['title' => $title, 'body' => $text, 'navigate' => $url, 'lang' => 'en'],
            ], 'json', ['json_encode_options' => \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR]);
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
