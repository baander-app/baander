<?php

declare(strict_types=1);

namespace App\Discovery\Infrastructure\Lan;

/**
 * Answers a client's search for servers on the local network: the datagram REQUEST gets a JSON
 * object with this server's name, origin and versions. Anyone can send that datagram with a forged
 * sender, and the answer is longer than the question, so only private, link-local and loopback
 * senders get one, each at most once per SENDER_INTERVAL_SECONDS and all together at most
 * ANSWERS_PER_SECOND times a second.
 *
 * bin/lan-discovery.php loads this file without an autoloader, so it uses no other class.
 */
final class LanDiscoveryResponder
{
    public const int PORT = 41234;
    public const string REQUEST = 'BAANDER_DISCOVER';
    public const string SERVER_VERSION = '1.0';
    public const string API_VERSION = '2.0.0';
    /** A client repeats its search every second, to several addresses of the same server. */
    public const float SENDER_INTERVAL_SECONDS = 0.5;
    public const int ANSWERS_PER_SECOND = 20;

    /** @var array<string, float> when each sender was last answered, oldest first, kept for one second */
    private array $answered = [];

    public function __construct(private readonly string $name, private readonly string $origin) {}

    /**
     * @param string $sender the datagram's source, `address:port`
     * @param float $now seconds on a clock that never goes back
     *
     * @return string|null the answer to send to $sender, or null for none
     */
    public function answer(string $datagram, string $sender, float $now): ?string
    {
        if ($datagram !== self::REQUEST || !self::isLocal($sender)) {
            return null;
        }
        $this->answered = array_filter($this->answered, static fn(float $at): bool => $now - $at < 1.0);
        if ($now - ($this->answered[$sender] ?? -INF) < self::SENDER_INTERVAL_SECONDS || count($this->answered) >= self::ANSWERS_PER_SECOND) {
            return null;
        }
        $this->answered[$sender] = $now;

        return json_encode([
            'name' => $this->name,
            'url' => $this->origin,
            'version' => self::SERVER_VERSION,
            'api_version' => self::API_VERSION,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function isLocal(string $sender): bool
    {
        $address = ip2long(strstr($sender, ':', true) ?: '');
        if ($address === false) {
            return false;
        }

        return array_any(
            [['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['169.254.0.0', 16], ['127.0.0.0', 8]],
            static fn(array $network): bool => ($address ^ (int) ip2long($network[0])) >> (32 - $network[1]) === 0,
        );
    }
}
